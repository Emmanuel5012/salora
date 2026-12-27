<?php

namespace App\Modules\Pharmacy\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Clinical\Services\AllergyChecker;
use App\Modules\Identity\Services\WitnessConfirmation;
use App\Modules\Inventory\Exceptions\InventoryException;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Pharmacy\Exceptions\PharmacyException;
use App\Modules\Pharmacy\Models\Dispensation;
use App\Modules\Pharmacy\Models\DispensationItem;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\PrescriptionVerification;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use App\Modules\Finance\Services\LedgerService as LedgerServiceAlias;
use Illuminate\Support\Facades\DB;

/**
 * Pharmacist workflow: screen -> verify -> dispense (from stock, first-expiry-first-out) or over-the-counter sale.
 * Safety gates: an allergy match or a contraindicated interaction needs a written override reason; a major
 * interaction needs explicit acknowledgement; controlled medicines need a second person; stock can never go
 * negative; a prescription cannot be dispensed beyond what was prescribed.
 */
class PharmacyService
{
    public const OVERRIDE_MIN_LENGTH = 15;

    /** An active medicine is one from a non-cancelled prescription still inside its duration (default 30 days). */
    private const DEFAULT_COURSE_DAYS = 30;

    public function __construct(
        private readonly AllergyChecker $allergies,
        private readonly InteractionChecker $interactions,
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
        private readonly NumberSequence $numbers,
        private readonly TenantContext $tenant,
        private readonly \App\Modules\Finance\Services\LedgerService $ledger,
        private readonly SupervisorApproval $supervisors,
    ) {}

    /** @return array<int, array{type: string, severity: string, detail: string, needs_override: bool, needs_acknowledgement: bool}> */
    public function screen(Prescription $rx): array
    {
        $items = PrescriptionItem::query()->goingOn()->where('prescription_id', $rx->id)->get();
        $meds = Medication::query()->with('ingredients')->whereIn('id', $items->pluck('medication_id')->filter())->get()->keyBy('id');
        $warnings = [];

        $screen = [];
        $drugs = [];
        foreach ($items as $item) {
            $med = $meds[$item->medication_id] ?? null;
            if (! $med) {
                $warnings[] = ['type' => 'unmapped_medication', 'severity' => 'info', 'detail' => "'{$item->medication_name}' is not linked to the formulary: it is screened by name only.",
                    'needs_override' => false, 'needs_acknowledgement' => false];
                $screen[] = ['label' => $item->medication_name, 'names' => []];

                continue;
            }
            $ingredients = $med->ingredients->pluck('name')->all();
            $screen[] = ['label' => $item->medication_name, 'names' => array_merge([$med->generic_name, $med->brand_name], $ingredients)];
            $drugs[$med->generic_name.'#'.$item->id] = $ingredients ?: [$med->generic_name];
        }
        foreach ($this->allergies->conflictsForDrugs($rx->patient_id, $screen) as $c) {
            $warnings[] = ['type' => 'allergy', 'severity' => $c['severity'], 'detail' => "Recorded allergy '{$c['allergen']}' matches '{$c['medication']}'.",
                'needs_override' => true, 'needs_acknowledgement' => true];
        }

        foreach ($this->activeMedicines($rx) as $label => $ingredients) {
            $drugs[$label.' (current)'] = $ingredients;
        }
        foreach ($this->interactions->check($drugs) as $i) {
            $warnings[] = ['type' => 'interaction', 'severity' => $i['severity'], 'detail' => implode(' + ', $i['drugs']).': '.$i['description'],
                'needs_override' => $i['severity'] === 'contraindicated', 'needs_acknowledgement' => in_array($i['severity'], ['major', 'contraindicated'], true)];
        }

        return $warnings;
    }

