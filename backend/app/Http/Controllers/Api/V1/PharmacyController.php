<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Patients\Models\Patient;
use App\Modules\Pharmacy\Models\Dispensation;
use App\Modules\Pharmacy\Models\DispensationItem;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PharmacyController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly PharmacyService $pharmacy, private readonly AuditLogger $audit) {}

    /** Prescriptions waiting for the pharmacy at the caller's facilities. */
    public function queue(Request $request): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');
        $status = $request->validate(['status' => ['nullable', Rule::in(['issued', 'verified'])]])['status'] ?? null;
        $query = Prescription::query()->whereIn('status', $status ? [$status] : ['issued', 'verified'])->orderBy('created_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->where(fn ($q) => $q->whereIn('dispensing_facility_id', $ids)
                ->orWhere(fn ($w) => $w->whereNull('dispensing_facility_id')->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'))));
        }

        $rows = $query->limit(100)->get();
        // The pharmacist needs to see WHO the prescription is for (names only for staff who may see patients; one lookup, not one per row).
        $people = Gate::allows('patients.view')
            ? Patient::query()->whereIn('id', $rows->pluck('patient_id'))->get()->mapWithKeys(fn ($p) => [$p->id => ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->format('Y-m-d'), 'sex' => $p->sex]])
            : collect();
        $counts = PrescriptionItem::query()->whereIn('prescription_id', $rows->pluck('id'))->selectRaw('prescription_id, count(*) as n')->groupBy('prescription_id')->pluck('n', 'prescription_id');

        return response()->json(['data' => $rows->map(fn ($p) => $p->only(['id', 'patient_id', 'status', 'dispensing_facility_id', 'created_at']) + ['patient' => $people[$p->patient_id] ?? null, 'item_count' => (int) ($counts[$p->id] ?? 0)])]);
    }

    /**
     * Who can witness a controlled-medicine supply at this stock location: other active pharmacy staff at its facility. A pharmacist cannot read
     * the user list, so the app asks here. Only the name and the membership id are returned; the witness proves presence with their own password.
     */
    public function witnesses(Request $request): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');
        $data = $request->validate(['location_id' => ['required', Rule::exists('stock_locations', 'id')->where('organization_id', $this->tenant->id())]]);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['location_id']);
        abort_unless($this->tenant->membership()->canAccessFacility($location->facility_id), 404);

        $people = \App\Modules\Identity\Models\OrganizationMembership::query()->with('user')->where('status', 'active')->where('user_id', '<>', $request->user()->id)->get()
            ->filter(fn ($m) => $m->user && $m->user->status === 'active' && $m->canAccessFacility($location->facility_id) && $m->user->can('pharmacy.manage'))
            ->map(fn ($m) => ['membership_id' => $m->id, 'name' => $m->user->name])->sortBy('name')->values();

        return response()->json(['data' => $people]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');
        $rx = $this->prescription($id);
        $this->audit->record('prescription.viewed_by_pharmacy', ['entity_type' => 'prescription', 'entity_id' => $rx->id]);

        $rx->load('items');
        $meds = Medication::query()->whereIn('id', $rx->items->pluck('medication_id')->filter())->get()->keyBy('id');
        $given = DispensationItem::query()->whereIn('prescription_item_id', $rx->items->pluck('id'))->selectRaw('prescription_item_id, sum(quantity) as q')->groupBy('prescription_item_id')->pluck('q', 'prescription_item_id');
        $patient = Gate::allows('patients.view') ? Patient::query()->find($rx->patient_id) : null;

        return response()->json(['data' => $rx->toArray() + [
            'warnings' => $rx->status === 'issued' ? $this->pharmacy->screen($rx) : [],
            'patient' => $patient ? ['id' => $patient->id, 'mrn' => $patient->mrn, 'name' => $patient->fullName(), 'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'), 'sex' => $patient->sex] : null,
            // What the pharmacist needs per item: the formulary medicine it maps to, whether it is controlled, and how much is still to give.
            'item_state' => $rx->items->map(function ($i) use ($meds, $given) {
                $m = $meds[$i->medication_id] ?? null;
                $remaining = $i->quantity === null ? null : max(0, (float) $i->quantity - (float) ($given[$i->id] ?? 0));

                return ['id' => $i->id, 'mapped' => $m !== null, 'is_controlled' => (bool) ($m?->is_controlled), 'medication' => $m ? $m->only(['id', 'generic_name', 'brand_name', 'form', 'strength']) : null,
                    'dispensed' => (float) ($given[$i->id] ?? 0), 'remaining' => $remaining];
            })->values(),
        ]]);
    }

    public function verify(Request $request, string $id): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['approved', 'rejected'])], 'notes' => ['nullable', 'string', 'max:2000'],
            'override_reason' => ['nullable', 'string', 'max:2000'], 'acknowledge_warnings' => ['sometimes', 'boolean'],
            'mappings' => ['sometimes', 'array', 'max:20'], 'mappings.*.prescription_item_id' => ['required', 'string'],
            'mappings.*.medication_id' => ['required', Rule::exists('medications', 'id')->where('organization_id', $this->tenant->id())],
        ]);
        $verification = $this->pharmacy->verify($this->prescription($id), $data['outcome'], $data['notes'] ?? null, $data['override_reason'] ?? null,
            (bool) ($data['acknowledge_warnings'] ?? false), $data['mappings'] ?? [], $request->user());

        return response()->json(['data' => ['outcome' => $verification->outcome, 'warnings' => $verification->warnings]]);
    }

    public function dispense(Request $request, string $id): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');
        $rx = $this->prescription($id);
        $data = $request->validate([
            'location_id' => ['required', Rule::exists('stock_locations', 'id')->where('organization_id', $this->tenant->id())], 'override_reason' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:20'], 'items.*.prescription_item_id' => ['required', 'string', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:100000'], 'items.*.witness_membership_id' => ['nullable', 'string'], 'items.*.witness_password' => ['nullable', 'string', 'max:255'],
        ]);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['location_id']);
        abort_unless($this->tenant->membership()->canAccessFacility($location->facility_id), 404);
        $dispensation = $this->pharmacy->dispense($rx, $location, $data['items'], $data['override_reason'] ?? null, $request->user());
        $this->audit->record('prescription.dispensed', ['entity_type' => 'dispensation', 'entity_id' => $dispensation->id, 'facility_id' => $dispensation->facility_id]);

        return response()->json(['data' => $this->presentDispensation($dispensation)], 201);
    }

    /** Over-the-counter sale of non-controlled, non-prescription medicines. */
    public function sell(Request $request): JsonResponse
    {
        Gate::authorize('pharmacy.manage');
        $data = $request->validate([
            'location_id' => ['required', Rule::exists('stock_locations', 'id')->where('organization_id', $this->tenant->id())],
            'patient_id' => ['nullable', 'string'], 'override_reason' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:20'], 'items.*.medication_id' => ['required', 'string'], 'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:100000'],
        ]);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['location_id']);
        abort_unless($this->tenant->membership()->canAccessFacility($location->facility_id), 404);
        if (! empty($data['patient_id'])) {
            Patient::query()->where('status', 'active')->findOrFail($data['patient_id']);
        }
        $dispensation = $this->pharmacy->sell($location, $data['items'], $data['patient_id'] ?? null, $data['override_reason'] ?? null, $request->user());

        return response()->json(['data' => $this->presentDispensation($dispensation)], 201);
    }

    public function dispensations(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['prescriptions.dispense', 'pharmacy.manage']), 403);
        $query = Dispensation::query()->orderByDesc('created_at')->limit(100);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        if ($request->filled('patient_id')) {
            $query->where('patient_id', $request->string('patient_id'));
        }

        return response()->json(['data' => $query->get()->map(fn ($d) => $this->presentDispensation($d))]);
    }

    private function prescription(string $id): Prescription
    {
        $rx = Prescription::query()->findOrFail($id);
        $facilityId = $rx->dispensing_facility_id ?? Encounter::query()->findOrFail($rx->encounter_id)->facility_id;
        abort_unless($this->tenant->membership()->canAccessFacility($facilityId), 404);

        return $rx;
    }

    private function presentDispensation(Dispensation $d): array
    {
        $items = DispensationItem::query()->where('dispensation_id', $d->id)->get();
        $total = $items->reduce(fn ($c, $i) => $c + (int) round((float) bcmul((string) $i->quantity, (string) ($i->unit_price_minor ?? 0), 3)), 0);

        return $d->toArray() + ['total_minor' => $total, 'items' => $items->map(fn ($i) => $i->only(['id', 'prescription_item_id', 'medication_id', 'batch_id', 'quantity', 'unit_price_minor']))];
    }
}
