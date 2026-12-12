<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\LoginLog;
use App\Modules\Identity\Models\UserMfaMethod;
use App\Modules\Identity\Services\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class MfaController extends Controller
{
    public function __construct(private readonly Totp $totp) {}

    /** Start enrolment: returns a secret and otpauth URI. Not active until confirmed with a valid code. */
    public function enroll(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($this->confirmed($user->id)) {
            return response()->json(['error' => ['code' => 'mfa_already_enabled', 'message' => 'MFA is already enabled.']], 409);
        }

        UserMfaMethod::query()->where('user_id', $user->id)->whereNull('confirmed_at')->delete();
        $secret = $this->totp->generateSecret();
        UserMfaMethod::query()->create(['user_id' => $user->id, 'type' => 'totp', 'secret' => $secret]);

        return response()->json(['data' => [
            'secret' => $secret,
            'otpauth_uri' => $this->totp->provisioningUri($secret, $user->email),
        ]]);
    }

    /** Confirm enrolment and receive one-time recovery codes (shown once). */
    public function confirm(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $method = UserMfaMethod::query()->where('user_id', $request->user()->id)->whereNull('confirmed_at')->latest()->first();

        if (! $method || ! $this->totp->verify($method->secret, $data['code'])) {
            return response()->json(['error' => ['code' => 'invalid_code', 'message' => 'The code is invalid.']], 422);
        }

        $plain = collect(range(1, 8))->map(fn () => Str::lower(Str::random(10)))->all();
        $method->update([
            'confirmed_at' => now(),
            'last_used_at' => now(),
            'recovery_codes' => array_map(fn ($c) => Hash::make($c), $plain),
        ]);
        $audit->record('auth.mfa.enabled', ['organization_id' => null, 'entity_type' => 'user', 'entity_id' => $request->user()->public_id]);

        return response()->json(['data' => ['recovery_codes' => $plain]]);
    }

    /** Exchange an `mfa-pending` token for a full token using a TOTP or recovery code. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $request->user();

        if ($user->isLocked()) {
            return response()->json(['error' => ['code' => 'account_locked', 'message' => 'This account is temporarily locked.']], 423);
        }

        $method = UserMfaMethod::query()->where('user_id', $user->id)->whereNotNull('confirmed_at')->latest()->first();
        $ok = $method && ($this->totp->verify($method->secret, $data['code']) || $this->consumeRecoveryCode($method, $data['code']));

        if (! $ok) {
            $count = $user->failed_login_count + 1;
            $locked = $count >= config('salora.auth.max_failed_logins');
            $user->forceFill([
                'failed_login_count' => $locked ? 0 : $count,
                'locked_until' => $locked ? now()->addMinutes(config('salora.auth.lockout_minutes')) : null,
            ])->save();
            LoginLog::record($user->email, 'mfa_failed', $user->id);

            return response()->json(['error' => ['code' => 'invalid_code', 'message' => 'The code is invalid.']], 422);
        }

        $method->forceFill(['last_used_at' => now()])->save();
        $user->forceFill(['failed_login_count' => 0])->save();

        $name = $data['device_name'] ?? $request->user()->currentAccessToken()->name;
        $request->user()->currentAccessToken()->delete();
        $expires = now()->addMinutes(config('salora.auth.token_ttl_minutes'));
        $token = $user->createToken($name, ['full'], $expires);

        return response()->json(['data' => [
            'token' => $token->plainTextToken, 'token_type' => 'Bearer',
            'expires_at' => $expires->toIso8601String(), 'requires_mfa' => false,
        ]]);
    }

    public function disable(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        if (! Hash::check($data['password'], $user->password)) {
            return response()->json(['error' => ['code' => 'invalid_credentials', 'message' => 'The password is incorrect.']], 403);
        }

        UserMfaMethod::query()->where('user_id', $user->id)->delete();
        $audit->record('auth.mfa.disabled', ['organization_id' => null, 'entity_type' => 'user', 'entity_id' => $user->public_id]);

        return response()->json(['data' => ['message' => 'MFA disabled.']]);
    }

    private function confirmed(int $userId): bool
    {
        return UserMfaMethod::query()->where('user_id', $userId)->whereNotNull('confirmed_at')->exists();
    }

    private function consumeRecoveryCode(UserMfaMethod $method, string $code): bool
    {
        $codes = $method->recovery_codes ?? [];
        foreach ($codes as $i => $hash) {
            if (Hash::check(Str::lower(trim($code)), $hash)) {
                unset($codes[$i]);
                $method->update(['recovery_codes' => array_values($codes)]); // single use

                return true;
            }
        }

        return false;
    }
}