    /** @param array<int, array{prescription_item_id: string, medication_id: string}> $mappings */
    public function verify(Prescription $rx, string $outcome, ?string $notes, ?string $overrideReason, bool $acknowledged, array $mappings, User $pharmacist): PrescriptionVerification
    {
        return DB::transaction(function () use ($rx, $outcome, $notes, $overrideReason, $acknowledged, $mappings, $pharmacist) {
            $rx = Prescription::query()->whereKey($rx->id)->lockForUpdate()->firstOrFail();
            if ($rx->status !== 'issued') {
                throw new PharmacyException('invalid_transition', "A {$rx->status} prescription cannot be verified.", 409);
            }

            foreach ($mappings as $m) {
                $item = PrescriptionItem::query()->where('prescription_id', $rx->id)->findOrFail($m['prescription_item_id']);
                $med = Medication::query()->where('is_active', true)->findOrFail($m['medication_id']);
                // Linking free text to the formulary is a pharmacy task; replacing a medicine the PRESCRIBER chose is a substitution
                // that needs the prescriber, so it is refused here.
                if ($item->medication_id !== null && $item->medication_id !== $med->id) {
                    throw new PharmacyException('substitution_not_allowed', "'{$item->medication_name}' was prescribed as a specific formulary medicine. Ask the prescriber to change it.", 422);
                }
                $item->forceFill(['medication_id' => $med->id])->save();
            }

            $warnings = $this->screen($rx);

            if ($outcome === 'rejected') {
                if (! $notes || mb_strlen(trim($notes)) < 5) {
                    throw new PharmacyException('notes_required', 'Say why the prescription is being rejected.', 422);
                }
                $rx->forceFill(['status' => 'rejected'])->save();
            } else {
                if ($rx->isExpired()) {
                    throw new PharmacyException('prescription_expired', 'This prescription has expired. Ask the prescriber to issue a new one.', 409);
                }
                if (PrescriptionItem::query()->goingOn()->where('prescription_id', $rx->id)->whereNull('medication_id')->exists()) {
                    throw new PharmacyException('unmapped_items', 'Link every item to a formulary medication before approving.', 422);
                }
                $needsOverride = collect($warnings)->contains('needs_override', true);
                $needsAck = collect($warnings)->contains('needs_acknowledgement', true);
                if ($needsOverride && (! $overrideReason || mb_strlen(trim($overrideReason)) < self::OVERRIDE_MIN_LENGTH)) {
                    throw new PharmacyException('override_required', 'An allergy or contraindicated interaction needs a written clinical reason to proceed.', 409, ['warnings' => $warnings]);
                }
                if ($needsAck && ! $acknowledged) {
                    throw new PharmacyException('acknowledgement_required', 'Serious warnings must be acknowledged before approval.', 409, ['warnings' => $warnings]);
                }
                $rx->forceFill(['status' => 'verified'])->save();
            }

            $verification = PrescriptionVerification::query()->create(['prescription_id' => $rx->id, 'outcome' => $outcome, 'pharmacist_user_id' => $pharmacist->id,
                'notes' => $notes, 'warnings' => $warnings, 'override_reason' => $overrideReason]);
            $this->audit->record("prescription.{$outcome}", ['entity_type' => 'prescription', 'entity_id' => $rx->id, 'justification' => $overrideReason,
                'changes' => ['warning_count' => count($warnings), 'warning_types' => array_values(array_unique(array_column($warnings, 'type')))]]);

            return $verification;
        });
    }

    /**
     * @param  array<int, array{prescription_item_id: string, quantity: string|int|float, witness_membership_id?: ?string}>  $lines
     */
    public function dispense(Prescription $rx, StockLocation $location, array $lines, ?string $overrideReason, User $pharmacist): Dispensation
    {
        try {
            return $this->dispenseInTransaction($rx, $location, $lines, $overrideReason, $pharmacist);
        } catch (PharmacyException $e) {
            // The transaction has rolled back, so a failed witness confirmation must be audited HERE or it would vanish with it.
            if (isset($e->details['failed_witness'])) {
                $this->audit->record('dispensation.witness_failed', ['entity_type' => 'user', 'entity_id' => $e->details['failed_witness'], 'actor_user_id' => $pharmacist->id]);
                throw new PharmacyException($e->errorCode, $e->getMessage(), $e->status);   // the witness id is not part of the response
            }
            throw $e;
        }
    }

