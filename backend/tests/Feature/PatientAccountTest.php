<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\PatientPortal\Models\PatientAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPatientPortal;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class PatientAccountTest extends TestCase
{
    use MakesPatientPortal, MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->setUpHospital();
    }

    public function test_a_person_registers_signs_in_and_out(): void
    {
        $token = $this->signUp(['email' => 'Chidi@Example.test']);
        $this->patient($token)->getJson('/api/v1/patient/me')->assertOk()->assertJsonPath('data.email', 'chidi@example.test')->assertJsonPath('data.phone', '08031234567')->assertJsonMissingPath('data.phone_hash');
        $this->patient($token)->postJson('/api/v1/patient/logout')->assertOk();
        $this->patient($token)->getJson('/api/v1/patient/me')->assertUnauthorized();

        $this->flushHeaders();
        $again = $this->postJson('/api/v1/patient/login', ['email' => 'chidi@example.test', 'password' => 'made-up-pass-1', 'device_name' => 'x'])->assertOk()->json('data.token');
        $this->patient($again)->getJson('/api/v1/patient/me')->assertOk();
        $this->flushHeaders();
        $this->postJson('/api/v1/patient/login', ['email' => 'nobody@example.test', 'password' => 'whatever-1', 'device_name' => 'x'])->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
    }

    public function test_registration_rules(): void
    {
        $post = fn (array $x) => $this->postJson('/api/v1/patient/register', $this->registerBody($x));
        $post(['consent' => false])->assertStatus(422);
        $post(['password' => 'short1'])->assertStatus(422);
        $post(['date_of_birth' => now()->subYears(17)->format('Y-m-d')])->assertStatus(422);
        $post(['phone' => '12345'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_phone');
        $post([])->assertCreated();
        $post([])->assertStatus(409)->assertJsonPath('error.code', 'email_taken');
        $row = DB::table('patient_accounts')->first();
        foreach (['Chidi', 'Okeke', '08031234567', '1990-05-17'] as $clear) {
            $this->assertStringNotContainsString($clear, json_encode($row));
        }
    }

    public function test_repeated_wrong_passwords_lock_the_account(): void
    {
        $this->signUp();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/patient/login', ['email' => 'chidi@example.test', 'password' => 'wrong-pass-1', 'device_name' => 'x'])->assertUnauthorized();
        }
        $this->postJson('/api/v1/patient/login', ['email' => 'chidi@example.test', 'password' => 'made-up-pass-1', 'device_name' => 'x'])->assertStatus(423);
    }

    public function test_patient_tokens_and_staff_tokens_never_cross(): void
    {
        $token = $this->signUp();
        // Give the account the same number as a doctor who works here; it must still not be that doctor. (Set by hand: the databases number new rows differently.)
        $tokens = DB::table('personal_access_tokens')->where('tokenable_type', (new PatientAccount)->getMorphClass())->update(['tokenable_id' => $this->doctor->id]);
        $this->assertSame([1, 1], [$tokens, DB::table('patient_accounts')->count()]);
        DB::table('patient_accounts')->update(['id' => $this->doctor->id]);
        $account = PatientAccount::query()->findOrFail($this->doctor->id);
        $this->patient($token)->getJson('/api/v1/patient/me')->assertOk();
        $broad = $account->createToken('broad', ['full', 'sync', 'mfa-pending', 'patient'])->plainTextToken;
        foreach (['auth/me', 'patients', 'platform/organizations', 'marketplace/booking-requests', 'sync/changes', 'auth/sessions'] as $path) {
            foreach ([$token, $broad] as $t) {
                $this->patient($t)->withHeader('X-Organization', $this->org->id)->getJson("/api/v1/{$path}")->assertUnauthorized();
            }
        }
        $staff = $this->doctor->createToken('s', ['full', 'patient'])->plainTextToken;
        foreach (['me', 'appointments', 'prescriptions', 'bills', 'lab-results'] as $path) {
            $this->patient($staff)->getJson("/api/v1/patient/{$path}")->assertUnauthorized();
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $this->getJson("/api/v1/patient/{$path}")->assertUnauthorized();
        }
        // A patient token without the patient ability is not enough either.
        $this->patient($account->createToken('n', ['other'])->plainTextToken)->getJson('/api/v1/patient/me')->assertUnauthorized();
    }

    public function test_what_a_patient_does_is_never_recorded_as_a_staff_user(): void
    {
        $token = $this->signUp();
        $this->book($token, $this->slot())->assertCreated();
        $log = AuditLog::query()->where('action', 'booking_request.created_online')->firstOrFail();
        $this->assertNull($log->actor_user_id);
        $this->assertSame('patient', $log->actor_type);
        $this->assertTrue(app(\App\Modules\Audit\Services\AuditLogger::class)->verify($this->org->id)['valid']);
    }

    public function test_password_change_signs_out_other_devices_and_closing_erases_the_account(): void
    {
        $token = $this->signUp();
        $other = $this->postJson('/api/v1/patient/login', ['email' => 'chidi@example.test', 'password' => 'made-up-pass-1', 'device_name' => 'x'])->json('data.token');
        $this->patient($token)->postJson('/api/v1/patient/password', ['current_password' => 'nope-nope-1', 'password' => 'another-pass-2'])->assertStatus(422);
        $this->patient($token)->postJson('/api/v1/patient/password', ['current_password' => 'made-up-pass-1', 'password' => 'another-pass-2'])->assertOk();
        $this->patient($other)->getJson('/api/v1/patient/me')->assertUnauthorized();

        $slot = $this->slot();
        $ref = $this->book($token, $slot)->assertCreated()->json('data.reference');
        $this->patient($token)->postJson('/api/v1/patient/close-account', ['password' => 'another-pass-2'])->assertStatus(409)->assertJsonPath('error.code', 'has_bookings');
        $this->patient($token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk();
        $this->patient($token)->postJson('/api/v1/patient/close-account', ['password' => 'another-pass-2'])->assertOk();
        $this->patient($token)->getJson('/api/v1/patient/me')->assertUnauthorized();
        $a = PatientAccount::query()->first();
        $this->assertSame(['closed', '[removed]', ''], [$a->status, $a->first_name, $a->phone]);
        $this->signUp();                                                            // the same email can start again
    }
}
