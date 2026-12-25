<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes tamper-evident audit rows. Each organization has its own hash chain
 * (chain_key = organization id; platform actions use 'platform'). Within a chain,
 * rows have a strictly increasing chain_seq (unique) and each hash covers the previous hash.
 */
class AuditLogger
{
    public const REDACTED = '[redacted]';

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  array<string,mixed>  $options  organization_id, facility_id, entity_type, entity_id, changes, justification, actor_user_id
     */
    public function record(string $action, array $options = []): AuditLog
    {
        $organizationId = array_key_exists('organization_id', $options) ? $options['organization_id'] : $this->tenant->id();
        $chainKey = $organizationId ?? 'platform';

        $attempts = 0;
        while (true) {
            try {
                return DB::transaction(fn () => $this->append($chainKey, $organizationId, $action, $options));
            } catch (UniqueConstraintViolationException $e) {
                // Two writers raced for the same chain_seq (e.g. an empty chain). Retry with fresh state.
                if (++$attempts >= 5) {
                    throw $e;
                }
            }
        }
    }

    public function recordModel(string $event, Model $model, array $changes = []): AuditLog
    {
        return $this->record($model::class.'.'.$event, [
            'organization_id' => $model->getAttribute('organization_id') ?? $this->tenant->id(),
            'facility_id' => $model->getAttribute('facility_id') ?? ($model->getTable() === 'facilities' ? $model->getKey() : null),
            'entity_type' => $model->getMorphClass(),
            'entity_id' => (string) $model->getKey(),
            'changes' => $changes,
        ]);
    }

    private function append(string $chainKey, ?string $organizationId, string $action, array $options): AuditLog
    {
        $last = AuditLog::query()
            ->where('chain_key', $chainKey)
            ->orderByDesc('chain_seq')
            ->lockForUpdate()
            ->first();

        $seq = $last ? $last->chain_seq + 1 : 1;
        $prevHash = $last?->hash ?? str_repeat('0', 64);

        $request = request();
        // actor_user_id points at staff users. A signed-in patient has a number from another table, so it is recorded as a patient, never as that user.
        $who = auth()->user();
        $actor = $options['actor_user_id'] ?? ($who instanceof \App\Models\User ? $who->id : null);

        $row = [
            'id' => (string) Str::ulid(),
            'chain_key' => $chainKey,
            'chain_seq' => $seq,
            'organization_id' => $organizationId,
            'facility_id' => $options['facility_id'] ?? null,
            'actor_user_id' => $actor,
            'actor_type' => $actor ? 'user' : ($who instanceof \App\Modules\PatientPortal\Models\PatientAccount ? 'patient' : 'system'),
            'action' => $action,
            'entity_type' => $options['entity_type'] ?? null,
            'entity_id' => $options['entity_id'] ?? null,
            'justification' => $options['justification'] ?? null,
            'changes' => json_encode($this->redact($options['changes'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'request_id' => $request?->attributes->get('request_id'),
            'ip' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s.u'),
            'prev_hash' => $prevHash,
        ];
        $row['hash'] = self::computeHash($row);

        return AuditLog::query()->create($row);
    }

    /** Canonical hash input. Must stay stable: changing it invalidates existing chains. */
    public static function computeHash(array $row): string
    {
        $canonical = json_encode([
            $row['id'], $row['chain_key'], (int) $row['chain_seq'], $row['organization_id'], $row['facility_id'],
            $row['actor_user_id'] === null ? null : (string) $row['actor_user_id'], $row['actor_type'], $row['action'],
            $row['entity_type'], $row['entity_id'], $row['justification'], $row['changes'], $row['occurred_at'], $row['prev_hash'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $canonical);
    }

    /** Remove sensitive values before they reach the log. */
    private function redact(array $changes): array
    {
        $sensitive = ['password', 'remember_token', 'secret', 'token', 'two_factor_secret', 'recovery_codes'];
        foreach ($changes as $key => $value) {
            if (is_array($value)) {
                $changes[$key] = $this->redact($value);
            } elseif (in_array($key, $sensitive, true)) {
                $changes[$key] = self::REDACTED;
            }
        }

        return $changes;
    }

    /**
     * Verify a chain end to end.
     *
     * @return array{valid: bool, checked: int, broken_at: int|null}
     */
    public function verify(string $chainKey): array
    {
        $expectedPrev = str_repeat('0', 64);
        $expectedSeq = 1;
        $checked = 0;

        foreach (AuditLog::query()->where('chain_key', $chainKey)->orderBy('chain_seq')->cursor() as $log) {
            $row = [
                'id' => $log->id, 'chain_key' => $log->chain_key, 'chain_seq' => $log->chain_seq,
                'organization_id' => $log->organization_id, 'facility_id' => $log->facility_id,
                'actor_user_id' => $log->actor_user_id, 'actor_type' => $log->actor_type, 'action' => $log->action,
                'entity_type' => $log->entity_type, 'entity_id' => $log->entity_id, 'justification' => $log->justification,
                'changes' => $log->getRawOriginal('changes'), 'occurred_at' => $log->getRawOriginal('occurred_at'),
                'prev_hash' => $log->prev_hash,
            ];

            if ((int) $log->chain_seq !== $expectedSeq || $log->prev_hash !== $expectedPrev || ! hash_equals($log->hash, self::computeHash($row))) {
                return ['valid' => false, 'checked' => $checked, 'broken_at' => $log->chain_seq];
            }

            $expectedPrev = $log->hash;
            $expectedSeq++;
            $checked++;
        }

        return ['valid' => true, 'checked' => $checked, 'broken_at' => null];
    }
}
