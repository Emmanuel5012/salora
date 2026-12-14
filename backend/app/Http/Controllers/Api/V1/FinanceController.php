<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceItem;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentIntent;
use App\Modules\Finance\Models\Refund;
use App\Modules\Finance\Services\ReceiptService;
use App\Modules\Finance\Services\BillingService;
use App\Modules\Finance\Services\FinanceReportService;
use App\Modules\Finance\Services\LedgerService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant, private readonly BillingService $billing, private readonly PaymentService $payments,
        private readonly FinanceReportService $reports, private readonly LedgerService $ledger,
    ) {}

    // ---------------------------------------------------------------- catalogue

    public function services(): JsonResponse
    {
        abort_unless(Gate::any(['billing.view', 'billing.manage']), 403);

        return response()->json(['data' => BillableService::query()->orderBy('name')->get()]);
    }

    public function createService(Request $request): JsonResponse
    {
        Gate::authorize('billing.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]+$/', Rule::unique('billable_services', 'code')->where('organization_id', $this->tenant->id())],
            'name' => ['required', 'string', 'max:255'], 'category' => ['required', Rule::in(['consultation', 'procedure', 'bed', 'other'])],
            'price_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ]);

        return response()->json(['data' => BillableService::query()->create($data)->refresh()], 201);
    }

    public function updateService(Request $request, string $id): JsonResponse
    {
        Gate::authorize('billing.manage');
        $service = BillableService::query()->findOrFail($id);
        $service->update($request->validate(['name' => ['sometimes', 'string', 'max:255'], 'price_minor' => ['sometimes', 'integer', 'min:1', 'max:100000000000'], 'is_active' => ['sometimes', 'boolean']]));

        return response()->json(['data' => $service->refresh()]);
    }

    // ---------------------------------------------------------------- invoices

    public function invoices(Request $request): JsonResponse
    {
        Gate::authorize('billing.view');
        $f = $request->validate(['patient_id' => ['nullable', 'string', 'size:26'], 'status' => ['nullable', Rule::in(['draft', 'issued', 'void'])], 'facility_id' => ['nullable', 'string', 'size:26'], 'unpaid' => ['nullable', 'boolean']]);
        $q = Invoice::query()->latest('id');
        $this->limit($q, 'facility_id');
        foreach (['patient_id', 'status', 'facility_id'] as $col) {
            isset($f[$col]) && $q->where($col, $f[$col]);
        }
        if (! empty($f['unpaid'])) {
            $q->where('status', 'issued')->whereRaw('total_minor - credited_minor - paid_minor - insurer_minor > 0');
        }

        $rows = $q->limit(100)->get();
        // Name and MRN only, as the invoice detail already shows to anyone who may view billing (one lookup, not one per row).
        $people = Patient::query()->whereIn('id', $rows->pluck('patient_id'))->get()->mapWithKeys(fn ($p) => [$p->id => ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName()]]);

        return response()->json(['data' => $rows->map(fn ($i) => $this->present($i) + ['patient' => $people[$i->patient_id] ?? null])]);
    }

    public function createInvoice(Request $request): JsonResponse
    {
        Gate::authorize('billing.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $org)],
            'patient_id' => ['required', Rule::exists('patients', 'id')->where('organization_id', $org)],
            'encounter_id' => ['nullable', Rule::exists('encounters', 'id')->where('organization_id', $org)],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        if (! empty($data['encounter_id'])) {
            abort_unless(DB::table('encounters')->where('organization_id', $org)->where('id', $data['encounter_id'])->where('patient_id', $data['patient_id'])->where('facility_id', $data['facility_id'])->exists(), 422, 'The encounter does not belong to this patient at this facility.');
        }

        return response()->json(['data' => $this->present($this->billing->create($data['facility_id'], $data['patient_id'], $data['encounter_id'] ?? null, $request->user()), true)], 201);
    }

    public function showInvoice(string $id): JsonResponse
    {
        Gate::authorize('billing.view');

        return response()->json(['data' => $this->present($this->invoiceOr404($id), true)]);
    }

    public function addItem(Request $request, string $id): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoiceOr404($id);
        $data = $request->validate([
            'type' => ['required', Rule::in(['service', 'manual', 'lab_request_item', 'imaging_request', 'dispensation_item'])],
            'source_id' => ['required_unless:type,manual', 'nullable', 'string', 'size:26'],
            'quantity' => ['nullable', 'string', 'regex:/^\d{1,11}(\.\d{1,3})?$/'],
            'description' => ['required_if:type,manual', 'nullable', 'string', 'max:255'],
            'category' => ['required_if:type,manual', 'nullable', Rule::in(['consultation', 'lab', 'imaging', 'pharmacy', 'procedure', 'bed', 'other'])],
            'unit_price_minor' => ['required_if:type,manual', 'nullable', 'integer', 'min:1', 'max:100000000000'],
        ]);
        $updated = match ($data['type']) {
            'service' => $this->billing->addService($invoice->id, $data['source_id'], $data['quantity'] ?? '1'),
            'manual' => $this->billing->addManual($invoice->id, $data['description'], $data['category'], $data['quantity'] ?? '1', $data['unit_price_minor'], $request->user()),
            default => $this->billing->addCharge($invoice->id, $data['type'], $data['source_id']),
        };

        return response()->json(['data' => $this->present($updated, true)], 201);
    }

    public function removeItem(string $id, string $itemId): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoiceOr404($id);

        return response()->json(['data' => $this->present($this->billing->removeItem($invoice->id, $itemId), true)]);
    }

    public function discount(Request $request, string $id): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoiceOr404($id);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:0', 'max:100000000000'], 'reason' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->present($this->billing->setDiscount($invoice->id, $data['amount_minor'], $data['reason'] ?? null, $request->user()), true)]);
    }

    public function issue(Request $request, string $id): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoiceOr404($id);

        return response()->json(['data' => $this->present($this->billing->issue($invoice->id, $request->user()), true)]);
    }

    public function void(Request $request, string $id): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoiceOr404($id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        return response()->json(['data' => $this->present($this->billing->void($invoice->id, $data['reason'], $request->user()), true)]);
    }

    // ---------------------------------------------------------------- payments

    public function pay(Request $request, string $id): JsonResponse
    {
        Gate::authorize('payments.take');
        $invoice = $this->invoiceOr404($id);
        $data = $request->validate(['method' => ['required', Rule::in(PaymentService::METHODS)], 'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'], 'reference' => ['nullable', 'string', 'max:100']]);
        $key = (string) $request->header('Idempotency-Key');
        if (! preg_match('/^[A-Za-z0-9_.:-]{8,80}$/', $key)) {
            throw new FinanceException('idempotency_key_required', 'Send an Idempotency-Key header (8-80 letters, digits, - _ . :) so a retry cannot charge twice.', 422);
        }
        [$payment, $replay] = $this->payments->record($invoice->id, $data['method'], $data['amount_minor'], $data['reference'] ?? null, $key, $request->user());

        return response()->json(['data' => $payment, 'replayed' => $replay], $replay ? 200 : 201);
    }

    public function listPayments(Request $request): JsonResponse
    {
        Gate::authorize('billing.view');
        $f = $request->validate(['invoice_id' => ['nullable', 'string', 'size:26'], 'patient_id' => ['nullable', 'string', 'size:26']]);
        $q = Payment::query()->latest('id');
        $this->limit($q, 'facility_id');
        isset($f['invoice_id']) && $q->where('invoice_id', $f['invoice_id']);
        isset($f['patient_id']) && $q->where('patient_id', $f['patient_id']);

        return response()->json(['data' => $q->limit(100)->get()]);
    }

    public function createIntent(Request $request, string $id): JsonResponse
    {
        Gate::authorize('payments.take');
        $invoice = $this->invoiceOr404($id);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000']]);
        $gateway = (string) config('salora.finance.gateway');

        return response()->json(['data' => $this->payments->createIntent($invoice->id, $data['amount_minor'], $gateway, $request->user())], 201);
    }

    public function intents(string $id): JsonResponse
    {
        Gate::authorize('billing.view');
        $invoice = $this->invoiceOr404($id);

        return response()->json(['data' => PaymentIntent::query()->where('invoice_id', $invoice->id)->latest('id')->get()]);
    }

    public function cancelIntent(Request $request, string $id): JsonResponse
    {
        Gate::authorize('payments.take');
        $intent = $this->intentOr404($id);

        return response()->json(['data' => $this->payments->cancelIntent($intent->id, $request->user())]);
    }

    public function resolveIntent(Request $request, string $id): JsonResponse
    {
        Gate::authorize('refunds.approve');
        $intent = $this->intentOr404($id);
        $data = $request->validate(['action' => ['required', Rule::in(['apply', 'dismiss'])], 'note' => ['required', 'string', 'min:10', 'max:250']]);

        return response()->json(['data' => $this->payments->resolveIntent($intent->id, $data['action'], $data['note'], $request->user())]);
    }

    // ---------------------------------------------------------------- refunds

    public function requestRefund(Request $request, string $paymentId): JsonResponse
    {
        Gate::authorize('payments.take');
        $payment = Payment::query()->findOrFail($paymentId);
        abort_unless($this->tenant->membership()->canAccessFacility($payment->facility_id), 404);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);

        return response()->json(['data' => $this->payments->requestRefund($payment->id, $data['amount_minor'], $data['reason'], $request->user())], 201);
    }

    public function refunds(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['billing.view', 'refunds.approve']), 403);
        $f = $request->validate(['status' => ['nullable', Rule::in(['requested', 'approved', 'rejected'])], 'payout' => ['nullable', Rule::in(['pending', 'paid'])]]);
        $q = Refund::query()->latest('id')->whereIn('invoice_id', $this->visibleInvoiceIds());
        isset($f['status']) && $q->where('status', $f['status']);
        // Approved before payouts were tracked counts as still to be confirmed.
        if (($f['payout'] ?? null) === 'pending') {
            $q->where('status', 'approved')->where(fn ($w) => $w->whereNull('payout_status')->orWhere('payout_status', 'pending'));
        } elseif (($f['payout'] ?? null) === 'paid') {
            $q->where('payout_status', 'paid');
        }

        return response()->json(['data' => $q->limit(100)->get()]);
    }

    /** Someone hands the money back and records it here. Needs the cashier's permission, not the approver's. */
    public function payoutRefund(Request $request, string $id): JsonResponse
    {
        Gate::authorize('payments.take');
        $refund = Refund::query()->whereIn('invoice_id', $this->visibleInvoiceIds())->findOrFail($id);
        $data = $request->validate(['method' => ['required', Rule::in(PaymentService::PAYOUT_METHODS)], 'reference' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->payments->recordPayout($refund->id, $data['method'], $data['reference'] ?? null, $request->user())]);
    }

    public function paymentReceipt(string $id, ReceiptService $receipts): JsonResponse
    {
        Gate::authorize('billing.view');
        $payment = Payment::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($payment->facility_id), 404);

        return response()->json(['data' => $receipts->forPayment($payment)]);
    }

    public function refundReceipt(string $id, ReceiptService $receipts): JsonResponse
    {
        Gate::authorize('billing.view');
        $refund = Refund::query()->whereIn('invoice_id', $this->visibleInvoiceIds())->findOrFail($id);

        return response()->json(['data' => $receipts->forRefund($refund)]);
    }

    public function decideRefund(Request $request, string $id): JsonResponse
    {
        Gate::authorize('refunds.approve');
        $refund = Refund::query()->whereIn('invoice_id', $this->visibleInvoiceIds())->findOrFail($id);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->payments->decideRefund($refund->id, $data['decision'] === 'approve', $data['note'] ?? null, $request->user())]);
    }

    // ---------------------------------------------------------------- reports (finance.reports)

    public function trialBalance(Request $request): JsonResponse
    {
        Gate::authorize('finance.reports');
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $rows = $this->ledger->trialBalance($this->tenant->membership()->accessibleFacilityIds(), $f['from'] ?? null, $this->endOf($f['to'] ?? null));

        return response()->json(['data' => $rows, 'totals' => ['debit_minor' => array_sum(array_column($rows, 'debit_minor')), 'credit_minor' => array_sum(array_column($rows, 'credit_minor'))]]);
    }

    public function aging(): JsonResponse
    {
        Gate::authorize('finance.reports');

        return response()->json(['data' => $this->reports->receivablesAging($this->tenant->membership()->accessibleFacilityIds())]);
    }

    public function collections(Request $request): JsonResponse
    {
        Gate::authorize('finance.reports');
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return response()->json(['data' => $this->reports->collections($this->tenant->membership()->accessibleFacilityIds(), $f['from'] ?? null, $this->endOf($f['to'] ?? null))]);
    }

    public function reconcile(): JsonResponse
    {
        Gate::authorize('finance.reports');
        abort_unless($this->tenant->membership()->accessibleFacilityIds() === null, 403, 'Reconciliation needs organization-wide access.');

        return response()->json(['data' => $this->reports->reconcile()]);
    }

    // ---------------------------------------------------------------- helpers

    private function intentOr404(string $id): PaymentIntent
    {
        $intent = PaymentIntent::query()->findOrFail($id);
        $this->invoiceOr404($intent->invoice_id);

        return $intent;
    }

    /** A date-only upper bound means 'through the end of that day'. */
    private function endOf(?string $to): ?string
    {
        return $to !== null && strlen($to) <= 10 ? \Carbon\Carbon::parse($to)->endOfDay()->toDateTimeString() : $to;
    }

    private function invoiceOr404(string $id): Invoice
    {
        $invoice = Invoice::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($invoice->facility_id), 404);

        return $invoice;
    }

    private function limit($query, string $column): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn($column, $ids);
        }
    }

    private function visibleInvoiceIds()
    {
        $q = Invoice::query()->select('id');
        $this->limit($q, 'facility_id');

        return $q;
    }

    private function present(Invoice $i, bool $detail = false): array
    {
        $out = $i->toArray() + ['balance_minor' => BillingService::balance($i),
            'payment_status' => $i->status !== 'issued' ? null : ((int) $i->paid_minor + (int) $i->insurer_minor + (int) $i->credited_minor >= (int) $i->total_minor ? 'paid' : ((int) $i->paid_minor + (int) $i->insurer_minor + (int) $i->credited_minor > 0 ? 'partial' : 'unpaid'))];
        if ($detail) {
            $patient = Patient::query()->find($i->patient_id);
            $out['patient'] = $patient ? ['id' => $patient->id, 'mrn' => $patient->mrn, 'name' => $patient->fullName()] : null;
            $out['items'] = InvoiceItem::query()->where('invoice_id', $i->id)->orderBy('id')->get();
            $out['payments'] = Payment::query()->where('invoice_id', $i->id)->orderBy('id')->get();
            $out['claims'] = Claim::query()->where('invoice_id', $i->id)->orderBy('id')->get();
        }

        return $out;
    }
}
