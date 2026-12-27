<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Services\AdmissionService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AdmissionController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly AdmissionService $admissions, private readonly AuditLogger $audit) {}

    private function reader(): void
    {
        abort_unless(Gate::any(['admissions.manage', 'encounters.manage', 'nursing.manage', 'facilities.manage']), 403);
    }

    // ---------------------------------------------------------------- structure (facilities.manage)

    public function wards(Request $request): JsonResponse
    {
        $this->reader();
        $q = Ward::query()->orderBy('name');
        $this->limitFacilities($q);
        $request->filled('facility_id') && $q->where('facility_id', $request->string('facility_id'));

        return response()->json(['data' => $q->get()]);
    }

    /**
     * One ward: every bed, and who is in it, in one answer so that beds and patients always belong together. Why someone is here is left out: a
     * board stays open on a desk, and the reason is read on the patient's own page, where reading it is recorded.
     */
    public function ward(string $id): JsonResponse
    {
        $this->reader();
        $ward = Ward::query()->findOrFail($id);
        $this->facilityOr404($ward->facility_id);
        $stays = collect($this->describe(Admission::query()->where('ward_id', $ward->id)->where('status', 'admitted')->get()))
            ->map(fn ($s) => \Illuminate\Support\Arr::except($s, ['reason', 'discharge_summary']))->keyBy('bed_id');
        $beds = Bed::query()->where('ward_id', $ward->id)->orderBy('label')->get();

        return response()->json(['data' => $ward->toArray() + ['beds' => $beds->map(fn ($b) => $b->only(['id', 'label', 'status', 'status_note', 'updated_at']) + ['admission' => $stays[$b->id] ?? null])]]);
    }

    public function createWard(Request $request): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'name' => ['required', 'string', 'max:255'], 'type' => ['required', Rule::in(['general', 'maternity', 'paediatric', 'icu', 'isolation', 'surgical', 'other'])],
            'daily_rate_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);
        $this->facilityOr404($data['facility_id']);
        abort_if(Ward::query()->where('facility_id', $data['facility_id'])->where('name', $data['name'])->exists(), 422, 'A ward with that name already exists.');

        try {
            return response()->json(['data' => Ward::query()->create($data)->refresh()], 201);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(422, 'A ward with that name already exists.');
        }
    }

    public function updateWard(Request $request, string $id): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $ward = Ward::query()->findOrFail($id);
        $this->facilityOr404($ward->facility_id);
        $in = $request->validate(['name' => ['sometimes', 'string', 'max:255'], 'is_active' => ['sometimes', 'boolean'], 'daily_rate_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000']]);
        abort_if(isset($in['name']) && Ward::query()->where('facility_id', $ward->facility_id)->where('name', $in['name'])->where('id', '<>', $ward->id)->exists(), 422, 'A ward with that name already exists.');
        abort_if(($in['is_active'] ?? true) === false && Bed::query()->where('ward_id', $ward->id)->where('status', 'occupied')->exists(), 409, 'Move or discharge the patients in this ward before closing it.');
        try {
            $ward->update($in);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(422, 'A ward with that name already exists.');
        }

        return response()->json(['data' => $ward->refresh()]);
    }

    public function createBeds(Request $request, string $wardId): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $ward = Ward::query()->findOrFail($wardId);
        $this->facilityOr404($ward->facility_id);
        $data = $request->validate(['labels' => ['required', 'array', 'min:1', 'max:100'], 'labels.*' => ['required', 'string', 'max:30', 'distinct']]);
        $existing = Bed::query()->where('ward_id', $ward->id)->whereIn('label', $data['labels'])->pluck('label')->all();
        abort_if($existing !== [], 422, 'Bed label(s) already exist: '.implode(', ', $existing));
        try {
            $created = \Illuminate\Support\Facades\DB::transaction(fn () => array_map(fn ($l) => Bed::query()->create(['facility_id' => $ward->facility_id, 'ward_id' => $ward->id, 'label' => $l])->refresh(), $data['labels']));
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(422, 'One of those bed labels already exists.');
        }

        return response()->json(['data' => $created], 201);
    }

    public function beds(Request $request): JsonResponse
    {
        $this->reader();
        $f = $request->validate(['ward_id' => ['nullable', 'string', 'size:26'], 'facility_id' => ['nullable', 'string', 'size:26'], 'status' => ['nullable', Rule::in(['available', 'occupied', 'cleaning', 'out_of_service'])]]);
        $q = Bed::query()->orderBy('ward_id')->orderBy('label');
        $this->limitFacilities($q);
        foreach (['ward_id', 'facility_id', 'status'] as $c) {
            isset($f[$c]) && $q->where($c, $f[$c]);
        }

        return response()->json(['data' => $q->limit(500)->get()]);
    }

    public function setBedStatus(Request $request, string $id): JsonResponse
    {
        Gate::authorize('admissions.manage');
        $bed = Bed::query()->findOrFail($id);
        $this->facilityOr404($bed->facility_id);
        $data = $request->validate(['status' => ['required', Rule::in(['available', 'cleaning', 'out_of_service'])], 'note' => ['required_if:status,out_of_service', 'nullable', 'string', 'max:200']]);

        return response()->json(['data' => $this->admissions->setBedStatus($bed->id, $data['status'], $data['note'] ?? null)]);
    }

    // ---------------------------------------------------------------- admissions

    public function index(Request $request): JsonResponse
    {
        $this->reader();
        $f = $request->validate(['status' => ['nullable', Rule::in(['admitted', 'discharged'])], 'facility_id' => ['nullable', 'string', 'size:26'], 'patient_id' => ['nullable', 'string', 'size:26']]);
        $q = Admission::query()->latest('id');
        $this->limitFacilities($q);
        foreach (['status', 'facility_id', 'patient_id'] as $c) {
            isset($f[$c]) && $q->where($c, $f[$c]);
        }

        return response()->json(['data' => $this->describe($q->limit(100)->get())]);
    }

    /** Who may answer for a patient at a facility: the people there who sign clinical notes. Names only, for the people who admit. */
    public function attending(Request $request): JsonResponse
    {
        Gate::authorize('admissions.manage');
        $data = $request->validate(['facility_id' => ['required', 'string', 'size:26']]);
        $this->facilityOr404($data['facility_id']);
        $doctors = OrganizationMembership::query()->where('status', 'active')->with('user')->get()
            ->filter(fn ($m) => $m->user?->can('clinical-notes.sign') && $m->canAccessFacility($data['facility_id']))
            ->map(fn ($m) => ['membership_id' => $m->id, 'name' => $m->user->name, 'is_you' => $m->user_id === $request->user()->id])->sortBy('name')->values();

        return response()->json(['data' => $doctors]);
    }

    public function show(string $id): JsonResponse
    {
        $this->reader();
        $a = Admission::query()->findOrFail($id);
        $this->facilityOr404($a->facility_id);
        $this->audit->record('admission.viewed', ['entity_type' => 'admission', 'entity_id' => $a->id, 'facility_id' => $a->facility_id]);

        $events = \Illuminate\Support\Facades\DB::table('bed_events')->where('organization_id', $this->tenant->id())->where('admission_id', $a->id)->orderBy('id')->get(['bed_id', 'event', 'occurred_at', 'actor_id']);
        $beds = Bed::query()->whereIn('id', $events->pluck('bed_id'))->get()->keyBy('id');
        $wards = Ward::query()->whereIn('id', $beds->pluck('ward_id'))->pluck('name', 'id');
        $names = \App\Models\User::query()->whereIn('id', $events->pluck('actor_id')->push($a->admitted_by, $a->discharged_by)->filter()->unique())->pluck('name', 'id');

        return response()->json(['data' => $this->describe(collect([$a]))[0] + [
            'admitted_by_name' => $names[$a->admitted_by] ?? null, 'discharged_by_name' => $names[$a->discharged_by] ?? null,
            'bed_history' => $events->map(fn ($e) => ['bed_id' => $e->bed_id, 'event' => $e->event, 'occurred_at' => \Illuminate\Support\Carbon::parse($e->occurred_at)->toIso8601String(),
                'bed_label' => $beds[$e->bed_id]->label ?? null, 'ward_name' => $wards[$beds[$e->bed_id]->ward_id ?? ''] ?? null, 'by' => $names[$e->actor_id] ?? null])]]);
    }

    public function admit(Request $request): JsonResponse
    {
        Gate::authorize('admissions.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'patient_id' => ['required', Rule::exists('patients', 'id')->where('organization_id', $org)],
            'bed_id' => ['required', Rule::exists('beds', 'id')->where('organization_id', $org)],
            'source' => ['required', Rule::in(['direct', 'referral', 'appointment'])],   // 'emergency' admissions come from the ED disposition
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'attending_membership_id' => ['nullable', 'string', 'size:26'],
            'encounter_id' => ['nullable', Rule::exists('encounters', 'id')->where('organization_id', $org)],
        ]);
        $facilityId = Bed::query()->findOrFail($data['bed_id'])->facility_id;
        $this->facilityOr404($facilityId);
        $a = $this->admissions->admit($facilityId, $data['patient_id'], $data['bed_id'], $data['source'], $data['reason'], $data['attending_membership_id'] ?? null, $data['encounter_id'] ?? null, null, $request->user());
        $this->audit->record('admission.created', ['entity_type' => 'admission', 'entity_id' => $a->id, 'facility_id' => $a->facility_id]);

        return response()->json(['data' => $this->present($a)], 201);
    }

    public function transfer(Request $request, string $id): JsonResponse
    {
        Gate::authorize('admissions.manage');
        $a = Admission::query()->findOrFail($id);
        $this->facilityOr404($a->facility_id);
        $data = $request->validate(['bed_id' => ['required', Rule::exists('beds', 'id')->where('organization_id', $this->tenant->id())]]);

        return response()->json(['data' => $this->present($this->admissions->transfer($a->id, $data['bed_id'], $request->user()))]);
    }

    public function discharge(Request $request, string $id): JsonResponse
    {
        Gate::authorize('admissions.manage');
        $a = Admission::query()->findOrFail($id);
        $this->facilityOr404($a->facility_id);
        $data = $request->validate(['type' => ['required', Rule::in(['discharged', 'referred', 'lama', 'absconded', 'deceased'])], 'summary' => ['nullable', 'string', 'max:5000'],
            'died_at' => ['required_if:type,deceased', 'nullable', 'date'], 'cause_of_death' => ['nullable', 'string', 'max:2000']]);
        if ($data['type'] === 'deceased') {
            // A death is certified by a doctor, and recording it updates the patient record and closes everything else open for them, so it is all one step.
            abort_unless($request->user()->can('clinical-notes.sign'), 403, 'Only a doctor can record a death.');
        }
        $out = \Illuminate\Support\Facades\DB::transaction(function () use ($a, $data, $request) {
            $out = $this->admissions->discharge($a->id, $data['type'], $data['summary'] ?? null, $request->user());
            if ($data['type'] === 'deceased') {
                app(\App\Modules\Clinical\Services\DeathService::class)->record(\App\Modules\Patients\Models\Patient::query()->findOrFail($a->patient_id), \Illuminate\Support\Carbon::parse($data['died_at']),
                    'ward', $a->facility_id, $data['cause_of_death'] ?? null, $request->user(), ['admission_id' => $a->id, 'encounter_id' => $a->encounter_id]);
            }

            return $out;
        });
        $this->audit->record('admission.discharged', ['entity_type' => 'admission', 'entity_id' => $out->id, 'facility_id' => $out->facility_id, 'changes' => ['type' => $data['type']]]);

        return response()->json(['data' => $this->present($out)]);
    }

    /** The charges accrued so far for a stay, and how many are still to be billed. */
    public function bedDays(string $id): JsonResponse
    {
        abort_unless(Gate::any(['admissions.manage', 'billing.manage', 'billing.view']), 403);
        $a = Admission::query()->findOrFail($id);
        $this->facilityOr404($a->facility_id);
        $beds = app(\App\Modules\Operations\Services\BedDayService::class);
        $charges = \App\Modules\Operations\Models\BedDayCharge::query()->where('admission_id', $a->id)->orderBy('charge_date')->get();
        $unbilled = $beds->unbilled($a);

        return response()->json(['data' => ['admission_id' => $a->id, 'days' => $charges->count(), 'total_minor' => (int) $charges->sum('rate_minor'),
            'unbilled_days' => $unbilled->count(), 'unbilled_minor' => (int) $unbilled->sum('rate_minor'), 'unpriced_days' => $charges->where('rate_minor', 0)->count(),
            'charges' => $charges->map(fn ($c) => ['id' => $c->id, 'date' => $c->charge_date->toDateString(), 'ward_id' => $c->ward_id, 'rate_minor' => $c->rate_minor, 'invoice_item_id' => $c->invoice_item_id])]]);
    }

    /** Record any days not yet accrued (the daily schedule does this too). */
    public function accrueBedDays(string $id): JsonResponse
    {
        Gate::authorize('admissions.manage');
        $a = Admission::query()->findOrFail($id);
        $this->facilityOr404($a->facility_id);

        return response()->json(['data' => ['accrued' => app(\App\Modules\Operations\Services\BedDayService::class)->accrue($a)]]);
    }

    /** Add the unbilled bed-days to a draft invoice of the same patient and facility. */
    public function billBedDays(Request $request, string $id): JsonResponse
    {
        Gate::authorize('billing.manage');
        $a = Admission::query()->findOrFail($id);
        $this->facilityOr404($a->facility_id);
        $data = $request->validate(['invoice_id' => ['required', Rule::exists('invoices', 'id')->where('organization_id', $this->tenant->id())]]);
        $invoice = \App\Modules\Finance\Models\Invoice::query()->findOrFail($data['invoice_id']);
        $this->facilityOr404($invoice->facility_id);
        $out = app(\App\Modules\Finance\Services\BillingService::class)->addBedDays($invoice->id, $a->id);

        return response()->json(['data' => ['invoice_id' => $out->id, 'subtotal_minor' => $out->subtotal_minor, 'total_minor' => $out->total_minor]]);
    }

    /** Occupancy by ward for the caller's facilities. */
    public function occupancy(): JsonResponse
    {
        $this->reader();
        $q = Bed::query()->selectRaw('ward_id, status, count(*) as n')->groupBy('ward_id', 'status');
        $this->limitFacilities($q);
        $out = [];
        foreach ($q->get() as $r) {
            $out[$r->ward_id][$r->status] = (int) $r->n;
        }

        return response()->json(['data' => $out]);
    }

    /**
     * Stays as staff read them: names instead of ids, and enough about the patient to be sure who it is. Someone who runs the building but may not
     * look at patients sees that a bed is taken, not by whom.
     *
     * @return array<int, array<string, mixed>>
     */
    private function describe(\Illuminate\Support\Collection $stays): array
    {
        $patients = Gate::allows('patients.view') ? \App\Modules\Patients\Models\Patient::query()->whereIn('id', $stays->pluck('patient_id'))->get()->keyBy('id') : collect();
        $wards = Ward::query()->whereIn('id', $stays->pluck('ward_id'))->pluck('name', 'id');
        $beds = Bed::query()->whereIn('id', $stays->pluck('bed_id'))->pluck('label', 'id');
        $doctors = OrganizationMembership::query()->whereIn('id', $stays->pluck('attending_membership_id')->filter())->with('user')->get()->keyBy('id');

        return $stays->map(function ($a) use ($patients, $wards, $beds, $doctors) {
            $p = $patients[$a->patient_id] ?? null;

            return $this->present($a) + ['ward_name' => $wards[$a->ward_id] ?? null, 'bed_label' => $beds[$a->bed_id] ?? null, 'attending_name' => $doctors[$a->attending_membership_id]?->user?->name ?? null,
                'patient' => $p ? ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->toDateString(), 'sex' => $p->sex] : null];
        })->values()->all();
    }

    private function present(Admission $a): array
    {
        $out = $a->toArray();
        unset($out['active_key']);
        if (! $this->canReadClinical()) {
            $out['reason'] = null;
            $out['discharge_summary'] = null;
        }

        return $out;
    }
}
