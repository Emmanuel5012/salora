<?php

namespace App\Modules\Platform\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Platform\Domains\DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the platform bills an organization for its package. When a subscription's period ends, the plan's price for that period is invoiced and the period moves on.
 * Payment is recorded by the platform's finance staff (a bank transfer reference, for instance): there is no online collection here. An unpaid invoice is shown as overdue
 * after the grace period but nothing is switched off automatically: suspending a hospital is a person's decision, because it stops patient care.
 */
class SubscriptionBilling
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return int invoices issued */
    public function billDue(?Carbon $now = null): int
    {
        $now ??= now();
        $issued = 0;
        $due = DB::table('subscriptions')->where('status', 'active')->whereNotNull('current_period_end')->where('current_period_end', '<=', $now)->get();
        foreach ($due as $sub) {
            $plan = DB::table('subscription_plans')->find($sub->plan_id);
            if (! $plan) {
                continue;
            }
            // Catch up one period at a time so a subscription that was missed for months is billed for each.
            $guard = 0;
            while ($sub->current_period_end !== null && Carbon::parse($sub->current_period_end)->lte($now) && $guard++ < 36) {
                $start = Carbon::parse($sub->current_period_start ?? $sub->current_period_end);
                $end = Carbon::parse($sub->current_period_end);
                $next = $plan->billing_interval === 'yearly' ? $end->copy()->addYear() : $end->copy()->addMonth();
                try {
                    DB::transaction(function () use ($sub, $plan, $start, $end, $now, &$issued) {
                        if ((int) $plan->price_minor > 0) {
                            $this->issue($sub, $plan, $start, $end, $now);
                            $issued++;
                        }
                    });
                } catch (UniqueConstraintViolationException) {
                    // already invoiced for this period (a re-run): fall through and move the period on
                }
                DB::table('subscriptions')->where('id', $sub->id)->update(['current_period_start' => $end, 'current_period_end' => $next, 'updated_at' => $now]);
                $sub->current_period_start = $end->toDateTimeString();
                $sub->current_period_end = $next->toDateTimeString();
            }
        }

        return $issued;
    }

    private function issue(object $sub, object $plan, Carbon $start, Carbon $end, Carbon $now): void
    {
        $id = (string) Str::ulid();
        $number = 'SUB-'.str_pad((string) (DB::table('subscription_invoices')->count() + 1), 6, '0', STR_PAD_LEFT);
        $grace = (int) config('salora.platform.billing_due_days', 14);
        DB::table('subscription_invoices')->insert(['id' => $id, 'organization_id' => $sub->organization_id, 'subscription_id' => $sub->id, 'number' => $number, 'plan_code' => $plan->code,
            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'amount_minor' => $plan->price_minor, 'currency' => $plan->currency, 'status' => 'issued',
            'issued_at' => $now, 'due_date' => $now->copy()->addDays($grace)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        $this->audit->record('platform.subscription_invoice.issued', ['organization_id' => $sub->organization_id, 'entity_type' => 'subscription_invoice', 'entity_id' => $id, 'changes' => ['number' => $number, 'amount_minor' => (int) $plan->price_minor]]);
    }

    public function markPaid(string $id, string $reference, string $method, int $actorId): array
    {
        return DB::transaction(function () use ($id, $reference, $method, $actorId) {
            $inv = DB::table('subscription_invoices')->where('id', $id)->lockForUpdate()->first();
            abort_if($inv === null, 404);
            if ($inv->status !== 'issued') {
                throw new DomainException('invoice_not_open', 'Only an issued invoice can be marked as paid.', 409);
            }
            DB::table('subscription_invoices')->where('id', $id)->update(['status' => 'paid', 'paid_at' => now(), 'payment_reference' => $reference, 'payment_method' => $method, 'recorded_by' => $actorId, 'updated_at' => now()]);
            $this->audit->record('platform.subscription_invoice.paid', ['organization_id' => $inv->organization_id, 'actor_user_id' => $actorId, 'entity_type' => 'subscription_invoice', 'entity_id' => $id, 'changes' => ['reference' => $reference, 'method' => $method]]);

            return $this->present(DB::table('subscription_invoices')->find($id));
        });
    }

    public function void(string $id, string $reason, int $actorId): array
    {
        return DB::transaction(function () use ($id, $reason, $actorId) {
            $inv = DB::table('subscription_invoices')->where('id', $id)->lockForUpdate()->first();
            abort_if($inv === null, 404);
            if ($inv->status !== 'issued') {
                throw new DomainException('invoice_not_open', 'Only an issued invoice can be voided. A paid one needs a refund handled outside the system.', 409);
            }
            DB::table('subscription_invoices')->where('id', $id)->update(['status' => 'void', 'void_reason' => $reason, 'recorded_by' => $actorId, 'updated_at' => now()]);
            $this->audit->record('platform.subscription_invoice.voided', ['organization_id' => $inv->organization_id, 'actor_user_id' => $actorId, 'entity_type' => 'subscription_invoice', 'entity_id' => $id, 'justification' => $reason]);

            return $this->present(DB::table('subscription_invoices')->find($id));
        });
    }

    /** @return array<string, mixed> */
    public function present(object $i): array
    {
        $overdue = $i->status === 'issued' && Carbon::parse($i->due_date)->endOfDay()->isPast();

        return ['id' => $i->id, 'organization_id' => $i->organization_id, 'number' => $i->number, 'plan_code' => $i->plan_code, 'period_start' => $i->period_start, 'period_end' => $i->period_end,
            'amount_minor' => (int) $i->amount_minor, 'currency' => $i->currency, 'status' => $i->status, 'overdue' => $overdue, 'issued_at' => $i->issued_at, 'due_date' => $i->due_date,
            'paid_at' => $i->paid_at, 'payment_reference' => $i->payment_reference, 'payment_method' => $i->payment_method];
    }
}
