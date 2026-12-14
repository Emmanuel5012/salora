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
 * rather than 0 for an average. Periods are whole days in the server time zone and include both end dates.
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
        ];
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
        ];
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
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Carbon $from, Carbon $to): array
    {
        return [$from->copy()->startOfDay(), $to->copy()->endOfDay()];
    }

    /** @return array<int, array<string, mixed>> */
    private function rows($map, string $key, string $value = 'count'): array
    {
        return collect($map)->map(fn ($n, $k) => [$key => $k === '' || $k === null ? 'unknown' : (string) $k, $value => is_numeric($n) ? $n + 0 : $n])->values()->all();
    }
}