    private function dispenseInTransaction(Prescription $rx, StockLocation $location, array $lines, ?string $overrideReason, User $pharmacist): Dispensation
    {
        return DB::transaction(function () use ($rx, $location, $lines, $overrideReason, $pharmacist) {
            // Serialise dispensing per prescription so "remaining quantity" cannot be double-spent.
            $rx = Prescription::query()->whereKey($rx->id)->lockForUpdate()->firstOrFail();
            if ($rx->status !== 'verified') {
                throw new PharmacyException('not_verified', 'A pharmacist must verify the prescription before it is dispensed.', 409);
            }
            if ($rx->isExpired()) {
                throw new PharmacyException('prescription_expired', 'This prescription has expired. Ask the prescriber to issue a new one.', 409);
            }
            $facilityId = $rx->dispensing_facility_id ?? Encounter::query()->findOrFail($rx->encounter_id)->facility_id;
            if ($location->facility_id !== $facilityId) {
                throw new PharmacyException('wrong_location', 'Dispense from a stock location at the pharmacy this prescription was sent to.', 422);
            }

            // Allergies recorded since verification still stop the supply.
            $itemRows = PrescriptionItem::query()->where('prescription_id', $rx->id)->get()->keyBy('id');
            $meds = Medication::query()->with('ingredients')->whereIn('id', $itemRows->pluck('medication_id')->filter())->get()->keyBy('id');
            $screen = [];
            foreach ($lines as $line) {
                $item = $itemRows[$line['prescription_item_id']] ?? throw new PharmacyException('unknown_item', 'That item is not on this prescription.', 422);
                if ($item->stopped_at !== null) {
                    throw new PharmacyException('medicine_stopped', "The doctor has stopped '{$item->medication_name}'. Do not give it out.", 409);
                }
                $med = $meds[$item->medication_id] ?? throw new PharmacyException('unmapped_items', 'The item is not linked to a formulary medication.', 422);
                if (! $med->is_active) {
                    throw new PharmacyException('medication_inactive', "{$med->generic_name} has been withdrawn from the formulary and cannot be dispensed.", 422);
                }
                $screen[] = ['label' => $item->medication_name, 'names' => array_merge([$med->generic_name, $med->brand_name], $med->ingredients->pluck('name')->all())];
            }
            $conflicts = $this->allergies->conflictsForDrugs($rx->patient_id, $screen);
            if ($conflicts && (! $overrideReason || mb_strlen(trim($overrideReason)) < self::OVERRIDE_MIN_LENGTH)) {
                throw new PharmacyException('allergy_conflict', 'A recorded allergy matches an item being dispensed.', 409, ['conflicts' => $conflicts]);
            }

            $dispensation = new Dispensation(['facility_id' => $facilityId, 'location_id' => $location->id, 'type' => 'prescription', 'prescription_id' => $rx->id,
                'patient_id' => $rx->patient_id, 'dispensed_by' => $pharmacist->id, 'currency' => 'NGN']);
            $dispensation->save();

            foreach ($lines as $line) {
                $item = $itemRows[$line['prescription_item_id']];
                $med = $meds[$item->medication_id];
                $qty = $this->inventory->fmt($line['quantity']);
                if ($item->quantity === null) {
                    throw new PharmacyException('quantity_not_specified', "'{$item->medication_name}' was prescribed without a quantity. Ask the prescriber to specify it.", 422);
                }
                $already = (string) DispensationItem::query()->where('prescription_item_id', $item->id)->sum('quantity');
                $remaining = bcsub($this->inventory->fmt($item->quantity), $this->inventory->fmt($already), 3);
                if (bccomp($qty, '0', 3) <= 0 || bccomp($qty, $remaining, 3) > 0) {
                    throw new PharmacyException('over_dispense', "Only {$remaining} of '{$item->medication_name}' remains to be dispensed.", 422, ['remaining' => $remaining]);
                }
                $witness = $this->witnessFor($med, $line['witness_membership_id'] ?? null, $line['witness_password'] ?? null, $location->facility_id, $pharmacist);

                $this->supply($dispensation, $med, $location, $qty, $item->id, $witness, 'dispense', $pharmacist);
            }

            $this->closeWhenDone($rx);
            if ($conflicts) {
                $this->audit->record('dispensation.allergy_override', ['entity_type' => 'dispensation', 'entity_id' => $dispensation->id, 'justification' => $overrideReason,
                    'changes' => ['conflict_count' => count($conflicts)]]);
            }

            return $dispensation;
        });
    }

