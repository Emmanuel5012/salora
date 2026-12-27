<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\ClinicalDocuments;
use App\Modules\Clinical\Services\PrescriptionService;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Services\StayVisit;
use App\Modules\Patients\Models\Patient;
use App\Modules\Pharmacy\Models\DispensationItem;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\PrescriptionVerification;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PrescriptionController extends Controller
{
    private const ROUTES = ['oral', 'iv', 'im', 'sc', 'topical', 'inhaled', 'rectal', 'sublingual', 'ophthalmic', 'otic', 'nasal', 'other'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly PrescriptionService $prescriptions,
        private readonly ClinicalDocuments $documents,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'prescriptions.write', true);

        return response()->json(['data' => $this->issue($encounter, $request->validate($this->rules()), $request->user())], 201);
    }

    /** For somebody in a bed. The visit that led to the admission is usually closed by then, so the stay has one of its own. */
    public function storeForStay(Request $request, string $admissionId, StayVisit $visits): JsonResponse
    {
        Gate::authorize('prescriptions.write');
        $stay = Admission::query()->findOrFail($admissionId);
        abort_unless($this->tenant->membership()->canAccessFacility($stay->facility_id), 404);
        $data = $request->validate($this->rules());

        // In one step: when a check stops the prescription, no empty visit is left behind.
        return response()->json(['data' => DB::transaction(fn () => $this->issue($visits->open($stay->id, $request->user(), $this->tenant->membership()->id), $data, $request->user()))], 201);
    }

    private function issue(Encounter $encounter, array $data, User $by): Prescription
    {
        return $this->prescriptions->issue($encounter, $data['items'], $by, $data['allergy_override_reason'] ?? null,
            $data['dispensing_facility_id'] ?? null, $data['duplicate_override_reason'] ?? null, null, $this->opts($data))->load('items');
    }

    /** End one medicine, also after it was given out. */
    public function stop(Request $request, string $itemId): JsonResponse
    {
        $item = PrescriptionItem::query()->findOrFail($itemId);
        [, $mode] = $this->access->encounter($request->user(), Prescription::query()->findOrFail($item->prescription_id)->encounter_id, 'prescriptions.write', true);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        return response()->json(['data' => $this->present(collect([$this->prescriptions->stop($item, $reason, $request->user())]), $request->user(), $mode === 'normal')[0]]);
    }

    /** Replace a prescription: the original is cancelled and a linked new one issued, atomically. Only the prescriber can do it. */
    public function revise(Request $request, string $id): JsonResponse
    {
        $original = Prescription::query()->findOrFail($id);
        $this->access->encounter($request->user(), $original->encounter_id, 'prescriptions.write', true);
        abort_unless($original->prescriber_user_id === $request->user()->id, 403, 'Only the prescriber can revise a prescription.');
        $data = $request->validate($this->rules() + ['reason' => ['required', 'string', 'min:5', 'max:450']]);
        $new = $this->prescriptions->revise($original, $data['items'], $request->user(), $data['reason'], $data['allergy_override_reason'] ?? null,
            $data['dispensing_facility_id'] ?? $original->dispensing_facility_id, $data['duplicate_override_reason'] ?? null, $this->opts($data));

        return response()->json(['data' => $new->load('items')], 201);
    }

    /** The next supply of a prescription that carries repeats. Needs the prescribing or the pharmacy role at the facility it was sent to. */
    public function repeat(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['prescriptions.write', 'pharmacy.manage']), 403);
        $previous = Prescription::query()->with('items')->findOrFail($id);
        $encounter = Encounter::query()->findOrFail($previous->encounter_id);
        abort_unless($this->tenant->membership()->canAccessFacility($previous->dispensing_facility_id ?? $encounter->facility_id), 404);
        $data = $request->validate(['allergy_override_reason' => ['nullable', 'string', 'max:1000'], 'interaction_override_reason' => ['nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $this->prescriptions->repeat($previous, $request->user(), $data['allergy_override_reason'] ?? null, $data['interaction_override_reason'] ?? null)->load('items')], 201);
    }

    /** @return array{repeats_allowed: int, repeat_interval_days: ?int, interaction_override_reason: ?string} */
    private function opts(array $data): array
    {
        return ['repeats_allowed' => (int) ($data['repeats_allowed'] ?? 0), 'repeat_interval_days' => $data['repeat_interval_days'] ?? null, 'interaction_override_reason' => $data['interaction_override_reason'] ?? null];
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->with('items')->findOrFail($id);
        [$encounter, $mode] = $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.view');
        $this->audit->record('prescription.viewed', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
            'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $this->present(collect([$prescription]), $request->user(), $mode === 'normal')[0]]);
    }

    /** The prescription slip as data (number, validity, prescriber, items). Layout and PDF are the client's job. */
    public function document(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->with('items')->findOrFail($id);
        [$encounter, $mode] = $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.view');
        $this->audit->record('prescription.document_viewed', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
            'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $this->documents->prescription($prescription)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->findOrFail($id);
        $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.write', true);
        abort_unless($prescription->prescriber_user_id === $request->user()->id, 403, 'Only the prescriber can cancel a prescription.');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        return response()->json(['data' => $this->prescriptions->cancel($prescription, $reason)->load('items')]);
    }

    public function forPatient(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('prescriptions.view');
        $patient = Patient::query()->findOrFail($patientId);
        $query = Prescription::query()->where('patient_id', $patient->id)->with('items')->orderByDesc('created_at')->limit(100);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'));
        }

        return response()->json(['data' => $this->present($query->get(), $request->user(), true)]);
    }

    /**
     * Prescriptions with what the people who treat the patient need next to them: who wrote it, what is still being taken, what was given out, why the
     * pharmacy refused it, and what this person may do with it.
     *
     * @param  Collection<int, Prescription>  $rows
     */
    private function present(Collection $rows, User $reader, bool $mayChange): Collection
    {
        $items = $rows->flatMap(fn ($rx) => $rx->items);
        $names = User::query()->whereIn('id', $rows->pluck('prescriber_user_id')->merge($items->pluck('stopped_by'))->filter()->unique())->pluck('name', 'id');
        $known = Medication::query()->whereIn('id', $items->pluck('medication_id')->filter()->unique())->get()->keyBy('id');
        $given = DispensationItem::query()->whereIn('prescription_item_id', $items->pluck('id'))->selectRaw('prescription_item_id, sum(quantity) as q')->groupBy('prescription_item_id')->pluck('q', 'prescription_item_id');
        $refused = PrescriptionVerification::query()->whereIn('prescription_id', $rows->where('status', 'rejected')->pluck('id'))->where('outcome', 'rejected')->get()->keyBy('prescription_id');
        $open = Encounter::query()->whereIn('id', $rows->pluck('encounter_id')->unique())->where('status', 'open')->pluck('id')->flip();
        $numbers = Prescription::query()->whereIn('id', $rows->pluck('replaces_prescription_id')->filter())->pluck('prescription_number', 'id');
        $left = Prescription::query()->whereIn('id', $rows->map(fn ($rx) => $rx->repeat_root_id ?? $rx->id))->pluck('repeats_remaining', 'id');       // counted down on the first of the chain
        $repeated = Prescription::query()->whereIn('repeat_of_id', $rows->pluck('id'))->pluck('repeat_of_id')->flip();
        $writes = $mayChange && Gate::allows('prescriptions.write');
        $repeats = $mayChange && Gate::any(['prescriptions.write', 'pharmacy.manage']);

        return $rows->toBase()->map(function (Prescription $rx) use ($reader, $names, $known, $given, $refused, $open, $numbers, $left, $repeated, $writes, $repeats) {
            $running = ! in_array($rx->status, ['cancelled', 'rejected'], true);
            $mine = $writes && $rx->prescriber_user_id === $reader->id && in_array($rx->status, ['issued', 'verified'], true) && ! $rx->items->contains(fn ($i) => isset($given[$i->id]));
            $remaining = (int) ($left[$rx->repeat_root_id ?? $rx->id] ?? 0);

            return array_merge($rx->toArray(), [
                'prescriber_name' => $names[$rx->prescriber_user_id] ?? null, 'rejected_because' => ($refused[$rx->id] ?? null)?->notes, 'replaces_number' => $numbers[$rx->replaces_prescription_id] ?? null,
                'expired' => $rx->isExpired() && in_array($rx->status, ['issued', 'verified'], true), 'repeats_left' => $remaining,
                'allowed' => ['cancel' => $mine, 'revise' => $mine && isset($open[$rx->encounter_id]), 'stop' => $writes && $running, 'again' => $writes && $rx->status === 'rejected' && isset($open[$rx->encounter_id]),
                    'repeat' => $repeats && $rx->status === 'completed' && $remaining > 0 && ! isset($repeated[$rx->id]) && $rx->items->contains(fn ($i) => $i->stopped_at === null)],
                'items' => $rx->items->map(fn (PrescriptionItem $i) => array_merge($i->toArray(), ['is_current' => $this->prescriptions->isCurrent($rx, $i), 'stopped_by_name' => $names[$i->stopped_by] ?? null,
                    'is_controlled' => (bool) ($known[$i->medication_id] ?? null)?->is_controlled, 'unit' => ($known[$i->medication_id] ?? null)?->form, 'dispensed' => (float) ($given[$i->id] ?? 0)]))->all(),
            ]);
        })->values();
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.medication_name' => ['required', 'string', 'max:255'],
            'items.*.medication_id' => ['nullable', Rule::exists('medications', 'id')->where('organization_id', $this->tenant->id())->where('is_active', true)],
            'items.*.dose' => ['required', 'string', 'max:100'],
            'items.*.route' => ['required', Rule::in(self::ROUTES)],
            'items.*.frequency' => ['required', 'string', 'max:100'],
            'items.*.duration_days' => ['nullable', 'integer', 'between:1,365'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.instructions' => ['nullable', 'string', 'max:500'],
            'allergy_override_reason' => ['nullable', 'string', 'max:1000'],
            'duplicate_override_reason' => ['nullable', 'string', 'max:1000'], 'interaction_override_reason' => ['nullable', 'string', 'max:1000'],
            'repeats_allowed' => ['sometimes', 'integer', 'between:0,11'], 'repeat_interval_days' => ['nullable', 'integer', 'between:7,180'],
            'dispensing_facility_id' => ['nullable', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
        ];
    }
}
