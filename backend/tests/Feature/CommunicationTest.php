<?php

namespace Tests\Feature;

use App\Modules\Communication\Models\OutboundMessage;
use App\Modules\Communication\Services\MessageDispatcher;
use App\Modules\Communication\Services\MessagingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** In-app notifications, the email/SMS outbox and its dispatcher, and staff-to-staff messages. */
class CommunicationTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $admin;

    private $doctor;

    private $doctorF2;

    private $nurse;

    private $scientist;

    private $scientist2;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.lab.qc_required' => false]);
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Comms Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctorF2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->scientist = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->scientist2 = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(["type" => "data_sharing", "granted" => true, "granted_at" => now()]));   // referrals need the patient's consent to share
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function contacts(array $self = ['phone' => '08031234567', 'email' => 'ada@example.com'], ?array $kin = null): void
    {
        $this->inTenant($this->org, function () use ($self, $kin) {
            $this->patient->contacts()->create(['kind' => 'self', 'is_primary' => true] + $self);
            if ($kin) {
                $this->patient->contacts()->create(['kind' => 'next_of_kin', 'name' => 'Chidi'] + $kin);
            }
        });
    }

    private function queue(string $purpose = 'transactional', string $contactKind = 'self', ?string $dedupe = null): array
    {
        return $this->inTenant($this->org, fn () => app(MessagingService::class)->toPatient($this->patient, 'test_kind', 'Your appointment', 'Your appointment has moved to 10:00.', $purpose, $contactKind, null, null, null, $dedupe));
    }

    // ------------------------------------------------------------ notifications

    public function test_a_referral_notifies_the_receiving_facility_and_the_answer_notifies_the_sender(): void
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $ref = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/referrals", ['to_facility_id' => $this->f2->id, 'specialty' => 'cardiology', 'urgency' => 'urgent', 'reason' => 'Chest pain on exertion'])->assertCreated()->json('data.id');

        $this->assertSame(1, $this->as($this->doctorF2)->getJson('/api/v1/notifications/unread-count')->json('data.unread'));
        $n = $this->as($this->doctorF2)->getJson('/api/v1/notifications?unread=1')->assertOk()->json('data');
        $this->assertSame('referral_received', $n[0]['kind']);
        $this->assertSame($ref, $n[0]['entity_id']);
        $this->assertStringNotContainsString('Chest pain', json_encode($n), 'Notifications carry no clinical detail.');
        $this->assertSame(0, $this->as($this->doctor)->getJson('/api/v1/notifications/unread-count')->json('data.unread'), 'The sender is not told about their own referral.');

        $this->as($this->doctorF2)->postJson("/api/v1/referrals/{$ref}", [])->assertStatus(405);
        $this->as($this->doctorF2)->patchJson("/api/v1/referrals/{$ref}", ['status' => 'accepted'])->assertOk();
        $back = $this->as($this->doctor)->getJson('/api/v1/notifications?unread=1')->json('data');
        $this->assertSame('referral_accepted', $back[0]['kind']);

        // mark read, one by one and all at once; nobody can touch someone else's
        $this->as($this->doctor)->postJson("/api/v1/notifications/{$back[0]['id']}/read")->assertOk();
        $this->assertSame(0, $this->as($this->doctor)->getJson('/api/v1/notifications/unread-count')->json('data.unread'));
        $this->as($this->doctor)->postJson("/api/v1/notifications/{$n[0]['id']}/read")->assertNotFound();
        $this->assertSame(1, $this->as($this->doctorF2)->postJson('/api/v1/notifications/read-all')->json('data.marked'));
        $this->assertCount(0, $this->as($this->doctorF2)->getJson('/api/v1/notifications?unread=1')->json('data'));
        $this->assertCount(1, $this->as($this->doctorF2)->getJson('/api/v1/notifications')->json('data'));
    }

    public function test_a_critical_lab_result_notifies_the_clinician_who_ordered_it(): void
    {
        $test = $this->as($this->scientist)->postJson('/api/v1/lab-tests', ['code' => 'K', 'name' => 'Potassium', 'specimen_type' => 'serum'])->json('data.id');
        $param = $this->as($this->scientist)->postJson("/api/v1/lab-tests/{$test}/parameters", ['code' => 'K', 'name' => 'Potassium', 'unit' => 'mmol/L'])->json('data.id');
        $this->as($this->scientist)->postJson("/api/v1/lab-parameters/{$param}/ranges", ['low' => 3.5, 'high' => 5.1, 'critical_low' => 2.5, 'critical_high' => 6.5])->assertCreated();
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $req = $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->patient->id, 'encounter_id' => $enc, 'test_ids' => [$test]])->assertCreated();
        foreach ($this->as($this->nurse)->postJson('/api/v1/lab-requests/'.$req->json('data.id').'/samples')->json('data') as $s) {
            $this->as($this->scientist)->postJson("/api/v1/lab-samples/{$s['id']}/receive")->assertOk();
        }
        $this->as($this->scientist)->postJson('/api/v1/lab-request-items/'.$req->json('data.items.0.id').'/results', ['results' => [['parameter_id' => $param, 'value' => '2.1']]])->assertCreated();

        $n = $this->as($this->doctor)->getJson('/api/v1/notifications?unread=1')->json('data');
        $this->assertCount(1, $n);
        $this->assertSame('critical_result', $n[0]['kind']);
        $this->assertStringNotContainsString('2.1', json_encode($n), 'The value is not in the notification.');
    }

    // ------------------------------------------------------------ outbox

    public function test_messages_to_a_patient_go_to_their_own_contact_and_gaps_are_recorded(): void
    {
        $none = $this->queue();
        $this->assertSame(['skipped', 'skipped'], array_map(fn ($m) => $m->status, $none));
        $this->assertSame('no sms contact on record', $none[0]->skip_reason);

        $this->contacts(['phone' => '08031234567', 'email' => 'ada@example.com'], ['phone' => '08099999999']);
        $sent = $this->queue();
        $this->assertEqualsCanonicalizing(['sms', 'email'], array_map(fn ($m) => $m->channel, $sent));
        $this->assertSame(['queued', 'queued'], array_map(fn ($m) => $m->status, $sent));
        $this->assertSame('08031234567', collect($sent)->firstWhere('channel', 'sms')->recipient);
        $this->assertStringNotContainsString('08031234567', (string) DB::table('outbound_messages')->orderByDesc('created_at')->value('recipient'), 'Encrypted at rest.');

        // next of kin only when asked for, and then only their own contact
        $kin = $this->queue('transactional', 'next_of_kin');
        $this->assertSame('08099999999', collect($kin)->firstWhere('channel', 'sms')->recipient);
        $this->assertSame('skipped', collect($kin)->firstWhere('channel', 'email')->status);
    }

    public function test_marketing_needs_a_granted_unrevoked_consent(): void
    {
        $this->contacts();
        $this->assertSame(['skipped', 'skipped'], array_map(fn ($m) => $m->status, $this->queue('marketing')));
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(['type' => 'marketing', 'granted' => true, 'granted_at' => now()]));
        $this->assertSame(['queued', 'queued'], array_map(fn ($m) => $m->status, $this->queue('marketing')));
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(['type' => 'marketing', 'granted' => false, 'revoked_at' => now()]));
        $this->assertSame('no marketing consent', $this->queue('marketing')[0]->skip_reason);
        $this->assertSame('queued', $this->queue('transactional')[0]->status, 'Service messages do not need marketing consent.');
    }

    public function test_the_same_message_is_not_queued_twice(): void
    {
        $this->contacts();
        $this->assertCount(2, $this->queue('transactional', 'self', 'appt-123'));
        $this->assertCount(0, $this->queue('transactional', 'self', 'appt-123'), 'A retried request must not text a patient twice.');
        $this->assertSame(2, DB::table('outbound_messages')->count());
    }

    public function test_the_dispatcher_logs_sends_retries_and_gives_up(): void
    {
        $this->contacts();
        $this->queue();

        // log driver: recorded as logged, never as sent
        config(['salora.messaging.email_driver' => 'log', 'salora.messaging.sms_driver' => 'log']);
        $r = app(MessageDispatcher::class)->dispatch();
        $this->assertSame(2, $r['logged']);
        $this->assertSame(0, $r['sent']);
        $this->assertSame(['logged', 'logged'], DB::table('outbound_messages')->orderBy('channel')->pluck('status')->all());

        // http sms driver against a fake gateway
        $this->queue('transactional', 'self', 'second');
        DB::table('outbound_messages')->where('channel', 'email')->where('status', 'queued')->update(['status' => 'cancelled']);
        config(['salora.messaging.sms_driver' => 'http', 'salora.messaging.sms_gateway_url' => 'https://sms.example.test/send', 'salora.messaging.sms_gateway_token' => 'tok']);
        Http::fake(['sms.example.test/*' => Http::response(['id' => 'ref-42'], 200)]);
        $this->assertSame(1, app(MessageDispatcher::class)->dispatch()['sent']);
        $sms = OutboundMessage::withoutGlobalScopes()->where('channel', 'sms')->where('provider', 'http')->first();
        $this->assertSame('sent', $sms->status);
        $this->assertSame('ref-42', $sms->provider_ref);
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer tok') && $req['to'] === '08031234567' && str_contains($req['message'], 'moved to 10:00'));

        // a failing gateway is retried with a growing delay, then marked failed
        $this->queue('transactional', 'self', 'third');
        DB::table('outbound_messages')->where('status', 'queued')->where('channel', 'email')->update(['status' => 'cancelled']);
        Http::fake(['down.example.test/*' => Http::response('no', 500)]);
        config(['salora.messaging.max_attempts' => 2, 'salora.messaging.sms_gateway_url' => 'https://down.example.test/send']);
        $this->assertSame(1, app(MessageDispatcher::class)->dispatch()['retry']);
        $row = OutboundMessage::withoutGlobalScopes()->where('dedupe_key', 'third:sms')->first();
        $this->assertSame('queued', $row->status);
        $this->assertTrue($row->send_after->isFuture());
        $this->assertSame(0, app(MessageDispatcher::class)->dispatch()['retry'], 'Not due yet.');
        DB::table('outbound_messages')->where('id', $row->id)->update(['send_after' => now()->subMinute()]);
        $this->assertSame(1, app(MessageDispatcher::class)->dispatch()['failed']);
        $this->assertSame('failed', OutboundMessage::withoutGlobalScopes()->find($row->id)->status);
        $this->assertStringContainsString('500', (string) OutboundMessage::withoutGlobalScopes()->find($row->id)->last_error);
    }

    public function test_an_sms_gateway_that_is_not_configured_fails_visibly(): void
    {
        $this->contacts();
        $this->queue();
        config(['salora.messaging.email_driver' => 'log', 'salora.messaging.sms_driver' => 'http', 'salora.messaging.sms_gateway_url' => '', 'salora.messaging.max_attempts' => 1]);
        $this->assertSame(1, app(MessageDispatcher::class)->dispatch()['failed']);
        $this->assertStringContainsString('SMS_GATEWAY_URL', (string) OutboundMessage::withoutGlobalScopes()->where('channel', 'sms')->value('last_error'));
    }

    public function test_the_dispatch_command_runs(): void
    {
        $this->contacts();
        $this->queue();
        config(['salora.messaging.email_driver' => 'log', 'salora.messaging.sms_driver' => 'log']);
        $this->artisan('messages:dispatch')->expectsOutputToContain('logged 2')->assertSuccessful();
    }

    public function test_messaging_managers_see_the_outbox_without_the_text_and_can_retry_or_cancel(): void
    {
        $this->contacts();
        $this->queue();
        $this->as($this->doctor)->getJson('/api/v1/messages/outbox')->assertForbidden();
        $list = $this->as($this->admin)->getJson('/api/v1/messages/outbox')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $this->assertStringNotContainsString('08031234567', json_encode($list));
        $this->assertStringNotContainsString('moved to 10:00', json_encode($list));
        $this->assertCount(1, $this->as($this->admin)->getJson('/api/v1/messages/outbox?channel=sms')->json('data'));

        $id = $list[0]['id'];
        $this->as($this->admin)->postJson("/api/v1/messages/outbox/{$id}/retry")->assertStatus(409);
        $this->as($this->admin)->postJson("/api/v1/messages/outbox/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->admin)->postJson("/api/v1/messages/outbox/{$id}/cancel")->assertStatus(409);
        $this->as($this->admin)->postJson("/api/v1/messages/outbox/{$id}/retry")->assertOk()->assertJsonPath('data.status', 'queued');
    }

    // ------------------------------------------------------------ staff messages

    public function test_staff_exchange_messages_in_threads_that_only_they_can_read(): void
    {
        $sent = $this->as($this->doctor)->postJson('/api/v1/staff-messages', ['to_user_id' => $this->nurse->id, 'subject' => 'Ward 3 handover', 'body' => 'Please check the oxygen supply.'])->assertCreated()->json('data');
        $this->assertStringNotContainsString('oxygen', (string) DB::table('staff_messages')->value('body'), 'Encrypted at rest.');
        $this->assertSame(1, $this->as($this->nurse)->getJson('/api/v1/notifications/unread-count')->json('data.unread'));

        $inbox = $this->as($this->nurse)->getJson('/api/v1/staff-messages')->assertOk()->json('data');
        $this->assertCount(1, $inbox);
        $this->assertArrayNotHasKey('body', $inbox[0], 'The list has no body.');
        $this->assertNull($inbox[0]['read_at']);

        $this->as($this->nurse)->getJson("/api/v1/staff-messages/{$sent['id']}")->assertOk()->assertJsonPath('data.body', 'Please check the oxygen supply.');
        $this->assertNotNull(DB::table('staff_messages')->where('id', $sent['id'])->value('read_at'));
        $this->as($this->nurse)->postJson('/api/v1/staff-messages', ['to_user_id' => $this->doctor->id, 'subject' => 'Re: Ward 3 handover', 'body' => 'Done, cylinder replaced.', 'thread_id' => $sent['thread_id']])->assertCreated();
        $thread = $this->as($this->doctor)->getJson("/api/v1/staff-messages/{$sent['id']}")->json('data.thread');
        $this->assertCount(2, $thread);
        $this->assertCount(1, $this->as($this->doctor)->getJson('/api/v1/staff-messages/sent')->json('data'));

        $this->as($this->scientist)->getJson("/api/v1/staff-messages/{$sent['id']}")->assertNotFound();
        $this->as($this->scientist)->postJson('/api/v1/staff-messages', ['to_user_id' => $this->doctor->id, 'subject' => 'x', 'body' => 'x', 'thread_id' => $sent['thread_id']])->assertNotFound();
    }

    public function test_staff_messages_only_go_to_active_colleagues_in_the_same_organization(): void
    {
        $this->as($this->doctor)->postJson('/api/v1/staff-messages', ['to_user_id' => $this->doctor->id, 'subject' => 'Note to self', 'body' => 'x'])->assertStatus(422);
        $other = $this->makeOrg('Other Org', 'professional');
        $this->makeFacility($other, 'X1');
        $stranger = $this->member($other, 'Doctor', []);
        $this->as($this->doctor)->postJson('/api/v1/staff-messages', ['to_user_id' => $stranger->id, 'subject' => 'Hello', 'body' => 'x'])->assertStatus(422);
        $this->as($this->doctor)->postJson('/api/v1/staff-messages', ['to_user_id' => $this->nurse->id, 'subject' => '', 'body' => 'x'])->assertStatus(422);
        $this->assertSame(0, DB::table('staff_messages')->count());
    }
}