    public const PAYMENT_METHODS = ['cash', 'card_pos', 'bank_transfer'];

    /**
     * Over-the-counter sale: only non-controlled medicines that do not need a prescription, every one priced. The sale is numbered and records how the
     * customer paid at the counter (a record for till reconciliation, not a ledger posting; billing a patient uses an invoice instead).
     */
    public function sell(StockLocation $location, array $lines, ?string $patientId, ?string $overrideReason, User $pharmacist, string $paymentMethod = 'cash', ?string $paymentReference = null, array $opts = []): Dispensation
    {
        if (! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new PharmacyException('invalid_payment_method', 'Payment method must be one of: '.implode(', ', self::PAYMENT_METHODS).'.', 422);
        }
        if ($paymentMethod !== 'cash' && ($paymentReference === null || trim($paymentReference) === '')) {
            throw new PharmacyException('payment_reference_required', 'Give the card terminal or transfer reference for a non-cash payment.', 422);
        }

        return DB::transaction(function () use ($location, $lines, $patientId, $overrideReason, $pharmacist, $paymentMethod, $paymentReference, $opts) {
            $meds = [];
            $screen = [];
            foreach ($lines as $line) {
                $med = Medication::query()->with('ingredients')->where('is_active', true)->findOrFail($line['medication_id']);
                if ($med->requires_prescription || $med->is_controlled) {
                    throw new PharmacyException('prescription_required', "{$med->generic_name} cannot be sold without a prescription.", 422);
                }
                if ($med->sale_price_minor === null || (int) $med->sale_price_minor <= 0) {
                    throw new PharmacyException('no_price', "{$med->generic_name} has no sale price, so it cannot be sold.", 422);
                }
                $meds[$line['medication_id']] = $med;
                $screen[] = ['label' => $med->generic_name, 'names' => array_merge([$med->brand_name], $med->ingredients->pluck('name')->all())];
            }
            if ($patientId) {
                $conflicts = $this->allergies->conflictsForDrugs($patientId, $screen);
                if ($conflicts && (! $overrideReason || mb_strlen(trim($overrideReason)) < self::OVERRIDE_MIN_LENGTH)) {
                    throw new PharmacyException('allergy_conflict', 'A recorded allergy matches an item in this sale.', 409, ['conflicts' => $conflicts]);
                }
            }

            $gross = 0;
            foreach ($lines as $line) {
                $gross += (int) round((float) bcmul($this->inventory->fmt($line['quantity']), (string) $meds[$line['medication_id']]->sale_price_minor, 3));
            }
            // A discount needs a reason; a large one needs a supervisor. VAT (if the hospital charges it) goes on top of the discounted price.
            $discount = (int) ($opts['discount_minor'] ?? 0);
            $approvedBy = null;
            if ($discount > 0) {
                if ($discount > $gross) {
                    throw new PharmacyException('discount_too_large', 'A discount cannot be more than the sale.', 422);
                }
                if (mb_strlen(trim((string) ($opts['discount_reason'] ?? ''))) < 10) {
                    throw new PharmacyException('discount_reason_required', 'A discount needs a written reason (at least 10 characters).', 422);
                }
                if ($discount * 100 > $gross * (int) config('salora.pharmacy.discount_approval_percent', 10)) {
                    $approvedBy = $this->supervisors->confirm($opts['supervisor_membership_id'] ?? null, $opts['supervisor_password'] ?? null, $location->facility_id, $pharmacist, 'A discount of this size');
                }
            }
            $vatRate = (float) config('salora.pharmacy.vat_percent', 0);
            $vat = $vatRate > 0 ? (int) bcadd(bcdiv(bcmul((string) ($gross - $discount), (string) $vatRate, 6), '100', 6), '0.5', 0) : 0;
            $total = $gross - $discount + $vat;
            $shift = DB::table('cash_shifts')->where('organization_id', $this->tenant->requireId())->where('open_key', $pharmacist->id.':'.$location->facility_id)->value('id');
            if ($shift === null && config('salora.pharmacy.require_open_shift', false)) {
                throw new PharmacyException('shift_required', 'Open your cash shift before selling.', 409);
            }
            $dispensation = new Dispensation(['facility_id' => $location->facility_id, 'location_id' => $location->id, 'type' => 'otc', 'patient_id' => $patientId,
                'dispensed_by' => $pharmacist->id, 'currency' => 'NGN', 'paid_minor' => $total, 'payment_method' => $paymentMethod,
                'gross_minor' => $gross, 'discount_minor' => $discount, 'discount_reason' => $discount > 0 ? trim($opts['discount_reason']) : null, 'vat_minor' => $vat, 'approved_by' => $approvedBy, 'shift_id' => $shift,
                'payment_reference' => $paymentReference !== null ? trim($paymentReference) : null,
                'sale_number' => 'SALE-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'pharmacy-sale'), 6, '0', STR_PAD_LEFT)]);
            $dispensation->save();
            foreach ($lines as $line) {
                $this->supply($dispensation, $meds[$line['medication_id']], $location, $this->inventory->fmt($line['quantity']), null, null, 'sale', $pharmacist);
            }
            if (! empty($conflicts)) {
                $this->audit->record('dispensation.allergy_override', ['entity_type' => 'dispensation', 'entity_id' => $dispensation->id, 'justification' => $overrideReason,
                    'changes' => ['conflict_count' => count($conflicts), 'channel' => 'otc']]);
            }
            if ($discount > 0) {
                $this->audit->record('pharmacy.sale_discount', ['entity_type' => 'dispensation', 'entity_id' => $dispensation->id, 'facility_id' => $location->facility_id, 'justification' => $opts['discount_reason'],
                    'changes' => ['discount_minor' => $discount, 'approved_by' => $approvedBy]]);
            }
            // The takings and the revenue are in the books from the moment of sale.
            $entry = [[LedgerServiceAlias::cashAccountFor($paymentMethod), 'debit', $total], [LedgerServiceAlias::revenueAccount('pharmacy'), 'credit', $gross]];
            if ($discount > 0) {
                $entry[] = [LedgerServiceAlias::DISCOUNTS, 'debit', $discount];
            }
            if ($vat > 0) {
                $entry[] = [LedgerServiceAlias::VAT_PAYABLE, 'credit', $vat];
            }
            if ($total > 0) {
                $this->ledger->post('otc_sale', $dispensation->id, "otc.sale:{$dispensation->id}", "Counter sale {$dispensation->sale_number}", $entry, $location->facility_id, $pharmacist);
            }

            return $dispensation;
        });
    }

    // ------------------------------------------------------------------ internals

    /** Issue stock (FEFO) and record one dispensation row per batch used. */
    private function supply(Dispensation $dispensation, Medication $med, StockLocation $location, string $qty, ?string $rxItemId, ?int $witness, string $reason, User $actor): void
    {
        $item = InventoryItem::query()->findOrFail($med->inventory_item_id);
        try {
            $allocations = $this->inventory->issue($item, $location, $qty, $reason, $actor, 'dispensation', $dispensation->id);
        } catch (InventoryException $e) {
            throw new PharmacyException($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
        foreach ($allocations as $a) {
            DispensationItem::query()->create(['dispensation_id' => $dispensation->id, 'prescription_item_id' => $rxItemId, 'medication_id' => $med->id,
                'batch_id' => $a['batch']->id, 'quantity' => $a['quantity'], 'unit_price_minor' => $med->sale_price_minor, 'witness_user_id' => $witness]);
        }
    }

    /** A controlled medicine needs a second person who is present and confirms with their own password (see WitnessConfirmation). */
    private function witnessFor(Medication $med, ?string $membershipId, ?string $password, string $facilityId, User $pharmacist): ?int
    {
        if (! $med->is_controlled) {
            return null;
        }
        if (! $membershipId || ! $password) {
            throw new PharmacyException('witness_required', "{$med->generic_name} is a controlled medicine: a second person must witness the supply and confirm with their own password.", 422);
        }
        [$witness, $problem] = app(WitnessConfirmation::class)->confirm($membershipId, $password, $facilityId, 'pharmacy.manage', $pharmacist);

        return match ($problem) {
            null => $witness->id,
            'locked' => throw new PharmacyException('witness_locked', 'Too many failed witness confirmations. Try again later.', 429),
            'failed' => throw new PharmacyException('invalid_witness', 'The witness could not be confirmed.', 422, ['failed_witness' => $witness->public_id]),
            default => throw new PharmacyException('invalid_witness', 'The witness must be a different, active pharmacy staff member at this facility.', 422),
        };
    }

    /** A prescription is finished when there is nothing left to give out: everything was given, or what was not has been stopped. The caller holds its lock. */
    public function closeWhenDone(Prescription $rx): void
    {
        if (! in_array($rx->status, ['issued', 'verified'], true)) {
            return;
        }
        $left = PrescriptionItem::query()->goingOn()->where('prescription_id', $rx->id)->get();
        if ($left->isEmpty() && ! DispensationItem::query()->whereIn('prescription_item_id', $rx->items()->select('id'))->exists()) {
            $rx->forceFill(['status' => 'cancelled', 'cancel_reason' => 'Every medicine on it was stopped.'])->save();

            return;
        }
        $open = $left->contains(function ($item) {
            $given = (string) DispensationItem::query()->where('prescription_item_id', $item->id)->sum('quantity');

            return $item->quantity === null || bccomp($this->inventory->fmt($given), $this->inventory->fmt($item->quantity), 3) < 0;
        });
        if (! $open) {
            $rx->forceFill(['status' => 'completed'])->save();
        }
    }

    /** @return array<string, array<int,string>> label => ingredient names of the patient's other current medicines */
    private function activeMedicines(Prescription $rx): array
    {
        $out = [];
        $others = Prescription::query()->where('patient_id', $rx->patient_id)->where('id', '!=', $rx->id)->whereIn('status', ['issued', 'verified', 'completed'])->get();
        foreach ($others as $other) {
            foreach (PrescriptionItem::query()->goingOn()->where('prescription_id', $other->id)->whereNotNull('medication_id')->get() as $item) {
                $days = $item->duration_days ?: self::DEFAULT_COURSE_DAYS;
                if ($other->created_at->addDays($days)->isPast()) {
                    continue;
                }
                $med = Medication::query()->with('ingredients')->find($item->medication_id);
                if ($med) {
                    $out[$med->generic_name] = $med->ingredients->pluck('name')->all() ?: [$med->generic_name];
                }
            }
        }

        return $out;
    }
}
