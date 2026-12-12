<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Clinical/financial accountability starts here: the audit trail must be complete and tamper-evident. */
class AuditTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    public function test_changes_are_audited_with_old_and_new_values(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');
        $id = $this->actingAsMember($admin, $org)->postJson('/api/v1/facilities', ['name' => 'Old Name', 'code' => 'F1'])->json('data.id');
        $this->actingAsMember($admin, $org)->patchJson("/api/v1/facilities/{$id}", ['name' => 'New Name'])->assertOk();

        $updates = AuditLog::query()->where('chain_key', $org->id)->where('entity_id', $id)->where('action', 'like', '%.updated')->get();
        $this->assertCount(1, $updates);
        $changes = $updates->first()->decodedChanges();
        $this->assertSame('Old Name', $changes['old']['name']);
        $this->assertSame('New Name', $changes['new']['name']);
        $this->assertSame($admin->id, $updates->first()->actor_user_id);
        $this->assertNotNull($updates->first()->request_id);
    }

    public function test_the_chain_verifies_and_is_per_organization(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $this->makeFacility($a, 'A1');
        $this->makeFacility($a, 'A2');
        $this->makeFacility($b, 'B1');

        $logger = app(AuditLogger::class);
        $this->assertTrue($logger->verify($a->id)['valid']);
        $this->assertTrue($logger->verify($b->id)['valid']);
        $this->assertGreaterThan(
            AuditLog::query()->where('chain_key', $b->id)->max('chain_seq'),
            AuditLog::query()->where('chain_key', $a->id)->max('chain_seq'),
        );
        $this->artisan('audit:verify')->assertExitCode(0);
    }

    public function test_editing_a_log_row_directly_is_detected(): void
    {
        $org = $this->makeOrg();
        $this->makeFacility($org, 'F1');
        $this->makeFacility($org, 'F2');
        $victim = AuditLog::query()->where('chain_key', $org->id)->orderBy('chain_seq')->skip(1)->first();

        // MySQL has append-only triggers, so tampering is rejected outright. SQLite has none, so we also prove
        // the hash chain DETECTS a rewrite that slips past the database.
        if ($this->databaseRefuses(fn () => DB::table('audit_logs')->where('id', $victim->id)->update(['action' => 'something.else']))) {
            $this->assertTrue(app(AuditLogger::class)->verify($org->id)['valid']);

            return;
        }

        $result = app(AuditLogger::class)->verify($org->id);
        $this->assertFalse($result['valid']);
        $this->assertSame($victim->chain_seq, $result['broken_at']);
        $this->artisan('audit:verify')->assertExitCode(1);
    }

    public function test_deleting_a_log_row_is_detected(): void
    {
        $org = $this->makeOrg();
        $this->makeFacility($org, 'F1');
        $this->makeFacility($org, 'F2');
        $victim = AuditLog::query()->where('chain_key', $org->id)->orderBy('chain_seq')->skip(1)->first();

        if ($this->databaseRefuses(fn () => DB::table('audit_logs')->where('id', $victim->id)->delete())) {
            $this->assertTrue(app(AuditLogger::class)->verify($org->id)['valid']);

            return;
        }

        $this->assertFalse(app(AuditLogger::class)->verify($org->id)['valid']);
    }

    /** True when the database itself blocks the statement (append-only trigger). */
    private function databaseRefuses(callable $statement): bool
    {
        try {
            $statement();

            return false;
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());

            return true;
        }
    }

    public function test_audit_models_refuse_updates_and_deletes(): void
    {
        $org = $this->makeOrg();
        $log = AuditLog::query()->where('chain_key', $org->id)->firstOrFail();

        try {
            $log->update(['action' => 'x']);
            $this->fail('update should be refused');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(LogicException::class);
        $log->delete();
    }

    public function test_sensitive_values_are_redacted(): void
    {
        $log = app(AuditLogger::class)->record('test.event', [
            'organization_id' => null, 'changes' => ['new' => ['password' => 'hunter2', 'name' => 'ok']],
        ]);

        $this->assertSame('[redacted]', $log->decodedChanges()['new']['password']);
        $this->assertStringNotContainsString('hunter2', (string) $log->getRawOriginal('changes'));
    }

    public function test_only_authorised_roles_can_read_the_audit_log(): void
    {
        $org = $this->makeOrg();
        $reception = $this->member($org, 'Receptionist');
        $owner = $this->member($org, 'Organization Owner');

        $this->actingAsMember($reception, $org)->getJson('/api/v1/audit-logs')->assertForbidden();
        $this->actingAsMember($owner, $org)->getJson('/api/v1/audit-logs')->assertOk();
    }

    public function test_login_events_enter_the_platform_chain(): void
    {
        $user = $this->makeUser();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'device_name' => 't'])->assertOk();

        $this->assertTrue(AuditLog::query()->where('chain_key', 'platform')->where('action', 'auth.login')->exists());
        $this->assertTrue(app(AuditLogger::class)->verify('platform')['valid']);
    }
}
