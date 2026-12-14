<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\LedgerAccount;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Double-entry ledger. Entries and lines are append-only (database triggers): a mistake is corrected by a
 * REVERSING entry, never by editing history. Every entry must balance (debits = credits) and carries an
 * idempotency key, so posting the same business event twice cannot double-count money.
 *
 * The chart below is a conventional hospital starter chart in the organization's currency; an accountant can add
 * accounts, but these system codes are what the posting rules use.
 */
class LedgerService
{
    public const CASH = '1000';

    public const BANK = '1010';

    public const RECEIVABLE_PATIENTS = '1200';

    public const RECEIVABLE_INSURERS = '1210';

    public const DISCOUNTS = '4900';

    public const VAT_PAYABLE = '2100';

    public const DEPOSITS = '2200';

    private const CHART = [
        '1000' => ['Cash on hand', 'asset'],
        '1010' => ['Bank and gateway clearing', 'asset'],
        '1200' => ['Patient receivables', 'asset'],
        '1210' => ['Insurer and HMO receivables', 'asset'],
        '2100' => ['VAT payable', 'liability'],
        '2200' => ['Patient deposits held', 'liability'],
        '4000' => ['Consultation and service revenue', 'revenue'],
        '4100' => ['Laboratory revenue', 'revenue'],
        '4200' => ['Imaging revenue', 'revenue'],
        '4300' => ['Pharmacy revenue', 'revenue'],
        '4400' => ['Procedure revenue', 'revenue'],
        '4500' => ['Bed and accommodation revenue', 'revenue'],
        '4900' => ['Discounts allowed', 'contra_revenue'],
    ];

    private const REVENUE_BY_CATEGORY = ['consultation' => '4000', 'lab' => '4100', 'imaging' => '4200', 'pharmacy' => '4300', 'procedure' => '4400', 'bed' => '4500', 'other' => '4000'];

    public function __construct(private readonly TenantContext $tenant) {}

    public static function revenueAccount(string $category): string
    {
        return self::REVENUE_BY_CATEGORY[$category] ?? '4000';
    }

    public static function cashAccountFor(string $method): string
    {
        return $method === 'cash' ? self::CASH : ($method === 'deposit' ? self::DEPOSITS : self::BANK);
    }

    /** @return array<string,string> code => id */
    private function accountIds(): array
    {
        $orgId = $this->tenant->requireId();
        $have = LedgerAccount::query()->pluck('id', 'code')->all();
        foreach (self::CHART as $code => [$name, $type]) {
            if (! isset($have[$code])) {
                try {
                    $have[$code] = LedgerAccount::query()->create(['code' => $code, 'name' => $name, 'type' => $type])->id;
                } catch (UniqueConstraintViolationException) {
                    $have[$code] = LedgerAccount::query()->where('code', $code)->value('id');
                }
            }
        }

        return $have;
    }

    /**
     * @param  array<int, array{0:string,1:'debit'|'credit',2:int}>  $lines  [account code, side, amount in minor units]
     */
    public function post(string $sourceType, string $sourceId, string $key, string $description, array $lines, ?string $facilityId, ?User $actor, ?string $reverses = null): JournalEntry
    {
        $debits = $credits = 0;
        foreach ($lines as [, $side, $amount]) {
            if (! is_int($amount) || $amount <= 0) {
                throw new FinanceException('invalid_ledger_line', 'Ledger lines must be positive whole minor units.', 500);
            }
            $side === 'debit' ? $debits += $amount : $credits += $amount;
        }
        if ($debits !== $credits || $debits === 0) {
            throw new FinanceException('unbalanced_entry', 'A journal entry must balance.', 500);
        }

        return DB::transaction(function () use ($sourceType, $sourceId, $key, $description, $lines, $facilityId, $actor, $reverses, $debits) {
            if ($existing = JournalEntry::query()->where('idempotency_key', $key)->first()) {
                return $existing;                                   // already posted: same business event, same entry
            }
            $accounts = $this->accountIds();
            $entry = JournalEntry::query()->create([
                'facility_id' => $facilityId, 'description' => $description, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'idempotency_key' => $key, 'reverses_entry_id' => $reverses, 'total_minor' => $debits, 'posted_by' => $actor?->id,
            ]);
            DB::table('journal_lines')->insert(array_map(fn ($l) => [
                'organization_id' => $this->tenant->requireId(), 'entry_id' => $entry->id, 'account_id' => $accounts[$l[0]], 'facility_id' => $facilityId,
                'debit_minor' => $l[1] === 'debit' ? $l[2] : 0, 'credit_minor' => $l[1] === 'credit' ? $l[2] : 0,
            ], $lines));

            return $entry;
        });
    }

    /** Post the mirror image of an entry. Reversing the same entry twice is refused by a unique index. */
    public function reverse(JournalEntry $entry, string $key, string $description, ?User $actor): JournalEntry
    {
        $lines = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.organization_id', $this->tenant->requireId())->where('l.entry_id', $entry->id)
            ->get(['a.code', 'l.debit_minor', 'l.credit_minor'])
            ->map(fn ($l) => [$l->code, $l->debit_minor > 0 ? 'credit' : 'debit', (int) ($l->debit_minor ?: $l->credit_minor)])->all();

        return $this->post($entry->source_type, $entry->source_id, $key, $description, $lines, $entry->facility_id, $actor, $entry->id);
    }

    /** @return array<int, array{code:string,name:string,type:string,debit_minor:int,credit_minor:int}> */
    public function trialBalance(?array $facilityIds = null, ?string $from = null, ?string $to = null): array
    {
        $orgId = $this->tenant->requireId();
        $rows = DB::table('ledger_accounts as a')
            ->leftJoin('journal_lines as l', fn ($j) => $j->on('l.account_id', '=', 'a.id')->on('l.organization_id', '=', 'a.organization_id'))
            ->leftJoin('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('a.organization_id', $orgId)
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('l.facility_id', $facilityIds))
            ->when($from, fn ($q) => $q->where('e.posted_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('e.posted_at', '<=', $to))
            ->groupBy('a.code', 'a.name', 'a.type')->orderBy('a.code')
            ->selectRaw('a.code, a.name, a.type, coalesce(sum(l.debit_minor),0) as debit_minor, coalesce(sum(l.credit_minor),0) as credit_minor')
            ->get();

        return $rows->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'debit_minor' => (int) $r->debit_minor, 'credit_minor' => (int) $r->credit_minor])->all();
    }

    /** Net balance of one account, debit-positive. */
    public function balance(string $code): int
    {
        $r = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.organization_id', $this->tenant->requireId())->where('a.code', $code)
            ->selectRaw('coalesce(sum(l.debit_minor),0) as d, coalesce(sum(l.credit_minor),0) as c')->first();

        return (int) $r->d - (int) $r->c;
    }

    /** Entries whose lines do not balance or disagree with the stored total. Empty means the ledger is internally consistent. */
    public function verify(): array
    {
        return DB::table('journal_entries as e')->leftJoin('journal_lines as l', 'l.entry_id', '=', 'e.id')
            ->where('e.organization_id', $this->tenant->requireId())
            ->groupBy('e.id', 'e.total_minor')
            ->havingRaw('coalesce(sum(l.debit_minor),0) <> coalesce(sum(l.credit_minor),0) or coalesce(sum(l.debit_minor),0) <> e.total_minor')
            ->pluck('e.id')->all();
    }
}
