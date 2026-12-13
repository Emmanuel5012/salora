<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class SyncTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $nurse;

    private $doctor;

    private $reception;

    private $admin;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.sync.feed_lag_seconds' => 0]);
        $this->seedReferenceData();
        $this->travelTo(CarbonImmutable::parse('2027-03-02 08:00:00', 'UTC'));
        $this->org = $this->makeOrg('Sync Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->reception = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1, ['first_name' => 'Zainabu', 'last_name' => 'Quxlington']);
    }

    private function as($user, $org = null)
    {
        return $this->actingAsMember($user, $org ?? $this->org);
    }

    /** Request, approve (by someone else) and collect a device token. */
    private function enrol($user, ?array $facilities = null, $org = null): string
    {
        $org ??= $this->org;
        $facilities ??= [$this->f1->id];
        $id = $this->as($user, $org)->postJson('/api/v1/sync/devices', ['name' => 'Ward tablet', 'platform' => 'android', 'facility_ids' => $facilities])->assertCreated()->json('data.id');
        $this->as($this->admin, $org)->postJson("/api/v1/sync/devices/{$id}/approve")->assertOk();

        return $this->as($user, $org)->postJson("/api/v1/sync/devices/{$id}/token")->assertCreated()->json('data.token');
    }

    private function device(string $token, $org = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Organization' => ($org ?? $this->org)->id]);
    }

    private function push(string $token, array $mutations, ?string $deviceTime = null)
    {
        return $this->device($token)->postJson('/api/v1/sync/mutations', ['device_time' => $deviceTime ?? now()->toIso8601String(), 'mutations' => $mutations]);
    }

    private function m(string $type, array $payload, ?string $id = null): array
    {
        if ($type === 'vital.record' && ! array_key_exists('recorded_at', $payload)) {
            $payload['recorded_at'] = now()->toIso8601String();     // an offline reading must carry its own time
        }

        return ['client_mutation_id' => $id ?? (string) Str::uuid(), 'type' => $type, 'payload' => $payload];
    }

    private function encounter($patient = null, $facility = null): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => ($facility ?? $this->f1)->id])->assertCreated()->json('data.id');
    }

    // ------------------------------------------------------------ enrolment

    public function test_a_device_needs_approval_by_someone_else_and_only_the_owner_collects_its_token(): void
    {
        $this->as($this->nurse)->postJson('/api/v1/sync/devices', ['name' => 'X', 'platform' => 'android', 'facility_ids' => [$this->f2->id]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_facility');
        $id = $this->as($this->nurse)->postJson('/api/v1/sync/devices', ['name' => 'Ward tablet', 'platform' => 'android', 'facility_ids' => [$this->f1->id]])->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.id');
        $this->assertArrayNotHasKey('token_id', $this->as($this->nurse)->getJson('/api/v1/sync/my-devices')->json('data.0'));

        $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/token")->assertStatus(409)->assertJsonPath('error.code', 'not_approved');
        $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/approve")->assertForbidden();                       // no permission
        $owner = $this->member($this->org, 'Organization Owner', [$this->f1->id]);
        $ownerDevice = $this->as($owner)->postJson('/api/v1/sync/devices', ['name' => 'Boss tablet', 'platform' => 'ios', 'facility_ids' => [$this->f1->id]])->json('data.id');
        $this->as($owner)->postJson("/api/v1/sync/devices/{$ownerDevice}/approve")->assertStatus(403)->assertJsonPath('error.code', 'self_approval');

        $this->as($this->admin)->postJson("/api/v1/sync/devices/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as($this->admin)->postJson("/api/v1/sync/devices/{$id}/approve")->assertStatus(409);
        $this->as($this->doctor)->postJson("/api/v1/sync/devices/{$id}/token")->assertNotFound();                         // not their device
        $token = $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/token")->assertCreated()->json('data.token');
        $this->assertNotEmpty($token);
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertOk();
        $this->assertNotNull(AuditLog::query()->where('action', 'sync.device.approved')->first());

        foreach (range(1, 2) as $i) {
            $this->as($this->nurse)->postJson('/api/v1/sync/devices', ['name' => "T{$i}", 'platform' => 'android', 'facility_ids' => [$this->f1->id]])->assertCreated();
        }
        $this->as($this->nurse)->postJson('/api/v1/sync/devices', ['name' => 'T4', 'platform' => 'android', 'facility_ids' => [$this->f1->id]])->assertStatus(422)->assertJsonPath('error.code', 'too_many_devices');
    }

    public function test_a_device_token_works_only_for_sync_and_a_login_token_never_for_device_routes(): void
    {
        $token = $this->enrol($this->nurse);
        $this->device($token)->getJson('/api/v1/patients')->assertForbidden();
        $this->device($token)->getJson('/api/v1/auth/me')->assertForbidden();
        $this->as($this->nurse)->getJson('/api/v1/sync/changes?cursor=0')->assertForbidden();
        $this->as($this->nurse)->postJson('/api/v1/sync/mutations', ['device_time' => now()->toIso8601String(), 'mutations' => []])->assertForbidden();
    }

    public function test_revoking_a_device_kills_its_token_at_once_and_owners_can_revoke_their_own(): void
    {
        $token = $this->enrol($this->nurse);
        $id = $this->as($this->nurse)->getJson('/api/v1/sync/my-devices')->json('data.0.id');
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/sync/devices/{$id}/revoke", ['reason' => 'Not my device at all'])->assertForbidden();
        $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/revoke", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/revoke", ['reason' => 'Tablet was lost on the bus'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertStatus(403)->assertJsonPath('error.code', 'device_revoked')->assertJsonPath('error.details.wipe', true);
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertStatus(401);       // after being told once, the token is deleted
        $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/revoke", ['reason' => 'Again for no reason'])->assertStatus(409);
        $this->as($this->nurse)->postJson("/api/v1/sync/devices/{$id}/token")->assertStatus(409);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('name', "sync-device:{$id}")->count());
    }

    public function test_removing_a_users_facility_access_cuts_the_device_off(): void
    {
        $token = $this->enrol($this->nurse);
        DB::table('user_facilities')->where('facility_id', $this->f1->id)->where('membership_id', $this->membershipId($this->org, $this->nurse))->delete();
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertStatus(403)->assertJsonPath('error.code', 'no_facilities');
        $res = $this->push($token, [$this->m('vital.record', ['encounter_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'pulse_bpm' => 70])]);
        $res->assertStatus(403);
    }

    // ------------------------------------------------------------ the change feed

    public function test_the_feed_carries_allow_listed_encrypted_changes_for_the_devices_facilities_only(): void
    {
        $token = $this->enrol($this->nurse);
        $f2Nurse = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $token2 = $this->enrol($f2Nurse, [$this->f2->id]);
        $this->as($this->reception)->postJson('/api/v1/patients', ['first_name' => 'Ngozi', 'last_name' => 'Feedcase', 'date_of_birth' => '1990-01-01', 'sex' => 'female', 'registered_facility_id' => $this->f1->id])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/patients/{$this->patient->id}/allergies", ['allergen' => 'penicillin', 'severity' => 'severe'])->assertCreated();

        $feed = $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertOk()->json();
        $types = array_column($feed['data'], 'type');
        $this->assertContains('patient', $types);
        $card = collect($feed['data'])->first(fn ($c) => $c['data']['last_name'] === 'Feedcase');
        $this->assertSame(['allergies', 'date_of_birth', 'first_name', 'id', 'last_name', 'middle_name', 'mrn', 'sex', 'status'], $this->keys($card['data']));
        $zain = collect($feed['data'])->last(fn ($c) => ($c['data']['last_name'] ?? '') === 'Quxlington');
        $this->assertSame([['allergen' => 'penicillin', 'severity' => 'severe']], $zain['data']['allergies']);
        $this->assertStringNotContainsString('Feedcase', (string) DB::table('sync_changes')->orderByDesc('id')->value('payload'), 'Encrypted at rest.');
        $this->assertSame([], $this->device($token2)->getJson('/api/v1/sync/changes?cursor=0')->json('data'), 'F2 devices never see F1 changes.');

        // Paging and the cursor.
        $first = $this->device($token)->getJson('/api/v1/sync/changes?cursor=0&limit=1')->json();
        $this->assertTrue($first['has_more']);
        $rest = $this->device($token)->getJson('/api/v1/sync/changes?cursor='.$first['next_cursor'])->json();
        $this->assertSame(count($feed['data']) - 1, count($rest['data']));
        $end = $this->device($token)->getJson('/api/v1/sync/changes?cursor='.$feed['next_cursor'])->json();
        $this->assertSame([], $end['data']);
        $this->assertFalse($end['has_more']);
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=-1')->assertStatus(422);
    }

    public function test_vitals_and_queue_activity_reach_the_feed_and_other_organizations_see_nothing(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 88, 'temperature_c' => 37.2])->assertCreated();
        $types = array_column($this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->json('data'), 'type');
        $this->assertContains('vital_sign', $types);

        $b = $this->makeOrg('Other Sync Org', 'professional');
        $bf = $this->makeFacility($b, 'B1');
        $bn = $this->member($b, 'Nurse', [$bf->id]);
        $bAdmin = $this->member($b, 'Hospital Administrator', [$bf->id]);
        $bp = $this->makePatient($b, $bf);
        $bTokenId = $this->as($bn, $b)->postJson('/api/v1/sync/devices', ['name' => 'B tablet', 'platform' => 'ios', 'facility_ids' => [$bf->id]])->json('data.id');
        $this->as($bAdmin, $b)->postJson("/api/v1/sync/devices/{$bTokenId}/approve")->assertOk();
        $bToken = $this->as($bn, $b)->postJson("/api/v1/sync/devices/{$bTokenId}/token")->json('data.token');
        $bFeed = $this->device($bToken, $b)->getJson('/api/v1/sync/changes?cursor=0')->assertOk()->json('data');
        $this->assertNotEmpty($bFeed);
        $this->assertNotContains($this->patient->id, array_map(fn ($c) => $c['data']['id'] ?? null, $bFeed));
        $this->as($this->admin)->getJson('/api/v1/sync/devices')->assertOk();
        $aDevice = $this->as($this->nurse)->getJson('/api/v1/sync/my-devices')->json('data.0.id');
        $this->as($bAdmin, $b)->postJson("/api/v1/sync/devices/{$aDevice}/approve")->assertNotFound();
    }

    public function test_the_snapshot_is_the_working_set_with_a_cursor_taken_before_reading(): void
    {
        $token = $this->enrol($this->nurse);
        $queue = $this->as($this->reception)->postJson('/api/v1/queues', ['facility_id' => $this->f1->id, 'name' => 'OPD'])->assertCreated()->json('data.id');
        $this->as($this->reception)->postJson("/api/v1/queues/{$queue}/walk-in", ['patient_id' => $this->patient->id, 'reason' => 'Cough'])->assertSuccessful();
        $idle = $this->makePatient($this->org, $this->f1, ['last_name' => 'Idleperson']);
        $enc = $this->encounter();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80])->assertCreated();

        $snap = $this->device($token)->getJson('/api/v1/sync/snapshot')->assertOk()->json();
        $patients = collect($snap['data'])->where('type', 'patient')->pluck('data.id')->all();
        $this->assertSame([$this->patient->id], $patients, 'Only patients with activity today, not everyone registered.');
        $this->assertContains('vital_sign', array_column($snap['data'], 'type'));
        $this->assertGreaterThan(0, $snap['cursor']);
        $this->assertSame((int) DB::table('sync_changes')->max('id'), $snap['cursor']);
        $this->assertFalse($snap['has_more']);

        // A change made after the snapshot shows up in the feed from its cursor.
        $this->as($this->reception)->postJson("/api/v1/patients/{$idle->id}/alerts", ['kind' => 'clinical', 'message' => 'x'])->status();
        $this->as($this->reception)->patchJson("/api/v1/patients/{$this->patient->id}", ['first_name' => 'Zainab'])->assertOk();
        $after = $this->device($token)->getJson('/api/v1/sync/changes?cursor='.$snap['cursor'])->json('data');
        $this->assertSame('Zainab', collect($after)->last(fn ($c) => $c['type'] === 'patient')['data']['first_name']);
    }

    // ------------------------------------------------------------ mutations

    public function test_a_vital_sign_is_applied_once_even_when_the_batch_is_retried(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $mutation = $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 92, 'systolic_mmhg' => 120, 'diastolic_mmhg' => 80, 'recorded_at' => now()->subHour()->toIso8601String()]);
        $first = $this->push($token, [$mutation])->assertOk()->json('data.0');
        $this->assertSame('applied', $first['status']);
        $this->assertSame(1, DB::table('vital_signs')->count());
        $this->assertSame($this->membershipId($this->org, $this->nurse) !== null, true);
        $this->assertSame($this->nurse->id, (int) DB::table('vital_signs')->value('recorded_by'));

        $again = $this->push($token, [$mutation])->assertOk()->json('data.0');
        $this->assertSame('duplicate', $again['status']);
        $this->assertSame($first['vital_sign_id'], $again['original']['vital_sign_id']);
        $this->assertSame(1, DB::table('vital_signs')->count(), 'A retried batch never duplicates.');

        // A half-new batch: the old one is answered, the new one applied.
        $new = $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 95]);
        $res = $this->push($token, [$mutation, $new])->json('data');
        $this->assertSame(['duplicate', 'applied'], array_column($res, 'status'));
        $this->assertSame(2, DB::table('vital_signs')->count());
    }

    public function test_invalid_or_unpermitted_mutations_are_rejected_without_blocking_the_batch(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $res = $this->push($token, [
            $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 999]),
            $this->m('vital.record', ['encounter_id' => $enc]),
            $this->m('vital.record', ['encounter_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'pulse_bpm' => 70]),
            $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 70, 'recorded_at' => now()->subDays(30)->toIso8601String()]),
            $this->m('teleport.patient', []),
            $this->m('patient.register', ['first_name' => 'No', 'last_name' => 'Permission', 'date_of_birth' => '1990-01-01', 'sex' => 'male', 'registered_facility_id' => $this->f1->id]),
            $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 71]),
        ])->assertOk()->json('data');
        $this->assertSame(['rejected', 'rejected', 'rejected', 'rejected', 'rejected', 'rejected', 'applied'], array_column($res, 'status'));
        $this->assertSame('validation_failed', $res[0]['code']);
        $this->assertSame('not_found', $res[2]['code']);
        $this->assertSame('unknown_type', $res[4]['code']);
        $this->assertSame('forbidden', $res[5]['code'], 'A nurse cannot register patients online, so not offline either.');
        $this->assertSame(1, DB::table('vital_signs')->count());
        // The same rejected mutation, retried, is answered as before and not re-run.
        $this->assertSame('duplicate', $this->push($token, [['client_mutation_id' => $res[0]['client_mutation_id'], 'type' => 'vital.record', 'payload' => ['encounter_id' => $enc, 'pulse_bpm' => 70]]])->json('data.0.status'));
    }

    public function test_a_device_can_only_act_on_the_facilities_it_was_approved_for(): void
    {
        $token = $this->enrol($this->nurse);
        $other = $this->makePatient($this->org, $this->f2);
        $f2Doctor = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $enc2 = $this->as($f2Doctor)->postJson('/api/v1/encounters', ['patient_id' => $other->id, 'facility_id' => $this->f2->id])->assertCreated()->json('data.id');
        $res = $this->push($token, [$this->m('vital.record', ['encounter_id' => $enc2, 'pulse_bpm' => 70])])->json('data.0');
        $this->assertSame('rejected', $res['status']);
        $this->assertSame(0, DB::table('vital_signs')->count());

        $recToken = $this->enrol($this->reception);
        $res = $this->push($recToken, [$this->m('patient.register', ['first_name' => 'Elsewhere', 'last_name' => 'Person', 'date_of_birth' => '1990-01-01', 'sex' => 'male', 'registered_facility_id' => $this->f2->id])])->json('data.0');
        $this->assertSame(['rejected', 'outside_device_scope'], [$res['status'], $res['code']]);
    }

    public function test_a_closed_encounter_is_a_conflict_for_a_person_to_review_never_a_silent_drop(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertSuccessful();
        $res = $this->push($token, [$this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 77, 'notes' => 'taken at the bedside'])])->json('data.0');
        $this->assertSame(['conflict', 'encounter_closed'], [$res['status'], $res['reason']]);
        $this->assertSame(0, DB::table('vital_signs')->count());
        $this->assertStringNotContainsString('bedside', (string) DB::table('sync_conflicts')->value('client_payload'), 'The device payload is kept encrypted.');

        $list = $this->as($this->nurse)->getJson('/api/v1/sync/conflicts')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame(77, $list[0]['client_payload']['pulse_bpm']);
        $this->assertSame('completed', $list[0]['server_state']['encounter_status']);
        $this->assertSame(1, count($this->device($token)->getJson('/api/v1/sync/my-conflicts')->json('data')));
        $this->assertSame([], $this->as($this->reception)->getJson('/api/v1/sync/conflicts')->assertOk()->json('data'), 'Receptionists do not see clinical (vital sign) payloads.');
        $this->as($this->admin)->getJson('/api/v1/sync/conflicts')->assertForbidden();            // administrators do not read clinical payloads

        $this->as($this->nurse)->postJson("/api/v1/sync/conflicts/{$list[0]['id']}/resolve", ['note' => 'Re-entered on the new encounter'])->assertStatus(403);   // not their own device's conflict
        $this->as($this->reception)->postJson("/api/v1/sync/conflicts/{$list[0]['id']}/resolve", ['note' => 'Re-entered on the new encounter'])->assertNotFound();   // clinical payload: not for receptionists
        $this->as($this->doctor)->postJson("/api/v1/sync/conflicts/{$list[0]['id']}/resolve", ['note' => 'x'])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/sync/conflicts/{$list[0]['id']}/resolve", ['note' => 'Re-entered on the new encounter'])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->as($this->doctor)->postJson("/api/v1/sync/conflicts/{$list[0]['id']}/resolve", ['note' => 'Re-entered on the new encounter'])->assertStatus(409);
        $this->assertSame([], $this->as($this->doctor)->getJson('/api/v1/sync/conflicts')->json('data'));
        $this->assertNotNull(AuditLog::query()->where('action', 'sync.conflict.resolved')->first());
    }

    public function test_offline_registration_never_force_creates_a_duplicate(): void
    {
        $token = $this->enrol($this->reception);
        $body = ['first_name' => 'Zainabu', 'last_name' => 'Quxlington', 'date_of_birth' => $this->patient->date_of_birth->format('Y-m-d'), 'sex' => $this->patient->sex, 'registered_facility_id' => $this->f1->id];
        $res = $this->push($token, [$this->m('patient.register', $body)])->json('data.0');
        $this->assertSame(['conflict', 'possible_duplicate'], [$res['status'], $res['reason']]);
        $this->assertSame(1, DB::table('patients')->count());
        $state = $this->as($this->reception)->getJson('/api/v1/sync/conflicts')->json('data.0.server_state');
        $this->assertSame($this->patient->id, $state['candidates'][0]['patient_id']);

        $fresh = $this->push($token, [$this->m('patient.register', ['first_name' => 'Tobechukwu', 'last_name' => 'Brandnew', 'date_of_birth' => '1971-06-30', 'sex' => 'male', 'registered_facility_id' => $this->f1->id, 'phone' => '08031112222'])])->json('data.0');
        $this->assertSame('applied', $fresh['status']);
        $this->assertMatchesRegularExpression('/^MRN-\d{7}$/', $fresh['mrn'], 'The server assigns the MRN.');
        $this->assertSame(2, DB::table('patients')->count());
    }

    public function test_check_in_through_sync_applies_once_and_a_second_attempt_is_a_conflict(): void
    {
        $token = $this->enrol($this->reception);
        $slot = $this->makeSlot($this->org, $this->f1, $this->membershipId($this->org, $this->doctor), CarbonImmutable::parse('2027-03-02 10:00:00', 'UTC'));
        $appt = $this->as($this->reception)->postJson('/api/v1/appointments', ['patient_id' => $this->patient->id, 'slot_id' => $slot->id, 'reason' => 'Review'])->assertCreated()->json('data.id');
        $queue = $this->as($this->reception)->postJson('/api/v1/queues', ['facility_id' => $this->f1->id, 'name' => 'OPD'])->json('data.id');

        $res = $this->push($token, [$this->m('appointment.check_in', ['appointment_id' => $appt, 'queue_id' => $queue])])->json('data.0');
        $this->assertSame('applied', $res['status']);
        $this->assertSame(1, $res['ticket_number']);
        $second = $this->push($token, [$this->m('appointment.check_in', ['appointment_id' => $appt, 'queue_id' => $queue])])->json('data.0');
        $this->assertSame(['conflict', 'invalid_state'], [$second['status'], $second['reason']]);
        $this->assertSame(1, DB::table('queue_entries')->count());
        $this->assertContains('queue_entry', array_column($this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->json('data'), 'type'));
    }

    public function test_the_clock_a_batch_limit_and_a_silent_device_are_all_handled(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $this->push($token, [$this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 70])], now()->subHour()->toIso8601String())->assertStatus(409)->assertJsonPath('error.code', 'clock_skew');
        $this->push($token, [$this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 70])], now()->addMinutes(3)->toIso8601String())->assertOk();
        $this->assertSame(180, (int) DB::table('sync_devices')->value('clock_offset_seconds'));
        $this->assertSame(1, DB::table('vital_signs')->count());

        $many = array_map(fn () => $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 70]), range(1, 51));
        $this->push($token, $many)->assertStatus(422);
        $this->push($token, [['client_mutation_id' => 'not-a-uuid', 'type' => 'vital.record', 'payload' => []]])->assertStatus(422);
        $this->push($token, [])->assertStatus(422);

        // 4 days of silence: past the 72 hour allowance.
        $this->travel(4)->days();
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertStatus(409)->assertJsonPath('error.code', 'full_resync_required');
        $this->travelTo(CarbonImmutable::parse('2027-03-06 08:00:00', 'UTC'));
        $stale = $this->push($token, [$this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 71])])->json('data.0');
        $this->assertSame(['conflict', 'device_offline_too_long'], [$stale['status'], $stale['reason']]);
        $this->assertSame(1, DB::table('vital_signs')->count(), 'A device offline too long is reviewed, not applied blindly.');
    }

    public function test_old_feed_rows_are_pruned_and_a_cursor_behind_them_must_resync(): void
    {
        $token = $this->enrol($this->nurse);
        $this->as($this->reception)->postJson('/api/v1/patients', ['first_name' => 'Old', 'last_name' => 'Change', 'date_of_birth' => '1990-01-01', 'sex' => 'male', 'registered_facility_id' => $this->f1->id])->assertCreated();
        $old = (int) DB::table('sync_changes')->max('id');
        DB::table('sync_changes')->update(['created_at' => now()->subDays(10)]);
        $this->as($this->reception)->postJson('/api/v1/patients', ['first_name' => 'New', 'last_name' => 'Change', 'date_of_birth' => '1991-01-01', 'sex' => 'male', 'registered_facility_id' => $this->f1->id])->assertCreated();

        Artisan::call('sync:prune');
        $this->assertSame($old, (int) DB::table('sync_state')->value('pruned_up_to'));
        $this->assertSame(0, DB::table('sync_changes')->where('id', '<=', $old)->count());
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=1')->assertStatus(409)->assertJsonPath('error.code', 'full_resync_required');
        $this->device($token)->getJson('/api/v1/sync/changes?cursor='.$old)->assertOk();
    }

    public function test_the_sync_module_is_required(): void
    {
        $starter = $this->makeOrg('Starter Sync', 'starter');
        $f = $this->makeFacility($starter, 'S1');
        $n = $this->member($starter, 'Nurse', [$f->id]);
        $this->assertNotSame(201, $this->as($n, $starter)->postJson('/api/v1/sync/devices', ['name' => 'T', 'platform' => 'ios', 'facility_ids' => [$f->id]])->status());
        $this->makePatient($starter, $f);
        $this->assertSame(0, DB::table('sync_changes')->where('organization_id', $starter->id)->count(), 'No feed is written for organizations without the module.');
    }

    private function keys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    // ------------------------------------------------------------ independent-review regressions

    public function test_a_transient_failure_is_retried_not_recorded_as_a_permanent_result(): void
    {
        $token = $this->enrol($this->reception);
        $body = ['first_name' => 'Tobechukwu', 'last_name' => 'Retrycase', 'date_of_birth' => '1971-06-30', 'sex' => 'male', 'registered_facility_id' => $this->f1->id];
        $mutation = $this->m('patient.register', $body);

        $this->app->bind(\App\Modules\Patients\Services\PatientService::class, fn () => new class extends \App\Modules\Patients\Services\PatientService
        {
            public function __construct() {}

            public function register(array $data, \App\Models\User $actor, bool $confirmNotDuplicate = false): \App\Modules\Patients\Models\Patient
            {
                throw new \Illuminate\Database\QueryException('mysql', 'select 1', [], new \PDOException('Deadlock found when trying to get lock', 40001));
            }
        });
        $res = $this->push($token, [$mutation])->assertOk()->json('data.0');
        $this->assertSame(['retry', 'server_error'], [$res['status'], $res['code']]);
        $this->assertSame(0, DB::table('sync_mutations')->count(), 'Nothing is recorded, so the same id can run again.');

        $this->app->forgetInstance(\App\Modules\Patients\Services\PatientService::class);
        $this->app->offsetUnset(\App\Modules\Patients\Services\PatientService::class);
        $this->app->bind(\App\Modules\Patients\Services\PatientService::class);
        $again = $this->push($token, [$mutation])->assertOk()->json('data.0');
        $this->assertSame('applied', $again['status']);
        $this->assertSame(1, DB::table('patients')->where('last_name', 'Retrycase')->count());
    }

    public function test_a_conflict_is_recorded_once_with_its_mutation_and_a_retry_adds_nothing(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertSuccessful();
        $mutation = $this->m('vital.record', ['encounter_id' => $enc, 'pulse_bpm' => 77]);
        $first = $this->push($token, [$mutation])->json('data.0');
        $second = $this->push($token, [$mutation])->json('data.0');
        $this->assertSame('conflict', $first['status']);
        $this->assertSame('duplicate', $second['status']);
        $this->assertSame(1, DB::table('sync_conflicts')->count());
        $this->assertSame(1, DB::table('sync_mutations')->count());
        $this->assertSame((int) DB::table('sync_mutations')->value('id'), (int) DB::table('sync_conflicts')->value('mutation_id'));
    }

    public function test_a_rejected_mutation_keeps_its_payload_encrypted_and_offline_readings_must_say_when(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $res = $this->push($token, [['client_mutation_id' => (string) Str::uuid(), 'type' => 'vital.record', 'payload' => ['encounter_id' => $enc, 'pulse_bpm' => 70]]])->json('data.0');
        $this->assertSame(['rejected', 'validation_failed'], [$res['status'], $res['code']]);
        $stored = DB::table('sync_mutations')->first();
        $this->assertNotNull($stored->payload);
        $this->assertStringNotContainsString('pulse_bpm', $stored->payload);
        $this->assertSame(70, json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored->payload), true)['pulse_bpm'], 'What the nurse measured is not lost.');
    }

    public function test_patient_and_allergy_changes_reach_every_facility_that_holds_the_patient(): void
    {
        $f2Nurse = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $f2Reception = $this->member($this->org, 'Receptionist', [$this->f2->id]);
        $token1 = $this->enrol($this->nurse);
        $token2 = $this->enrol($f2Nurse, [$this->f2->id]);
        // The F1 patient visits F2 today.
        $queue = $this->as($f2Reception)->postJson('/api/v1/queues', ['facility_id' => $this->f2->id, 'name' => 'OPD'])->assertCreated()->json('data.id');
        $this->as($f2Reception)->postJson("/api/v1/queues/{$queue}/walk-in", ['patient_id' => $this->patient->id, 'reason' => 'Visit'])->assertSuccessful();
        $c1 = $this->device($token1)->getJson('/api/v1/sync/changes?cursor=0')->json('next_cursor');
        $c2 = $this->device($token2)->getJson('/api/v1/sync/changes?cursor=0')->json('next_cursor');

        $this->as($f2Nurse)->postJson("/api/v1/patients/{$this->patient->id}/allergies", ['allergen' => 'sulfa', 'severity' => 'severe'])->assertCreated();
        foreach ([[$token1, $c1], [$token2, $c2]] as [$tok, $cursor]) {
            $after = collect($this->device($tok)->getJson("/api/v1/sync/changes?cursor={$cursor}")->json('data'))->where('type', 'patient')->pluck('data.allergies')->flatten(1)->pluck('allergen')->all();
            $this->assertContains('sulfa', $after, 'A safety-critical allergy must reach every device that holds the patient.');
        }
    }

    public function test_a_quiet_facility_device_does_not_fall_behind_the_prune_point(): void
    {
        $f2Nurse = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $token2 = $this->enrol($f2Nurse, [$this->f2->id]);
        $this->as($this->reception)->postJson('/api/v1/patients', ['first_name' => 'Busy', 'last_name' => 'Facility', 'date_of_birth' => '1990-01-01', 'sex' => 'male', 'registered_facility_id' => $this->f1->id])->assertCreated();
        $feed = $this->device($token2)->getJson('/api/v1/sync/changes?cursor=0')->assertOk()->json();
        $this->assertSame([], $feed['data']);
        $this->assertSame((int) DB::table('sync_changes')->max('id'), $feed['next_cursor'], 'The cursor moves past rows of other facilities.');
        $this->assertSame((int) DB::table('sync_changes')->max('id'), $this->device($token2)->getJson('/api/v1/sync/snapshot')->json('cursor'));
    }

    public function test_the_feed_gives_a_device_only_what_its_user_may_read_online(): void
    {
        $token = $this->enrol($this->reception);
        $enc = $this->encounter();
        $this->as($this->nurse)->postJson("/api/v1/patients/{$this->patient->id}/allergies", ['allergen' => 'latex', 'severity' => 'moderate'])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80])->assertCreated();
        $types = array_column($this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->json('data'), 'type');
        $this->assertContains('patient', $types);
        $this->assertNotContains('vital_sign', $types, 'A receptionist cannot read vitals online, so neither on a device.');
        $this->assertNotContains('encounter', $types);
        $cards = collect($this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->json('data'))->where('type', 'patient');
        $this->assertSame([], $cards->pluck('data.allergies')->flatten(1)->all());
        $snap = $this->device($token)->getJson('/api/v1/sync/snapshot')->json('data');
        $this->assertNotContains('vital_sign', array_column($snap, 'type'));

        $cashier = $this->member($this->org, 'Cashier', [$this->f1->id]);
        $this->as($cashier)->postJson('/api/v1/sync/devices', ['name' => 'X', 'platform' => 'ios', 'facility_ids' => [$this->f1->id]])->assertStatus(403);
    }

    public function test_queues_of_the_devices_facilities_reach_it_in_the_snapshot_and_the_feed_but_other_facilities_do_not(): void
    {
        $token = $this->enrol($this->nurse);
        $f2Reception = $this->member($this->org, 'Receptionist', [$this->f2->id]);
        $this->as($this->reception)->postJson("/api/v1/queues", ["facility_id" => $this->f1->id, "name" => "OPD"])->assertCreated();
        $this->as($f2Reception)->postJson("/api/v1/queues", ["facility_id" => $this->f2->id, "name" => "Elsewhere"])->assertCreated();

        $snap = collect($this->device($token)->getJson("/api/v1/sync/snapshot")->json("data"))->where("type", "queue");
        $this->assertSame(["OPD"], $snap->pluck("data.name")->all(), "Only the queues of the device facilities are sent.");
        $this->assertSame(["id", "facility_id", "name", "status"], array_keys($snap->first()["data"]), "A queue carries only what a check-in needs.");

        $cursor = $this->device($token)->getJson("/api/v1/sync/snapshot")->json("cursor");
        $this->as($this->reception)->postJson("/api/v1/queues", ["facility_id" => $this->f1->id, "name" => "Antenatal"])->assertCreated();
        $this->travel(10)->seconds();
        $feed = collect($this->device($token)->getJson("/api/v1/sync/changes?cursor={$cursor}")->json("data"))->where("type", "queue");
        $this->assertSame(["Antenatal"], $feed->pluck("data.name")->all());
        $this->assertSame(['open'], $feed->pluck('data.status')->all(), 'A queue created a moment ago must arrive as open: a device drops queues that are not open.');

        $page2 = collect($this->device($token)->getJson("/api/v1/sync/snapshot?after=".str_repeat("0", 26))->json("data"))->where("type", "queue");
        $this->assertCount(0, $page2, "Queues travel once, with the first page, not on every page.");
    }

    public function test_the_snapshot_carries_what_a_device_needs_to_act_and_a_stale_device_recovers_only_by_finishing_it(): void
    {
        $token = $this->enrol($this->nurse);
        $enc = $this->encounter();
        $slot = $this->makeSlot($this->org, $this->f1, $this->membershipId($this->org, $this->doctor), CarbonImmutable::parse('2027-03-02 10:00:00', 'UTC'));
        $appt = $this->as($this->reception)->postJson('/api/v1/appointments', ['patient_id' => $this->patient->id, 'slot_id' => $slot->id, 'reason' => 'Review'])->json('data.id');
        $types = array_column($this->device($token)->getJson('/api/v1/sync/snapshot')->json('data'), 'type');
        foreach (['patient', 'encounter', 'appointment'] as $needed) {
            $this->assertContains($needed, $types, "The snapshot must include {$needed} so the device can discover the ids it needs.");
        }
        $this->assertNotNull($appt);

        $this->travel(4)->days();
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertStatus(409);
        $paged = $this->device($token)->getJson('/api/v1/sync/snapshot?limit=1')->json();       // one page of a longer load does not clear staleness...
        if ($paged['has_more']) {
            $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertStatus(409);
        }
        $this->device($token)->getJson('/api/v1/sync/snapshot?limit=50')->assertOk();            // ...finishing it does
        $this->device($token)->getJson('/api/v1/sync/changes?cursor=0')->assertOk();
    }

    public function test_an_owner_can_revoke_a_lost_device_after_losing_a_facility_and_managers_need_one_facility(): void
    {
        $roamer = $this->member($this->org, 'Nurse', [$this->f1->id, $this->f2->id]);
        $id = $this->as($roamer)->postJson('/api/v1/sync/devices', ['name' => 'Roaming tablet', 'platform' => 'android', 'facility_ids' => [$this->f1->id, $this->f2->id]])->assertCreated()->json('data.id');
        DB::table('user_facilities')->where('facility_id', $this->f2->id)->where('membership_id', $this->membershipId($this->org, $roamer))->delete();
        $this->as($roamer)->postJson("/api/v1/sync/devices/{$id}/revoke", ['reason' => 'Lost on the ward round'])->assertOk()->assertJsonPath('data.status', 'revoked');

        $id2 = $this->as($roamer)->postJson('/api/v1/sync/devices', ['name' => 'Second tablet', 'platform' => 'android', 'facility_ids' => [$this->f1->id]])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/sync/devices/{$id2}/revoke", ['reason' => 'Staff member left'])->assertOk();
    }
}
