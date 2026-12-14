<?php

namespace App\Modules\Pharmacy\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Pharmacy\Exceptions\PharmacyException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The seller's cash drawer. A shift starts with the float put in the drawer and ends with the cash counted out of it; the difference from what the records say
 * should be there (float plus cash taken for sales, less cash handed back for voids and returns) is the variance, and a variance needs a written explanation.
 * One open shift per person per facility (unique index). Sales made while a shift is open are tied to it. Card and transfer takings are not in the drawer and do not count.
 */
class CashShiftService
{
    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    public function open(string $facilityId, int $openingFloat, User $actor): array
    {
        $id = (string) Str::ulid();
        try {
            DB::table('cash_shifts')->insert(['id' => $id, 'organization_id' => $this->tenant->requireId(), 'facility_id' => $facilityId, 'opened_by' => $actor->id, 'opened_at' => now(),
                'opening_float_minor' => $openingFloat, 'open_key' => $actor->id.':'.$facilityId, 'created_at' => now(), 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw new PharmacyException('shift_open', 'You already have an open cash shift at this facility. Close it first.', 409);
        }
        $this->audit->record('cash_shift.opened', ['entity_type' => 'cash_shift', 'entity_id' => $id, 'facility_id' => $facilityId, 'changes' => ['opening_float_minor' => $openingFloat]]);

        return $this->present($id);
    }

    public function close(string $shiftId, int $counted, ?string $note, User $actor): array
    {
        return DB::transaction(function () use ($shiftId, $counted, $note, $actor) {
            $shift = DB::table('cash_shifts')->where('organization_id', $this->tenant->requireId())->where('id', $shiftId)->lockForUpdate()->first();
            abort_if($shift === null, 404);
            if ($shift->closed_at !== null) {
                throw new PharmacyException('shift_closed', 'This shift is already closed.', 409);
            }
            if ((int) $shift->opened_by !== $actor->id) {
                throw new PharmacyException('not_your_shift', 'Only the person who opened a shift can close it.', 403);
            }
            $expected = $this->expected($shift);
            $variance = $counted - $expected;
            if ($variance !== 0 && ($note === null || mb_strlen(trim($note)) < 5)) {
                throw new PharmacyException('variance_note_required', 'The cash counted differs from the records ('.($variance > 0 ? 'over' : 'short').' by '.abs($variance).'). Say why (at least 5 characters).', 422, ['expected_minor' => $expected, 'variance_minor' => $variance]);
            }
            DB::table('cash_shifts')->where('id', $shift->id)->update(['closed_by' => $actor->id, 'closed_at' => now(), 'counted_cash_minor' => $counted, 'expected_cash_minor' => $expected,
                'variance_minor' => $variance, 'close_note' => $note !== null ? trim($note) : null, 'open_key' => null, 'updated_at' => now()]);
            $this->audit->record('cash_shift.closed', ['entity_type' => 'cash_shift', 'entity_id' => $shift->id, 'facility_id' => $shift->facility_id, 'justification' => $note, 'changes' => ['variance_minor' => $variance]]);

            return $this->present($shift->id);
        });
    }

    /** What should be in the drawer: the float plus cash sales of the shift, less cash handed back (voids and returns) while it was open. */
    public function expected(object $shift): int
    {
        $org = $this->tenant->requireId();
        $sales = (int) DB::table('dispensations')->where('organization_id', $org)->where('shift_id', $shift->id)->where('payment_method', 'cash')->sum('paid_minor');
        $voids = (int) DB::table('dispensation_voids')->where('organization_id', $org)->where('shift_id', $shift->id)->where('refund_method', 'cash')->sum('refunded_minor');
        $returns = (int) DB::table('dispensation_returns')->where('organization_id', $org)->where('shift_id', $shift->id)->where('refund_method', 'cash')->sum('refunded_minor');

        return (int) $shift->opening_float_minor + $sales - $voids - $returns;
    }

    public function currentFor(string $facilityId, User $user): ?string
    {
        return DB::table('cash_shifts')->where('organization_id', $this->tenant->requireId())->where('open_key', $user->id.':'.$facilityId)->value('id');
    }

    /** @return array<string, mixed> */
    public function present(string $id): array
    {
        $s = DB::table('cash_shifts')->where('organization_id', $this->tenant->requireId())->where('id', $id)->first();
        abort_if($s === null, 404);
        $open = $s->closed_at === null;

        return ['id' => $s->id, 'facility_id' => $s->facility_id, 'opened_by' => (int) $s->opened_by, 'opened_at' => $s->opened_at, 'opening_float_minor' => (int) $s->opening_float_minor,
            'status' => $open ? 'open' : 'closed', 'closed_at' => $s->closed_at, 'counted_cash_minor' => $s->counted_cash_minor !== null ? (int) $s->counted_cash_minor : null,
            'expected_cash_minor' => $open ? $this->expected($s) : (int) $s->expected_cash_minor, 'variance_minor' => $s->variance_minor !== null ? (int) $s->variance_minor : null, 'close_note' => $s->close_note,
            'sales_count' => (int) DB::table('dispensations')->where('organization_id', $s->organization_id)->where('shift_id', $s->id)->count()];
    }
}
