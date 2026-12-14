<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Models\WardHandover;
use App\Modules\Operations\Models\WardHandoverItem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Nursing handover for a whole ward at shift change: ward-level matters plus one SBAR entry per admitted patient. The reply flags admitted patients who
 * were left out, so an omission is visible. The incoming nurse acknowledges it (someone other than the author). Text is clinical: encounters.manage only.
 */
class WardHandoverController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    /** Who is on the ward now (the checklist the handover should cover). */
    public function draft(string $wardId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $ward = $this->ward($wardId);
        $admitted = Admission::query()->where('ward_id', $ward->id)->where('status', 'admitted')->orderBy('admitted_at')->get();
        $people = $this->patientSummaries($admitted->pluck('patient_id'));
        $beds = Bed::query()->whereIn('id', $admitted->pluck('bed_id'))->pluck('label', 'id');
        $last = WardHandover::query()->where('ward_id', $ward->id)->orderByDesc('handed_over_at')->first();

        return response()->json(['data' => ['ward_id' => $ward->id, 'last_handover_at' => $last?->handed_over_at,
            'patients' => $admitted->map(fn ($a) => ['admission_id' => $a->id, 'patient' => $people[$a->patient_id] ?? null, 'bed' => $beds[$a->bed_id] ?? null, 'admitted_at' => $a->admitted_at])->values()]]);
    }

    public function store(Request $request, string $wardId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $ward = $this->ward($wardId);
        $data = $request->validate([
            'shift' => ['required', Rule::in(['morning', 'afternoon', 'night', 'other'])], 'summary' => ['nullable', 'string', 'max:4000'],
            'items' => ['present', 'array', 'max:100'], 'items.*.admission_id' => ['required', 'string', 'size:26', 'distinct'], 'items.*.situation' => ['required', 'string', 'min:3', 'max:2000'],
            'items.*.background' => ['nullable', 'string', 'max:2000'], 'items.*.assessment' => ['nullable', 'string', 'max:2000'], 'items.*.recommendation' => ['nullable', 'string', 'max:2000'],
            'items.*.risk' => ['sometimes', Rule::in(['none', 'watch', 'high'])],
        ]);
        $admitted = Admission::query()->where('ward_id', $ward->id)->where('status', 'admitted')->get()->keyBy('id');
        foreach ($data['items'] as $i) {
            if (! $admitted->has($i['admission_id'])) {
                return response()->json(['error' => ['code' => 'not_on_ward', 'message' => 'A patient in the handover is not currently admitted on this ward.']], 409);
            }
        }
        $handover = DB::transaction(function () use ($data, $ward, $admitted, $request) {
            $h = WardHandover::query()->create(['facility_id' => $ward->facility_id, 'ward_id' => $ward->id, 'shift' => $data['shift'], 'handed_over_by' => $request->user()->id,
                'handed_over_at' => now(), 'summary' => $data['summary'] ?? null, 'patients_on_ward' => $admitted->count()]);
            foreach ($data['items'] as $i) {
                WardHandoverItem::query()->create(['handover_id' => $h->id, 'admission_id' => $i['admission_id'], 'patient_id' => $admitted[$i['admission_id']]->patient_id, 'situation' => $i['situation'],
                    'background' => $i['background'] ?? null, 'assessment' => $i['assessment'] ?? null, 'recommendation' => $i['recommendation'] ?? null, 'risk' => $i['risk'] ?? 'none']);
            }

            return $h;
        });
        $this->audit->record('ward_handover.created', ['entity_type' => 'ward_handover', 'entity_id' => $handover->id, 'facility_id' => $ward->facility_id, 'changes' => ['shift' => $data['shift'], 'patients' => count($data['items'])]]);

        return response()->json(['data' => $this->present($handover)], 201);
    }

    public function index(string $wardId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $ward = $this->ward($wardId);

        return response()->json(['data' => WardHandover::query()->where('ward_id', $ward->id)->orderByDesc('handed_over_at')->limit(30)->get()->map(fn ($h) => $this->head($h))]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $h = $this->handover($id);
        $this->audit->record('ward_handover.viewed', ['entity_type' => 'ward_handover', 'entity_id' => $h->id, 'facility_id' => $h->facility_id]);

        return response()->json(['data' => $this->present($h)]);
    }

    /** The incoming nurse confirms they received it. Not the person who wrote it, and only once. */
    public function acknowledge(Request $request, string $id): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $h = DB::transaction(function () use ($id, $request) {
            $h = WardHandover::query()->whereKey($this->handover($id)->id)->lockForUpdate()->firstOrFail();
            abort_if((int) $h->handed_over_by === $request->user()->id, 403, 'The incoming nurse acknowledges a handover, not the person who gave it.');
            abort_if($h->acknowledged_at !== null, 409, 'This handover was already acknowledged.');
            $h->forceFill(['acknowledged_by' => $request->user()->id, 'acknowledged_at' => now()])->save();

            return $h;
        });
        $this->audit->record('ward_handover.acknowledged', ['entity_type' => 'ward_handover', 'entity_id' => $h->id, 'facility_id' => $h->facility_id]);

        return response()->json(['data' => $this->present($h)]);
    }

    private function ward(string $id): Ward
    {
        $ward = Ward::query()->findOrFail($id);
        $this->facilityOr404($ward->facility_id);

        return $ward;
    }

    private function handover(string $id): WardHandover
    {
        $h = WardHandover::query()->findOrFail($id);
        $this->facilityOr404($h->facility_id);

        return $h;
    }

    private function head(WardHandover $h): array
    {
        return ['id' => $h->id, 'ward_id' => $h->ward_id, 'shift' => $h->shift, 'handed_over_by' => $h->handed_over_by, 'handed_over_at' => $h->handed_over_at,
            'patients_on_ward' => $h->patients_on_ward, 'acknowledged_by' => $h->acknowledged_by, 'acknowledged_at' => $h->acknowledged_at];
    }

    private function present(WardHandover $h): array
    {
        $clinical = $this->canReadClinical();
        $items = WardHandoverItem::query()->where('handover_id', $h->id)->get();
        $missing = Admission::query()->where('ward_id', $h->ward_id)->where('status', 'admitted')->where('admitted_at', '<=', $h->handed_over_at)
            ->whereNotIn('id', $items->pluck('admission_id'))->pluck('patient_id');
        $people = $this->patientSummaries($items->pluck('patient_id')->merge($missing));

        return $this->head($h) + ['summary' => $clinical ? $h->summary : null,
            'items' => $items->map(fn ($i) => ['admission_id' => $i->admission_id, 'patient' => $people[$i->patient_id] ?? null, 'risk' => $i->risk,
                'situation' => $clinical ? $i->situation : null, 'background' => $clinical ? $i->background : null, 'assessment' => $clinical ? $i->assessment : null, 'recommendation' => $clinical ? $i->recommendation : null])->values(),
            'patients_without_item' => $missing->map(fn ($p) => $people[$p] ?? null)->values()];
    }
}
