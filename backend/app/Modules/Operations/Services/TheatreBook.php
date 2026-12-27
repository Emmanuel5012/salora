<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\AnaesthesiaRecord;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\CaseImplant;
use App\Modules\Operations\Models\CaseSupply;
use App\Modules\Operations\Models\RecoveryRecord;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Models\Theatre;
use App\Modules\Operations\Models\Ward;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Operations as the theatre reads them: names in place of ids, where each of them stands, and what the reader may do next. */
class TheatreBook
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @param Collection<int, SurgicalCase> $cases */
    public function rows(Collection $cases, User $reader): Collection
    {
        $patients = Patient::query()->whereIn('id', $cases->pluck('patient_id')->unique())->get()->keyBy('id');
        $rooms = Theatre::query()->whereIn('id', $cases->pluck('theatre_id')->unique())->pluck('name', 'id');
        $team = OrganizationMembership::query()->with('user')->whereIn('id', $cases->pluck('surgeon_membership_id')->merge($cases->pluck('anaesthetist_membership_id'))->filter()->unique())->get()->keyBy('id');
        $phases = DB::table('case_checklists')->where('organization_id', $this->tenant->requireId())->whereIn('case_id', $cases->pluck('id'))->get(['case_id', 'phase'])->groupBy('case_id');
        $recovery = RecoveryRecord::query()->whereIn('case_id', $cases->pluck('id'))->get()->keyBy('case_id');
        $me = $this->tenant->membership()?->id;

        return $cases->map(function (SurgicalCase $c) use ($patients, $rooms, $team, $phases, $recovery, $me, $reader) {
            $p = $patients->get($c->patient_id);
            $r = $recovery->get($c->id);
            $done = ($phases->get($c->id) ?? collect())->pluck('phase')->all();

            // Date of birth and sex as well: a name alone is not enough to be sure who is operated on.
            return ($reader->can('encounters.manage') ? [] : ['notes' => null]) + $c->toArray() + [
                'patient' => $p ? ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->toDateString(), 'sex' => $p->sex] : null,
                'theatre_name' => $rooms->get($c->theatre_id),
                'surgeon_name' => $team->get($c->surgeon_membership_id)?->user?->name,
                'anaesthetist_name' => $team->get($c->anaesthetist_membership_id)?->user?->name,
                'mine' => $me !== null && in_array($me, [$c->surgeon_membership_id, $c->anaesthetist_membership_id], true),
                'phases' => $done,
                'recovery' => $r ? ['id' => $r->id, 'arrived_at' => $r->arrived_at, 'discharged_at' => $r->discharged_at, 'discharged_to' => $r->discharged_to] : null,
                'step' => $this->step($c, $done, $r),
            ];
        })->values();
    }

    public function one(SurgicalCase $c, User $reader): array
    {
        $row = $this->rows(collect([$c]), $reader)[0];
        $checks = DB::table('case_checklists')->where('organization_id', $this->tenant->requireId())->where('case_id', $c->id)->orderBy('id')->get();
        $people = User::query()->whereIn('id', $checks->pluck('confirmed_by')->push($c->consent_confirmed_by, $c->created_by)->filter()->unique())->pluck('name', 'id');
        $anaesthesia = AnaesthesiaRecord::query()->where('case_id', $c->id)->first();
        $stay = Admission::query()->where('patient_id', $c->patient_id)->where('status', 'admitted')->first();
        $bed = $stay ? Bed::query()->find($stay->bed_id) : null;
        $next = in_array($row['step'], ['sign_in', 'time_out', 'sign_out'], true) ? $row['step'] : null;

        return $row + [
            'checklists' => $checks->map(fn ($k) => ['phase' => $k->phase, 'confirmed_by' => $k->confirmed_by, 'confirmed_by_name' => $people[$k->confirmed_by] ?? null, 'confirmed_at' => Carbon::parse($k->confirmed_at)->toIso8601String(), 'items' => json_decode($k->items, true)]),
            'next_checklist' => $next ? ['phase' => $next, 'items' => TheatreService::CHECKLIST[$next]] : null,
            'consent_confirmed_by_name' => $people[$c->consent_confirmed_by] ?? null,
            'planned_by_name' => $people[$c->created_by] ?? null,
            'anaesthesia' => $anaesthesia ? ['id' => $anaesthesia->id, 'technique' => $anaesthesia->technique, 'started_at' => $anaesthesia->started_at, 'finalized_at' => $anaesthesia->finalized_at] : null,
            'implants' => CaseImplant::query()->where('case_id', $c->id)->count(),
            'supplies' => CaseSupply::query()->where('case_id', $c->id)->distinct()->count('item_id'),
            // Where to fetch the patient, and where to bring them back to.
            'stay' => $stay ? ['id' => $stay->id, 'bed' => $bed?->label, 'ward' => $bed ? Ward::query()->whereKey($bed->ward_id)->value('name') : null] : null,
            'allowed' => $this->allowed($c, $row['step'], $anaesthesia, $reader),
        ];
    }

    /** What has to happen next, in the order the services insist on. */
    private function step(SurgicalCase $c, array $done, ?RecoveryRecord $r): string
    {
        return match ($c->status) {
            'scheduled' => match (true) {
                ! $c->consent_confirmed => 'consent',
                ! in_array('sign_in', $done, true) => 'sign_in',
                ! in_array('time_out', $done, true) => 'time_out',
                default => 'start',
            },
            'in_progress' => in_array('sign_out', $done, true) ? 'complete' : 'sign_out',
            'completed' => match (true) {
                ! $r => 'finished',
                $r->discharged_at === null => 'in_recovery',
                default => 'left_recovery',
            },
            default => $c->status,
        };
    }

    /** The same conditions as the services check, so that no button leads to a refusal. @return array<string, bool> */
    private function allowed(SurgicalCase $c, string $step, ?AnaesthesiaRecord $a, User $reader): array
    {
        $clinical = $reader->can('encounters.manage');
        $begun = in_array($c->status, ['in_progress', 'completed'], true);

        return ['consent' => $step === 'consent', 'checklist' => in_array($step, ['sign_in', 'time_out', 'sign_out'], true), 'start' => $step === 'start', 'complete' => $step === 'complete',
            'move' => in_array($step, ['consent', 'sign_in'], true), 'cancel' => $c->status === 'scheduled',
            'anaesthesia' => $clinical && ($a !== null || $c->status !== 'cancelled'), 'implants' => $clinical && $begun,
            'supplies' => $begun && (bool) request()->attributes->get('organization')?->hasModule('inventory'),
            // Offered while it makes sense: nobody arrives in recovery days after the operation.
            'recovery' => $clinical && $step === 'finished' && $c->actual_end?->gt(now()->subDay())];
    }
}
