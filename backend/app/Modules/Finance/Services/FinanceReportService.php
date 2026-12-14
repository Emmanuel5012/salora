<?php

namespace App\Modules\Finance\Services;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class FinanceReportService
{
    public function __construct(private readonly TenantContext $tenant, private readonly LedgerService $ledger) {}

    /** Outstanding patient balances by age since the invoice was issued. */
    public function receivablesAging(?array $facilityIds): array
    {
        $buckets = ['0-30' => 0, '31-60' => 0, '61-90' => 0, '90+' => 0];
        $count = 0;
        DB::table('invoices')->where('organization_id', $this->tenant->requireId())->where('status', 'issued')
            ->whereRaw('total_minor - credited_minor - paid_minor - insurer_minor > 0')
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('facility_id', $facilityIds))
            ->orderBy('id')->each(function ($i) use (&$buckets, &$count) {
                $age = (int) now()->diffInDays($i->issued_at ? \Carbon\Carbon::parse($i->issued_at) : now(), true);
                $key = $age <= 30 ? '0-30' : ($age <= 60 ? '31-60' : ($age <= 90 ? '61-90' : '90+'));
                $buckets[$key] += (int) $i->total_minor - (int) $i->credited_minor - (int) $i->paid_minor - (int) $i->insurer_minor;
                $count++;
            });

        return ['invoices' => $count, 'total_minor' => array_sum($buckets), 'buckets_minor' => $buckets];
    }

    /** Money received, by method, in a date range. */
    public function collections(?array $facilityIds, ?string $from, ?string $to): array
    {
        $rows = DB::table('payments')->where('organization_id', $this->tenant->requireId())
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('facility_id', $facilityIds))
            ->when($from, fn ($q) => $q->where('received_at', '>=', $from))->when($to, fn ($q) => $q->where('received_at', '<=', $to))
            ->groupBy('method')->selectRaw('method, count(*) as payments, sum(amount_minor) as total_minor')->get();

        return $rows->map(fn ($r) => ['method' => $r->method, 'payments' => (int) $r->payments, 'total_minor' => (int) $r->total_minor])->all();
    }

    /**
     * Proves the books agree with the sub-ledgers. Organization-wide only (a facility slice cannot be reconciled).
     * Patient receivables in the ledger must equal the sum of invoice balances; insurer receivables must equal what claims say is still owed.
     */
    public function reconcile(): array
    {
        $org = $this->tenant->requireId();
        $invoiceBalances = (int) DB::table('invoices')->where('organization_id', $org)->where('status', 'issued')->selectRaw('coalesce(sum(total_minor - credited_minor - paid_minor - insurer_minor),0) as t')->value('t');
        $claimsOwed = (int) DB::table('claims')->where('organization_id', $org)->whereIn('status', ['submitted', 'adjudicated', 'settled', 'rejected'])
            ->selectRaw('coalesce(sum(case when status = \'submitted\' then claimed_minor else approved_minor - settled_minor end),0) as t')->value('t');
        $ar = $this->ledger->balance(LedgerService::RECEIVABLE_PATIENTS);
        $ir = $this->ledger->balance(LedgerService::RECEIVABLE_INSURERS);
        $tb = $this->ledger->trialBalance();
        $unbalanced = $this->ledger->verify();
        $parked = DB::table('payment_intents')->where('organization_id', $org)->where('status', 'needs_review')->selectRaw('count(*) as c, coalesce(sum(amount_minor),0) as t')->first();

        return [
            'patient_receivables' => ['ledger_minor' => $ar, 'invoices_minor' => $invoiceBalances, 'matches' => $ar === $invoiceBalances],
            'insurer_receivables' => ['ledger_minor' => $ir, 'claims_minor' => $claimsOwed, 'matches' => $ir === $claimsOwed],
            'trial_balance' => ['debits_minor' => array_sum(array_column($tb, 'debit_minor')), 'credits_minor' => array_sum(array_column($tb, 'credit_minor')),
                'matches' => array_sum(array_column($tb, 'debit_minor')) === array_sum(array_column($tb, 'credit_minor'))],
            'unbalanced_entries' => $unbalanced,
            // Money a gateway reported but that is not in the books yet; a person must apply or dismiss each one.
            'unresolved_gateway_payments' => ['count' => (int) $parked->c, 'amount_minor' => (int) $parked->t],
            'ok' => $ar === $invoiceBalances && $ir === $claimsOwed && ! $unbalanced,
        ];
    }
}
