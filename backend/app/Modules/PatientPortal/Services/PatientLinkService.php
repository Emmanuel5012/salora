<?php

namespace App\Modules\PatientPortal\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\PatientPortal\Models\PatientAccount;
use App\Modules\PatientPortal\Models\PatientAccountLink;
use App\Modules\Patients\Models\Patient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Opens a hospital's record of a patient to that patient's own account.
 *
 * Phone numbers and emails are not verified, so signing up with someone's details must never show their records. The person shows a short-lived code from their app at
 * the desk; staff check who they are and type it on the right patient record. Nothing else creates a link: not a matching name, not a booking.
 */
class PatientLinkService
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{code: string, expires_at: string} replaces any earlier code of this account */
    public function issueCode(PatientAccount $account): array
    {
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= self::ALPHABET[random_int(0, 31)];
        }
        $expires = now()->addMinutes((int) config('salora.patient_portal.connect_code_minutes'));
        DB::transaction(function () use ($account, $raw, $expires) {
            DB::table('patient_connect_codes')->where('patient_account_id', $account->id)->delete();
            DB::table('patient_connect_codes')->insert(['patient_account_id' => $account->id, 'code_hash' => $this->hash($raw), 'expires_at' => $expires, 'created_at' => now()]);
        }, 3);

        return ['code' => substr($raw, 0, 4).'-'.substr($raw, 4), 'expires_at' => $expires->toIso8601String()];
    }

    public function connect(Patient $patient, string $code, bool $detailsConfirmed, User $actor): PatientAccountLink
    {
        return DB::transaction(function () use ($patient, $code, $detailsConfirmed, $actor) {
            if ($patient->status !== 'active') {
                throw new MarketplaceException('patient_not_active', 'This patient record is not active.', 409);
            }
            $row = DB::table('patient_connect_codes')->where('code_hash', $this->hash($code))->where('expires_at', '>', now())->lockForUpdate()->first();
            $account = $row ? PatientAccount::query()->where('status', 'active')->find($row->patient_account_id) : null;
            if (! $account) {
                throw new MarketplaceException('invalid_code', 'That code is wrong or has expired. Ask the patient for a new one.', 422);
            }
            $differs = array_keys(array_filter([
                'date_of_birth' => $account->date_of_birth !== $patient->date_of_birth->format('Y-m-d'),
                'last_name' => mb_strtolower(trim($account->last_name)) !== mb_strtolower(trim($patient->last_name)),
            ]));
            if ($differs && ! $detailsConfirmed) {
                throw new MarketplaceException('details_differ', 'The app was set up with a different '.str_replace('_', ' ', implode(' and ', $differs)).'. Check that this is the right person before connecting.', 409, ['differs' => $differs]);
            }
            $existing = PatientAccountLink::query()->where('patient_account_id', $account->id)->first();
            if ($existing && $existing->patient_id !== $patient->id) {
                throw new MarketplaceException('linked_to_other', 'This app is already connected to a different patient record here. Disconnect it there first.', 409);
            }
            $link = $existing ?? PatientAccountLink::query()->create(['patient_account_id' => $account->id, 'patient_id' => $patient->id, 'linked_by' => $actor->id]);
            DB::table('patient_connect_codes')->where('id', $row->id)->delete();
            $this->audit->record('patient.app_connected', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $patient->registered_facility_id, 'changes' => ['account' => $account->public_id, 'details_confirmed' => (bool) $differs]]);

            return $link;
        });
    }

    /** @return int accounts that lost access */
    public function disconnect(Patient $patient): int
    {
        $n = PatientAccountLink::query()->where('patient_id', $patient->id)->delete();
        $n && $this->audit->record('patient.app_disconnected', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $patient->registered_facility_id]);

        return $n;
    }

    /** @return Collection<int, PatientAccountLink> links whose hospital is operating, across all hospitals */
    public function linksOf(PatientAccount $account): Collection
    {
        return PatientAccountLink::withoutGlobalScopes()->where('patient_account_id', $account->id)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('organizations')->whereColumn('organizations.id', 'patient_account_links.organization_id')->whereIn('organizations.status', \App\Modules\Platform\Models\Organization::ACTIVE_STATUSES))->get();
    }

    private function hash(string $code): string
    {
        $c = strtr(strtoupper(preg_replace('/[\s-]+/', '', $code) ?? ''), ['I' => '1', 'L' => '1', 'O' => '0']);

        return hash_hmac('sha256', 'connect|'.$c, (string) config('app.key'));
    }
}
