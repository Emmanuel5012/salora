<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Services\LedgerService;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class FinanceTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $accountant;

    private $accountant2;

    private $cashier;

    private $insOfficer;

    private $doctor;

    private $scientist;

    private $radiologist;

    private $pharmacist;

    private $boss;

    private $patient;

    private $other;     // a second patient

    private string $consult;

    private string $labTest;

    private string $xray;

    private string $ibuprofen;

    private string $shelf;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.lab.qc_required' => false]);
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Finance Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        foreach (['accountant' => 'Accountant', 'accountant2' => 'Accountant', 'cashier' => 'Cashier', 'insOfficer' => 'Insurance Officer', 'doctor' => 'Doctor',
            'scientist' => 'Laboratory Scientist', 'radiologist' => 'Radiologist', 'pharmacist' => 'Pharmacist'] as $prop => $role) {
            $this->$prop = $this->member($this->org, $role, [$this->f1->id]);
        }
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->other = $this->makePatient($this->org, $this->f1);

        $this->consult = $this->as($this->accountant)->postJson('/api/v1/billable-services', ['code' => 'CONSULT', 'name' => 'General consultation', 'category' => 'consultation', 'price_minor' => 500000])->assertCreated()->json('data.id');
        $this->labTest = $this->as($this->scientist)->postJson('/api/v1/lab-tests', ['code' => 'HB', 'name' => 'Haemoglobin', 'specimen_type' => 'blood', 'price_minor' => 150000])->assertCreated()->json('data.id');
        $this->xray = $this->as($this->radiologist)->postJson('/api/v1/imaging-services', ['code' => 'CXR', 'name' => 'Chest X-ray', 'modality' => 'xray', 'body_part' => 'chest', 'price_minor' => 800000])->assertCreated()->json('data.id');
        $this->shelf = $this->as($this->pharmacist)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->json('data.id');
        $this->ibuprofen = $this->as($this->pharmacist)->postJson('/api/v1/medications', ['code' => 'IBU400', 'generic_name' => 'Ibuprofen', 'form' => 'tablet', 'strength' => '400 mg', 'requires_prescription' => false, 'sale_price_minor' => 15000])->assertCreated()->json('data.id');
        $this->inTenant($this->org, function () {
            $item = InventoryItem::query()->findOrFail(Medication::query()->findOrFail($this->ibuprofen)->inventory_item_id);
            $batch = InventoryBatch::query()->create(['item_id' => $item->id, 'batch_number' => 'B1', 'expiry_date' => now()->addYear()->format('Y-m-d')]);
            app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($this->shelf), '100', $batch, 'opening', $this->pharmacist);
        });
    }

    private function as($user, $org = null)
    {
        return $this->actingAsMember($user, $org ?? $this->org);
    }

    private function draft($patient = null, $facility = null): string
    {
        return $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => ($facility ?? $this->f1)->id, 'patient_id' => ($patient ?? $this->patient)->id])->assertCreated()->json('data.id');
    }

    /** An issued invoice for a single manual line. */
    private function issued(int $amount = 1000000, $patient = null): string
    {
        $id = $this->draft($patient);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Procedure', 'category' => 'procedure', 'unit_price_minor' => $amount])->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();

        return $id;
    }

    private function pay(string $invoice, int $amount, string $key, string $method = 'cash', $user = null)
    {
        return $this->as($user ?? $this->cashier)->withHeader('Idempotency-Key', $key)->postJson("/api/v1/invoices/{$invoice}/payments", ['method' => $method, 'amount_minor' => $amount]);
    }

    private function show(string $invoice, $user = null): array
    {
        return $this->as($user ?? $this->accountant)->getJson("/api/v1/invoices/{$invoice}")->assertOk()->json('data');
    }

    private function reconciled(): array
    {
        $this->boss ??= $this->member($this->org, 'Organization Owner', [$this->f1->id]);
        return $this->as($this->boss)->getJson('/api/v1/finance/reconcile')->assertOk()->json('data');
    }

    private function trial(): \Illuminate\Support\Collection
    {
        return collect($this->as($this->accountant)->getJson('/api/v1/finance/trial-balance')->assertOk()->json('data'))->keyBy('code');
    }

    private function labItem($patient = null): string
    {
        $patient ??= $this->patient;
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $patient->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
        $res = $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $patient->id, 'encounter_id' => $enc, 'test_ids' => [$this->labTest]])->assertCreated();

        return $res->json('data.items.0.id');
    }

    private function imaging($patient = null): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/imaging-requests', ['patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => $this->f1->id, 'service_id' => $this->xray,
            'external_requester' => 'Dr. Okon', 'clinical_indication' => 'Persistent cough for three weeks', 'pregnancy_checked' => true])->assertCreated()->json('data.id');
    }

    private function dispensedItem($patient = null): string
    {
        // A hospital supply on a prescription (a counter sale is paid at the till and is not billed on an invoice).
        $patient ??= $this->patient;
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $patient->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
        $rx = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'Ibuprofen', 'medication_id' => $this->ibuprofen, 'dose' => '400 mg', 'route' => 'oral',
            'frequency' => 'daily', 'quantity' => 2, 'duration_days' => 1]], 'duplicate_override_reason' => 'Test setup: the same medicine prescribed again for the same patient.'])->assertCreated()->json('data');
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx['id']}/verify", ['outcome' => 'approved'])->assertOk();
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx['id']}/dispense", ['location_id' => $this->shelf, 'items' => [['prescription_item_id' => $rx['items'][0]['id'], 'quantity' => 2]]])->assertCreated();

        return DB::table('dispensation_items')->where('prescription_item_id', $rx['items'][0]['id'])->value('id');
    }

    // ------------------------------------------------------------ invoices and the ledger

    public function test_an_invoice_is_built_from_price_snapshots_issued_and_posted_to_the_ledger(): void
    {
        $id = $this->draft();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'service', 'source_id' => $this->consult, 'quantity' => '1'])->assertCreated();
        [$lab, $img, $disp] = [$this->labItem(), $this->imaging(), $this->dispensedItem()];
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'lab_request_item', 'source_id' => $lab])->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'imaging_request', 'source_id' => $img])->assertCreated();
        $res = $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'dispensation_item', 'source_id' => $disp])->assertCreated();

        $this->assertSame(500000 + 150000 + 800000 + 30000, $res->json('data.subtotal_minor'), '2 x 15,000 dispensed, priced from the snapshot.');
        $this->assertSame('draft', $res->json('data.status'));
        $this->assertNull($res->json('data.number'));

        // A later catalogue price change must not rewrite what was quoted.
        $this->as($this->scientist)->patchJson("/api/v1/lab-tests/{$this->labTest}", ['price_minor' => 999999]);
        $this->assertSame(1480000, $this->show($id)['subtotal_minor']);

        $issued = $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk()->json('data');
        $this->assertSame('INV-000001', $issued['number']);
        $this->assertSame(1480000, $issued['balance_minor']);
        $this->assertSame('unpaid', $issued['payment_status']);

        $tb = $this->as($this->accountant)->getJson('/api/v1/finance/trial-balance')->assertOk();
        $this->assertSame($tb->json('totals.debit_minor'), $tb->json('totals.credit_minor'));
        $rows = collect($tb->json('data'))->keyBy('code');
        $this->assertSame(1480000, $rows['1200']['debit_minor']);
        $this->assertSame(500000, $rows['4000']['credit_minor']);
        $this->assertSame(150000, $rows['4100']['credit_minor']);
        $this->assertSame(800000, $rows['4200']['credit_minor']);
        $this->assertSame(30000, $rows['4300']['credit_minor']);
        $this->assertTrue($this->reconciled()['ok']);

        // Issued means frozen.
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'service', 'source_id' => $this->consult])->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_draft');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertStatus(409);
    }

    public function test_one_billable_item_cannot_be_billed_twice_until_the_invoice_is_voided(): void
    {
        $lab = $this->labItem();
        $a = $this->draft();
        $b = $this->draft();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$a}/items", ['type' => 'lab_request_item', 'source_id' => $lab])->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$b}/items", ['type' => 'lab_request_item', 'source_id' => $lab])->assertStatus(409)->assertJsonPath('error.code', 'already_billed');

        $this->as($this->accountant)->postJson("/api/v1/invoices/{$a}/issue")->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$a}/void", ['reason' => 'Billed to the wrong visit'])->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$b}/items", ['type' => 'lab_request_item', 'source_id' => $lab])->assertCreated();
    }

    public function test_charges_must_belong_to_the_invoice_patient_and_facility_and_have_a_price(): void
    {
        $id = $this->draft();
        $a = fn () => $this->as($this->accountant);
        [$lab, $disp, $img] = [$this->labItem($this->other), $this->dispensedItem($this->other), $this->imaging($this->other)];
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'lab_request_item', 'source_id' => $lab])->assertStatus(404)->assertJsonPath('error.code', 'source_not_found');
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'dispensation_item', 'source_id' => $disp])->assertStatus(404);
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'imaging_request', 'source_id' => $img])->assertStatus(404);
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'lab_request_item', 'source_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertStatus(404);
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'bogus', 'source_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertStatus(422);

        $unpriced = $this->as($this->scientist)->postJson('/api/v1/lab-tests', ['code' => 'MP', 'name' => 'Malaria parasite', 'specimen_type' => 'blood'])->json('data.id');
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $item = $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->patient->id, 'encounter_id' => $enc, 'test_ids' => [$unpriced]])->json('data.items.0.id');
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'lab_request_item', 'source_id' => $item])->assertStatus(422)->assertJsonPath('error.code', 'no_price');

        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'service', 'source_id' => $this->consult, 'quantity' => '0'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_quantity');
        $a()->postJson("/api/v1/invoices/{$id}/items", ['type' => 'service', 'source_id' => $this->consult, 'quantity' => '1e3'])->assertStatus(422);
    }

    public function test_fractional_quantities_round_half_up_in_whole_minor_units(): void
    {
        $id = $this->draft();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Per ml', 'category' => 'other', 'quantity' => '2.5', 'unit_price_minor' => 333])->assertCreated();
        $this->assertSame(833, $this->show($id)['subtotal_minor'], '2.5 x 333 = 832.5 -> 833');
    }

    public function test_discounts_need_a_reason_and_large_ones_need_an_approver(): void
    {
        $id = $this->draft();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Procedure', 'category' => 'procedure', 'unit_price_minor' => 100000])->assertCreated();

        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 5000])->assertStatus(422)->assertJsonPath('error.code', 'discount_reason_required');
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 100001, 'reason' => 'Staff relative, approved'])->assertStatus(422)->assertJsonPath('error.code', 'discount_too_large');

        // A billing clerk who cannot approve refunds/write-offs: 10% is fine, 50% is not.
        $clerk = $this->member($this->org, 'Cashier', [$this->f1->id]);
        $this->inTenant($this->org, function () use ($clerk) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->org->id);
            $clerk->givePermissionTo('billing.manage');
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        });
        $this->as($clerk)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 10000, 'reason' => 'Staff relative, approved'])->assertOk()->assertJsonPath('data.total_minor', 90000);
        $this->as($clerk)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 50000, 'reason' => 'Staff relative, approved'])->assertStatus(403)->assertJsonPath('error.code', 'discount_needs_approval');
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 50000, 'reason' => 'Charity case, approved by board'])->assertOk()->assertJsonPath('data.total_minor', 50000);

        $issued = $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk()->json('data');
        $this->assertSame(50000, $issued['total_minor']);
        $tb = $this->trial();
        $this->assertSame(50000, $tb['4900']['debit_minor'], 'Discounts are a contra-revenue debit, not hidden by netting revenue.');
        $this->assertSame(100000, $tb['4400']['credit_minor']);
        $this->assertTrue($this->reconciled()['ok']);
        $this->assertNotNull(AuditLog::query()->where('action', 'invoice.discount_set')->first());
    }

    public function test_the_invoice_list_names_the_patient_with_only_a_name_and_an_mrn(): void
    {
        $unpaid = $this->issued(1000000, $this->patient);
        $paid = $this->issued(500000, $this->other);
        $this->pay($paid, 500000, 'list-paid-0001')->assertCreated();

        $rows = collect($this->as($this->cashier)->getJson('/api/v1/invoices')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame($this->patient->fullName(), $rows[$unpaid]['patient']['name']);
        $this->assertSame(['id', 'mrn', 'name'], array_keys($rows[$unpaid]['patient']), 'Nothing about the person beyond who they are.');
        $this->assertSame(1000000, $rows[$unpaid]['balance_minor']);
        $this->assertSame('paid', $rows[$paid]['payment_status']);

        $owing = collect($this->as($this->cashier)->getJson('/api/v1/invoices?unpaid=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$unpaid], $owing, 'The "to collect" list has only what still has a balance.');
    }

    public function test_an_invoice_must_have_a_positive_total_to_be_issued(): void
    {
        $id = $this->draft();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertStatus(422)->assertJsonPath('error.code', 'invoice_empty');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'X', 'category' => 'other', 'unit_price_minor' => 1000])->assertCreated();
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 1000, 'reason' => 'Full waiver approved'])->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertStatus(422)->assertJsonPath('error.code', 'invoice_empty');
    }

    // ------------------------------------------------------------ payments

    public function test_payments_reduce_the_balance_and_post_to_cash_or_bank(): void
    {
        $id = $this->issued(1000000);
        $this->pay($id, 400000, 'key-0000-0001', 'cash')->assertCreated()->assertJsonPath('data.receipt_number', 'RCT-000001');
        $this->pay($id, 100000, 'key-0000-0002', 'bank_transfer')->assertCreated();
        $inv = $this->show($id);
        $this->assertSame(500000, $inv['balance_minor']);
        $this->assertSame('partial', $inv['payment_status']);

        $tb = $this->trial();
        $this->assertSame(400000, $tb['1000']['debit_minor']);
        $this->assertSame(100000, $tb['1010']['debit_minor']);

        $this->pay($id, 500001, 'key-0000-0003')->assertStatus(422)->assertJsonPath('error.code', 'overpayment');
        $this->pay($id, 500000, 'key-0000-0004', 'card_pos')->assertCreated();
        $this->assertSame('paid', $this->show($id)['payment_status']);
        $this->pay($id, 1, 'key-0000-0005')->assertStatus(422);
        $this->assertTrue($this->reconciled()['ok']);
    }

    public function test_a_retried_payment_returns_the_same_receipt_and_never_double_charges(): void
    {
        $id = $this->issued(1000000);
        $first = $this->pay($id, 300000, 'retry-key-0001')->assertCreated();
        $second = $this->pay($id, 300000, 'retry-key-0001')->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame($first->json('data.id'), $second->json('data.id'));

        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'payment')->count());
        $this->assertSame(700000, $this->show($id)['balance_minor']);

        // The same key may not be reused for something else.
        $this->pay($id, 100000, 'retry-key-0001')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        $other = $this->issued(200000, $this->other);
        $this->pay($other, 200000, 'retry-key-0001')->assertStatus(409);
        $this->assertSame(1, DB::table('payments')->count());
    }

    public function test_a_payment_needs_an_idempotency_key_and_the_right_permission(): void
    {
        $id = $this->issued(100000);
        $this->as($this->cashier)->postJson("/api/v1/invoices/{$id}/payments", ['method' => 'cash', 'amount_minor' => 1000])->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->as($this->cashier)->withHeader('Idempotency-Key', 'short')->postJson("/api/v1/invoices/{$id}/payments", ['method' => 'cash', 'amount_minor' => 1000])->assertStatus(422);
        $this->pay($id, 1000, 'key-0000-0009', 'cash', $this->accountant)->assertForbidden();
        $this->pay($id, 1000, 'key-0000-0010', 'cash', $this->doctor)->assertForbidden();
        $this->pay($id, 1000, 'key-0000-0011', 'bitcoin')->assertStatus(422);
        $this->pay($id, 0, 'key-0000-0012')->assertStatus(422);
        $this->pay($id, -5, 'key-0000-0013')->assertStatus(422);

        $draft = $this->draft();
        $this->pay($draft, 1000, 'key-0000-0014')->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_payable');
        $this->as($this->cashier)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->assertForbidden();
        $this->as($this->doctor)->getJson('/api/v1/invoices')->assertForbidden();
    }

    public function test_voiding_reverses_the_ledger_and_is_blocked_by_payments(): void
    {
        $id = $this->issued(500000);
        $this->pay($id, 1000, 'key-0000-0020')->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/void", ['reason' => 'Entered in error'])->assertStatus(409)->assertJsonPath('error.code', 'invoice_has_payments');

        $clean = $this->issued(700000, $this->other);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$clean}/void", ['reason' => 'short'])->assertStatus(422);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$clean}/void", ['reason' => 'Duplicate of another invoice'])->assertOk()->assertJsonPath('data.status', 'void');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$clean}/void", ['reason' => 'Duplicate of another invoice'])->assertStatus(409);
        $this->pay($clean, 100, 'key-0000-0021')->assertStatus(409);

        $this->assertSame(2, DB::table('journal_entries')->where('source_id', $clean)->count(), 'Original entry plus its reversal; nothing was edited.');
        $this->assertTrue($this->reconciled()['ok']);
        $this->assertSame(499000, $this->inTenant($this->org, fn () => app(LedgerService::class)->balance('1200')));
    }

    public function test_ledger_rows_cannot_be_changed_or_unbalanced_entries_posted(): void
    {
        $id = $this->issued(100000);
        $this->pay($id, 1000, 'key-0000-0099')->assertCreated();
        foreach (['journal_entries', 'journal_lines', 'payments'] as $table) {
            try {
                DB::table($table)->update(['organization_id' => 'x']);
                $this->fail("$table accepted an UPDATE");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
            try {
                DB::table($table)->delete();
                $this->fail("$table accepted a DELETE");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $this->expectException(FinanceException::class);
        $this->inTenant($this->org, fn () => app(LedgerService::class)->post('manual', '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'bad-1', 'Unbalanced', [['1000', 'debit', 100], ['4000', 'credit', 99]], null, null));
    }

    public function test_an_entry_with_the_same_idempotency_key_is_posted_once(): void
    {
        $this->issued(100000);
        $ledger = app(LedgerService::class);
        $this->inTenant($this->org, function () use ($ledger) {
            $a = $ledger->post('manual', '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'once-1', 'x', [['1000', 'debit', 100], ['4000', 'credit', 100]], null, null);
            $b = $ledger->post('manual', '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'once-1', 'x', [['1000', 'debit', 100], ['4000', 'credit', 100]], null, null);
            $this->assertSame($a->id, $b->id);
            $this->assertSame([], $ledger->verify());
        });
        $this->assertSame(1, DB::table('journal_entries')->where('idempotency_key', 'once-1')->count());
    }

    // ------------------------------------------------------------ refunds

    public function test_a_refund_is_requested_then_approved_by_someone_else_and_reverses_the_money(): void
    {
        $id = $this->issued(1000000);
        $payment = $this->pay($id, 600000, 'key-0000-0030')->assertCreated()->json('data.id');

        $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 700000, 'reason' => 'Patient overcharged by mistake'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_refund_amount');
        $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 100000, 'reason' => 'short'])->assertStatus(422);
        $refund = $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 400000, 'reason' => 'Patient overcharged by mistake'])->assertCreated()->json('data.id');
        $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 300000, 'reason' => 'Second attempt on same payment'])->assertStatus(422);

        $this->as($this->cashier)->postJson("/api/v1/refunds/{$refund}/decision", ['decision' => 'approve'])->assertForbidden();
        $this->assertSame(600000, $this->show($id)['paid_minor'], 'Nothing moves until approval.');

        $this->as($this->accountant)->postJson("/api/v1/refunds/{$refund}/decision", ['decision' => 'approve', 'note' => 'Verified against the receipt'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as($this->accountant2)->postJson("/api/v1/refunds/{$refund}/decision", ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('error.code', 'refund_decided');

        $inv = $this->show($id);
        $this->assertSame(200000, $inv['paid_minor']);
        $this->assertSame(800000, $inv['balance_minor']);
        $this->assertSame(400000, $this->trial()['1000']['credit_minor']);
        $this->assertTrue($this->reconciled()['ok']);
    }

    public function test_nobody_can_approve_their_own_refund(): void
    {
        $id = $this->issued(500000);
        $payment = $this->pay($id, 100000, 'key-0000-0040')->json('data.id');
        // The owner holds both payments.take and refunds.approve.
        $boss = $this->member($this->org, 'Organization Owner', [$this->f1->id]);
        $refund = $this->as($boss)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 50000, 'reason' => 'Customer changed their mind'])->assertCreated()->json('data.id');
        $this->as($boss)->postJson("/api/v1/refunds/{$refund}/decision", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('error.code', 'self_approval');
        $this->as($this->accountant)->postJson("/api/v1/refunds/{$refund}/decision", ['decision' => 'reject', 'note' => 'Not valid'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(100000, $this->show($id)['paid_minor']);
        // A rejected refund frees the amount again.
        $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 100000, 'reason' => 'Fully refundable again'])->assertCreated();
    }

    // ------------------------------------------------------------ online payments

    private function webhook(array $payload, ?string $secret = 'whsec_test_secret', string $gateway = 'generic')
    {
        $body = json_encode($payload);
        $headers = $secret === null ? [] : ['HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, $secret)];

        return $this->call('POST', "/api/v1/webhooks/payments/{$gateway}", [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $body);
    }

    private function enableGateway(): void
    {
        config(['salora.finance.gateway' => 'generic', 'salora.finance.webhook_secret' => 'whsec_test_secret']);
    }

    private function intent(string $invoice, int $amount): array
    {
        return $this->as($this->cashier)->postJson("/api/v1/invoices/{$invoice}/payment-intents", ['amount_minor' => $amount])->assertCreated()->json('data');
    }

    public function test_online_payments_are_off_until_a_gateway_is_enabled(): void
    {
        $id = $this->issued(100000);
        $this->as($this->cashier)->postJson("/api/v1/invoices/{$id}/payment-intents", ['amount_minor' => 1000])->assertStatus(404)->assertJsonPath('error.code', 'gateway_not_configured');
        $this->webhook(['event_id' => 'e1', 'reference' => 'x', 'status' => 'success', 'amount_minor' => 1, 'currency' => 'NGN'])->assertStatus(404);
    }

    public function test_a_signed_callback_pays_the_invoice_exactly_once(): void
    {
        $this->enableGateway();
        $id = $this->issued(500000);
        $intent = $this->intent($id, 200000);
        $event = ['event_id' => 'evt-1', 'reference' => $intent['reference'], 'status' => 'success', 'amount_minor' => 200000, 'currency' => 'NGN'];

        $this->webhook($event)->assertOk()->assertJsonPath('outcome', 'paid');
        // Providers retry: replays, and even a re-sent event with a new id, must not pay twice.
        $this->webhook($event)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->webhook(['event_id' => 'evt-2'] + $event)->assertOk()->assertJsonPath('outcome', 'duplicate');

        $this->assertSame(1, DB::table('payments')->where('method', 'gateway')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'payment')->count());
        $inv = $this->show($id);
        $this->assertSame(300000, $inv['balance_minor']);
        $this->assertSame('gateway', $inv['payments'][0]['method']);
        $this->assertNull($inv['payments'][0]['received_by']);
        $this->assertSame('succeeded', $this->as($this->accountant)->getJson("/api/v1/invoices/{$id}/payment-intents")->json('data.0.status'));
        $this->assertTrue($this->reconciled()['ok']);

        // A "failed" event arriving after success changes nothing (but is audited).
        $this->webhook(['event_id' => 'evt-3', 'status' => 'failed'] + $event)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertSame(300000, $this->show($id)['balance_minor']);
        $this->assertNotNull(AuditLog::query()->where('action', 'payment.callback_conflict')->first());
    }

    public function test_unauthentic_or_malformed_callbacks_are_rejected_before_touching_data(): void
    {
        $this->enableGateway();
        $id = $this->issued(500000);
        $intent = $this->intent($id, 200000);
        $event = ['event_id' => 'evt-1', 'reference' => $intent['reference'], 'status' => 'success', 'amount_minor' => 200000, 'currency' => 'NGN'];

        $this->webhook($event, null)->assertStatus(401);
        $this->webhook($event, 'wrong-secret')->assertStatus(401);
        $this->webhook(['amount_minor' => '200000'] + $event)->assertStatus(422);
        $this->webhook(['status' => 'maybe'] + $event)->assertStatus(422);
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame('pending', DB::table('payment_intents')->value('status'));

        config(['salora.finance.webhook_secret' => '']);
        $this->webhook($event, '')->assertStatus(503);                     // an unset secret can never validate anything
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_callbacks_that_cannot_be_applied_safely_are_parked_for_review(): void
    {
        $this->enableGateway();
        $id = $this->issued(500000);

        $wrongAmount = $this->intent($id, 200000);
        $this->webhook(['event_id' => 'a', 'reference' => $wrongAmount['reference'], 'status' => 'success', 'amount_minor' => 199999, 'currency' => 'NGN'])->assertJsonPath('outcome', 'needs_review');
        $this->assertSame('needs_review', DB::table('payment_intents')->where('id', $wrongAmount['id'])->value('status'));

        // The patient also paid cash in the meantime, so the online amount no longer fits the balance.
        $late = $this->intent($id, 300000);
        $this->pay($id, 400000, 'key-0000-0050')->assertCreated();
        $this->webhook(['event_id' => 'b', 'reference' => $late['reference'], 'status' => 'success', 'amount_minor' => 300000, 'currency' => 'NGN'])->assertJsonPath('outcome', 'needs_review');

        $this->assertSame(1, DB::table('payments')->count(), 'Only the cash payment exists; nothing was guessed.');
        $this->assertNotEmpty(AuditLog::query()->where('action', 'payment.needs_review')->get());
        $this->webhook(['event_id' => 'c', 'reference' => 'SAL-UNKNOWN', 'status' => 'success', 'amount_minor' => 1, 'currency' => 'NGN'])->assertOk()->assertJsonPath('outcome', 'ignored');
        $this->assertTrue($this->reconciled()['ok']);
    }

    public function test_a_failed_callback_marks_the_intent_and_creates_no_payment(): void
    {
        $this->enableGateway();
        $id = $this->issued(500000);
        $intent = $this->intent($id, 100000);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/void", ['reason' => 'Billed to the wrong patient'])->assertStatus(409)->assertJsonPath('error.code', 'invoice_has_pending_payment');
        $this->webhook(['event_id' => 'f', 'reference' => $intent['reference'], 'status' => 'failed', 'amount_minor' => 100000, 'currency' => 'NGN'])->assertJsonPath('outcome', 'failed');
        $this->assertSame(0, DB::table('payments')->count());
        $this->as($this->cashier)->postJson("/api/v1/invoices/{$id}/payment-intents", ['amount_minor' => 600000])->assertStatus(422);
        $this->as($this->cashier)->postJson("/api/v1/invoices/{$id}/payment-intents", ['amount_minor' => 100000])->assertCreated();
    }

    // ------------------------------------------------------------ insurance

    private function insurer(): string
    {
        return $this->as($this->insOfficer)->postJson('/api/v1/insurers', ['code' => 'HMO1', 'name' => 'Acme Health HMO', 'type' => 'hmo'])->assertCreated()->json('data.id');
    }

    private function policy(string $insurer, int $percent = 80, array $extra = [], $patient = null): string
    {
        return $this->as($this->insOfficer)->postJson('/api/v1/patient-policies', array_merge(['patient_id' => ($patient ?? $this->patient)->id, 'insurer_id' => $insurer, 'member_number' => 'ACM-12345678', 'coverage_percent' => $percent], $extra))->assertCreated()->json('data.id');
    }

    public function test_policy_member_numbers_are_encrypted_and_masked(): void
    {
        $insurer = $this->insurer();
        $policy = $this->policy($insurer);
        $this->assertStringNotContainsString('ACM-12345678', (string) DB::table('patient_policies')->value('member_number'));
        $list = $this->as($this->insOfficer)->getJson('/api/v1/patient-policies?patient_id='.$this->patient->id)->assertOk();
        $this->assertSame('********5678', $list->json('data.0.member_number'));
        $this->assertArrayNotHasKey('member_number_index', $list->json('data.0'));
        $this->as($this->insOfficer)->getJson("/api/v1/patient-policies/{$policy}")->assertOk()->assertJsonPath('data.member_number', 'ACM-12345678');
        $this->assertNotNull(AuditLog::query()->where('action', 'policy.viewed')->first());
        $this->as($this->cashier)->getJson('/api/v1/patient-policies?patient_id='.$this->patient->id)->assertForbidden();
        $this->as($this->insOfficer)->postJson('/api/v1/patient-policies', ['patient_id' => $this->patient->id, 'insurer_id' => $insurer, 'member_number' => 'acm-12345678', 'coverage_percent' => 50])->assertStatus(422);
    }

    public function test_a_claim_moves_the_insurers_share_off_the_patient_and_follows_the_money(): void
    {
        $insurer = $this->insurer();
        $policy = $this->policy($insurer, 80);
        $invoice = $this->issued(1000000);
        $ins = fn () => $this->as($this->insOfficer);

        $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $policy, 'amount_minor' => 900000])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_cover')->assertJsonPath('error.details.claimable_minor', 800000);
        $claim = $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $policy, 'amount_minor' => 800000])->assertCreated()->assertJsonPath('data.number', 'CLM-000001')->json('data.id');
        $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $policy, 'amount_minor' => 1])->assertStatus(422);   // the cover is fully used by the open claim
        $this->assertSame(1000000, $this->show($invoice)['balance_minor'], 'A draft claim moves nothing.');

        $ins()->postJson("/api/v1/claims/{$claim}/adjudicate", ['approved_minor' => 1])->assertStatus(409);
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 1, 'reference' => 'REM-0'])->assertStatus(409);
        $ins()->postJson("/api/v1/claims/{$claim}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $ins()->postJson("/api/v1/claims/{$claim}/submit")->assertStatus(409);
        $inv = $this->show($invoice);
        $this->assertSame(200000, $inv['balance_minor']);
        $this->assertSame(800000, $inv['insurer_minor']);
        $this->assertTrue($this->reconciled()['ok']);

        // The insurer approves 700,000 of the 800,000: the 100,000 shortfall returns to the patient.
        $ins()->postJson("/api/v1/claims/{$claim}/adjudicate", ['approved_minor' => 700000])->assertStatus(422)->assertJsonPath('error.code', 'rejection_reason_required');
        $ins()->postJson("/api/v1/claims/{$claim}/adjudicate", ['approved_minor' => 800001, 'rejection_reason' => 'x'])->assertStatus(422);
        $ins()->postJson("/api/v1/claims/{$claim}/adjudicate", ['approved_minor' => 700000, 'rejection_reason' => 'Lab test not covered by plan', 'authorization_code' => 'AUTH-77'])->assertOk()->assertJsonPath('data.status', 'adjudicated');
        $this->assertSame(300000, $this->show($invoice)['balance_minor']);
        $this->assertTrue($this->reconciled()['ok']);

        // Insurer pays in two remittances; a re-keyed remittance and an overpayment are refused.
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 400000, 'reference' => 'REM-001'])->assertOk()->assertJsonPath('data.status', 'adjudicated');
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 100000, 'reference' => 'REM-001'])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_settlement');
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 300001, 'reference' => 'REM-002'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_settlement_amount');
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 300000, 'reference' => 'REM-002'])->assertOk()->assertJsonPath('data.status', 'settled');
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 1, 'reference' => 'REM-003'])->assertStatus(409);

        $this->assertSame(700000, (int) $this->trial()['1010']['debit_minor']);
        $this->pay($invoice, 300000, 'key-0000-0060')->assertCreated();
        $this->assertSame('paid', $this->show($invoice)['payment_status']);
        $r = $this->reconciled();
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(0, $r['insurer_receivables']['ledger_minor']);
        $this->assertSame(0, $r['patient_receivables']['ledger_minor']);
    }

    public function test_a_fully_rejected_claim_returns_everything_to_the_patient(): void
    {
        $insurer = $this->insurer();
        $invoice = $this->issued(1000000);
        $claim = $this->as($this->insOfficer)->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $this->policy($insurer, 100), 'amount_minor' => 1000000])->json('data.id');
        $this->as($this->insOfficer)->postJson("/api/v1/claims/{$claim}/submit")->assertOk();
        $this->assertSame(0, $this->show($invoice)['balance_minor']);
        $this->as($this->insOfficer)->postJson("/api/v1/claims/{$claim}/adjudicate", ['approved_minor' => 0, 'rejection_reason' => 'Member not active on date of service'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(1000000, $this->show($invoice)['balance_minor']);
        $this->assertTrue($this->reconciled()['ok']);
        // ... and the cover is free again for a corrected claim.
        $this->as($this->insOfficer)->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $this->policy($insurer, 100, ['member_number' => 'ACM-99999999']), 'amount_minor' => 1000000])->assertCreated();
    }

    public function test_claim_rules_policy_ownership_validity_and_voiding(): void
    {
        $insurer = $this->insurer();
        $invoice = $this->issued(1000000);
        $ins = fn () => $this->as($this->insOfficer);

        $otherPolicy = $this->policy($insurer, 100, ['member_number' => 'OTH-11111111'], $this->other);
        $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $otherPolicy, 'amount_minor' => 1000])->assertStatus(422)->assertJsonPath('error.code', 'policy_patient_mismatch');
        $expired = $this->policy($insurer, 100, ['member_number' => 'EXP-11111111', 'valid_from' => now()->subYear()->format('Y-m-d'), 'valid_to' => now()->subDay()->format('Y-m-d')]);
        $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $expired, 'amount_minor' => 1000])->assertStatus(422)->assertJsonPath('error.code', 'policy_not_valid');
        $good = $this->policy($insurer, 100, ['member_number' => 'LIVE-1111111']);
        $draftInvoice = $this->draft();
        $ins()->postJson('/api/v1/claims', ['invoice_id' => $draftInvoice, 'policy_id' => $good, 'amount_minor' => 1000])->assertStatus(409);

        $this->pay($invoice, 950000, 'key-0000-0070')->assertCreated();
        $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $good, 'amount_minor' => 60000])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_balance');
        $claim = $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $good, 'amount_minor' => 50000])->assertCreated()->json('data.id');
        $ins()->postJson("/api/v1/claims/{$claim}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $ins()->postJson("/api/v1/claims/{$claim}/submit")->assertStatus(409);

        // A policy that lapses before submission blocks it.
        $c2 = $ins()->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $good, 'amount_minor' => 50000])->json('data.id');
        $ins()->patchJson("/api/v1/patient-policies/{$good}", ['is_active' => false])->assertOk();
        $ins()->postJson("/api/v1/claims/{$c2}/submit")->assertStatus(422)->assertJsonPath('error.code', 'policy_not_valid');

        // A submitted claim blocks voiding the invoice.
        $second = $this->issued(300000, $this->other);
        $c3 = $ins()->postJson('/api/v1/claims', ['invoice_id' => $second, 'policy_id' => $otherPolicy, 'amount_minor' => 100000])->json('data.id');
        $ins()->postJson("/api/v1/claims/{$c3}/submit")->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$second}/void", ['reason' => 'Raised against wrong patient'])->assertStatus(409)->assertJsonPath('error.code', 'invoice_has_claims');
        $this->as($this->doctor)->getJson('/api/v1/claims')->assertForbidden();
        $this->as($this->cashier)->postJson("/api/v1/claims/{$c3}/adjudicate", ['approved_minor' => 1])->assertForbidden();
    }

    // ------------------------------------------------------------ isolation, scope, modules, reports

    public function test_other_organizations_see_and_touch_nothing(): void
    {
        $id = $this->issued(500000);
        $insurer = $this->insurer();
        $claim = $this->as($this->insOfficer)->postJson('/api/v1/claims', ['invoice_id' => $id, 'policy_id' => $this->policy($insurer), 'amount_minor' => 100000])->json('data.id');
        $payment = $this->pay($id, 1000, 'key-0000-0080')->json('data.id');

        $b = $this->makeOrg('Other Org', 'professional');
        $bf = $this->makeFacility($b, 'B1');
        $acct = $this->member($b, 'Accountant', [$bf->id]);
        $cash = $this->member($b, 'Cashier', [$bf->id]);
        $ins = $this->member($b, 'Insurance Officer', [$bf->id]);
        $bPatient = $this->makePatient($b, $bf);

        $this->assertSame([], $this->actingAsMember($acct, $b)->getJson('/api/v1/invoices')->assertOk()->json('data'));
        $this->actingAsMember($acct, $b)->getJson("/api/v1/invoices/{$id}")->assertNotFound();
        $this->actingAsMember($acct, $b)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'x', 'category' => 'other', 'unit_price_minor' => 1])->assertNotFound();
        $this->actingAsMember($acct, $b)->postJson("/api/v1/invoices/{$id}/issue")->assertNotFound();
        $this->actingAsMember($cash, $b)->withHeader('Idempotency-Key', 'cross-tenant-key')->postJson("/api/v1/invoices/{$id}/payments", ['method' => 'cash', 'amount_minor' => 1])->assertNotFound();
        $this->actingAsMember($cash, $b)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 1, 'reason' => 'Cross tenant attempt'])->assertNotFound();
        $this->actingAsMember($ins, $b)->getJson("/api/v1/claims/{$claim}")->assertNotFound();
        $this->actingAsMember($ins, $b)->postJson("/api/v1/claims/{$claim}/submit")->assertNotFound();
        $this->assertSame([], $this->actingAsMember($ins, $b)->getJson('/api/v1/claims')->json('data'));
        $this->assertSame([], $this->actingAsMember($ins, $b)->getJson('/api/v1/insurers')->json('data'));

        // Cross-tenant references on creation fail validation rather than linking.
        $this->actingAsMember($acct, $b)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $bPatient->id])->assertStatus(422);
        $this->actingAsMember($acct, $b)->postJson('/api/v1/invoices', ['facility_id' => $bf->id, 'patient_id' => $this->patient->id])->assertStatus(422);
        $bInvoice = $this->actingAsMember($acct, $b)->postJson('/api/v1/invoices', ['facility_id' => $bf->id, 'patient_id' => $bPatient->id])->assertCreated()->json('data.id');
        $this->actingAsMember($acct, $b)->postJson("/api/v1/invoices/{$bInvoice}/items", ['type' => 'service', 'source_id' => $this->consult])->assertStatus(404);

        // Ledgers are separate: the other org's books are empty.
        $this->assertSame(0, $this->actingAsMember($acct, $b)->getJson('/api/v1/finance/trial-balance')->json('totals.debit_minor'));
        $this->assertTrue($this->reconciled()['ok']);
    }

    public function test_facility_restricted_staff_only_see_their_facilities_invoices(): void
    {
        $f2Patient = $this->makePatient($this->org, $this->f2);
        $f1Invoice = $this->issued(100000);
        $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f2->id, 'patient_id' => $f2Patient->id])->assertStatus(404);   // accountant works at F1 only

        $f2Staff = $this->member($this->org, 'Accountant', [$this->f2->id]);
        $this->as($f2Staff)->getJson("/api/v1/invoices/{$f1Invoice}")->assertNotFound();
        $this->assertSame([], $this->as($f2Staff)->getJson('/api/v1/invoices')->json('data'));
        $this->as($f2Staff)->postJson("/api/v1/invoices/{$f1Invoice}/void", ['reason' => 'Not my facility at all'])->assertNotFound();
        $this->as($f2Staff)->getJson('/api/v1/finance/reconcile')->assertForbidden();   // organization-wide only
        $this->assertSame(0, $this->as($f2Staff)->getJson('/api/v1/finance/trial-balance')->json('totals.debit_minor'));
    }

    public function test_reports_aging_collections_and_reconciliation(): void
    {
        $a = $this->issued(100000);
        $b = $this->issued(200000, $this->other);
        DB::table('invoices')->where('id', $b)->update(['issued_at' => now()->subDays(45)]);
        $this->pay($a, 40000, 'key-0000-0090', 'cash')->assertCreated();
        $this->pay($b, 50000, 'key-0000-0091', 'card_pos')->assertCreated();

        $aging = $this->as($this->accountant)->getJson('/api/v1/finance/receivables-aging')->assertOk()->json('data');
        $this->assertSame(2, $aging['invoices']);
        $this->assertSame(60000, $aging['buckets_minor']['0-30']);
        $this->assertSame(150000, $aging['buckets_minor']['31-60']);
        $this->assertSame(210000, $aging['total_minor']);

        $col = collect($this->as($this->accountant)->getJson('/api/v1/finance/collections')->json('data'))->keyBy('method');
        $this->assertSame(40000, $col['cash']['total_minor']);
        $this->assertSame(50000, $col['card_pos']['total_minor']);

        $this->as($this->cashier)->getJson('/api/v1/finance/trial-balance')->assertForbidden();
        $this->as($this->cashier)->getJson('/api/v1/finance/reconcile')->assertForbidden();
        $this->assertTrue($this->reconciled()['ok']);
    }

    public function test_the_insurance_module_is_gated_by_plan(): void
    {
        $starter = $this->makeOrg('Starter Org', 'starter');
        $f = $this->makeFacility($starter, 'S1');
        $acct = $this->member($starter, 'Accountant', [$f->id]);
        $ins = $this->member($starter, 'Insurance Officer', [$f->id]);
        $this->actingAsMember($acct, $starter)->getJson('/api/v1/invoices')->assertOk();
        $this->assertNotSame(200, $this->actingAsMember($ins, $starter)->getJson('/api/v1/insurers')->status());
    }

    public function test_money_changes_are_audited(): void
    {
        $id = $this->issued(500000);
        $this->pay($id, 1000, 'key-0000-0095')->assertCreated();
        $actions = AuditLog::query()->pluck('action')->all();
        foreach (['invoice.issued', 'payment.received'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    // ------------------------------------------------------------ independent-review regressions

    public function test_lines_that_round_to_zero_or_are_absurdly_large_are_refused_not_500(): void
    {
        $id = $this->draft();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Tiny', 'category' => 'lab', 'quantity' => '0.001', 'unit_price_minor' => 100])->assertStatus(422)->assertJsonPath('error.code', 'line_total_zero');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Huge', 'category' => 'lab', 'quantity' => '99999999999', 'unit_price_minor' => 100000000000])->assertStatus(422)->assertJsonPath('error.code', 'line_too_large');
        $this->assertSame(0, $this->show($id)['subtotal_minor']);
    }

    public function test_changing_the_lines_voids_an_agreed_discount_so_the_approval_rule_cannot_be_dodged(): void
    {
        $id = $this->draft();
        $a = $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'A', 'category' => 'other', 'unit_price_minor' => 1000])->json('data.items.0.id') ?? null;
        $inv = $this->show($id);
        $a = $inv['items'][0]['id'];
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'B', 'category' => 'other', 'unit_price_minor' => 500])->assertCreated();
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 150, 'reason' => 'Ten percent goodwill'])->assertOk();
        $after = $this->as($this->accountant)->deleteJson("/api/v1/invoices/{$id}/items/{$a}")->assertOk()->json('data');
        $this->assertSame(0, $after['discount_minor']);
        $this->assertSame(500, $after['total_minor']);
    }

    public function test_a_success_after_a_failure_is_parked_and_a_person_resolves_it(): void
    {
        $this->enableGateway();
        $id = $this->issued(500000);
        $intent = $this->intent($id, 200000);
        $ev = ['reference' => $intent['reference'], 'amount_minor' => 200000, 'currency' => 'NGN'];
        $this->webhook(['event_id' => '1', 'status' => 'failed'] + $ev)->assertJsonPath('outcome', 'failed');
        $this->webhook(['event_id' => '2', 'status' => 'success'] + $ev)->assertJsonPath('outcome', 'needs_review');
        $this->assertSame(0, DB::table('payments')->count());

        $r = $this->reconciled();
        $this->assertSame(1, $r['unresolved_gateway_payments']['count']);
        $this->assertSame(200000, $r['unresolved_gateway_payments']['amount_minor']);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/void", ['reason' => 'Raised against wrong patient'])->assertStatus(409)->assertJsonPath('error.code', 'invoice_has_pending_payment');

        $this->as($this->cashier)->postJson("/api/v1/payment-intents/{$intent['id']}/resolve", ['action' => 'apply', 'note' => 'Confirmed on provider dashboard'])->assertForbidden();
        $this->as($this->accountant)->postJson("/api/v1/payment-intents/{$intent['id']}/resolve", ['action' => 'apply', 'note' => 'short'])->assertStatus(422);
        $this->as($this->accountant)->postJson("/api/v1/payment-intents/{$intent['id']}/resolve", ['action' => 'apply', 'note' => 'Confirmed on provider dashboard'])->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->as($this->accountant)->postJson("/api/v1/payment-intents/{$intent['id']}/resolve", ['action' => 'apply', 'note' => 'Confirmed on provider dashboard'])->assertStatus(409);
        $this->assertSame(300000, $this->show($id)['balance_minor']);
        $r = $this->reconciled();
        $this->assertTrue($r['ok']);
        $this->assertSame(0, $r['unresolved_gateway_payments']['count']);
    }

    public function test_a_dismissed_review_records_no_payment_and_an_abandoned_checkout_can_be_cancelled(): void
    {
        $this->enableGateway();
        $id = $this->issued(500000);
        $parked = $this->intent($id, 100000);
        $this->webhook(['event_id' => 'x', 'reference' => $parked['reference'], 'status' => 'success', 'amount_minor' => 99999, 'currency' => 'NGN'])->assertJsonPath('outcome', 'needs_review');
        $this->as($this->accountant)->postJson("/api/v1/payment-intents/{$parked['id']}/resolve", ['action' => 'dismiss', 'note' => 'Returned to the payer by bank transfer'])->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertSame(0, DB::table('payments')->count());

        $abandoned = $this->intent($id, 100000);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/void", ['reason' => 'Raised against wrong patient'])->assertStatus(409);
        $this->as($this->cashier)->postJson("/api/v1/payment-intents/{$abandoned['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'failed');
        $this->as($this->cashier)->postJson("/api/v1/payment-intents/{$abandoned['id']}/cancel")->assertStatus(409);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/void", ['reason' => 'Raised against wrong patient'])->assertOk();
        // The provider later reports success for the cancelled checkout: nothing is applied to a void invoice.
        $this->webhook(['event_id' => 'y', 'reference' => $abandoned['reference'], 'status' => 'success', 'amount_minor' => 100000, 'currency' => 'NGN'])->assertJsonPath('outcome', 'needs_review');
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_an_insurer_that_underpays_can_be_closed_short_and_the_rest_returns_to_the_patient(): void
    {
        $insurer = $this->insurer();
        $invoice = $this->issued(1000000);
        $claim = $this->as($this->insOfficer)->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $this->policy($insurer, 80), 'amount_minor' => 800000])->json('data.id');
        $ins = fn () => $this->as($this->insOfficer);
        $ins()->postJson("/api/v1/claims/{$claim}/close", ['reason' => 'Insurer will not pay more'])->assertStatus(409);
        $ins()->postJson("/api/v1/claims/{$claim}/submit")->assertOk();
        $ins()->postJson("/api/v1/claims/{$claim}/adjudicate", ['approved_minor' => 800000])->assertOk();
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 500000, 'reference' => 'REM-A'])->assertOk();
        $this->assertSame(200000, $this->show($invoice)['balance_minor']);

        $ins()->postJson("/api/v1/claims/{$claim}/close", ['reason' => 'short'])->assertStatus(422);
        $ins()->postJson("/api/v1/claims/{$claim}/close", ['reason' => 'Insurer will not pay the balance'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame(500000, $this->show($invoice)['balance_minor'], '300,000 unpaid by the insurer is now the patient\'s.');
        $ins()->postJson("/api/v1/claims/{$claim}/settlements", ['amount_minor' => 1, 'reference' => 'REM-B'])->assertStatus(409);
        $ins()->postJson("/api/v1/claims/{$claim}/close", ['reason' => 'Insurer will not pay the balance'])->assertStatus(409);
        $r = $this->reconciled();
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(0, $r['insurer_receivables']['ledger_minor']);
    }

    public function test_an_inactive_insurer_cannot_receive_new_claims(): void
    {
        $insurer = $this->insurer();
        $policy = $this->policy($insurer, 100);
        $invoice = $this->issued(100000);
        $this->as($this->insOfficer)->patchJson("/api/v1/insurers/{$insurer}", ['is_active' => false])->assertOk();
        $this->as($this->insOfficer)->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $policy, 'amount_minor' => 1000])->assertStatus(422)->assertJsonPath('error.code', 'insurer_inactive');
        $this->as($this->insOfficer)->patchJson("/api/v1/patient-policies/{$policy}", ['valid_from' => '2026-06-01', 'valid_to' => '2026-01-01'])->assertStatus(422);
    }

    public function test_a_date_only_upper_bound_includes_that_whole_day(): void
    {
        $id = $this->issued(100000);
        $this->pay($id, 1000, 'key-0000-0101')->assertCreated();
        $today = now()->format('Y-m-d');
        $col = $this->as($this->accountant)->getJson("/api/v1/finance/collections?from={$today}&to={$today}")->assertOk()->json('data');
        $this->assertSame(1000, $col[0]['total_minor']);
        $tb = $this->as($this->accountant)->getJson("/api/v1/finance/trial-balance?to={$today}")->assertOk();
        $this->assertGreaterThan(0, $tb->json('totals.debit_minor'));
    }

    // ------------------------------------------------------------ receipts and refund payouts

    private function approvedRefund(int $paid = 600000, int $refund = 250000, string $key = 'key-rcpt-0001'): array
    {
        $id = $this->issued(1000000);
        $payment = $this->pay($id, $paid, $key)->assertCreated()->json('data.id');
        $r = $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => $refund, 'reason' => 'Patient was overcharged'])->assertCreated()->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/refunds/{$r}/decision", ['decision' => 'approve'])->assertOk();

        return [$id, $payment, $r];
    }

    public function test_a_payment_receipt_shows_what_was_paid_and_what_has_been_refunded_since(): void
    {
        $id = $this->issued(1000000);
        $payment = $this->pay($id, 600000, 'key-rcpt-0002', 'bank_transfer')->assertCreated()->json('data.id');

        $r = $this->as($this->cashier)->getJson("/api/v1/payments/{$payment}/receipt")->assertOk()->json('data');
        $this->assertSame('payment_receipt', $r['type']);
        $this->assertMatchesRegularExpression('/^RCT-\d{6}$/', $r['number']);
        $this->assertSame(600000, $r['payment']['amount_minor']);
        $this->assertSame('bank_transfer', $r['payment']['method']);
        $this->assertSame(0, $r['refunded_minor']);
        $this->assertSame(600000, $r['net_minor']);
        $this->assertSame(400000, $r['invoice']['balance_minor']);
        $this->assertSame('Finance Org', $r['seller']['organization']);
        $this->assertSame($this->patient->mrn, $r['patient']['mrn']);
        $this->assertSame(trim($this->patient->first_name.' '.$this->patient->last_name), $r['patient']['name']);
        $this->assertSame($this->cashier->name, $r['payment']['received_by']);

        $refund = $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 100000, 'reason' => 'Patient was overcharged'])->assertCreated()->json('data.id');
        $this->assertSame(0, $this->as($this->cashier)->getJson("/api/v1/payments/{$payment}/receipt")->json('data.refunded_minor'), 'A requested refund is not yet a refund.');
        $this->as($this->accountant)->postJson("/api/v1/refunds/{$refund}/decision", ['decision' => 'approve'])->assertOk();
        $again = $this->as($this->cashier)->getJson("/api/v1/payments/{$payment}/receipt")->json('data');
        $this->assertSame(100000, $again['refunded_minor']);
        $this->assertSame(500000, $again['net_minor']);
        $this->assertSame('RFD-000001', $again['refunds'][0]['refund_number']);
        $this->assertSame($r['number'], $again['number'], 'A reprint keeps its number.');
    }

    public function test_an_approved_refund_waits_for_its_payout_which_is_recorded_once(): void
    {
        [, , $refund] = $this->approvedRefund();
        $row = $this->as($this->cashier)->getJson('/api/v1/refunds?payout=pending')->assertOk()->json('data');
        $this->assertSame([$refund], array_column($row, 'id'));
        $this->assertSame('RFD-000001', $row[0]['refund_number']);
        $this->assertSame('pending', $row[0]['payout_status']);
        $before = $this->trial()->toArray();

        $this->as($this->cashier)->postJson("/api/v1/refunds/{$refund}/payout", ['method' => 'cheque'])->assertStatus(422);
        $this->as($this->cashier)->postJson("/api/v1/refunds/{$refund}/payout", ['method' => 'bank_transfer'])->assertStatus(422)->assertJsonPath('error.code', 'reference_required');
        $this->as($this->cashier)->postJson("/api/v1/refunds/{$refund}/payout", ['method' => 'bank_transfer', 'reference' => 'NIP-998877'])->assertOk()
            ->assertJsonPath('data.payout_status', 'paid')->assertJsonPath('data.payout_reference', 'NIP-998877');
        $this->as($this->cashier)->postJson("/api/v1/refunds/{$refund}/payout", ['method' => 'cash'])->assertStatus(409)->assertJsonPath('error.code', 'payout_recorded');

        $this->assertSame($before, $this->trial()->toArray(), 'Recording a payout must not move the books.');
        $this->assertTrue($this->reconciled()['ok']);
        $this->assertSame([], $this->as($this->cashier)->getJson('/api/v1/refunds?payout=pending')->json('data'));
        $this->assertCount(1, $this->as($this->cashier)->getJson('/api/v1/refunds?payout=paid')->json('data'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'refund.paid_out', 'entity_id' => $refund]);
    }

    public function test_only_an_approved_refund_can_be_paid_out_and_only_by_someone_who_takes_payments(): void
    {
        $id = $this->issued(1000000);
        $payment = $this->pay($id, 600000, 'key-rcpt-0003')->assertCreated()->json('data.id');
        $requested = $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 100000, 'reason' => 'Patient was overcharged'])->assertCreated()->json('data.id');
        $this->as($this->cashier)->postJson("/api/v1/refunds/{$requested}/payout", ['method' => 'cash'])->assertStatus(409)->assertJsonPath('error.code', 'refund_not_approved');
        $this->as($this->accountant)->postJson("/api/v1/refunds/{$requested}/decision", ['decision' => 'reject', 'note' => 'Not valid'])->assertOk();
        $this->as($this->cashier)->postJson("/api/v1/refunds/{$requested}/payout", ['method' => 'cash'])->assertStatus(409);

        [, , $ok] = $this->approvedRefund(600000, 100000, 'key-rcpt-0004');
        $this->as($this->doctor)->postJson("/api/v1/refunds/{$ok}/payout", ['method' => 'cash'])->assertForbidden();
        $this->as($this->cashier)->postJson("/api/v1/refunds/{$ok}/payout", ['method' => 'cash'])->assertOk();
    }

    public function test_a_refund_receipt_exists_only_once_approved_and_shows_the_payout(): void
    {
        $id = $this->issued(1000000);
        $payment = $this->pay($id, 600000, 'key-rcpt-0005')->assertCreated()->json('data.id');
        $requested = $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 100000, 'reason' => 'Patient was overcharged'])->assertCreated()->json('data.id');
        $this->as($this->cashier)->getJson("/api/v1/refunds/{$requested}/receipt")->assertStatus(409)->assertJsonPath('error.code', 'refund_not_approved');

        $this->as($this->accountant)->postJson("/api/v1/refunds/{$requested}/decision", ['decision' => 'approve'])->assertOk();
        $r = $this->as($this->cashier)->getJson("/api/v1/refunds/{$requested}/receipt")->assertOk()->json('data');
        $this->assertSame('refund_receipt', $r['type']);
        $this->assertSame('RFD-000001', $r['number']);
        $this->assertSame(100000, $r['refund']['amount_minor']);
        $this->assertSame($this->accountant->name, $r['refund']['approved_by']);
        $this->assertSame('pending', $r['payout']['status']);
        $this->assertNotNull($r['original_receipt']);

        $this->as($this->cashier)->postJson("/api/v1/refunds/{$requested}/payout", ['method' => 'cash'])->assertOk();
        $paid = $this->as($this->cashier)->getJson("/api/v1/refunds/{$requested}/receipt")->json('data');
        $this->assertSame('paid', $paid['payout']['status']);
        $this->assertSame($this->cashier->name, $paid['payout']['paid_by']);
    }

    public function test_refund_numbers_are_unique_and_a_refund_approved_before_numbers_existed_is_numbered_when_paid(): void
    {
        [, , $a] = $this->approvedRefund(600000, 100000, 'key-rcpt-0006');
        [, , $b] = $this->approvedRefund(600000, 100000, 'key-rcpt-0007');
        $numbers = array_column($this->as($this->cashier)->getJson('/api/v1/refunds')->json('data'), 'refund_number');
        sort($numbers);
        $this->assertSame(['RFD-000001', 'RFD-000002'], $numbers);

        // As the database looked before this release: approved, no number, no payout state.
        DB::table('refunds')->where('id', $a)->update(['refund_number' => null, 'payout_status' => null]);
        $this->assertContains($a, array_column($this->as($this->cashier)->getJson('/api/v1/refunds?payout=pending')->json('data'), 'id'));
        $this->assertNull($this->as($this->cashier)->getJson("/api/v1/refunds/{$a}/receipt")->json('data.number'));
        $paid = $this->as($this->cashier)->postJson("/api/v1/refunds/{$a}/payout", ['method' => 'cash'])->assertOk()->json('data');
        $this->assertMatchesRegularExpression('/^RFD-\d{6}$/', $paid['refund_number']);
        $this->assertNotSame($b, $paid['id']);
        $this->assertCount(2, array_unique(array_column($this->as($this->cashier)->getJson('/api/v1/refunds')->json('data'), 'refund_number')));
    }

    public function test_receipts_and_payouts_stay_inside_the_organization_and_the_facility(): void
    {
        [, $payment, $refund] = $this->approvedRefund(600000, 100000, 'key-rcpt-0008');
        $other = $this->makeOrg('Other Org', 'professional');
        $strangerFacility = $this->makeFacility($other, 'X1');
        $stranger = $this->member($other, 'Cashier', [$strangerFacility->id]);
        $this->actingAsMember($stranger, $other)->getJson("/api/v1/payments/{$payment}/receipt")->assertNotFound();
        $this->actingAsMember($stranger, $other)->getJson("/api/v1/refunds/{$refund}/receipt")->assertNotFound();
        $this->actingAsMember($stranger, $other)->postJson("/api/v1/refunds/{$refund}/payout", ['method' => 'cash'])->assertNotFound();

        // A cashier limited to the other facility of the same organization cannot see this facility's receipts either.
        $f2cashier = $this->member($this->org, 'Cashier', [$this->f2->id]);
        $this->as($f2cashier)->getJson("/api/v1/payments/{$payment}/receipt")->assertNotFound();
        $this->as($f2cashier)->getJson("/api/v1/refunds/{$refund}/receipt")->assertNotFound();
        $this->as($f2cashier)->postJson("/api/v1/refunds/{$refund}/payout", ['method' => 'cash'])->assertNotFound();
    }
}
