<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\ClaimSettlement;
use App\Modules\Finance\Models\Insurer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\PatientPolicy;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Batch recording of what an insurer reports back, from a file the insurer sent (CSV) or rows typed or posted by staff. Nothing is read from or sent to an
 * insurer: it is the same adjudicate and settle steps staff already do one claim at a time, done in bulk, with a preview that shows exactly what would
 * happen and which rows are refused. Each row stands alone: a bad row does not stop the others. Claims made of lines cannot take part, because their
 * decisions are per line.
 *
 * CSV columns (header required): claim_number, approved_minor, paid_minor, reference, rejection_reason, authorization_code.
 * The submission export is the other direction: the claims to send, as a file, for upload on the insurer's own portal.
 */
class RemittanceService
{
    public const MAX_ROWS = 500;

    public function __construct(private readonly TenantContext $tenant, private readonly InsuranceService $insurance) {}

    /** @return array<int, array<string, string>> */
    public function parseCsv(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', trim($text)) ?: [];
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), str_getcsv(array_shift($lines) ?? ''));
        foreach (['claim_number'] as $required) {
            if (! in_array($required, $header, true)) {
                throw new FinanceException('bad_file', "The file needs a header row with a '{$required}' column.", 422);
            }
        }
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            $rows[] = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{rows: array<int, array<string, mixed>>, valid: int, refused: int}
     */
    public function preview(array $rows, ?array $facilityIds): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new FinanceException('too_many_rows', 'A remittance can hold at most '.self::MAX_ROWS.' rows.', 422);
        }
        $out = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $out[] = $this->plan($i + 1, $row, $facilityIds, $seen);
        }

        return ['rows' => $out, 'valid' => count(array_filter($out, fn ($r) => $r['problems'] === [])), 'refused' => count(array_filter($out, fn ($r) => $r['problems'] !== []))];
    }

    /** @return array{applied: int, failed: int, rows: array<int, array<string, mixed>>} */
    public function apply(array $rows, ?array $facilityIds, User $actor): array
    {
        $plan = $this->preview($rows, $facilityIds);
        $applied = 0;
        $failed = 0;
        foreach ($plan['rows'] as &$r) {
            if ($r['problems'] !== []) {
                $failed++;
                $r['result'] = 'refused';

                continue;
            }
            try {
                DB::transaction(function () use ($r, $actor) {
                    $claim = Claim::query()->where('number', $r['claim_number'])->firstOrFail();
                    if ($r['approve'] !== null) {
                        $this->insurance->adjudicate($claim->id, $r['approve']['approved_minor'], $r['approve']['authorization_code'], $r['approve']['rejection_reason'], $actor);
                    }
                    if ($r['settle'] !== null) {
                        $this->insurance->settle($claim->id, $r['settle']['amount_minor'], $r['settle']['reference'], $actor);
                    }
                });
                $r['result'] = 'applied';
                $applied++;
            } catch (FinanceException $e) {
                $r['result'] = 'failed';
                $r['problems'][] = ['code' => $e->errorCode, 'message' => $e->getMessage()];
                $failed++;
            }
        }
        unset($r);

        return ['applied' => $applied, 'failed' => $failed, 'rows' => $plan['rows']];
    }

    /**
     * The claims to send to an insurer, as CSV (formula-neutralized). The member number is the full number: the insurer cannot match the claim without it.
     *
     * @param  array<int,string>|null  $facilityIds
     */
    public function exportCsv(string $insurerId, string $status, ?array $facilityIds): array
    {
        $claims = Claim::query()->where('insurer_id', $insurerId)->where('status', $status)->when($facilityIds !== null, fn ($q) => $q->whereIn('facility_id', $facilityIds))->orderBy('number')->limit(1000)->get();
        $insurer = Insurer::query()->find($insurerId);
        $policies = PatientPolicy::query()->whereIn('id', $claims->pluck('policy_id'))->get()->keyBy('id');
        $patients = Patient::query()->whereIn('id', $claims->pluck('patient_id'))->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', $claims->pluck('invoice_id'))->get()->keyBy('id');
        $lineCounts = DB::table('claim_lines')->whereIn('claim_id', $claims->pluck('id'))->selectRaw('claim_id, count(*) as n')->groupBy('claim_id')->pluck('n', 'claim_id');

        $rows = [['claim_number', 'insurer_code', 'member_number', 'patient_mrn', 'patient_name', 'invoice_number', 'invoice_date', 'claimed_minor', 'authorization_code', 'lines']];
        foreach ($claims as $c) {
            $p = $patients[$c->patient_id] ?? null;
            $rows[] = [$c->number, $insurer?->code, (string) ($policies[$c->policy_id]->member_number ?? ''), $p?->mrn, $p ? trim($p->first_name.' '.$p->last_name) : '', $invoices[$c->invoice_id]->number ?? '',
                $invoices[$c->invoice_id]->issued_at?->toDateString() ?? '', (string) $c->claimed_minor, (string) ($c->authorization_code ?? ''), (string) ($lineCounts[$c->id] ?? 0)];
        }
        $safe = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', $safe($v)).'"', $row))."\n";
        }

        return ['csv' => $csv, 'count' => $claims->count()];
    }

    // ------------------------------------------------------------ planning one row

    /** @param array<string, bool> $seen references already used in this file */
    private function plan(int $n, array $row, ?array $facilityIds, array &$seen): array
    {
        $number = trim((string) ($row['claim_number'] ?? ''));
        $out = ['row' => $n, 'claim_number' => $number, 'approve' => null, 'settle' => null, 'problems' => []];
        $problem = function (string $code, string $message) use (&$out) {
            $out['problems'][] = ['code' => $code, 'message' => $message];
        };

        $claim = $number === '' ? null : Claim::query()->where('number', $number)->when($facilityIds !== null, fn ($q) => $q->whereIn('facility_id', $facilityIds))->first();
        if (! $claim) {
            $problem('claim_not_found', 'No claim with that number.');

            return $out;
        }
        if (DB::table('claim_lines')->where('organization_id', $claim->organization_id)->where('claim_id', $claim->id)->exists()) {
            $problem('lines_claim', 'This claim is made of lines; decide it line by line.');

            return $out;
        }
        $approved = $this->money($row['approved_minor'] ?? null);
        $paid = $this->money($row['paid_minor'] ?? null);
        $reference = trim((string) ($row['reference'] ?? ''));
        if ($approved === -1 || $paid === -1) {
            $problem('invalid_amount', 'Amounts must be whole numbers of minor units (kobo).');

            return $out;
        }
        $status = $claim->status;
        $outstandingAfter = null;

        if ($status === 'submitted') {
            if ($approved === null) {
                $problem('approved_required', 'The claim is waiting for a decision: give approved_minor.');
            } elseif ($approved > (int) $claim->claimed_minor) {
                $problem('invalid_approved_amount', 'Approved is more than was claimed ('.$claim->claimed_minor.').');
            } elseif ($approved < (int) $claim->claimed_minor && trim((string) ($row['rejection_reason'] ?? '')) === '') {
                $problem('rejection_reason_required', 'Say why part or all of the claim was not approved.');
            } else {
                $out['approve'] = ['approved_minor' => $approved, 'authorization_code' => trim((string) ($row['authorization_code'] ?? '')) ?: null, 'rejection_reason' => trim((string) ($row['rejection_reason'] ?? '')) ?: null];
                $outstandingAfter = $approved;
                $status = $approved === 0 ? 'rejected' : 'adjudicated';
            }
        } elseif ($status === 'adjudicated') {
            $outstandingAfter = (int) $claim->approved_minor - (int) $claim->settled_minor;
        } elseif ($paid !== null && $paid > 0) {
            $problem('claim_not_payable', "A {$status} claim cannot take a payment.");
        } elseif ($approved !== null) {
            $problem('claim_not_submitted', "A {$status} claim is not waiting for a decision.");
        }

        if ($paid !== null && $paid > 0 && $out['problems'] === []) {
            if ($status !== 'adjudicated') {
                $problem('claim_not_payable', 'Nothing is payable on this claim (it was not approved).');
            } elseif ($paid > (int) $outstandingAfter) {
                $problem('invalid_settlement_amount', "The payment is more than the approved amount still unpaid ({$outstandingAfter}).");
            } elseif (strlen($reference) < 3) {
                $problem('reference_required', 'Give the remittance reference (at least 3 characters).');
            } elseif (isset($seen[$number.'|'.$reference]) || ClaimSettlement::query()->where('claim_id', $claim->id)->where('reference', $reference)->exists()) {
                $problem('duplicate_settlement', 'This remittance reference was already recorded for the claim.');
            } else {
                $seen[$number.'|'.$reference] = true;
                $out['settle'] = ['amount_minor' => $paid, 'reference' => $reference];
            }
        }
        if ($out['problems'] === [] && $out['approve'] === null && $out['settle'] === null) {
            $problem('nothing_to_do', 'The row changes nothing.');
        }

        return $out;
    }

    private function money(mixed $v): ?int
    {
        if ($v === null || trim((string) $v) === '') {
            return null;
        }

        return ctype_digit(trim((string) $v)) ? (int) $v : -1;
    }
}
