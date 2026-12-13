<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Models\Theatre;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class TheatreService
{
    /** WHO surgical safety checklist: every item must be confirmed for the phase to be recorded. */
    public const CHECKLIST = [
        'sign_in' => ['identity_confirmed', 'site_marked', 'consent_confirmed', 'allergies_checked', 'anaesthesia_check_complete'],
        'time_out' => ['team_introduced', 'patient_procedure_site_confirmed', 'antibiotic_prophylaxis_considered', 'imaging_displayed_if_needed'],
        'sign_out' => ['procedure_recorded', 'counts_correct', 'specimens_labelled', 'recovery_concerns_stated'],
    ];

    public function __construct(private readonly TenantContext $tenant, private readonly AdmissionService $staff) {}

    public function schedule(array $d, User $actor): SurgicalCase
    {
        $start = \Carbon\Carbon::parse($d['scheduled_start'])->utc();
        $end = \Carbon\Carbon::parse($d['scheduled_end'])->utc();
        if ($end->lte($start) || $start->diffInMinutes($end) > 720) {
            throw new OperationsException('invalid_time', 'The end must be after the start, within 12 hours.', 422);
        }
        if (($d['anaesthetist_membership_id'] ?? null) === $d['surgeon_membership_id']) {
            throw new OperationsException('same_person', 'The surgeon and anaesthetist must be different people.', 422);
        }
        $this->staff->assertStaffAtFacility($d['surgeon_membership_id'], $d['facility_id'], 'surgeon');
        $this->staff->assertStaffAtFacility($d['anaesthetist_membership_id'] ?? null, $d['facility_id'], 'anaesthetist');

        return DB::transaction(function () use ($d, $start, $end, $actor) {
            // Lock the theatre, then every person involved (in id order, so two requests cannot deadlock): one booking at a time per resource.
            $people = array_values(array_unique(array_filter([$d['surgeon_membership_id'], $d['anaesthetist_membership_id'] ?? null])));
            sort($people);
            $theatre = Theatre::query()->where('is_active', true)->whereKey($d['theatre_id'])->lockForUpdate()->first();   // serialises scheduling per theatre
            \App\Modules\Identity\Models\OrganizationMembership::query()->whereIn('id', $people)->orderBy('id')->lockForUpdate()->get();
            Patient::query()->whereKey($d['patient_id'])->lockForUpdate()->first();
            if (! $theatre || $theatre->facility_id !== $d['facility_id']) {
                throw new OperationsException('theatre_not_found', 'Theatre not found at this facility.', 404);
            }
            if (! Patient::query()->where('status', 'active')->whereKey($d['patient_id'])->exists()) {
                throw new OperationsException('patient_not_found', 'Patient not found or not active.', 404);
            }
            $this->assertFree('theatre_id', $theatre->id, $start, $end, 'theatre');
            $this->assertFree('patient_id', $d['patient_id'], $start, $end, 'patient');
            $this->assertPersonFree($d['surgeon_membership_id'], $start, $end, 'surgeon');
            if (! empty($d['anaesthetist_membership_id'])) {
                $this->assertPersonFree($d['anaesthetist_membership_id'], $start, $end, 'anaesthetist');
            }
            $case = new SurgicalCase(['facility_id' => $d['facility_id'], 'patient_id' => $d['patient_id'], 'theatre_id' => $theatre->id, 'procedure_name' => $d['procedure_name'],
                'laterality' => $d['laterality'] ?? null, 'scheduled_start' => $start, 'scheduled_end' => $end, 'surgeon_membership_id' => $d['surgeon_membership_id'],
                'anaesthetist_membership_id' => $d['anaesthetist_membership_id'] ?? null, 'notes' => $d['notes'] ?? null, 'created_by' => $actor->id]);
            $case->status = 'scheduled';
            $case->save();

            return $case->refresh();
        });
    }

    public function confirmConsent(string $caseId, User $actor): SurgicalCase
    {
        return DB::transaction(function () use ($caseId, $actor) {
            $c = $this->lock($caseId, ['scheduled']);
            $c->consent_confirmed = true;
            $c->consent_confirmed_by = $actor->id;
            $c->consent_confirmed_at = now();
            $c->save();

            return $c->refresh();
        });
    }

    public function checklist(string $caseId, string $phase, array $items, User $actor): SurgicalCase
    {
        return DB::transaction(function () use ($caseId, $phase, $items, $actor) {
            $c = $this->lock($caseId, $phase === 'sign_out' ? ['in_progress'] : ['scheduled']);
            $missing = array_values(array_filter(self::CHECKLIST[$phase], fn ($k) => ($items[$k] ?? false) !== true));
            if ($missing) {
                throw new OperationsException('checklist_incomplete', 'Every checklist item must be confirmed.', 422, ['missing' => $missing]);
            }
            $prior = ['sign_in' => null, 'time_out' => 'sign_in', 'sign_out' => 'time_out'][$phase];
            if ($prior && ! DB::table('case_checklists')->where('organization_id', $c->organization_id)->where('case_id', $c->id)->where('phase', $prior)->exists()) {
                throw new OperationsException('checklist_order', "Complete the {$prior} phase first.", 409);
            }
            if ($phase === 'sign_in' && ! $c->consent_confirmed) {
                throw new OperationsException('consent_required', 'Confirm the patient\'s consent first.', 409);
            }
            if (DB::table('case_checklists')->where('organization_id', $c->organization_id)->where('case_id', $c->id)->where('phase', $phase)->exists()) {
                throw new OperationsException('checklist_done', 'This phase was already recorded.', 409);
            }
            DB::table('case_checklists')->insert(['organization_id' => $c->organization_id, 'case_id' => $c->id, 'phase' => $phase, 'items' => json_encode(array_fill_keys(self::CHECKLIST[$phase], true)),
                'confirmed_by' => $actor->id, 'confirmed_at' => now()]);

            return $c->refresh();
        });
    }

    public function start(string $caseId): SurgicalCase
    {
        return DB::transaction(function () use ($caseId) {
            $c = $this->lock($caseId, ['scheduled']);
            $phases = DB::table('case_checklists')->where('organization_id', $c->organization_id)->where('case_id', $c->id)->pluck('phase')->all();
            if (! $c->consent_confirmed || ! in_array('sign_in', $phases, true) || ! in_array('time_out', $phases, true)) {
                throw new OperationsException('checklist_required', 'Consent, the sign-in and the time-out must be completed before surgery starts.', 409);
            }
            if (SurgicalCase::query()->where('theatre_id', $c->theatre_id)->where('status', 'in_progress')->exists()) {
                throw new OperationsException('theatre_busy', 'Another operation is still in progress in this theatre.', 409);
            }
            $c->status = 'in_progress';
            $c->actual_start = now();
            $c->save();

            return $c->refresh();
        });
    }

    public function complete(string $caseId): SurgicalCase
    {
        return DB::transaction(function () use ($caseId) {
            $c = $this->lock($caseId, ['in_progress']);
            if (! DB::table('case_checklists')->where('organization_id', $c->organization_id)->where('case_id', $c->id)->where('phase', 'sign_out')->exists()) {
                throw new OperationsException('checklist_required', 'The sign-out (including counts) must be completed first.', 409);
            }
            $c->status = 'completed';
            $c->actual_end = now();
            $c->save();

            return $c->refresh();
        });
    }

    public function cancel(string $caseId, string $reason): SurgicalCase
    {
        return DB::transaction(function () use ($caseId, $reason) {
            $c = $this->lock($caseId, ['scheduled']);
            $c->status = 'cancelled';
            $c->cancel_reason = $reason;
            $c->save();

            return $c->refresh();
        });
    }

    private function lock(string $id, array $statuses): SurgicalCase
    {
        $c = SurgicalCase::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        if (! in_array($c->status, $statuses, true)) {
            throw new OperationsException('invalid_case_state', "This case is {$c->status}.", 409);
        }

        return $c;
    }

    private function assertFree(string $col, string $val, CarbonInterface $start, CarbonInterface $end, string $what): void
    {
        $clash = SurgicalCase::query()->where($col, $val)->whereIn('status', ['scheduled', 'in_progress'])->where('scheduled_start', '<', $end)->where('scheduled_end', '>', $start)->exists();
        if ($clash) {
            throw new OperationsException('schedule_conflict', "The {$what} is already booked for part of that time.", 409, ['resource' => $what]);
        }
    }

    /** A person is busy if they are booked in EITHER role, or on approved leave. */
    private function assertPersonFree(string $membershipId, CarbonInterface $start, CarbonInterface $end, string $what): void
    {
        $this->assertFree('surgeon_membership_id', $membershipId, $start, $end, $what);
        $this->assertFree('anaesthetist_membership_id', $membershipId, $start, $end, $what);
        if (\App\Modules\Operations\Models\LeaveRequest::query()->where('membership_id', $membershipId)->where('status', 'approved')->where('starts_on', '<=', $end->toDateString())->where('ends_on', '>=', $start->toDateString())->exists()) {
            throw new OperationsException('on_leave', "The {$what} is on approved leave on that date.", 409, ['resource' => $what]);
        }
    }
}
