<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\EdResuscitation;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Emergency visits as the department reads them: names in place of ids, and what the reader may do next. */
class EmergencyBook
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @param Collection<int, EdVisit> $visits */
    public function rows(Collection $visits, User $reader): Collection
    {
        $patients = Patient::query()->whereIn('id', $visits->pluck('patient_id')->filter()->unique())->get()->keyBy('id');
        $clinicians = OrganizationMembership::query()->with('user')->whereIn('id', $visits->pluck('clinician_membership_id')->filter()->unique())->get()->keyBy('id');
        $running = EdResuscitation::query()->whereIn('visit_id', $visits->pluck('id'))->whereNull('ended_at')->get()->keyBy('visit_id');
        $clinical = $reader->can('encounters.manage');

        return $visits->map(function (EdVisit $v) use ($patients, $clinicians, $running, $clinical) {
            $p = $patients->get($v->patient_id);

            // Date of birth and sex as well: a name alone is not enough to be sure who is treated.
            return ($clinical ? [] : ['complaint' => null, 'cause_of_death' => null]) + $v->toArray() + [
                'patient' => $p ? ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->toDateString(), 'sex' => $p->sex] : null,
                'clinician_name' => $clinicians->get($v->clinician_membership_id)?->user?->name,
                'resuscitation' => ($r = $running->get($v->id)) ? ['id' => $r->id, 'started_at' => $r->started_at] : null,
            ];
        })->values();
    }

    public function one(EdVisit $v, User $reader): array
    {
        $assessments = DB::table('ed_triage_assessments')->where('organization_id', $this->tenant->requireId())->where('visit_id', $v->id)->orderBy('id')->get();
        $people = User::query()->whereIn('id', $assessments->pluck('assessed_by')->push($v->registered_by)->filter()->unique())->pluck('name', 'id');
        $stay = Admission::query()->where('ed_visit_id', $v->id)->first();

        return $this->rows(collect([$v]), $reader)[0] + [
            'assessments' => $assessments->map(fn ($a) => ['category' => $a->category, 'findings' => $reader->can('encounters.manage') ? Crypt::decryptString($a->findings) : null,
                'assessed_at' => Carbon::parse($a->assessed_at)->toIso8601String(), 'assessed_by_name' => $people[$a->assessed_by] ?? null]),
            'registered_by_name' => $people[$v->registered_by] ?? null,
            'admission_id' => $stay?->id,
            'resuscitations' => EdResuscitation::query()->where('visit_id', $v->id)->count(),
            'allowed' => $this->allowed($v, $reader),
        ];
    }

    /** The same conditions as the services check, so that no button leads to a refusal. @return array<string, bool> */
    private function allowed(EdVisit $v, User $reader): array
    {
        $open = in_array($v->status, EmergencyService::OPEN, true);
        $seen = $v->status === 'in_treatment';
        $clinical = $reader->can('encounters.manage');

        return ['triage' => $open, 'treat' => $open && $v->status !== 'waiting_triage', 'identify' => $v->patient_id === null, 'record' => $open && $v->patient_id !== null && $clinical,
            'resuscitate' => $open && $clinical, 'leave' => $open && ! $seen, 'discharge' => $seen, 'transfer' => $seen,
            'admit' => $seen && $v->patient_id !== null && $reader->can('admissions.manage') && (bool) request()->attributes->get('organization')?->hasModule('admissions'),
            'die' => $open && $reader->can('clinical-notes.sign')];
    }
}
