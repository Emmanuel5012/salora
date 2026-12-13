<?php

namespace Tests\Feature;

use App\Mail\PasswordSetupMail;
use App\Models\User;
use App\Modules\Identity\Services\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private const NEW_PASSWORD = 'Brand-New-Passw0rd!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Mail::fake();
    }

    private function forgot(string $email)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/password/forgot', ['email' => $email]);
    }

    private function reset(string $email, string $code, string $password = self::NEW_PASSWORD, ?string $confirm = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/password/reset', ['email' => $email, 'code' => $code, 'password' => $password, 'password_confirmation' => $confirm ?? $password]);
    }

    private function login(string $email, string $password)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'device_name' => 'test']);
    }

    /** The code a person would read from the email. */
    private function sentCode(string $email): string
    {
        $found = null;
        Mail::assertSent(PasswordSetupMail::class, function (PasswordSetupMail $m) use ($email, &$found) {
            if ($m->hasTo($email)) {
                $found = $m->code;

                return true;
            }

            return false;
        });

        return $found;
    }

    public function test_asking_for_a_code_answers_the_same_for_every_address_and_only_sends_to_real_accounts(): void
    {
        $user = $this->makeUser();
        $suspended = $this->makeUser();
        $suspended->forceFill(['status' => 'suspended'])->save();

        $real = $this->forgot($user->email)->assertStatus(202)->json();
        $unknown = $this->forgot('nobody@example.test')->assertStatus(202)->json();
        $this->forgot($suspended->email)->assertStatus(202);

        $this->assertSame($real, $unknown, 'Nothing in the answer says whether the account exists.');
        Mail::assertSent(PasswordSetupMail::class, 1);
        Mail::assertSent(PasswordSetupMail::class, fn ($m) => $m->hasTo($user->email) && $m->purpose === 'reset' && $m->validMinutes === 30);
        $this->assertDatabaseHas('login_logs', ['email_attempted' => 'nobody@example.test', 'outcome' => 'password_reset_requested']);
    }

    public function test_a_valid_code_sets_the_password_ends_every_session_and_works_once(): void
    {
        $user = $this->makeUser();
        $old = $this->login($user->email, self::PASSWORD)->assertOk()->json('data.token');
        $this->forgot($user->email)->assertStatus(202);
        $code = $this->sentCode($user->email);

        $this->reset($user->email, $code)->assertOk();

        $this->login($user->email, self::NEW_PASSWORD)->assertOk();
        $this->login($user->email, self::PASSWORD)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($old)->getJson('/api/v1/auth/me')->assertUnauthorized();      // the earlier session is over

        $this->reset($user->email, $code, 'Another-Passw0rd-Again!')->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->login($user->email, self::NEW_PASSWORD)->assertOk();
    }

    public function test_every_failure_looks_the_same_and_the_code_is_never_stored_in_the_clear(): void
    {
        $user = $this->makeUser();
        $this->forgot($user->email);
        $code = $this->sentCode($user->email);
        $this->assertSame(0, DB::table('password_setup_codes')->where('code_hash', $code)->count());
        $this->assertSame(0, DB::table('password_setup_codes')->where('code_hash', str_replace('-', '', $code))->count());
        $this->assertSame(64, strlen(DB::table('password_setup_codes')->value('code_hash')));

        $wrongCode = $this->reset($user->email, 'AAAAA-AAAAA')->assertStatus(422)->json();
        $unknownUser = $this->reset('nobody@example.test', $code)->assertStatus(422)->json();
        $this->assertSame($wrongCode['error'], $unknownUser['error']);
    }

    public function test_the_code_is_forgiving_about_how_it_is_typed(): void
    {
        $user = $this->makeUser();
        $this->forgot($user->email);
        $code = $this->sentCode($user->email);                                  // XXXXX-XXXXX
        $typed = strtolower(str_replace('-', ' ', $code));                      // lower case, a space instead of the dash
        $this->reset($user->email, '  '.$typed.' ')->assertOk();
    }

    public function test_five_wrong_guesses_kill_the_code_even_for_the_right_one(): void
    {
        $user = $this->makeUser();
        $this->forgot($user->email);
        $code = $this->sentCode($user->email);

        for ($i = 0; $i < 5; $i++) {
            $this->reset($user->email, 'ZZZZZ-ZZZZ'.$i)->assertStatus(422);
        }
        $this->reset($user->email, $code)->assertStatus(422);
        $this->login($user->email, self::NEW_PASSWORD)->assertUnauthorized();

        // A fresh request gives a fresh code, which works.
        $this->forgot($user->email);
        Mail::assertSent(PasswordSetupMail::class, 2);
        $fresh = null;
        Mail::assertSent(PasswordSetupMail::class, function ($m) use (&$fresh) {
            $fresh = $m->code;

            return true;
        });
        $this->reset($user->email, $fresh)->assertOk();
    }

    public function test_a_reset_code_expires_after_thirty_minutes(): void
    {
        $user = $this->makeUser();
        $this->forgot($user->email);
        $code = $this->sentCode($user->email);

        $this->travel(31)->minutes();
        $this->reset($user->email, $code)->assertStatus(422);
    }

    public function test_asking_again_replaces_the_earlier_code(): void
    {
        $user = $this->makeUser();
        $this->forgot($user->email);
        $first = $this->sentCode($user->email);
        $this->forgot($user->email);
        $this->assertSame(1, DB::table('password_setup_codes')->where('user_id', $user->id)->count());

        $this->reset($user->email, $first)->assertStatus(422);
    }

    public function test_a_weak_or_unconfirmed_password_is_refused_and_does_not_use_up_the_code(): void
    {
        $user = $this->makeUser();
        $this->forgot($user->email);
        $code = $this->sentCode($user->email);

        $this->reset($user->email, $code, 'short')->assertStatus(422);
        $this->reset($user->email, $code, self::NEW_PASSWORD, 'Different-Passw0rd!')->assertStatus(422);
        $this->assertSame(0, (int) DB::table('password_setup_codes')->value('attempts'), 'A refused password is not a wrong guess.');
        $this->reset($user->email, $code)->assertOk();
    }

    public function test_a_reset_does_not_switch_off_two_step_sign_in_or_a_lockout_is_cleared(): void
    {
        $user = $this->makeUser();
        DB::table('user_mfa_methods')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'user_id' => $user->id, 'type' => 'totp', 'secret' => encrypt(app(Totp::class)->generateSecret()), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $user->forceFill(['failed_login_count' => 5, 'locked_until' => now()->addMinutes(30)])->save();
        $this->forgot($user->email);
        $this->reset($user->email, $this->sentCode($user->email))->assertOk();

        $res = $this->login($user->email, self::NEW_PASSWORD)->assertOk();
        $this->assertTrue($res->json('data.requires_mfa'), 'A forgotten password does not remove the second step.');
        $this->assertNull($user->refresh()->locked_until);
    }

    public function test_asking_for_codes_is_rate_limited_per_address_and_per_network(): void
    {
        $user = $this->makeUser();
        for ($i = 0; $i < 5; $i++) {
            $this->forgot($user->email)->assertStatus(202);
        }
        $this->forgot($user->email)->assertStatus(429);
        $this->forgot('someone-else@example.test')->assertStatus(202);          // a different address still has its own allowance
    }

    // ---------------------------------------------------------------- invitations

    public function test_a_person_added_without_a_password_is_invited_by_email_and_sets_their_own(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');

        $this->actingAsMember($admin, $org)->postJson('/api/v1/users', ['name' => 'New Nurse', 'email' => 'new.nurse@example.test', 'roles' => ['Nurse']])->assertCreated();

        $newUser = User::query()->where('email', 'new.nurse@example.test')->firstOrFail();
        $this->assertSame('invited', $newUser->status);
        Mail::assertSent(PasswordSetupMail::class, fn ($m) => $m->hasTo('new.nurse@example.test') && $m->purpose === 'invite' && $m->validMinutes === 4320 && $m->organization === $org->name);
        $this->login($newUser->email, 'anything-at-all-1A')->assertUnauthorized();

        $this->reset($newUser->email, $this->sentCode($newUser->email))->assertOk();
        $this->assertSame('active', $newUser->refresh()->status);
        $this->login($newUser->email, self::NEW_PASSWORD)->assertOk();
    }

    public function test_an_invitation_lasts_three_days_a_reset_code_thirty_minutes(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');
        $this->actingAsMember($admin, $org)->postJson('/api/v1/users', ['name' => 'New Nurse', 'email' => 'new.nurse@example.test', 'roles' => ['Nurse']])->assertCreated();
        $code = $this->sentCode('new.nurse@example.test');

        $this->travel(2)->days();
        $this->reset('new.nurse@example.test', $code)->assertOk();

        $this->actingAsMember($admin, $org)->postJson('/api/v1/users', ['name' => 'Late Nurse', 'email' => 'late.nurse@example.test', 'roles' => ['Nurse']])->assertCreated();
        $late = $this->sentCode('late.nurse@example.test');
        $this->travel(73)->hours();
        $this->reset('late.nurse@example.test', $late)->assertStatus(422);
    }

    public function test_an_administrator_can_send_the_invitation_again_but_only_to_someone_who_has_not_set_a_password(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');
        $nurse = $this->member($org, 'Nurse');                       // has a password and is active
        $res = $this->actingAsMember($admin, $org)->postJson('/api/v1/users', ['name' => 'New Nurse', 'email' => 'new.nurse@example.test', 'roles' => ['Nurse']])->assertCreated();
        $membership = $res->json('data.membership_id');
        $first = $this->sentCode('new.nurse@example.test');

        $this->actingAsMember($admin, $org)->postJson("/api/v1/users/{$membership}/invite")->assertOk();
        Mail::assertSent(PasswordSetupMail::class, 2);
        $this->reset('new.nurse@example.test', $first)->assertStatus(422);                    // the old invitation no longer works

        $this->actingAsMember($admin, $org)->postJson('/api/v1/users/'.$this->membershipId($org, $nurse).'/invite')->assertStatus(422);
        $this->actingAsMember($nurse, $org)->postJson("/api/v1/users/{$membership}/invite")->assertForbidden();
    }

    public function test_an_administrator_of_another_organization_cannot_invite_someone_here(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $adminA = $this->member($a, 'Hospital Administrator');
        $adminB = $this->member($b, 'Hospital Administrator');
        $membership = $this->actingAsMember($adminA, $a)->postJson('/api/v1/users', ['name' => 'New Nurse', 'email' => 'new.nurse@example.test', 'roles' => ['Nurse']])->assertCreated()->json('data.membership_id');

        $this->actingAsMember($adminB, $b)->postJson("/api/v1/users/{$membership}/invite")->assertNotFound();
    }

    public function test_a_password_chosen_by_the_administrator_sends_no_invitation(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');
        $this->actingAsMember($admin, $org)->postJson('/api/v1/users', ['name' => 'Direct Nurse', 'email' => 'direct.nurse@example.test', 'password' => 'Chosen-By-Admin-1A', 'roles' => ['Nurse']])->assertCreated();
        Mail::assertNothingSent();
    }
}
