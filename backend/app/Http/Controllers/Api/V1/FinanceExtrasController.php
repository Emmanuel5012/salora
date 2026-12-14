<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Finance\Models\Insurer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceItem;
use App\Modules\Finance\Services\BillingService;
use App\Modules\Finance\Services\CreditNoteService;
use App\Modules\Finance\Services\DepositService;
use App\Modules\Finance\Services\RemittanceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Credit notes, patient deposits, per-payer price lists, and batch remittance import / submission export. */
class FinanceExtrasController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly CreditNoteService $creditNotes,
        private readonly DepositService $deposits,
        private readonly RemittanceService $remittance,
        private readonly AuditLogger $audit,
    ) {}

    private function invoice(string $id): Invoice
    {
        $i = Invoice::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($i->facility_id), 404);

        return $i;
    }

    // ------------------------------------------------------------ credit notes

    public function issueCreditNote(Request $request, string $invoiceId): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoice($invoiceId);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500'], 'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.invoice_item_id' => ['required', 'string', 'size:26'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000']]);

        return response()->json(['data' => $this->creditNotes->issue($invoice->id, $data['lines'], $data['reason'], $request->user())], 201);
    }

    public function creditNotes(string $invoiceId): JsonResponse
    {
        abort_unless(Gate::any(['billing.view', 'billing.manage']), 403);
        $invoice = $this->invoice($invoiceId);

        return response()->json(['data' => DB::table('credit_notes')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->id)->orderBy('issued_at')->pluck('id')->map(fn ($id) => $this->creditNotes->present($id))]);
    }

    public function showCreditNote(string $id): JsonResponse
    {
        abort_unless(Gate::any(['billing.view', 'billing.manage']), 403);
        $note = $this->creditNotes->present($id);
        abort_unless($this->tenant->membership()->canAccessFacility($note['facility_id']), 404);

        return response()->json(['data' => $note]);
    }

    // ------------------------------------------------------------ deposits

    public function receiveDeposit(Request $request): JsonResponse
    {
        Gate::authorize('payments.take');
        $key = (string) $request->header('Idempotency-Key');
        if (strlen($key) < 8 || strlen($key) > 80) {
            return response()->json(['error' => ['code' => 'idempotency_key_required', 'message' => 'Send an Idempotency-Key header (8 to 80 characters) so a retried request cannot take the money twice.']], 422);
        }
        $data = $request->validate(['patient_id' => ['required', 'string', 'size:26'], 'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'], 'method' => ['required', Rule::in(DepositService::METHODS)], 'reference' => ['nullable', 'string', 'max:100']]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        [$deposit, $replay] = $this->deposits->receive($data['patient_id'], $data['facility_id'], $data['amount_minor'], $data['method'], $data['reference'] ?? null, $key, $request->user());

        return response()->json(['data' => $deposit], $replay ? 200 : 201);
    }

    public function deposits(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['payments.take', 'billing.view']), 403);
        $patient = $request->validate(['patient_id' => ['required', 'string', 'size:26']])['patient_id'];
        $q = DB::table('patient_deposits')->where('organization_id', $this->tenant->id())->where('patient_id', $patient)->orderByDesc('received_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('facility_id', $ids);
        }

        return response()->json(['data' => $q->limit(100)->pluck('id')->map(fn ($id) => $this->deposits->present($id))]);
    }

    public function applyDeposit(Request $request, string $id): JsonResponse
    {
        Gate::authorize('payments.take');
        $this->depositOr404($id);
        $data = $request->validate(['invoice_id' => ['required', Rule::exists('invoices', 'id')->where('organization_id', $this->tenant->id())], 'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000']]);
        $this->invoice($data['invoice_id']);

        return response()->json(['data' => $this->deposits->apply($id, $data['invoice_id'], $data['amount_minor'], $request->user())], 201);
    }

    public function refundDeposit(Request $request, string $id): JsonResponse
    {
        Gate::authorize('refunds.approve');
        $this->depositOr404($id);
        $data = $request->validate(['method' => ['required', Rule::in(DepositService::METHODS)], 'reference' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->deposits->refundRemainder($id, $data['method'], $data['reference'] ?? null, $request->user())]);
    }

    private function depositOr404(string $id): void
    {
        $facility = DB::table('patient_deposits')->where('organization_id', $this->tenant->id())->where('id', $id)->value('facility_id');
        abort_if($facility === null, 404);
        abort_unless($this->tenant->membership()->canAccessFacility($facility), 404);
    }

    // ------------------------------------------------------------ per-payer price lists

    public function insurerPrices(string $insurerId): JsonResponse
    {
        abort_unless(Gate::any(['insurance.manage', 'billing.view']), 403);
        $insurer = Insurer::query()->findOrFail($insurerId);

        return response()->json(['data' => DB::table('insurer_service_prices as p')->join('billable_services as s', 's.id', '=', 'p.service_id')->where('p.organization_id', $this->tenant->id())->where('p.insurer_id', $insurer->id)
            ->orderBy('s.name')->get(['p.service_id', 's.code', 's.name', 'p.price_minor', 's.price_minor as standard_price_minor'])]);
    }

    /** Set (or replace) the prices this payer agreed for services. A service not listed keeps its standard price. */
    public function setInsurerPrices(Request $request, string $insurerId): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $insurer = Insurer::query()->findOrFail($insurerId);
        $org = $this->tenant->id();
        $data = $request->validate(['prices' => ['required', 'array', 'min:1', 'max:500'], 'prices.*.service_id' => ['required', Rule::exists('billable_services', 'id')->where('organization_id', $org)],
            'prices.*.price_minor' => ['required', 'integer', 'min:1', 'max:100000000000']]);
        DB::transaction(function () use ($data, $insurer, $org) {
            foreach ($data['prices'] as $p) {
                DB::table('insurer_service_prices')->updateOrInsert(['organization_id' => $org, 'insurer_id' => $insurer->id, 'service_id' => $p['service_id']],
                    ['id' => DB::table('insurer_service_prices')->where('organization_id', $org)->where('insurer_id', $insurer->id)->where('service_id', $p['service_id'])->value('id') ?? (string) \Illuminate\Support\Str::ulid(),
                        'price_minor' => $p['price_minor'], 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $this->audit->record('insurer.prices_set', ['entity_type' => 'insurer', 'entity_id' => $insurer->id, 'changes' => ['count' => count($data['prices'])]]);

        return $this->insurerPrices($insurerId);
    }

    /** Price a DRAFT invoice from a payer's list (or back to standard with insurer_id null). Service lines already on it are re-priced; lab, imaging and pharmacy lines keep the price they were given. */
    public function setInvoicePriceList(Request $request, string $invoiceId): JsonResponse
    {
        Gate::authorize('billing.manage');
        $invoice = $this->invoice($invoiceId);
        $data = $request->validate(['insurer_id' => ['nullable', Rule::exists('insurers', 'id')->where('organization_id', $this->tenant->id())]]);
        $out = DB::transaction(function () use ($invoice, $data) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'draft') {
                throw new FinanceException('invoice_not_draft', 'Only a draft invoice can be re-priced.', 409);
            }
            $invoice->price_list_insurer_id = $data['insurer_id'] ?? null;
            $invoice->save();
            foreach (InvoiceItem::query()->where('invoice_id', $invoice->id)->where('source_type', 'service')->get() as $item) {
                $service = BillableService::query()->find($item->source_id);
                if (! $service) {
                    continue;
                }
                $price = $invoice->price_list_insurer_id ? DB::table('insurer_service_prices')->where('organization_id', $invoice->organization_id)->where('insurer_id', $invoice->price_list_insurer_id)->where('service_id', $service->id)->value('price_minor') : null;
                $unit = (int) ($price ?? $service->price_minor);
                $item->forceFill(['unit_price_minor' => $unit, 'line_total_minor' => BillingService::lineTotal((string) $item->quantity, $unit)])->save();
            }

            return app(BillingService::class)->recalculate($invoice->id);
        });

        return response()->json(['data' => ['invoice_id' => $out->id, 'price_list_insurer_id' => $out->price_list_insurer_id, 'subtotal_minor' => $out->subtotal_minor, 'total_minor' => $out->total_minor]]);
    }

    // ------------------------------------------------------------ remittance and submission file

    public function remittancePreview(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');

        return response()->json(['data' => $this->remittance->preview($this->rows($request), $this->tenant->membership()->accessibleFacilityIds())]);
    }

    public function remittanceApply(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $result = $this->remittance->apply($this->rows($request), $this->tenant->membership()->accessibleFacilityIds(), $request->user());
        $this->audit->record('remittance.applied', ['entity_type' => 'remittance', 'entity_id' => 'batch', 'changes' => ['applied' => $result['applied'], 'failed' => $result['failed']]]);

        return response()->json(['data' => $result]);
    }

    /** The claims to send an insurer, as a CSV file. Audited, because it carries full member numbers. */
    public function submissionExport(Request $request): Response
    {
        Gate::authorize('insurance.manage');
        $f = $request->validate(['insurer_id' => ['required', Rule::exists('insurers', 'id')->where('organization_id', $this->tenant->id())], 'status' => ['sometimes', Rule::in(['draft', 'submitted'])]]);
        $out = $this->remittance->exportCsv($f['insurer_id'], $f['status'] ?? 'draft', $this->tenant->membership()->accessibleFacilityIds());
        $this->audit->record('claims.exported', ['entity_type' => 'insurer', 'entity_id' => $f['insurer_id'], 'changes' => ['claims' => $out['count'], 'status' => $f['status'] ?? 'draft']]);

        return response($out['csv'], 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="claims-'.now()->toDateString().'.csv"']);
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(Request $request): array
    {
        $request->validate(['file' => ['sometimes', 'file', 'max:1024', 'mimetypes:text/csv,text/plain,application/csv'], 'rows' => ['sometimes', 'array', 'max:500']]);
        if ($request->hasFile('file')) {
            return $this->remittance->parseCsv((string) file_get_contents($request->file('file')->getRealPath()));
        }
        abort_unless($request->has('rows'), 422, 'Send a CSV file or a list of rows.');

        return $request->input('rows');
    }
}
