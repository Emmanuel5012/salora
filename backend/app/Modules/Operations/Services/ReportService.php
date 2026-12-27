<?php

namespace App\Modules\Operations\Services;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aggregate reports for a period, limited to the facilities the caller works at. They hold counts, durations and money, never a patient: there is no
 * per-person row in any of them. A report is a set of named sections, each a list of rows, so every one can be shown as a table or exported as CSV.
 *
 * Durations are in whole minutes or hours as stated; "average" means the arithmetic mean of the cases in the period; a section with no cases returns null
 * rather than 0 for an average. Periods are whole days of the hospital, not of the server, and include both end dates.
 *
 * A number says little by itself, so each report has `previous`: its main numbers for the same number of days just before. `over_time` has them day by day
 * (by week when the period is longer than two months, by month beyond half a year).
 */
class ReportService
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @param array<int,string>|null $facilityIds null = every facility of the organization */
    public function operations(Carbon $from, Carbon $to, ?array $facilityIds): array
    {
        $r = $this->range($from, $to);
        $org = $this->tenant->requireId();
        $f = fn ($q, string $col = 'facility_id') => $facilityIds === null ? $q : $q->whereIn($col, $facilityIds);

        $appointments = $f(DB::table('appointments')->where('organization_id', $org)->whereBetween('starts_at', $r))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $encounters = $f(DB::table('encounters')->where('organization_id', $org)->whereBetween('started_at', $r))->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
        $beds = $f(DB::table('beds')->where('organization_id', $org))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $bedTotal = (int) $beds->sum();
        $admitted = $f(DB::table('admissions')->where('organization_id', $org)->whereBetween('admitted_at', $r))->count();
        $discharged = $f(DB::table('admissions')->where('organization_id', $org)->whereBetween('discharged_at', $r))->get(['admitted_at', 'discharged_at', 'discharge_type']);
        $los = $discharged->filter(fn ($a) => $a->discharged_at)->map(fn ($a) => Carbon::parse($a->admitted_at)->diffInHours(Carbon::parse($a->discharged_at)));
        $ed = $f(DB::table('ed_visits')->where('organization_id', $org)->whereBetween('arrived_at', $r))->get(['status', 'triage_category', 'arrived_at', 'treatment_started_at']);
        $waits = $ed->filter(fn ($v) => $v->treatment_started_at)->map(fn ($v) => Carbon::parse($v->arrived_at)->diffInMinutes(Carbon::parse($v->treatment_started_at)));
        $cases = $f(DB::table('surgical_cases')->where('organization_id', $org)->whereBetween('scheduled_start', $r))->get(['status', 'actual_start', 'actual_end']);
        $surgeryMinutes = $cases->filter(fn ($c) => $c->status === 'completed' && $c->actual_start && $c->actual_end)->map(fn ($c) => Carbon::parse($c->actual_start)->diffInMinutes(Carbon::parse($c->actual_end)));

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'appointments_by_status' => $this->rows($appointments, 'status'),
            'encounters_by_type' => $this->rows($encounters, 'type'),
            'beds' => ['total' => $bedTotal, 'by_status' => $this->rows($beds, 'status'), 'occupancy_percent' => $bedTotal > 0 ? round(100 * (int) ($beds['occupied'] ?? 0) / max(1, $bedTotal - (int) ($beds['out_of_service'] ?? 0)), 1) : null],
            'admissions' => ['admitted' => $admitted, 'discharged' => $discharged->count(), 'discharges_by_type' => $this->rows($discharged->groupBy('discharge_type')->map->count(), 'type'),
                'average_length_of_stay_hours' => $los->isEmpty() ? null : round($los->avg(), 1)],
            'emergency' => ['visits' => $ed->count(), 'by_triage' => $this->rows($ed->groupBy('triage_category')->map->count(), 'triage'), 'by_outcome' => $this->rows($ed->groupBy('status')->map->count(), 'status'),
                'average_wait_to_treatment_minutes' => $waits->isEmpty() ? null : round($waits->avg(), 1)],
            'theatre' => ['cases' => $cases->count(), 'by_status' => $this->rows($cases->groupBy('status')->map->count(), 'status'), 'average_operation_minutes' => $surgeryMinutes->isEmpty() ? null : round($surgeryMinutes->avg(), 1)],
        ] + $this->compared($from, $to, [
            'appointments' => [fn () => $f(DB::table('appointments')->where('organization_id', $org)), 'starts_at'],
            'visits' => [fn () => $f(DB::table('encounters')->where('organization_id', $org)), 'started_at'],
            'admitted' => [fn () => $f(DB::table('admissions')->where('organization_id', $org)), 'admitted_at'],
            'emergency' => [fn () => $f(DB::table('ed_visits')->where('organization_id', $org)), 'arrived_at'],
            'operations' => [fn () => $f(DB::table('surgical_cases')->where('organization_id', $org)), 'scheduled_start'],
        ]);
    }

    public function clinical(Carbon $from, Carbon $to, ?array $facilityIds): array
    {
        $r = $this->range($from, $to);
        $org = $this->tenant->requireId();
        $f = fn ($q, string $col = 'facility_id') => $facilityIds === null ? $q : $q->whereIn($col, $facilityIds);
        $enc = fn () => $f(DB::table('encounters')->where('organization_id', $org)->whereBetween('started_at', $r))->select('id');

        $diagnoses = DB::table('encounter_diagnoses')->where('organization_id', $org)->whereIn('encounter_id', $enc())->where('status', 'active')->whereNotNull('code')
            ->selectRaw('code, max(description) as description, count(*) as n')->groupBy('code')->orderByDesc('n')->limit(15)->get();
        $referrals = DB::table('referrals')->where('organization_id', $org)->whereIn('encounter_id', $enc())->selectRaw('status, urgency, count(*) as n')->groupBy('status', 'urgency')->get();
        $prescriptions = DB::table('prescriptions')->where('organization_id', $org)->whereIn('encounter_id', $enc())->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $labItems = DB::table('lab_request_items as i')->join('lab_requests as q', 'q.id', '=', 'i.request_id')->where('i.organization_id', $org)->whereBetween('q.created_at', $r)
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('q.facility_id', $facilityIds))->where('i.status', '!=', 'cancelled')->get(['i.test_name', 'i.status', 'i.due_at', 'i.updated_at']);
        $verified = $labItems->where('status', 'verified');
        $late = $verified->filter(fn ($i) => $i->due_at && Carbon::parse($i->updated_at)->gt(Carbon::parse($i->due_at)))->count();

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'top_diagnoses' => $diagnoses->map(fn ($d) => ['code' => $d->code, 'description' => $d->description, 'count' => (int) $d->n])->all(),
            'referrals' => $referrals->map(fn ($x) => ['status' => $x->status, 'urgency' => $x->urgency, 'count' => (int) $x->n])->all(),
            'prescriptions_by_status' => $this->rows($prescriptions, 'status'),
            'laboratory' => ['tests_ordered' => $labItems->count(), 'tests_verified' => $verified->count(), 'verified_after_due_time' => $late,
                'top_tests' => $this->rows($labItems->groupBy('test_name')->map->count()->sortDesc()->take(10), 'test')],
        ] + $this->compared($from, $to, [
            'prescriptions' => [fn () => $f(DB::table('prescriptions as p')->join('encounters as e', 'e.id', '=', 'p.encounter_id')->where('p.organization_id', $org), 'e.facility_id'), 'e.started_at'],
            'referrals' => [fn () => $f(DB::table('referrals as x')->join('encounters as e', 'e.id', '=', 'x.encounter_id')->where('x.organization_id', $org), 'e.facility_id'), 'e.started_at'],
            'tests_ordered' => [fn () => $f(DB::table('lab_request_items as i')->join('lab_requests as q', 'q.id', '=', 'i.request_id')->where('i.organization_id', $org)->where('i.status', '!=', 'cancelled'), 'q.facility_id'), 'q.created_at'],
        ]);
    }

    public function finance(Carbon $from, Carbon $to, ?array $facilityIds): array
    {
        $r = $this->range($from, $to);
        $org = $this->tenant->requireId();
        $f = fn ($q, string $col = 'facility_id') => $facilityIds === null ? $q : $q->whereIn($col, $facilityIds);

        $invoices = $f(DB::table('invoices')->where('organization_id', $org)->where('status', 'issued')->whereBetween('issued_at', $r));
        $byCategory = DB::table('invoice_items')->where('organization_id', $org)->whereIn('invoice_id', (clone $invoices)->select('id'))->selectRaw('category, sum(line_total_minor) as total')->groupBy('category')->pluck('total', 'category');
        $payments = $f(DB::table('payments')->where('organization_id', $org)->whereBetween('received_at', $r))->selectRaw('method, sum(amount_minor) as total')->groupBy('method')->pluck('total', 'method');
        $refunds = DB::table('refunds as rf')->join('invoices as inv', 'inv.id', '=', 'rf.invoice_id')->where('rf.organization_id', $org)->where('rf.status', 'approved')->whereBetween('rf.decided_at', $r)
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('inv.facility_id', $facilityIds))->sum('rf.amount_minor');
        $claims = $f(DB::table('claims')->where('organization_id', $org)->whereBetween('created_at', $r))->selectRaw('status, count(*) as n, sum(claimed_minor) as claimed, sum(coalesce(approved_minor,0)) as approved, sum(settled_minor) as settled')->groupBy('status')->get();
        $otc = $f(DB::table('dispensations')->where('organization_id', $org)->where('type', 'otc')->whereBetween('created_at', $r))->get(['id', 'paid_minor']);
        $voided = DB::table('dispensation_voids')->where('organization_id', $org)->whereIn('dispensation_id', $otc->pluck('id'))->sum('refunded_minor');

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'currency' => 'NGN',
            'invoices' => ['issued' => (clone $invoices)->count(), 'invoiced_minor' => (int) (clone $invoices)->sum('total_minor')],
            'revenue_by_category_minor' => $this->rows($byCategory, 'category', 'total_minor'),
            'collected_by_method_minor' => $this->rows($payments, 'method', 'total_minor'),
            'collected_minor' => (int) $payments->sum(), 'refunded_minor' => (int) $refunds, 'net_collected_minor' => (int) $payments->sum() - (int) $refunds,
            'claims_by_status' => $claims->map(fn ($c) => ['status' => $c->status, 'count' => (int) $c->n, 'claimed_minor' => (int) $c->claimed, 'approved_minor' => (int) $c->approved, 'settled_minor' => (int) $c->settled])->all(),
            'pharmacy_counter_sales' => ['count' => $otc->count(), 'taken_minor' => (int) $otc->sum('paid_minor'), 'voided_refunded_minor' => (int) $voided],
        ] + $this->compared($from, $to, [
            'invoiced_minor' => [fn () => $f(DB::table('invoices')->where('organization_id', $org)->where('status', 'issued')), 'issued_at', 'total_minor'],
            'collected_minor' => [fn () => $f(DB::table('payments')->where('organization_id', $org)), 'received_at', 'amount_minor'],
            'refunded_minor' => [fn () => $f(DB::table('refunds as rf')->join('invoices as inv', 'inv.id', '=', 'rf.invoice_id')->where('rf.organization_id', $org)->where('rf.status', 'approved'), 'inv.facility_id'), 'rf.decided_at', 'rf.amount_minor'],
        ]);
    }

    /** The days are those of the calendar the caller sent (the hospital's), the moments are as the database keeps them. @return array{0: Carbon, 1: Carbon} */
    private function range(Carbon $from, Carbon $to): array
    {
        return [$this->stored($from->copy()->startOfDay()), $this->stored($to->copy()->endOfDay())];
    }

    private function stored(Carbon $moment): Carbon
    {
        return $moment->setTimezone(config('app.timezone'));
    }

    /**
     * The main numbers for the days just before, and how they went over time.
     *
     * @param  array<string, array{0: callable(): \Illuminate\Database\Query\Builder, 1: string, 2?: string}>  $numbers  what is counted: the rows, the column that says when, and the column to add up (without one, the rows are counted)
     */
    private function compared(Carbon $from, Carbon $to, array $numbers): array
    {
        $days = (int) round($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1;
        $before = [$from->copy()->subDays($days), $from->copy()->subDay()];
        $steps = $this->steps($from, $to, $days);
        $previous = ['from' => $before[0]->toDateString(), 'to' => $before[1]->toDateString()];
        $over = array_map(fn (array $s) => ['from' => $s[0]->toDateString(), 'to' => $s[1]->toDateString()], $steps);
        foreach ($numbers as $name => $number) {
            // One question for all of them: a year of a busy hospital is far too many rows to fetch and count here.
            $found = $this->perStep($number, [$before, ...$steps]);
            $previous[$name] = array_shift($found);
            foreach ($found as $i => $n) {
                $over[$i][$name] = $n;
            }
        }

        return ['previous' => $previous, 'over_time' => $over];
    }

    /** @return array<int, array{0: Carbon, 1: Carbon}> first and last day of each step */
    private function steps(Carbon $from, Carbon $to, int $days): array
    {
        $steps = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day = $last->copy()->addDay()) {
            $last = match (true) {
                $days <= 62 => $day->copy(),
                $days <= 183 => $day->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay(),
                default => $day->copy()->endOfMonth()->startOfDay(),
            };
            $last = $last->gt($to) ? $to->copy()->startOfDay() : $last;
            $steps[] = [$day->copy(), $last->copy()];
        }

        return $steps;
    }

    /** @return array<int, int> one number for each pair of days */
    private function perStep(array $number, array $steps): array
    {
        [$rows, $when, $sum] = [...$number, null];
        $q = $rows();
        [$when, $sum] = [$q->getGrammar()->wrap($when), $sum ? $q->getGrammar()->wrap($sum) : '1'];
        foreach ($steps as $i => $step) {
            [$a, $b] = $this->range(...$step);
            $q->selectRaw("sum(case when {$when} between ? and ? then {$sum} else 0 end) as s{$i}", [$a->toDateTimeString(), $b->toDateTimeString()]);
        }
        $row = (array) $q->where(fn ($w) => $w->whereBetween($number[1], [$this->range(...$steps[0])[0], $this->range(...end($steps))[1]]))->first();

        return array_map(fn (int $i) => (int) ($row["s{$i}"] ?? 0), array_keys($steps));
    }

    /** @return array<int, array<string, mixed>> */
    private function rows($map, string $key, string $value = 'count'): array
    {
        return collect($map)->map(fn ($n, $k) => [$key => $k === '' || $k === null ? 'unknown' : (string) $k, $value => is_numeric($n) ? $n + 0 : $n])->values()->all();
    }
}
