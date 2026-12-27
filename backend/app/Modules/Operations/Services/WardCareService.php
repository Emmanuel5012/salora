<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Models\WardHandover;
use App\Modules\Operations\Models\WardHandoverItem;
use App\Modules\Operations\Models\WardRound;
use App\Modules\Operations\Models\WardRoundEntry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Ward rounds and shift handovers: one open round per ward, one entry per patient in a round, and a handover that somebody else confirms once. */
class WardCareService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return Collection<int, Admission> */
    public function onWard(string $wardId): Collection
    {
        return Admission::query()->where('ward_id', $wardId)->where('status', 'admitted')->orderBy('admitted_at')->get();
    }

    public function startRound(Ward $ward, User $by): WardRound
    {
        if (! $ward->is_active) {
            throw new OperationsException('ward_inactive', 'This ward is closed.', 422);
        }
        try {
            $round = DB::transaction(fn () => WardRound::query()->create(['facility_id' => $ward->facility_id, 'ward_id' => $ward->id, 'started_by' => $by->id, 'started_at' => now(), 'open_key' => $ward->id]));
        } catch (UniqueConstraintViolationException) {
            throw new OperationsException('round_open', 'A round is already open on this ward. Finish it first.', 409);
        }
        $this->audit->record('ward_round.started', ['entity_type' => 'ward_round', 'entity_id' => $round->id, 'facility_id' => $ward->facility_id]);

        return $round;
    }

    /** @param array{admission_id: string, note: string, plan?: ?string, needs_review?: bool} $data */
    public function seeOnRound(WardRound $round, array $data, User $by): WardRoundEntry
    {
        if ($round->ended_at !== null) {
            throw new OperationsException('round_ended', 'This round has ended.', 409);
        }
        $admission = Admission::query()->where('ward_id', $round->ward_id)->where('status', 'admitted')->find($data['admission_id']);
        if (! $admission) {
            throw new OperationsException('not_on_ward', 'That patient is not currently admitted on this ward.', 409);
        }
        try {
            return DB::transaction(fn () => WardRoundEntry::query()->create(['round_id' => $round->id, 'admission_id' => $admission->id, 'patient_id' => $admission->patient_id, 'seen_by' => $by->id,
                'seen_at' => now(), 'note' => trim($data['note']), 'plan' => $data['plan'] ?? null, 'needs_review' => (bool) ($data['needs_review'] ?? false)]));
        } catch (UniqueConstraintViolationException) {
            throw new OperationsException('already_seen', 'This patient already has an entry in this round.', 409);
        }
    }

    public function endRound(WardRound $round, ?string $summary, User $by): WardRound
    {
        $round = DB::transaction(function () use ($round, $summary, $by) {
            $round = WardRound::query()->whereKey($round->id)->lockForUpdate()->firstOrFail();
            if ($round->ended_at !== null) {
                throw new OperationsException('round_ended', 'This round has already ended.', 409);
            }
            $round->forceFill(['ended_at' => now(), 'ended_by' => $by->id, 'summary' => $summary, 'open_key' => null,
                'patients_on_ward' => $this->onWard($round->ward_id)->count(), 'patients_seen' => WardRoundEntry::query()->where('round_id', $round->id)->count()])->save();

            return $round;
        });
        $this->audit->record('ward_round.ended', ['entity_type' => 'ward_round', 'entity_id' => $round->id, 'facility_id' => $round->facility_id, 'changes' => ['seen' => $round->patients_seen, 'on_ward' => $round->patients_on_ward]]);

        return $round;
    }

    public function lastHandover(string $wardId): ?WardHandover
    {
        return WardHandover::query()->where('ward_id', $wardId)->orderByDesc('handed_over_at')->orderByDesc('id')->first();
    }

    /** @param array{shift: string, summary?: ?string, last_handover_id?: ?string, items: array<int, array{admission_id: string, situation: string, background?: ?string, assessment?: ?string, recommendation?: ?string, risk?: string}>} $data */
    public function handOver(Ward $ward, array $data, User $by): WardHandover
    {
        $admitted = $this->onWard($ward->id)->keyBy('id');
        foreach ($data['items'] as $i) {
            if (! $admitted->has($i['admission_id'])) {
                throw new OperationsException('not_on_ward', 'A patient in the handover is not currently admitted on this ward.', 409);
            }
        }
        $handover = DB::transaction(function () use ($data, $ward, $admitted, $by) {
            Ward::query()->whereKey($ward->id)->lockForUpdate()->first();
            if (array_key_exists('last_handover_id', $data) && $this->lastHandover($ward->id)?->id !== $data['last_handover_id']) {
                throw new OperationsException('handover_exists', 'A handover was sent from this ward while you were writing. Look at it before you send another.', 409);
            }
            $h = WardHandover::query()->create(['facility_id' => $ward->facility_id, 'ward_id' => $ward->id, 'shift' => $data['shift'], 'handed_over_by' => $by->id,
                'handed_over_at' => now(), 'summary' => $data['summary'] ?? null, 'patients_on_ward' => $admitted->count()]);
            foreach ($data['items'] as $i) {
                WardHandoverItem::query()->create(['handover_id' => $h->id, 'admission_id' => $i['admission_id'], 'patient_id' => $admitted[$i['admission_id']]->patient_id, 'situation' => $i['situation'],
                    'background' => $i['background'] ?? null, 'assessment' => $i['assessment'] ?? null, 'recommendation' => $i['recommendation'] ?? null, 'risk' => $i['risk'] ?? 'none']);
            }

            return $h;
        });
        $this->audit->record('ward_handover.created', ['entity_type' => 'ward_handover', 'entity_id' => $handover->id, 'facility_id' => $ward->facility_id, 'changes' => ['shift' => $data['shift'], 'patients' => count($data['items'])]]);

        return $handover;
    }

    /** The incoming nurse confirms they received it. Not the person who wrote it, and only once. */
    public function receive(WardHandover $handover, User $by): WardHandover
    {
        $h = DB::transaction(function () use ($handover, $by) {
            $h = WardHandover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();
            if ((int) $h->handed_over_by === $by->id) {
                throw new OperationsException('own_handover', 'The incoming nurse acknowledges a handover, not the person who gave it.', 403);
            }
            if ($h->acknowledged_at !== null) {
                throw new OperationsException('already_acknowledged', 'This handover was already acknowledged.', 409);
            }
            $h->forceFill(['acknowledged_by' => $by->id, 'acknowledged_at' => now()])->save();

            return $h;
        });
        $this->audit->record('ward_handover.acknowledged', ['entity_type' => 'ward_handover', 'entity_id' => $h->id, 'facility_id' => $h->facility_id]);

        return $h;
    }
}
