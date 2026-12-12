<?php

namespace App\Modules\Patients\Services;

use App\Models\User;
use App\Modules\Patients\Exceptions\PossibleDuplicates;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientContact;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class PatientService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSequence $sequences,
        private readonly DuplicateDetector $duplicates,
    ) {}

    /**
     * Register a patient. Likely duplicates stop the registration (409) unless the registrar explicitly
     * confirms; a matching identifier can never be overridden.
     */
    public function register(array $data, User $actor, bool $confirmNotDuplicate = false): Patient
    {
        $candidates = $this->duplicates->find($data);
        $blocking = $candidates->contains(fn ($c) => $c['score'] >= DuplicateDetector::BLOCKING_SCORE);
        if ($blocking || ($candidates->isNotEmpty() && ! $confirmNotDuplicate)) {
            throw new PossibleDuplicates($candidates, $blocking);
        }

        return DB::transaction(function () use ($data, $actor) {
            $orgId = $this->tenant->requireId();
            $patient = new Patient(collect($data)->only(['first_name', 'middle_name', 'last_name', 'date_of_birth', 'sex', 'marital_status', 'blood_group', 'registered_facility_id'])->all());
            $patient->mrn = 'MRN-'.str_pad((string) $this->sequences->next($orgId, 'mrn'), 7, '0', STR_PAD_LEFT);
            $patient->search_name = Patient::searchName($data['first_name'], $data['middle_name'] ?? null, $data['last_name']);
            $patient->phone_hash = BlindIndex::phone($data['phone'] ?? null);
            $patient->status = 'active';
            $patient->created_by = $actor->id;
            $patient->save();

            if (! empty($data['phone']) || ! empty($data['email'])) {
                $patient->contacts()->create(['kind' => 'self', 'phone' => $data['phone'] ?? null, 'phone_hash' => $patient->phone_hash,
                    'email' => $data['email'] ?? null, 'is_primary' => true]);
            }
            foreach ($data['identifiers'] ?? [] as $identifier) {
                $patient->identifiers()->create(['type' => $identifier['type'], 'value' => $identifier['value'],
                    'value_hash' => BlindIndex::make($identifier['value']), 'issuer' => $identifier['issuer'] ?? null]);
            }
            if (! empty($data['address'])) {
                $patient->addresses()->create($data['address'] + ['is_primary' => true]);
            }
            if (! empty($data['next_of_kin'])) {
                $nok = $data['next_of_kin'];
                $patient->contacts()->create(['kind' => 'next_of_kin', 'name' => $nok['name'], 'relationship' => $nok['relationship'] ?? null,
                    'phone' => $nok['phone'] ?? null, 'phone_hash' => BlindIndex::phone($nok['phone'] ?? null)]);
            }

            return $patient;
        });
    }

    public function update(Patient $patient, array $data): Patient
    {
        $patient->fill($data);
        $patient->search_name = Patient::searchName($patient->first_name, $patient->middle_name, $patient->last_name);
        $patient->save();

        return $patient;
    }

    /** Keep the searchable phone index in step with the primary 'self' contact. */
    public function syncPrimaryPhone(Patient $patient): void
    {
        $primary = $patient->contacts()->where('kind', 'self')->where('is_primary', true)->first();
        $patient->forceFill(['phone_hash' => $primary?->phone_hash])->save();
    }

    public function newContact(Patient $patient, array $data): PatientContact
    {
        $data['phone_hash'] = BlindIndex::phone($data['phone'] ?? null);

        return $patient->contacts()->create($data);
    }
}
