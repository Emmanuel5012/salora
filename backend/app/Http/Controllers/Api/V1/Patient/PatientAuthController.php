<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\Marketplace\Services\BookingRequestService;
use App\Modules\PatientPortal\Models\PatientAccount;
use App\Modules\PatientPortal\Services\SlotBookingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Accounts that members of the public make for themselves. Signing up proves nothing about who someone is (no phone or email check yet), so it opens no medical record:
 * a hospital does that at the desk (PatientLinkService).
 */
class PatientAuthController extends Controller
{
    /** Valid bcrypt hash of a throwaway string, compared against when the email is unknown (timing parity). */
    private const DUMMY_HASH = '$2y$12$YWywI87e721TGdfHlyZq2Onv93QbGuhOxyeCfQi6yO78vFJLuE70e';

    public function __construct(private readonly AuditLogger $audit) {}

    public function register(Request $request): JsonResponse
    {
        $d = $request->validate([
            'first_name' => ['required', 'string', 'min:2', 'max:60'], 'last_name' => ['required', 'string', 'min:2', 'max:60'],
            'email' => ['required', 'email', 'max:255'], 'phone' => ['required', 'string', 'max:20'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:'.now()->subYears((int) config('salora.patient_portal.minimum_age'))->format('Y-m-d')],
            'sex' => ['required', Rule::in(['female', 'male'])],
            'password' => ['required', 'string', 'max:255', $this->passwordRule()], 'consent' => ['required', 'accepted'], 'device_name' => ['required', 'string', 'max:100'],
        ], ['date_of_birth.before_or_equal' => 'You must be at least '.config('salora.patient_portal.minimum_age').' to have your own account.']);
        $d['phone'] = $this->phone($d['phone']);
        try {
            $account = new PatientAccount($d);
            $account->forceFill(['consent_at' => now(), 'notice_version' => config('salora.marketplace.notice_version')])->save();
        } catch (UniqueConstraintViolationException) {
            throw new MarketplaceException('email_taken', 'There is already an account with that email. Sign in instead.', 409);
        }
        $this->audit->record('patient_account.registered', ['organization_id' => null, 'entity_type' => 'patient_account', 'entity_id' => $account->public_id]);

        return $this->token($account->refresh(), $d['device_name'], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $d = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:255'], 'device_name' => ['required', 'string', 'max:100']]);
        $a = PatientAccount::query()->where('email', mb_strtolower($d['email']))->where('status', 'active')->first();
        if ($a?->isLocked()) {
            throw new MarketplaceException('account_locked', 'This account is temporarily locked. Try again later.', 423);
        }
        $ok = Hash::check($d['password'], $a->password ?? self::DUMMY_HASH);           // the same work whether or not the account exists
        if (! $a || ! $ok) {
            $a && $this->failed($a);
            throw new MarketplaceException('invalid_credentials', 'The email or password is not right.', 401);
        }
        $a->forceFill(['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();

        return $this->token($a, $d['device_name'], 200);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['data' => ['message' => 'Signed out.']]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    /** Name and date of birth are what a hospital matched against, so they are not editable here. */
    public function update(Request $request): JsonResponse
    {
        $d = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $a = $request->user();
        $a->phone = $this->phone($d['phone']);
        $a->save();

        return response()->json(['data' => $this->present($a)]);
    }

    public function password(Request $request): JsonResponse
    {
        $d = $request->validate(['current_password' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255', $this->passwordRule()]]);
        $a = $request->user();
        $this->assertPassword($a, $d['current_password']);
        DB::transaction(function () use ($a, $d) {
            $a->forceFill(['password' => $d['password']])->save();
            $a->tokens()->whereKeyNot($a->currentAccessToken()->id)->delete();         // every other phone and browser is signed out
        });
        $this->audit->record('patient_account.password_changed', ['organization_id' => null, 'entity_type' => 'patient_account', 'entity_id' => $a->public_id]);

        return response()->json(['data' => ['message' => 'Password changed.']]);
    }

    /** Closes the account and erases what it holds. Hospitals keep their own medical records, as they must; this account just stops being able to see them. */
    public function close(Request $request): JsonResponse
    {
        $d = $request->validate(['password' => ['required', 'string', 'max:255']]);
        $a = $request->user();
        $this->assertPassword($a, $d['password']);
        if (BookingRequest::withoutGlobalScopes()->where('patient_account_id', $a->id)->whereIn('status', SlotBookingService::OPEN)->where('slot_ends_at', '>', now()->utc())->exists()) {
            throw new MarketplaceException('has_bookings', 'Cancel your upcoming bookings first.', 409);
        }
        DB::transaction(function () use ($a) {
            DB::table('patient_account_links')->where('patient_account_id', $a->id)->delete();
            DB::table('patient_connect_codes')->where('patient_account_id', $a->id)->delete();
            $a->tokens()->delete();
            $a->forceFill(['status' => 'closed', 'email' => 'closed-'.$a->public_id.'@invalid', 'first_name' => '[removed]', 'last_name' => '[removed]', 'phone' => '', 'date_of_birth' => '1900-01-01', 'password' => Str::random(60)])->save();
        });
        $this->audit->record('patient_account.closed', ['organization_id' => null, 'entity_type' => 'patient_account', 'entity_id' => $a->public_id]);

        return response()->json(['data' => ['message' => 'Your account is closed.']]);
    }

    // ---------------------------------------------------------------- internals

    private function passwordRule(): Password
    {
        return Password::min(10)->letters()->numbers();
    }

    private function phone(string $raw): string
    {
        return BookingRequestService::normalizePhone($raw) ?? throw new MarketplaceException('invalid_phone', 'Enter a Nigerian mobile number, for example 0803 123 4567.', 422);
    }

    private function assertPassword(PatientAccount $a, string $password): void
    {
        if ($a->isLocked()) {
            throw new MarketplaceException('account_locked', 'This account is temporarily locked. Try again later.', 423);
        }
        if (! Hash::check($password, $a->password)) {
            $this->failed($a);
            throw new MarketplaceException('wrong_password', 'That is not your current password.', 422);
        }
    }

    private function failed(PatientAccount $a): void
    {
        $count = $a->failed_login_count + 1;
        $lock = $count >= (int) config('salora.auth.max_failed_logins');
        $a->forceFill(['failed_login_count' => $lock ? 0 : $count, 'locked_until' => $lock ? now()->addMinutes((int) config('salora.auth.lockout_minutes')) : $a->locked_until])->save();
    }

    private function token(PatientAccount $a, string $device, int $status): JsonResponse
    {
        $expires = now()->addDays((int) config('salora.patient_portal.token_days'));

        return response()->json(['data' => ['token' => $a->createToken($device, ['patient'], $expires)->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $expires->toIso8601String(), 'account' => $this->present($a)]], $status);
    }

    /** @return array<string, mixed> */
    private function present(PatientAccount $a): array
    {
        return ['id' => $a->public_id, 'first_name' => $a->first_name, 'last_name' => $a->last_name, 'email' => $a->email, 'phone' => $a->phone, 'date_of_birth' => $a->date_of_birth, 'sex' => $a->sex];
    }
}
