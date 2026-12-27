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
use App\Modules\Operations\Services\WardCareService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Nursing handover for a whole ward at shift change: ward-level matters plus one SBAR entry per admitted patient. The reply flags admitted patients who
 * were left out, so an omission is visible. The incoming nurse acknowledges it (someone other than the author). Text is clinical: encounters.manage only.
 */
class WardHandoverController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit, private readonly WardCareService $care) {}

    /** Who is on the ward now (the checklist the handover should cover), with what was last said about each of them. */
    public function draft(string $wardId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $ward = $this->ward($wardId);
        $admitted = $this->care->onWard($ward->id);
        $people = $this->patientsInBed($admitted->pluck('patient_id'));
        $beds = $this->beds($admitted);
        $last = $this->care->lastHandover($ward->id);
        $said = $this->canReadClinical() ? WardHandoverItem::query()->whereIn('admission_id', $admitted->pluck('id'))->orderBy('id')->get()->keyBy('admission_id') : collect();
        $when = WardHandover::query()->whereIn('id', $said->pluck('handover_id'))->pluck('handed_over_at', 'id');

        return response()->json(['data' => ['ward_id' => $ward->id, 'ward_name' => $ward->name, 'last_handover_at' => $last?->handed_over_at, 'last_handover_id' => $last?->id,
            'patients' => $admitted->map(fn ($a) => ['admission_id' => $a->id, 'patient' => $people[$a->patient_id] ?? null, 'bed' => $beds[$a->id] ?? null, 'admitted_at' => $a->admitted_at,
                'last_item' => ($i = $said[$a->id] ?? null) ? ['handed_over_at' => $when[$i->handover_id] ?? null] + $i->only(['risk', 'situation', 'background', 'assessment', 'recommendation']) : null])->values()]]);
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
            // The newest handover the writer had seen (empty when there was none): a second one written at the same time, or a retry of one that did arrive, is refused.
            'last_handover_id' => ['sometimes', 'nullable', 'string', 'size:26'],
        ]);

        return response()->json(['data' => $this->present($this->care->handOver($ward, $data, $request->user()))], 201);
    }

    public function index(string $wardId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $ward = $this->ward($wardId);

        $list = WardHandover::query()->where('ward_id', $ward->id)->orderByDesc('handed_over_at')->orderByDesc('id')->limit(30)->get();
        $names = $this->staffNames($list->flatMap(fn ($h) => [$h->handed_over_by, $h->acknowledged_by]));
        $risks = WardHandoverItem::query()->whereIn('handover_id', $list->pluck('id'))->get(['handover_id', 'risk'])->groupBy('handover_id');

        return response()->json(['data' => $list->map(fn ($h) => $this->head($h, $names) + ['patients_covered' => count($risks[$h->id] ?? []), 'high_risk' => ($risks[$h->id] ?? collect())->where('risk', 'high')->count()])]);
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

        return response()->json(['data' => $this->present($this->care->receive($this->handover($id), $request->user()))]);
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

    /** @return array<string, ?string> the bed each stay is in now, by admission id */
    private function beds(Collection $stays): array
    {
        $labels = Bed::query()->whereIn('id', $stays->pluck('bed_id'))->pluck('label', 'id');

        return $stays->mapWithKeys(fn ($a) => [$a->id => $labels[$a->bed_id] ?? null])->all();
    }

    private function head(WardHandover $h, Collection $names): array
    {
        return ['id' => $h->id, 'ward_id' => $h->ward_id, 'shift' => $h->shift, 'handed_over_by_name' => $names[$h->handed_over_by] ?? null, 'acknowledged_by_name' => $names[$h->acknowledged_by] ?? null,
            'is_yours' => (int) $h->handed_over_by === (int) auth()->id(), 'handed_over_by' => $h->handed_over_by, 'handed_over_at' => $h->handed_over_at,
            'patients_on_ward' => $h->patients_on_ward, 'acknowledged_by' => $h->acknowledged_by, 'acknowledged_at' => $h->acknowledged_at];
    }

    private function present(WardHandover $h): array
    {
        $clinical = $this->canReadClinical();
        $items = WardHandoverItem::query()->where('handover_id', $h->id)->orderBy('id')->get();
        $missing = Admission::query()->where('ward_id', $h->ward_id)->where('status', 'admitted')->where('admitted_at', '<=', $h->handed_over_at)
            ->whereNotIn('id', $items->pluck('admission_id'))->get();
        $people = $this->patientsInBed($items->pluck('patient_id')->merge($missing->pluck('patient_id')));
        $beds = $this->beds(Admission::query()->whereIn('id', $items->pluck('admission_id'))->get()->merge($missing));

        return $this->head($h, $this->staffNames([$h->handed_over_by, $h->acknowledged_by])) + ['ward_name' => Ward::query()->whereKey($h->ward_id)->value('name'), 'facility_id' => $h->facility_id, 'summary' => $clinical ? $h->summary : null,
            'items' => $items->map(fn ($i) => ['admission_id' => $i->admission_id, 'patient' => $people[$i->patient_id] ?? null, 'bed' => $beds[$i->admission_id] ?? null, 'risk' => $i->risk,
                'situation' => $clinical ? $i->situation : null, 'background' => $clinical ? $i->background : null, 'assessment' => $clinical ? $i->assessment : null, 'recommendation' => $clinical ? $i->recommendation : null])->values(),
            'patients_without_item' => $missing->map(fn ($a) => ($people[$a->patient_id] ?? []) + ['admission_id' => $a->id, 'bed' => $beds[$a->id] ?? null])->values()];
    }
}
