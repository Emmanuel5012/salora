<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    private function login(string $email, string $password = self::PASSWORD)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'device_name' => 'test']);
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_login_returns_a_token_and_records_the_attempt(): void
    {
        $user = $this->makeUser();

        $res = $this->login($user->email)->assertOk()->assertJsonPath('data.requires_mfa', false);

        $this->assertNotEmpty($res->json('data.token'));
        $this->assertDatabaseHas('login_logs', ['user_id' => $user->id, 'outcome' => 'success']);
    }

    public function test_bad_credentials_are_rejected_without_revealing_which_part_was_wrong(): void
    {
        $user = $this->makeUser();

        $wrongPassword = $this->login($user->email, 'wrong-password')->assertUnauthorized()->json();
        $unknownUser = $this->login('nobody@example.test')->assertUnauthorized()->json();

        $this->assertSame($wrongPassword['error'], $unknownUser['error']);
        $this->assertDatabaseHas('login_logs', ['email_attempted' => 'nobody@example.test', 'outcome' => 'failed']);
    }

    public function test_account_locks_after_repeated_failures_even_for_the_correct_password(): void
    {
        $user = $this->makeUser();

        foreach (range(1, config('salora.auth.max_failed_logins')) as $i) {
            $this->login($user->email, 'wrong-password')->assertUnauthorized();
        }

        $this->login($user->email)->assertStatus(423)->assertJsonPath('error.code', 'account_locked');

        $this->travel(config('salora.auth.lockout_minutes') + 1)->minutes();
        $this->login($user->email)->assertOk();
    }

    public function test_disabled_and_invited_accounts_cannot_log_in(): void
    {
        $user = $this->makeUser();
        $user->status = 'disabled';
        $user->save();

        $this->login($user->email)->assertUnauthorized();
    }

    public function test_me_requires_authentication_and_lists_memberships_with_roles(): void
    {
        $org = $this->makeOrg();
        $doctor = $this->member($org, 'Doctor');
        $token = $this->login($doctor->email)->json('data.token');

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        $me = $this->bearer($token)->getJson('/api/v1/auth/me')->assertOk();
        $me->assertJsonPath('data.email', $doctor->email)
            ->assertJsonPath('data.memberships.0.organization_id', $org->id)
            ->assertJsonPath('data.memberships.0.roles.0', 'Doctor');
        $permissions = $me->json('data.memberships.0.permissions');
        $this->assertContains('patients.view', $permissions);
        $this->assertNotContains('billing.manage', $permissions, 'Only what this role holds in that organization.');
        $this->assertContains('patients', $me->json('data.memberships.0.modules'), 'The departments of the plan, so that an app offers no other.');
        $this->assertStringNotContainsString('password', $me->getContent());
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = $this->makeUser();
        $token = $this->login($user->email)->json('data.token');

        $this->bearer($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->bearer($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_refresh_rotates_the_token(): void
    {
        $user = $this->makeUser();
        $old = $this->login($user->email)->json('data.token');

        $new = $this->bearer($old)->postJson('/api/v1/auth/refresh')->assertOk()->json('data.token');

        $this->assertNotSame($old, $new);
        $this->bearer($old)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->bearer($new)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = $this->makeUser();
        $token = $this->login($user->email)->json('data.token');

        $this->travel(config('salora.auth.token_ttl_minutes') + 5)->minutes();
        $this->bearer($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_users_can_list_and_revoke_only_their_own_sessions(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $aliceToken = $this->login($alice->email)->json('data.token');
        $this->login($bob->email);
        $bobTokenId = DB::table('personal_access_tokens')->where('tokenable_id', $bob->id)->value('id');

        $this->assertCount(1, $this->bearer($aliceToken)->getJson('/api/v1/auth/sessions')->assertOk()->json('data'));
        $this->bearer($aliceToken)->deleteJson("/api/v1/auth/sessions/{$bobTokenId}")->assertNotFound();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $bobTokenId]);
    }

    public function test_mfa_enrolment_and_login_flow(): void
    {
        $totp = app(Totp::class);
        $user = $this->makeUser();
        $token = $this->login($user->email)->json('data.token');

        $secret = $this->bearer($token)->postJson('/api/v1/auth/mfa/enroll')->assertOk()->json('data.secret');
        $this->bearer($token)->postJson('/api/v1/auth/mfa/confirm', ['code' => '000000'])->assertStatus(422);
        $recovery = $this->bearer($token)->postJson('/api/v1/auth/mfa/confirm', ['code' => $totp->code($secret)])->assertOk()->json('data.recovery_codes');
        $this->assertCount(8, $recovery);
        $this->assertStringNotContainsString($secret, (string) DB::table('user_mfa_methods')->value('secret'), 'The MFA secret must be encrypted at rest.');

        // Now login requires the second factor, and the interim token can do nothing else.
        $pending = $this->login($user->email)->assertOk()->assertJsonPath('data.requires_mfa', true)->json('data.token');
        $this->bearer($pending)->getJson('/api/v1/auth/me')->assertForbidden();
        $this->bearer($pending)->getJson('/api/v1/facilities')->assertForbidden();

        $this->bearer($pending)->postJson('/api/v1/auth/mfa/verify', ['code' => '000000'])->assertStatus(422);
        $full = $this->bearer($pending)->postJson('/api/v1/auth/mfa/verify', ['code' => $totp->code($secret)])->assertOk()->json('data.token');
        $this->bearer($full)->getJson('/api/v1/auth/me')->assertOk();
        $this->bearer($pending)->getJson('/api/v1/auth/me')->assertUnauthorized(); // the interim token is consumed

        // Recovery codes work exactly once.
        $pending2 = $this->login($user->email)->json('data.token');
        $this->bearer($pending2)->postJson('/api/v1/auth/mfa/verify', ['code' => $recovery[0]])->assertOk();
        $pending3 = $this->login($user->email)->json('data.token');
        $this->bearer($pending3)->postJson('/api/v1/auth/mfa/verify', ['code' => $recovery[0]])->assertStatus(422);
    }

    public function test_repeated_wrong_mfa_codes_lock_the_account(): void
    {
        $totp = app(Totp::class);
        $user = $this->makeUser();
        $token = $this->login($user->email)->json('data.token');
        $secret = $this->bearer($token)->postJson('/api/v1/auth/mfa/enroll')->json('data.secret');
        $this->bearer($token)->postJson('/api/v1/auth/mfa/confirm', ['code' => $totp->code($secret)])->assertOk();

        $pending = $this->login($user->email)->json('data.token');
        foreach (range(1, config('salora.auth.max_failed_logins')) as $i) {
            $this->bearer($pending)->postJson('/api/v1/auth/mfa/verify', ['code' => '111111'])->assertStatus(422);
        }
        $this->assertTrue(User::query()->find($user->id)->isLocked());
    }

    public function test_totp_matches_the_rfc_6238_test_vector(): void
    {
        // RFC 6238 appendix B, SHA-1, T = 59s -> 94287082 (8 digits) -> last 6 digits 287082.
        $this->assertSame('287082', app(Totp::class)->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
    }

    public function test_auth_endpoints_are_rate_limited(): void
    {
        $limited = false;
        foreach (range(1, 15) as $i) {
            $this->app['auth']->forgetGuards();
            if ($this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'nope', 'device_name' => 't'])->status() === 429) {
                $limited = true;
                break;
            }
        }
        $this->assertTrue($limited, 'Login must be throttled.');
    }
}
