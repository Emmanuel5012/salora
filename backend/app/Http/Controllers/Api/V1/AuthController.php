<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\LoginLog;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Models\UserMfaMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

class AuthController extends Controller
{
    /** Valid bcrypt hash of a throwaway string, compared against when the email is unknown (timing parity). */
    private const DUMMY_HASH = '$2y$12$YWywI87e721TGdfHlyZq2Onv93QbGuhOxyeCfQi6yO78vFJLuE70e';

    public function login(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $email = mb_strtolower($data['email']);
        $user = User::query()->where('email', $email)->first();

        if ($user?->isLocked()) {
            LoginLog::record($email, 'locked', $user->id, 'account_locked');

            return $this->error('account_locked', 'This account is temporarily locked. Try again later.', 423);
        }

        // Always run a hash comparison so response time does not reveal whether the account exists.
        $passwordOk = Hash::check($data['password'], $user->password ?? self::DUMMY_HASH);

        if (! $user || ! $passwordOk || $user->status !== 'active') {
            if ($user) {
                $this->registerFailure($user);
            }
            LoginLog::record($email, 'failed', $user?->id, $user ? 'bad_credentials' : 'unknown_user');

            return $this->error('invalid_credentials', 'The provided credentials are incorrect.', 401);
        }

        $user->forceFill(['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();
        LoginLog::record($email, 'success', $user->id);
        $audit->record('auth.login', ['organization_id' => null, 'actor_user_id' => $user->id, 'entity_type' => 'user', 'entity_id' => $user->public_id]);

        $hasMfa = UserMfaMethod::query()->where('user_id', $user->id)->where('type', 'totp')->whereNotNull('confirmed_at')->exists();

        return $hasMfa
            ? $this->tokenResponse($user, $data['device_name'], ['mfa-pending'], config('salora.auth.mfa_pending_ttl_minutes'), true)
            : $this->tokenResponse($user, $data['device_name'], ['full'], config('salora.auth.token_ttl_minutes'), false);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['data' => ['message' => 'Logged out.']]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();
        $name = $current->name;
        $current->delete();

        return $this->tokenResponse($user, $name, ['full'], config('salora.auth.token_ttl_minutes'), false);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();

        $memberships = OrganizationMembership::forUser($user->id)->with('organization:id,name,slug,status')->get()->map(function ($m) use ($user, $registrar) {
            $registrar->setPermissionsTeamId($m->organization_id);
            $user->unsetRelation('roles');

            return [
                'organization_id' => $m->organization_id,
                'organization_name' => $m->organization?->name,
                'status' => $m->status,
                'roles' => $user->getRoleNames()->values(),
                // What this person may do in that organization, so a client can show only the screens they can use. Hiding is a convenience: the server checks every call.
                'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values(),
                // A department that is not part of the hospital's plan answers nobody, whatever they may do.
                'modules' => $m->organization?->activeModules()->pluck('modules.code')->sort()->values() ?? [],
            ];
        });

        $registrar->setPermissionsTeamId($previous);
        $user->unsetRelation('roles');

        return response()->json(['data' => [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'is_platform_staff' => $user->is_platform_staff,
            'platform_role' => $user->platform_role,
            'mfa_enabled' => UserMfaMethod::query()->where('user_id', $user->id)->whereNotNull('confirmed_at')->exists(),
            'memberships' => $memberships,
        ]]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()->id;

        return response()->json(['data' => $request->user()->tokens()->latest()->get()->map(fn ($t) => [
            'id' => $t->id, 'device' => $t->name, 'created_at' => $t->created_at, 'last_used_at' => $t->last_used_at,
            'expires_at' => $t->expires_at, 'current' => $t->id === $currentId,
        ])]);
    }

    public function revokeSession(Request $request, int $id): JsonResponse
    {
        // Scoped to the caller's own tokens: other users' sessions are simply "not found".
        $token = $request->user()->tokens()->whereKey($id)->firstOrFail();
        $token->delete();

        return response()->json(['data' => ['message' => 'Session revoked.']]);
    }

    private function registerFailure(User $user): void
    {
        $count = $user->failed_login_count + 1;
        $locked = $count >= config('salora.auth.max_failed_logins');
        $user->forceFill([
            'failed_login_count' => $locked ? 0 : $count,
            'locked_until' => $locked ? now()->addMinutes(config('salora.auth.lockout_minutes')) : $user->locked_until,
        ])->save();
    }

    private function tokenResponse(User $user, string $device, array $abilities, int $ttlMinutes, bool $requiresMfa): JsonResponse
    {
        $expires = now()->addMinutes($ttlMinutes);
        $token = $user->createToken($device, $abilities, $expires);

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expires->toIso8601String(),
            'requires_mfa' => $requiresMfa,
        ]]);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
