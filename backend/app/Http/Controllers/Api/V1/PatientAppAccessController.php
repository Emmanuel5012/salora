<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\PatientPortal\Models\PatientAccountLink;
use App\Modules\PatientPortal\Services\PatientLinkService;
use App\Modules\Patients\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Reception connects a patient's own app to their record, with the patient at the desk. */
class PatientAppAccessController extends Controller
{
    public function __construct(private readonly PatientLinkService $links) {}

    public function show(string $id): JsonResponse
    {
        Gate::authorize('patients.view');
        $patient = Patient::query()->findOrFail($id);
        $link = PatientAccountLink::query()->where('patient_id', $patient->id)->oldest()->first();

        return response()->json(['data' => ['connected' => $link !== null, 'connected_at' => $link?->created_at]]);
    }

    public function connect(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        $d = $request->validate(['code' => ['required', 'string', 'max:20'], 'identity_checked' => ['required', 'accepted'], 'details_confirmed' => ['nullable', 'boolean']]);
        $link = $this->links->connect($patient, $d['code'], $request->boolean('details_confirmed'), $request->user());

        return response()->json(['data' => ['connected' => true, 'connected_at' => $link->created_at]], 201);
    }

    public function disconnect(string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $this->links->disconnect(Patient::query()->findOrFail($id));

        return response()->json(['data' => ['connected' => false, 'connected_at' => null]]);
    }
}
