<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Services\MedicineRecord;
use App\Modules\Identity\Services\WitnessConfirmation;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Services\MedicineChart;
use App\Modules\Patients\Models\PatientAllergy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** What the patients of a ward are given: a list for the medicine round, and one stay's chart. An entry is recorded through NursingController::administer. */
class MedicineChartController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly MedicineChart $chart, private readonly AuditLogger $audit) {}

    public function ward(string $id): JsonResponse
    {
        $this->reader();
        $ward = Ward::query()->findOrFail($id);
        $this->facilityOr404($ward->facility_id);
        $stays = Admission::query()->where('ward_id', $ward->id)->where('status', 'admitted')->get();
        $this->audit->record('ward_medicines.viewed', ['entity_type' => 'ward', 'entity_id' => $ward->id, 'facility_id' => $ward->facility_id]);
        $chart = $this->chart->forStays($stays);

        return response()->json(['data' => $this->whose($stays)->map(fn ($s) => $s + ['medicines' => $chart[$s['admission_id']]['medicines']])]);
    }

    public function stay(string $id): JsonResponse
    {
        $this->reader();
        $stay = Admission::query()->findOrFail($id);
        $this->facilityOr404($stay->facility_id);
        $this->audit->record('medicine_chart.viewed', ['entity_type' => 'admission', 'entity_id' => $stay->id, 'facility_id' => $stay->facility_id]);

        return response()->json(['data' => $this->whose(collect([$stay]))[0] + ['status' => $stay->status, 'facility_id' => $stay->facility_id] + $this->chart->forStays(collect([$stay]))[$stay->id]]);
    }

    /** Who can watch a controlled medicine being given here. */
    public function witnesses(Request $request, WitnessConfirmation $witnesses): JsonResponse
    {
        Gate::authorize(MedicineRecord::PERMISSION);
        $facility = $request->validate(['facility_id' => ['required', 'string', 'size:26']])['facility_id'];
        $this->facilityOr404($facility);

        return response()->json(['data' => $witnesses->candidates($facility, MedicineRecord::PERMISSION, $request->user())]);
    }

    private function reader(): void
    {
        Gate::authorize('clinical-notes.view');
        Gate::authorize('prescriptions.view');
    }

    /**
     * Whose medicines these are, and what they must not be given. The allergies are null for someone who may not read them, which is not the same as none.
     *
     * @param  Collection<int, Admission>  $stays
     */
    private function whose(Collection $stays): Collection
    {
        $people = $this->patientsInBed($stays->pluck('patient_id'));
        $beds = Bed::query()->whereIn('id', $stays->pluck('bed_id'))->pluck('label', 'id');
        $wards = Ward::query()->whereIn('id', $stays->pluck('ward_id'))->pluck('name', 'id');
        $allergies = Gate::allows('patient-history.view') ? PatientAllergy::query()->whereIn('patient_id', $stays->pluck('patient_id'))->where('status', 'active')->get()->groupBy('patient_id') : null;

        return $stays->toBase()->map(fn ($a) => ['admission_id' => $a->id, 'bed' => $beds[$a->bed_id] ?? null, 'ward_name' => $wards[$a->ward_id] ?? null, 'patient' => $people[$a->patient_id] ?? null,
            'allergies' => $allergies === null ? null : ($allergies[$a->patient_id] ?? collect())->map(fn ($x) => ['allergen' => $x->allergen, 'severity' => $x->severity])->values()])->values();
    }
}
