<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\NumberSequence;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\MedicationCategory;
use App\Modules\Pharmacy\Services\InteractionChecker;
use App\Modules\Pharmacy\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class PrescriptionService
{
    public const OVERRIDE_MIN_LENGTH = 15;

    /** Course length assumed for an item with no duration when deciding whether the patient is still on it (same assumption the pharmacy uses). */
    private const DEFAULT_COURSE_DAYS = 30;

    private const CURRENT = ['issued', 'verified', 'completed'];

    public function __construct(
        private readonly AllergyChecker $allergies,
        private readonly EncounterService $encounters,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
        private readonly NumberSequence $numbers,
        private readonly InteractionChecker $interactions,
    ) {}

    /**
     * Issue a prescription. Three checks can stop it with 409 unless the prescriber gives a clinical reason (stored on the prescription and audited): a
     * recorded-allergy match (by medicine name, brand, ingredient or drug class), a medicine the patient is already on (duplicate therapy), and a
     * CONTRAINDICATED interaction among the items or with what the patient is currently taking. The same medicine twice in one prescription is always refused.
     * Lesser interactions do not stop it; they come back as `screening_warnings`. Controlled medicines have their own rules (see assertControlledRules).
     *
     * @param  array{repeats_allowed?: int, repeat_interval_days?: ?int, interaction_override_reason?: ?string}  $opts
     */
    public function issue(Encounter $encounter, array $items, User $prescriber, ?string $overrideReason, ?string $dispensingFacilityId = null, ?string $duplicateOverrideReason = null, ?string $replaces = null, array $opts = []): Prescription
    {
        $this->encounters->assertOpen($encounter);

        return $this->create($encounter, $items, $prescriber, $overrideReason, $dispensingFacilityId, $duplicateOverrideReason, $replaces, $opts);
    }

    private function create(Encounter $encounter, array $items, User $prescriber, ?string $overrideReason, ?string $dispensingFacilityId, ?string $duplicateOverrideReason, ?string $replaces, array $opts, ?Prescription $repeatOf = null, ?User $issuedBy = null): Prescription
    {
        $this->assertNoRepeatedItem($items);
        $repeats = (int) ($opts['repeats_allowed'] ?? 0);
        $this->assertControlledRules($items, $repeats);
        $conflicts = $this->allergies->conflictsForDrugs($encounter->patient_id, $this->drugsToScreen($items));
        if ($conflicts && ! $this->hasReason($overrideReason)) {
            throw new ClinicalException('allergy_conflict', 'A recorded allergy matches a prescribed medication. Review, or confirm with a clinical reason.', 409, ['conflicts' => $conflicts]);
        }
        $duplicates = $repeatOf ? [] : $this->duplicateTherapy($encounter->patient_id, $items);
        if ($duplicates && ! $this->hasReason($duplicateOverrideReason)) {
            throw new ClinicalException('duplicate_therapy', 'The patient already has a current prescription for a medicine on this one. Review, or confirm with a clinical reason.', 409, ['duplicates' => $duplicates]);
        }
        $found = $this->interactionsFor($encounter->patient_id, $items, $repeatOf?->id);
        $blocking = array_values(array_filter($found, fn ($i) => $i['severity'] === 'contraindicated'));
        $interactionReason = $opts['interaction_override_reason'] ?? null;
        if ($blocking && ! $this->hasReason($interactionReason)) {
            throw new ClinicalException('interaction_contraindicated', 'A contraindicated interaction was found. Review, or confirm with a clinical reason.', 409, ['interactions' => $blocking]);
        }

        $prescription = DB::transaction(function () use ($encounter, $items, $prescriber, $overrideReason, $conflicts, $dispensingFacilityId, $duplicates, $duplicateOverrideReason, $replaces, $opts, $repeats, $repeatOf, $issuedBy, $blocking, $interactionReason) {
            $prescription = new Prescription(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'prescriber_user_id' => $prescriber->id,
                'status' => 'issued', 'allergy_override_reason' => $conflicts ? $overrideReason : null, 'dispensing_facility_id' => $dispensingFacilityId,
                'prescription_number' => 'RX-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'prescription'), 6, '0', STR_PAD_LEFT),
                'valid_until' => now()->addDays(max(1, (int) config('salora.prescribing.validity_days', 30))),
                'duplicate_override_reason' => $duplicates ? $duplicateOverrideReason : null, 'replaces_prescription_id' => $replaces,
                'repeats_allowed' => $repeatOf ? 0 : $repeats, 'repeats_remaining' => $repeatOf ? 0 : $repeats, 'repeat_interval_days' => $repeatOf ? null : ($repeats > 0 ? (int) ($opts['repeat_interval_days'] ?? 28) : null),
                'repeat_of_id' => $repeatOf?->id, 'repeat_root_id' => $repeatOf ? ($repeatOf->repeat_root_id ?? $repeatOf->id) : null, 'repeat_number' => $repeatOf ? (int) $repeatOf->repeat_number + 1 : 0,
                'repeat_issued_by' => $issuedBy?->id, 'interaction_override_reason' => $blocking ? $interactionReason : null]);
            $prescription->save();
            foreach ($items as $item) {
                $prescription->items()->create($item);
            }
            if ($conflicts) {
                $this->audit->record('prescription.allergy_override', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
                    'facility_id' => $encounter->facility_id, 'justification' => $overrideReason, 'changes' => ['conflict_count' => count($conflicts), 'max_severity' => collect($conflicts)->pluck('severity')->first()]]);
            }
            if ($duplicates) {
                $this->audit->record('prescription.duplicate_override', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
                    'facility_id' => $encounter->facility_id, 'justification' => $duplicateOverrideReason, 'changes' => ['duplicate_count' => count($duplicates)]]);
            }
            if ($blocking) {
                $this->audit->record('prescription.interaction_override', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
                    'facility_id' => $encounter->facility_id, 'justification' => $interactionReason, 'changes' => ['interaction_count' => count($blocking)]]);
            }
            if ($this->containsControlled($items)) {
                $this->audit->record('prescription.controlled_issued', ['entity_type' => 'prescription', 'entity_id' => $prescription->id, 'facility_id' => $encounter->facility_id]);
            }

            return $prescription;
        });
        $prescription->setAttribute('screening_warnings', array_values(array_filter($found, fn ($i) => $i['severity'] !== 'contraindicated')));

        return $prescription;
    }

    /**
     * The next supply of a prescription the prescriber authorized repeats for. It becomes a new prescription (new number, new validity) that the pharmacy
     * verifies and dispenses like any other, so allergies and interactions are screened again. Conditions: the previous one is fully dispensed, repeats are
     * left, the interval has passed, no controlled medicine, and that one has not been repeated already.
     */
    public function repeat(Prescription $previous, User $actor, ?string $allergyOverride = null, ?string $interactionOverride = null): Prescription
    {
        try {
            return DB::transaction(function () use ($previous, $actor, $allergyOverride, $interactionOverride) {
                $previous = Prescription::query()->whereKey($previous->id)->lockForUpdate()->firstOrFail();
                $rootId = $previous->repeat_root_id ?? $previous->id;
                $root = Prescription::query()->whereKey($rootId)->lockForUpdate()->firstOrFail();
                if (Prescription::query()->where('repeat_of_id', $previous->id)->exists()) {
                    throw new ClinicalException('already_repeated', 'This prescription has already been repeated.', 409);
                }
                if ($previous->status !== 'completed') {
                    throw new ClinicalException('not_dispensed', 'A prescription can be repeated once it has been fully dispensed.', 409);
                }
                if ((int) $root->repeats_remaining < 1) {
                    throw new ClinicalException('no_repeats_left', 'There are no repeats left on this prescription.', 409);
                }
                $days = (int) ($root->repeat_interval_days ?? 28);
                $lastSupply = \App\Modules\Pharmacy\Models\Dispensation::query()->where('prescription_id', $previous->id)->max('created_at');
                $due = \Illuminate\Support\Carbon::parse($lastSupply ?? $previous->updated_at)->addDays($days);
                if ($due->isFuture()) {
                    throw new ClinicalException('too_soon', "The next repeat is not due until {$due->toDateString()}.", 409, ['due' => $due->toDateString()]);
                }
                $items = $previous->items->whereNull('stopped_at')->values()->map(fn ($i) => $i->only(['medication_id', 'medication_name', 'dose', 'route', 'frequency', 'duration_days', 'quantity', 'instructions']))->all();
                if ($items === []) {
                    throw new ClinicalException('all_stopped', 'Every medicine on this prescription was stopped.', 409);
                }
                if ($this->containsControlled($items)) {
                    throw new ClinicalException('controlled_no_repeat', 'A controlled medicine cannot be repeated: it needs a new prescription.', 422);
                }
                $patient = Patient::query()->find($previous->patient_id);
                if (! $patient || $patient->status !== 'active') {
                    throw new ClinicalException('patient_inactive', 'The patient record is not active.', 422);
                }
                $encounter = Encounter::query()->findOrFail($previous->encounter_id);
                $prescriber = User::query()->findOrFail($previous->prescriber_user_id);
                $new = $this->create($encounter, $items, $prescriber, $allergyOverride, $previous->dispensing_facility_id, null, null, ['interaction_override_reason' => $interactionOverride], $previous, $actor);
                $root->forceFill(['repeats_remaining' => (int) $root->repeats_remaining - 1])->save();
                $this->audit->record('prescription.repeated', ['entity_type' => 'prescription', 'entity_id' => $new->id, 'facility_id' => $encounter->facility_id, 'changes' => ['repeat_of' => $previous->id, 'repeat_number' => $new->repeat_number]]);

                return $new;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ClinicalException('already_repeated', 'This prescription has already been repeated.', 409);
        }
    }

    /**
     * Replace a prescription: the original is cancelled (refused once dispensing has started) and a new one is issued in the same transaction,
     * linked to it. Nothing is changed in place, so the original stays on record exactly as it was issued.
     */
    public function revise(Prescription $original, array $items, User $prescriber, string $reason, ?string $overrideReason, ?string $dispensingFacilityId, ?string $duplicateOverrideReason, array $opts = []): Prescription
    {
        return DB::transaction(function () use ($original, $items, $prescriber, $reason, $overrideReason, $dispensingFacilityId, $duplicateOverrideReason, $opts) {
            $original = Prescription::query()->whereKey($original->id)->lockForUpdate()->firstOrFail();
            $encounter = Encounter::query()->findOrFail($original->encounter_id);
            $this->encounters->assertOpen($encounter);
            $this->cancelLocked($original, 'Revised: '.$reason);   // from here the original no longer counts as current therapy

            return $this->issue($encounter, $items, $prescriber, $overrideReason, $dispensingFacilityId, $duplicateOverrideReason, $original->id, $opts);
        });
    }

    public function cancel(Prescription $prescription, string $reason): Prescription
    {
        return DB::transaction(function () use ($prescription, $reason) {
            // Lock first: a concurrent dispense takes the same lock, so cancel and dispense cannot interleave.
            $prescription = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();

            return $this->cancelLocked($prescription, $reason);
        });
    }

    /**
     * End one medicine, whether or not it was already given out. Any prescriber who may treat the patient can do it: on a ward that is rarely the person who
     * ordered it. The pharmacy gives out no more of it, the ward's chart shows it as stopped, and it no longer counts as something the patient takes.
     */
    public function stop(PrescriptionItem $item, string $reason, User $by): Prescription
    {
        return DB::transaction(function () use ($item, $reason, $by) {
            // The lock that dispensing and recording a dose take as well.
            $rx = Prescription::query()->whereKey($item->prescription_id)->lockForUpdate()->firstOrFail();
            $item = PrescriptionItem::query()->whereKey($item->id)->firstOrFail();
            if ($item->stopped_at !== null) {
                throw new ClinicalException('already_stopped', 'This medicine has already been stopped.', 409);
            }
            if (in_array($rx->status, ['cancelled', 'rejected'], true)) {
                throw new ClinicalException('invalid_transition', "This prescription was {$rx->status}, so nothing on it is being taken.", 409);
            }
            $item->forceFill(['stopped_at' => now(), 'stopped_by' => $by->id, 'stop_reason' => trim($reason)])->save();
            $this->audit->record('prescription.medicine_stopped', ['entity_type' => 'prescription', 'entity_id' => $rx->id, 'facility_id' => Encounter::query()->whereKey($rx->encounter_id)->value('facility_id'),
                'justification' => trim($reason), 'changes' => ['prescription_item_id' => $item->id]]);
            app(PharmacyService::class)->closeWhenDone($rx);

            return $rx->refresh()->load('items');
        });
    }

    /** Whether the patient is on this medicine now, as far as the prescription says. */
    public function isCurrent(Prescription $rx, PrescriptionItem $item): bool
    {
        return in_array($rx->status, self::CURRENT, true) && ! $this->courseEnded($rx, $item);
    }

    private function cancelLocked(Prescription $prescription, string $reason): Prescription
    {
        // Once dispensing has started (or finished) a prescription can no longer be cancelled.
        if (! in_array($prescription->status, ['issued', 'verified'], true) || \App\Modules\Pharmacy\Models\DispensationItem::query()
            ->whereIn('prescription_item_id', $prescription->items()->select('id'))->exists()) {
            throw new ClinicalException('invalid_transition', "A {$prescription->status} prescription cannot be cancelled.", 422);
        }
        $prescription->fill(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 500)])->save();

        return $prescription;
    }

    private function hasReason(?string $reason): bool
    {
        return $reason !== null && mb_strlen(trim($reason)) >= self::OVERRIDE_MIN_LENGTH;
    }

    private function key(array $item): string
    {
        return ! empty($item['medication_id']) ? 'id:'.$item['medication_id'] : 'name:'.mb_strtolower(trim($item['medication_name']));
    }

    /** The same medicine twice on one prescription is a typing slip, not a clinical decision, so there is no override. */
    private function assertNoRepeatedItem(array $items): void
    {
        $seen = [];
        foreach ($items as $item) {
            $k = $this->key($item);
            if (isset($seen[$k])) {
                throw new ClinicalException('duplicate_item', "'{$item['medication_name']}' is listed twice on this prescription.", 422);
            }
            $seen[$k] = true;
        }
    }

    private function containsControlled(array $items): bool
    {
        $ids = array_filter(array_column($items, 'medication_id'));

        return $ids !== [] && Medication::query()->whereIn('id', $ids)->where('is_controlled', true)->exists();
    }

    /**
     * Controlled medicines (those the formulary marks controlled) need the quantity written out, a course no longer than `prescribing.controlled_max_days`
     * (default 30), and cannot carry repeats. This applies to formulary-linked items: a controlled medicine typed as free text cannot be recognized.
     */
    private function assertControlledRules(array $items, int $repeats): void
    {
        $ids = array_filter(array_column($items, 'medication_id'));
        if ($ids === []) {
            return;
        }
        $controlled = Medication::query()->whereIn('id', $ids)->where('is_controlled', true)->get()->keyBy('id');
        if ($controlled->isEmpty()) {
            return;
        }
        $max = (int) config('salora.prescribing.controlled_max_days', 30);
        $problems = [];
        foreach ($items as $item) {
            if (! isset($controlled[$item['medication_id'] ?? null])) {
                continue;
            }
            $name = $item['medication_name'];
            if (empty($item['quantity'])) {
                $problems[] = "{$name}: the quantity must be written out.";
            }
            if (empty($item['duration_days'])) {
                $problems[] = "{$name}: give the number of days.";
            } elseif ((int) $item['duration_days'] > $max) {
                $problems[] = "{$name}: a controlled medicine is limited to {$max} days.";
            }
        }
        if ($repeats > 0) {
            $problems[] = 'A controlled medicine cannot carry repeats.';
        }
        if ($problems) {
            throw new ClinicalException('controlled_rules', 'A controlled medicine needs: '.implode(' ', $problems), 422, ['problems' => $problems]);
        }
    }

    /**
     * Medicines on the new prescription that the patient still has on another current prescription (issued, verified or already dispensed, inside its course).
     * Matching is by formulary medicine or by identical name; it does not know brands, generics or drug classes of free-text entries.
     *
     * @return array<int, array{medication: string, prescription_number: ?string, prescribed_at: string}>
     */
    private function duplicateTherapy(string $patientId, array $items): array
    {
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$this->key($item)] = $item['medication_name'];
        }
        $found = [];
        foreach ($this->currentPrescriptions($patientId) as $rx) {
            foreach ($rx->items as $existing) {
                if ($this->courseEnded($rx, $existing)) {
                    continue;
                }
                $keys = ['name:'.mb_strtolower(trim($existing->medication_name))];
                if ($existing->medication_id) {
                    $keys[] = 'id:'.$existing->medication_id;
                }
                foreach ($keys as $k) {
                    if (isset($wanted[$k])) {
                        $found[] = ['medication' => $wanted[$k], 'prescription_number' => $rx->prescription_number, 'prescribed_at' => $rx->created_at->toIso8601String()];
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /** @return \Illuminate\Support\Collection<int, Prescription> */
    private function currentPrescriptions(string $patientId, ?string $exceptId = null)
    {
        return Prescription::query()->where('patient_id', $patientId)->whereIn('status', self::CURRENT)->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->with('items')->get();
    }

    private function courseEnded(Prescription $rx, $item): bool
    {
        return $item->stopped_at !== null || $rx->created_at->copy()->addDays($item->duration_days ?: self::DEFAULT_COURSE_DAYS)->isPast();
    }

    /**
     * Interactions among the items and between them and the patient's current medicines, from the rules THE ORGANIZATION loaded (none ship with the software).
     * Only formulary-linked items can be checked: an empty result means no configured rule matched, never that there is no interaction.
     *
     * @return array<int, array{severity: string, description: string, drugs: array<int,string>, ingredients: array<int,string>, source: ?string}>
     */
    private function interactionsFor(string $patientId, array $items, ?string $exceptPrescriptionId): array
    {
        $ids = array_values(array_filter(array_column($items, 'medication_id')));
        $meds = Medication::query()->with('ingredients')->whereIn('id', $ids)->get()->keyBy('id');
        $drugs = [];
        foreach ($items as $i => $item) {
            if ($m = $meds[$item['medication_id'] ?? null] ?? null) {
                $drugs[$item['medication_name'].'#'.$i] = $m->ingredients->pluck('name')->all() ?: [$m->generic_name];
            }
        }
        foreach ($this->currentPrescriptions($patientId, $exceptPrescriptionId) as $rx) {
            foreach ($rx->items as $existing) {
                if (! $existing->medication_id || $this->courseEnded($rx, $existing)) {
                    continue;
                }
                $m = Medication::query()->with('ingredients')->find($existing->medication_id);
                if ($m) {
                    $drugs[$existing->medication_name.' (current)'] = $m->ingredients->pluck('name')->all() ?: [$m->generic_name];
                }
            }
        }

        if (count($drugs) < 2) {
            return [];
        }

        // Only interactions that involve something on THIS prescription: what the patient already takes was screened when it was prescribed.
        return array_values(array_filter($this->interactions->check($drugs), fn ($i) => collect($i['drugs'])->contains(fn ($d) => ! str_ends_with($d, ' (current)'))));
    }

    /** @return array<int, array{label: string, names: array<int, ?string>}> one entry per item, so same-named items cannot hide each other; names include the drug class */
    private function drugsToScreen(array $items): array
    {
        $meds = Medication::query()->with('ingredients')->whereIn('id', array_filter(array_column($items, 'medication_id')))->get()->keyBy('id');
        $classes = MedicationCategory::query()->whereIn('id', $meds->pluck('category_id')->filter())->pluck('name', 'id');
        $drugs = [];
        foreach ($items as $item) {
            $m = $meds[$item['medication_id'] ?? null] ?? null;
            $drugs[] = ['label' => $item['medication_name'], 'names' => $m ? array_merge([$m->generic_name, $m->brand_name, $classes[$m->category_id] ?? null], $m->ingredients->pluck('name')->all()) : []];
        }

        return $drugs;
    }
}
