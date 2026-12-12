<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Clinical\Models\DiagnosisCatalogue;
use App\Modules\Clinical\Models\EncounterDiagnosis;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\EncounterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DiagnosisController extends Controller
{
    public function __construct(private readonly ClinicalAccess $access, private readonly EncounterService $encounters) {}

    /** Search the diagnosis code catalogue (ICD-10 today; `system` allows ICD-11 alongside). */
    public function catalogue(Request $request): JsonResponse
    {
        Gate::authorize('diagnoses.view');
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'system' => ['nullable', Rule::in(['icd10', 'icd11'])]]);
        $q = addcslashes($data['q'], '%_\\');

        return response()->json(['data' => DiagnosisCatalogue::query()->where('is_active', true)
            ->when($data['system'] ?? null, fn ($x, $s) => $x->where('system', $s))
            ->where(fn ($x) => $x->where('code', 'like', "{$q}%")->orWhere('title', 'like', "%{$q}%"))
            ->orderBy('code')->limit(25)->get(['id', 'system', 'code', 'title', 'source'])]);
    }

    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'diagnoses.modify', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate([
            'catalogue_id' => ['nullable', 'integer', 'exists:diagnosis_catalogue,id'],
            'description' => ['required_without:catalogue_id', 'nullable', 'string', 'max:500'],
            'type' => ['sometimes', Rule::in(['provisional', 'confirmed', 'differential'])],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $entry = ['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'type' => $data['type'] ?? 'provisional',
            'is_primary' => (bool) ($data['is_primary'] ?? false), 'status' => 'active', 'recorded_by' => $request->user()->id];
        if (! empty($data['catalogue_id'])) {
            $c = DiagnosisCatalogue::query()->findOrFail($data['catalogue_id']);
            $entry += ['catalogue_id' => $c->id, 'system' => $c->system, 'code' => $c->code, 'description' => $c->title];
        } else {
            $entry += ['system' => 'icd10', 'code' => null, 'description' => $data['description']];   // free text, uncoded
        }

        $diagnosis = DB::transaction(function () use ($entry, $encounter) {
            if ($entry['is_primary']) {
                EncounterDiagnosis::query()->where('encounter_id', $encounter->id)->where('is_primary', true)->update(['is_primary' => false]);
            }

            return EncounterDiagnosis::query()->create($entry);
        });

        return response()->json(['data' => $diagnosis], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $diagnosis = EncounterDiagnosis::query()->findOrFail($id);
        [$encounter] = $this->access->encounter($request->user(), $diagnosis->encounter_id, 'diagnoses.modify', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['active', 'ruled_out', 'resolved', 'entered_in_error'])],
            'type' => ['sometimes', Rule::in(['provisional', 'confirmed', 'differential'])],
        ]);
        $diagnosis->update($data);

        return response()->json(['data' => $diagnosis]);
    }
}
