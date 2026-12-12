<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Patients\Exceptions\PossibleDuplicates;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientIdentifier;
use App\Modules\Patients\Services\PatientMergeService;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Scheduling\Models\Appointment;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class PatientController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PatientService $patients,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('patients.view');
        $request->validate(['q' => ['nullable', 'string', 'min:2', 'max:100'], 'status' => ['nullable', Rule::in(['active', 'inactive', 'deceased', 'merged'])]]);

        $query = Patient::query()->orderBy('search_name');
        $term = trim((string) $request->input('q'));

        if ($term !== '') {
            if (preg_match('/^mrn-?\d+$/i', $term)) {
                $query->where('mrn', 'MRN-'.str_pad(preg_replace('/\D/', '', $term), 7, '0', STR_PAD_LEFT));
            } elseif (preg_match('/^\+?[\d\s\-()]{7,}$/', $term)) {
                // Phone numbers and identifiers are matched exactly through their blind indexes.
                $phone = BlindIndex::phone($term);
                $idHash = BlindIndex::make($term);
                $query->where(fn ($q) => $q->where('phone_hash', $phone)
                    ->orWhereIn('id', PatientIdentifier::query()->where('value_hash', $idHash)->select('patient_id')));
            } else {
                foreach (preg_split('/\s+/', mb_strtolower($term)) as $token) {
                    $query->where('search_name', 'like', '%'.addcslashes($token, '%_\\').'%');
                }
            }
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        } else {
            $query->where('status', '!=', 'merged');
        }

        $page = $query->limit(25)->get();
        $this->audit->record('patient.searched', ['entity_type' => 'patient', 'changes' => ['query_length' => mb_strlen($term), 'results' => $page->count()]]);

        return response()->json(['data' => $page->map(fn (Patient $p) => $this->summary($p))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.view');
        $patient = Patient::query()->findOrFail($id);
        $this->audit->record('patient.viewed', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $patient->registered_facility_id]);

        return response()->json(['data' => $this->detail($patient, $request->user()->can('patients.view_identifiers'))]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('patients.register');
        $data = $this->validated($request, true);
        abort_unless($this->tenant->membership()->canAccessFacility($data['registered_facility_id']), 404);

        try {
            $patient = $this->patients->register($data, $request->user(), $request->boolean('confirm_not_duplicate'));
        } catch (PossibleDuplicates $e) {
            return response()->json(['error' => [
                'code' => $e->blocking ? 'patient_already_exists' : 'possible_duplicates',
                'message' => $e->blocking
                    ? 'A patient with the same identifier is already registered. Use the existing record.'
                    : 'Similar patients already exist. Review them, then resubmit with confirm_not_duplicate=true if this is a different person.',
                'details' => ['candidates' => $e->candidates->map(fn ($c) => [
                    'patient_id' => $c['patient']->id, 'mrn' => $c['patient']->mrn, 'name' => $c['patient']->fullName(),
                    'date_of_birth' => $c['patient']->date_of_birth->format('Y-m-d'), 'score' => $c['score'], 'reasons' => $c['reasons'],
                ])->all()],
            ]], 409);
        }
        $this->audit->record('patient.registered', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $patient->registered_facility_id]);

        return response()->json(['data' => $this->detail($patient->refresh(), $request->user()->can('patients.view_identifiers'))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        abort_if($patient->status === 'merged', 422, 'A merged patient record cannot be edited. Edit the surviving record.');
        $patient = $this->patients->update($patient, $this->validated($request, false));

        return response()->json(['data' => $this->summary($patient->refresh())]);
    }

    /** Merge another (duplicate) patient INTO the patient in the URL. */
    public function merge(Request $request, string $id, PatientMergeService $merger): JsonResponse
    {
        Gate::authorize('patients.merge');
        $data = $request->validate(['source_patient_id' => ['required', 'string'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $target = Patient::query()->findOrFail($id);
        $source = Patient::query()->findOrFail($data['source_patient_id']);

        try {
            $history = $merger->merge($source, $target, $request->user(), $data['reason']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => ['code' => 'merge_not_allowed', 'message' => $e->getMessage()]], 422);
        }

        return response()->json(['data' => ['merge_id' => $history->id, 'target_patient_id' => $target->id, 'source_patient_id' => $source->id,
            'moved_counts' => array_map('count', $history->moved)]]);
    }

    public function appointments(string $id): JsonResponse
    {
        Gate::authorize('appointments.view');
        $patient = Patient::query()->findOrFail($id);
        $query = Appointment::query()->where('patient_id', $patient->id);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }

        return response()->json(['data' => $query->orderByDesc('starts_at')->limit(100)->get(),
            'meta' => ['no_show_count' => (clone $query)->where('status', 'no_show')->count()]]);
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'first_name' => [$req, 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => [$req, 'string', 'max:100'],
            'date_of_birth' => [$req, 'date', 'before_or_equal:today', 'after:1890-01-01'],
            'sex' => [$req, Rule::in(['male', 'female', 'other', 'unknown'])],
            'marital_status' => ['nullable', Rule::in(['single', 'married', 'divorced', 'widowed', 'other'])],
            'blood_group' => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'registered_facility_id' => $creating ? ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())] : ['prohibited'],
            'phone' => $creating ? ['nullable', 'string', 'max:30'] : ['prohibited'],
            'email' => $creating ? ['nullable', 'email', 'max:255'] : ['prohibited'],
            'identifiers' => $creating ? ['sometimes', 'array', 'max:5'] : ['prohibited'],
            'identifiers.*.type' => ['required_with:identifiers', Rule::in(['national_id', 'passport', 'nhis', 'drivers_licence', 'other'])],
            'identifiers.*.value' => ['required_with:identifiers', 'string', 'max:64'],
            'identifiers.*.issuer' => ['nullable', 'string', 'max:100'],
            'address' => $creating ? ['sometimes', 'array'] : ['prohibited'],
            'address.line' => ['nullable', 'string', 'max:255'], 'address.city' => ['nullable', 'string', 'max:100'],
            'address.lga' => ['nullable', 'string', 'max:100'], 'address.state' => ['nullable', 'string', 'max:100'],
            'address.country_code' => ['sometimes', 'string', 'size:2'],
            'next_of_kin' => $creating ? ['sometimes', 'array'] : ['prohibited'],
            'next_of_kin.name' => ['required_with:next_of_kin', 'string', 'max:255'],
            'next_of_kin.relationship' => ['nullable', 'string', 'max:50'], 'next_of_kin.phone' => ['nullable', 'string', 'max:30'],
        ]);
    }

    private function summary(Patient $p): array
    {
        return ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'first_name' => $p->first_name, 'last_name' => $p->last_name,
            'date_of_birth' => $p->date_of_birth->format('Y-m-d'), 'sex' => $p->sex, 'status' => $p->status,
            'registered_facility_id' => $p->registered_facility_id, 'merged_into_id' => $p->merged_into_id];
    }

    private function detail(Patient $p, bool $showIdentifiers): array
    {
        $p->load(['contacts', 'addresses', 'guardians', 'consents', 'identifiers']);

        return $this->summary($p) + [
            'middle_name' => $p->middle_name, 'marital_status' => $p->marital_status, 'blood_group' => $p->blood_group,
            'contacts' => $p->contacts, 'addresses' => $p->addresses, 'guardians' => $p->guardians, 'consents' => $p->consents,
            // National IDs and similar are masked unless the role holds patients.view_identifiers.
            'identifiers' => $p->identifiers->map(fn ($i) => ['id' => $i->id, 'type' => $i->type, 'issuer' => $i->issuer,
                'value' => $showIdentifiers ? $i->value : str_repeat('*', max(strlen($i->value) - 4, 0)).substr($i->value, -4)]),
            'no_show_count' => Appointment::query()->where('patient_id', $p->id)->where('status', 'no_show')->count(),
        ];
    }
}
