<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\EncounterDiagnosis;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\Referral;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Patients\Models\Patient;
use Illuminate\Support\Facades\DB;

/**
 * The documents handed to a patient or another provider: the prescription slip and the referral letter. They are built from stored records on every request
 * (so a reprint shows the current status, e.g. CANCELLED), and layout/PDF is the client's job. Neither carries clinical notes or vitals.
 */
class ClinicalDocuments
{
    /** @return array<string, mixed> */
    public function prescription(Prescription $rx): array
    {
        $encounter = Encounter::query()->findOrFail($rx->encounter_id);
        $dispensing = $rx->dispensing_facility_id ? Facility::query()->find($rx->dispensing_facility_id) : null;

        return [
            'type' => 'prescription',
            'number' => $rx->prescription_number,
            'status' => $rx->status,
            'issued_at' => $rx->created_at?->toIso8601String(),
            'valid_until' => $rx->valid_until?->toIso8601String(),
            'expired' => $rx->isExpired() && in_array($rx->status, ['issued', 'verified'], true),
            'replaces' => $rx->replaces_prescription_id ? Prescription::query()->whereKey($rx->replaces_prescription_id)->value('prescription_number') : null,
            'issuer' => $this->facility($encounter->facility_id),
            'prescriber' => $this->staff($rx->prescriber_user_id),
            'patient' => $this->patient($rx->patient_id, withBirth: true),
            'send_to' => $dispensing ? ['facility' => $dispensing->name] : null,
            'items' => $rx->items->map(fn ($i) => ['medication' => $i->medication_name, 'dose' => $i->dose, 'route' => $i->route, 'frequency' => $i->frequency,
                'duration_days' => $i->duration_days, 'quantity' => $i->quantity, 'instructions' => $i->instructions] + ($i->stopped_at ? ['stopped_on' => $i->stopped_at->toDateString()] : []))->all(),
            'cancel_reason' => $rx->status === 'cancelled' ? $rx->cancel_reason : null,
        ];
    }

    /** @return array<string, mixed> */
    public function referralLetter(Referral $referral): array
    {
        $encounter = Encounter::query()->findOrFail($referral->encounter_id);
        $diagnoses = EncounterDiagnosis::query()->where('encounter_id', $encounter->id)->where('status', 'active')
            ->orderByDesc('is_primary')->orderBy('id')->get(['code', 'description', 'type', 'is_primary']);

        return [
            'type' => 'referral_letter',
            'number' => $referral->referral_number,
            'status' => $referral->status,
            'issued_at' => $referral->created_at?->toIso8601String(),
            'urgency' => $referral->urgency,
            'from' => $this->facility($encounter->facility_id) + ['referring_clinician' => $this->staff($referral->created_by)],
            'to' => ['facility' => $referral->to_facility_id ? $this->facility($referral->to_facility_id)['facility'] : null, 'name' => $referral->to_name, 'specialty' => $referral->specialty],
            'patient' => $this->patient($referral->patient_id, withBirth: true),
            'reason' => $referral->reason,
            'diagnoses' => $diagnoses->map(fn ($d) => ['code' => $d->code, 'description' => $d->description, 'type' => $d->type, 'primary' => (bool) $d->is_primary])->all(),
        ];
    }

    /** @return array{organization: ?string, facility: ?string, address: ?string} */
    private function facility(?string $id): array
    {
        $f = $id ? Facility::query()->find($id) : null;

        return ['organization' => $f ? DB::table('organizations')->where('id', $f->organization_id)->value('name') : null, 'facility' => $f?->name,
            'address' => $f ? trim(implode(', ', array_filter([$f->address_line, $f->city, $f->state]))) : null];
    }

    private function patient(string $id, bool $withBirth): array
    {
        $p = Patient::query()->find($id);

        return ['mrn' => $p?->mrn, 'name' => $p ? trim($p->first_name.' '.$p->last_name) : null]
            + ($withBirth ? ['date_of_birth' => $p?->date_of_birth?->toDateString(), 'sex' => $p?->sex] : []);
    }

    private function staff(?int $userId): ?string
    {
        return $userId ? User::query()->whereKey($userId)->value('name') : null;
    }
}
