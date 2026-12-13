<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\PasswordSetupMail;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\LoginLog;
use App\Modules\Identity\Services\PasswordSetupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;

/**
 * Forgotten passwords and first-time passwords for invited people. Both use a one-time code sent to the account's email address.
 * Nothing here reveals whether an account exists.
 */
class PasswordController extends Controller
{
    public function __construct(private readonly PasswordSetupService $codes, private readonly AuditLogger $audit) {}

    /** Always answers the same way: an unknown address, a suspended account and a real one look identical. */
    public function forgot(Request $request): JsonResponse
    {
        $email = mb_strtolower($request->validate(['email' => ['required', 'email', 'max:255']])['email']);
        $user = User::query()->where('email', $email)->first();

        if ($user && in_array($user->status, ['active', 'invited'], true)) {
            $code = $this->codes->issue($user, 'reset');
            self::send($user, $code, 'reset', 30);
            LoginLog::record($email, 'password_reset_requested', $user->id);
        } else {
            LoginLog::record($email, 'password_reset_requested', null, 'no_eligible_account');
        }

        return response()->json(['data' => ['message' => 'If that email address belongs to an account, a code has been sent to it. It expires in 30 minutes.']], 202);
    }

    /** Sets the password with a valid code. Every failure answers the same, so a guess learns nothing. */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'max:40'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()],
        ]);
        $email = mb_strtolower($data['email']);
        $user = User::query()->where('email', $email)->first();

        $ok = $user && in_array($user->status, ['active', 'invited'], true) && $this->codes->redeem($user, $data['code'], $data['password']);
        if (! $ok) {
            LoginLog::record($email, 'password_reset_failed', $user?->id, 'invalid_code');

            return response()->json(['error' => ['code' => 'invalid_code', 'message' => 'That code is not valid or has expired. Ask for a new one.']], 422);
        }
        LoginLog::record($email, 'password_reset', $user->id);
        $this->audit->record('auth.password_reset', ['organization_id' => null, 'actor_user_id' => $user->id, 'entity_type' => 'user', 'entity_id' => $user->public_id]);

        return response()->json(['data' => ['message' => 'Your password has been set. Sign in with it now.']]);
    }

    /** Sends the code; a failure to send is reported to the operators but never shown to the caller (it would reveal the account). */
    public static function send(User $user, string $code, string $purpose, int $validMinutes, ?string $organization = null): void
    {
        try {
            Mail::to($user->email)->send(new PasswordSetupMail($user->name, $code, $purpose, $validMinutes, $organization));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
