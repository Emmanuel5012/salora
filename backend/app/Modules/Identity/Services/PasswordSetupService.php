<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time codes for setting a password (an invitation or a forgotten password).
 *
 *  - A code is 10 characters from an alphabet without look-alikes, shown as XXXXX-XXXXX (about 50 bits). Only a keyed hash is stored.
 *  - Issuing a new code replaces every unused earlier one of the same person and kind.
 *  - Wrong guesses are counted against the active code; after MAX_ATTEMPTS it is dead and a new one must be requested.
 *  - A code is used once, and expires (reset: 30 minutes, invitation: 72 hours).
 *  - Every failure looks the same to the caller, so nothing says whether an account, a code or an expiry was the problem.
 */
class PasswordSetupService
{
    public const MAX_ATTEMPTS = 5;

    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const TTL_MINUTES = ['reset' => 30, 'invite' => 4320];

    /** @return string the plain code, formatted for display; it is never stored */
    public function issue(User $user, string $purpose): string
    {
        $raw = '';
        for ($i = 0; $i < 10; $i++) {
            $raw .= self::ALPHABET[random_int(0, 31)];
        }
        DB::transaction(function () use ($user, $purpose, $raw) {
            DB::table('password_setup_codes')->where('user_id', $user->id)->where('purpose', $purpose)->whereNull('used_at')->delete();
            DB::table('password_setup_codes')->insert([
                'id' => (string) Str::ulid(), 'user_id' => $user->id, 'purpose' => $purpose, 'code_hash' => $this->hash($raw),
                'expires_at' => now()->addMinutes(self::TTL_MINUTES[$purpose]), 'attempts' => 0, 'created_at' => now(),
            ]);
        });

        return substr($raw, 0, 5).'-'.substr($raw, 5);
    }

    /**
     * Checks a code and, when it is right, sets the new password in the same transaction. Returns false for every kind of failure.
     * A wrong guess is counted even if the request then fails, so the attempt limit cannot be dodged.
     */
    public function redeem(User $user, string $code, string $newPassword): bool
    {
        $normalized = $this->normalize($code);
        $ok = false;
        DB::transaction(function () use ($user, $normalized, $newPassword, &$ok) {
            // Codes of either kind may set a password; the newest unused, unexpired one is the only one that counts.
            $row = DB::table('password_setup_codes')->where('user_id', $user->id)->whereNull('used_at')->where('expires_at', '>', now())
                ->where('attempts', '<', self::MAX_ATTEMPTS)->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
            if (! $row) {
                hash_equals($this->hash('0000000000'), $this->hash($normalized));      // same work whether or not there is a code
                return;
            }
            if (! hash_equals($row->code_hash, $this->hash($normalized))) {
                DB::table('password_setup_codes')->where('id', $row->id)->increment('attempts');

                return;
            }
            DB::table('password_setup_codes')->where('id', $row->id)->update(['used_at' => now()]);
            DB::table('password_setup_codes')->where('user_id', $user->id)->whereNull('used_at')->delete();      // nothing else may be used after this
            $user->forceFill(['password' => $newPassword, 'status' => 'active', 'failed_login_count' => 0, 'locked_until' => null])->save();
            $user->tokens()->delete();                                                                       // every signed-in session ends
            $ok = true;
        });

        return $ok;
    }

    /** Upper case, without spaces or dashes, with the look-alike letters read as the digits they were meant to be. */
    public function normalize(string $code): string
    {
        $c = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');

        return strtr($c, ['I' => '1', 'L' => '1', 'O' => '0']);
    }

    private function hash(string $normalized): string
    {
        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }
}
