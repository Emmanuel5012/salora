<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** VAT, credit notes, deposits, payer price lists, deductibles and co-payments, claim lines, remittance import and the submission export. */
class FinanceExtrasTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $accountant;

    private $accountantF2;

    private $cashier;

    private $officer;

    private $boss;

    private $patient;

    private $patient2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Finance Extras Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $this->accountantF2 = $this->member($this->org, 'Accountant', [$this->f2->id]);
        $this->cashier = $this->member($this->org, 'Cashier', [$this->f1->id]);
        $this->officer = $this->member($this->org, 'Insurance Officer', [$this->f1->id]);
        $this->boss = $this->member($this->org, 'Organization Owner', [$this->f1->id]);   // reconciliation needs organization-wide access
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->patient2 = $this->makePatient($this->org, $this->f1);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    /** @param array<int, array{0:string,1:int,2?:string,3?:string}> $lines description, unit price, quantity, category */
    private function invoice(array $lines, bool $issue = true, $patient = null): string
    {
        $id = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => ($patient ?? $this->patient)->id])->assertCreated()->json('data.id');
        foreach ($lines as $l) {
            $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => $l[0], 'category' => $l[3] ?? 'procedure', 'unit_price_minor' => $l[1], 'quantity' => $l[2] ?? '1'])->assertCreated();
        }
        if ($issue) {
            $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
        }

        return $id;
    }

    private function items(string $inv): array
    {
        return DB::table('invoice_items')->where('invoice_id', $inv)->orderBy('created_at')->orderBy('id')->pluck('id')->all();
    }

    private function reconciled(): void
    {
        $r = $this->as($this->boss)->getJson('/api/v1/finance/reconcile')->assertOk()->json('data');
        $this->assertTrue($r['ok'], 'The books must reconcile: '.json_encode($r));
    }

    private function balance(string $account): int
    {
        $r = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')->where('a.code', $account)->selectRaw('coalesce(sum(l.debit_minor),0) as d, coalesce(sum(l.credit_minor),0) as c')->first();

        return (int) $r->d - (int) $r->c;
    }

    // ------------------------------------------------------------ VAT

    public function test_vat_is_off_by_default_and_added_for_chosen_categories_when_set(): void
    {
        $plain = $this->invoice([['Surgery', 1000000], ['Private room extras', 1000000, '1', 'other']]);
        $this->assertSame(2000000, (int) DB::table('invoices')->where('id', $plain)->value('total_minor'));

        config(['salora.finance.vat_percent' => 7.5, 'salora.finance.vat_categories' => ['other']]);
        $inv = $this->invoice([['Surgery', 1000000], ['Private room extras', 1000000, '1', 'other']], true, $this->patient2);
        $row = DB::table('invoices')->where('id', $inv)->first();
        $this->assertSame(75000, (int) $row->vat_minor);
        $this->assertSame(1000000, (int) $row->taxable_minor);
        $this->assertSame(2075000, (int) $row->total_minor);
        $this->assertEquals(7.5, (float) $row->vat_rate_percent);
        $this->assertSame(-75000, $this->balance('2100'), 'VAT payable is a credit balance.');
        $this->reconciled();
    }

    public function test_a_discount_reduces_the_vat_in_proportion(): void
    {
        config(['salora.finance.vat_percent' => 7.5, 'salora.finance.vat_categories' => ['other']]);
        $id = $this->invoice([['Surgery', 1000000], ['Private room extras', 1000000, '1', 'other']], false);
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 200000, 'reason' => 'Staff member discount agreed'])->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
        $row = DB::table('invoices')->where('id', $id)->first();
        $this->assertSame(67500, (int) $row->vat_minor, '(2,000,000 - 200,000 discount) is 90 percent, so 900,000 of the 1,000,000 taxable, times 7.5 percent.');
        $this->assertSame(1800000 + 67500, (int) $row->total_minor);
        $this->reconciled();
    }

    // ------------------------------------------------------------ credit notes

    public function test_a_credit_note_takes_lines_off_an_issued_invoice_and_keeps_the_books_straight(): void
    {
        $inv = $this->invoice([['Surgery', 1000000], ['Dressing pack', 100000, '2']]);
        [$surgery, $dressing] = $this->items($inv);

        $this->as($this->cashier)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'Billed twice in error', 'lines' => [['invoice_item_id' => $dressing, 'quantity' => 1]]])->assertForbidden();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'short', 'lines' => [['invoice_item_id' => $dressing, 'quantity' => 1]]])->assertStatus(422);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'Only one pack was used', 'lines' => [['invoice_item_id' => $dressing, 'quantity' => 3]]])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_creditable');
        $note = $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'Only one pack was used', 'lines' => [['invoice_item_id' => $dressing, 'quantity' => 1]]])->assertCreated()->json('data');
        $this->assertSame('CN-000001', $note['number']);
        $this->assertSame(100000, $note['amount_minor']);

        $show = $this->as($this->accountant)->getJson("/api/v1/invoices/{$inv}")->json('data');
        $this->assertSame(1100000, $show['balance_minor']);
        $this->assertSame(100000, $show['credited_minor']);
        $this->reconciled();

        // the rest of the pack line, then it is used up
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'Second pack returned unopened', 'lines' => [['invoice_item_id' => $dressing, 'quantity' => 1]]])->assertCreated()->assertJsonPath('data.amount_minor', 100000);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'No more of that line to credit', 'lines' => [['invoice_item_id' => $dressing, 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_creditable');
        $this->assertCount(2, $this->as($this->accountant)->getJson("/api/v1/invoices/{$inv}/credit-notes")->json('data'));
        $this->as($this->accountant)->getJson("/api/v1/credit-notes/{$note['id']}")->assertOk()->assertJsonPath('data.lines.0.description', 'Dressing pack');
        $this->as($this->accountantF2)->getJson("/api/v1/credit-notes/{$note['id']}")->assertNotFound();
        $this->assertTrue(AuditLog::query()->where('action', 'credit_note.issued')->exists());
        $this->reconciled();

        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/void", ['reason' => 'Raised for the wrong patient'])->assertStatus(409)->assertJsonPath('error.code', 'invoice_has_credit_notes');
        $this->assertNotNull($surgery);
    }

    public function test_a_credit_cannot_take_an_invoice_below_what_is_unpaid_and_a_draft_cannot_be_credited(): void
    {
        $inv = $this->invoice([['Surgery', 1000000]]);
        [$line] = $this->items($inv);
        $this->as($this->cashier)->postJson("/api/v1/invoices/{$inv}/payments", ['method' => 'cash', 'amount_minor' => 700000], ['Idempotency-Key' => 'cn-pay-0001'])->assertCreated();

        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/credit-notes", ['reason' => 'Procedure was cancelled', 'lines' => [['invoice_item_id' => $line, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('error.code', 'exceeds_balance')->assertJsonPath('error.details.balance_minor', 300000);

        $draft = $this->invoice([['Consultation', 500000, '1', 'consultation']], false);
        [$dl] = $this->items($draft);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$draft}/credit-notes", ['reason' => 'Not issued yet', 'lines' => [['invoice_item_id' => $dl, 'quantity' => 1]]])->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_creditable');
    }

    public function test_a_credit_hands_back_the_discount_share_and_the_vat_share(): void
    {
        config(['salora.finance.vat_percent' => 7.5, 'salora.finance.vat_categories' => ['other']]);
        $id = $this->invoice([['Surgery', 1000000], ['Private room extras', 1000000, '1', 'other']], false);
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$id}/discount", ['amount_minor' => 200000, 'reason' => 'Staff member discount agreed'])->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();   // total 1,867,500 (1,800,000 + 67,500 VAT)
        [, $room] = $this->items($id);

        $note = $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/credit-notes", ['reason' => 'Room was not used', 'lines' => [['invoice_item_id' => $room, 'quantity' => 1]]])->assertCreated()->json('data');
        $this->assertSame(1000000, $note['net_minor']);
        $this->assertSame(67500, $note['vat_minor'], 'All of the invoice VAT came from this line.');
        $this->assertSame(900000 + 67500, $note['amount_minor'], 'The patient is credited the line less its 10 percent share of the discount, plus its VAT.');
        $this->assertSame(900000, $this->as($this->accountant)->getJson("/api/v1/invoices/{$id}")->json('data.balance_minor'), 'What is left to pay is the surgery line less its discount share.');
        $this->assertSame(0, $this->balance('2100'), 'The VAT payable is released.');
        $this->reconciled();
    }

    // ------------------------------------------------------------ deposits

    public function test_a_deposit_is_held_then_applied_to_an_invoice_and_the_rest_handed_back(): void
    {
        $post = fn (array $b, string $key = 'dep-key-0001') => $this->as($this->cashier)->postJson('/api/v1/deposits', $b + ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'amount_minor' => 1000000, 'method' => 'cash'], ['Idempotency-Key' => $key]);
        $first = $post([])->assertCreated()->assertJsonPath('data.number', 'DEP-000001')->assertJsonPath('data.available_minor', 1000000)->json('data');
        $post([], 'dep-key-0001')->assertOk()->assertJsonPath('data.id', $first['id']);
        $this->assertSame(1, DB::table('patient_deposits')->count(), 'A retried request does not take the money twice.');
        $post(['amount_minor' => 5], 'dep-key-0001')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        $this->as($this->cashier)->postJson('/api/v1/deposits', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'amount_minor' => 100, 'method' => 'cash'])->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->assertSame(-1000000, $this->balance('2200'), 'Held as a liability, not income.');
        $this->assertSame(1000000, $this->balance('1000'));

        $inv = $this->invoice([['Surgery', 600000]]);
        $other = $this->invoice([['Consultation', 100000, '1', 'consultation']], true, $this->patient2);
        $this->as($this->cashier)->postJson("/api/v1/deposits/{$first['id']}/apply", ['invoice_id' => $other, 'amount_minor' => 50000])->assertStatus(422)->assertJsonPath('error.code', 'wrong_patient');
        $this->as($this->cashier)->postJson("/api/v1/deposits/{$first['id']}/apply", ['invoice_id' => $inv, 'amount_minor' => 700000])->assertStatus(422)->assertJsonPath('error.code', 'overpayment');
        $applied = $this->as($this->cashier)->postJson("/api/v1/deposits/{$first['id']}/apply", ['invoice_id' => $inv, 'amount_minor' => 600000])->assertCreated()->json('data');
        $this->assertSame(400000, $applied['deposit']['available_minor']);
        $this->assertSame('paid', $this->as($this->cashier)->getJson("/api/v1/invoices/{$inv}")->json('data.payment_status'));
        $this->assertSame('deposit', DB::table('payments')->where('invoice_id', $inv)->value('method'));
        $this->assertSame(-400000, $this->balance('2200'));
        $this->reconciled();

        $this->as($this->cashier)->postJson("/api/v1/deposits/{$first['id']}/apply", ['invoice_id' => $inv, 'amount_minor' => 500000])->assertStatus(422);
        $this->as($this->cashier)->postJson("/api/v1/deposits/{$first['id']}/refund", ['method' => 'cash'])->assertForbidden();
        $this->as($this->accountant)->postJson("/api/v1/deposits/{$first['id']}/refund", ['method' => 'cash', 'reference' => 'RFND-1'])->assertOk()->assertJsonPath('data.available_minor', 0);
        $this->assertSame(0, $this->balance('2200'));
        $this->as($this->accountant)->postJson("/api/v1/deposits/{$first['id']}/refund", ['method' => 'cash'])->assertStatus(409)->assertJsonPath('error.code', 'nothing_to_refund');
        $this->assertCount(1, $this->as($this->cashier)->getJson("/api/v1/deposits?patient_id={$this->patient->id}")->json('data'));
        $this->reconciled();
    }

    public function test_a_payment_made_from_a_deposit_cannot_be_refunded_as_a_payment(): void
    {
        $dep = $this->as($this->cashier)->postJson('/api/v1/deposits', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'amount_minor' => 500000, 'method' => 'card_pos', 'reference' => 'POS-1'], ['Idempotency-Key' => 'dep-key-0002'])->json('data.id');
        $inv = $this->invoice([['Surgery', 300000]]);
        $this->as($this->cashier)->postJson("/api/v1/deposits/{$dep}/apply", ['invoice_id' => $inv, 'amount_minor' => 300000])->assertCreated();
        $payment = DB::table('payments')->where('invoice_id', $inv)->value('id');
        $this->as($this->cashier)->postJson("/api/v1/payments/{$payment}/refunds", ['amount_minor' => 100000, 'reason' => 'Patient asked for the money back'])->assertStatus(409)->assertJsonPath('error.code', 'deposit_payment_not_refundable');
        $this->assertSame(0, $this->as($this->accountantF2)->getJson("/api/v1/deposits?patient_id={$this->patient->id}")->assertOk()->json('data') ? 1 : 0, 'Another facility sees no deposits.');
    }

    // ------------------------------------------------------------ price lists

    public function test_a_payers_price_list_prices_service_lines_on_a_draft_invoice(): void
    {
        $service = $this->as($this->accountant)->postJson('/api/v1/billable-services', ['code' => 'CONSULT', 'name' => 'Consultation', 'category' => 'consultation', 'price_minor' => 500000])->assertCreated()->json('data.id');
        $insurer = $this->as($this->officer)->postJson('/api/v1/insurers', ['code' => 'HMO1', 'name' => 'Acme HMO', 'type' => 'hmo'])->json('data.id');
        $this->as($this->cashier)->putJson("/api/v1/insurers/{$insurer}/prices", ['prices' => [['service_id' => $service, 'price_minor' => 400000]]])->assertForbidden();
        $set = $this->as($this->officer)->putJson("/api/v1/insurers/{$insurer}/prices", ['prices' => [['service_id' => $service, 'price_minor' => 400000]]])->assertOk()->json('data');
        $this->assertSame([400000, 500000], [$set[0]['price_minor'], $set[0]['standard_price_minor']]);
        $this->as($this->officer)->putJson("/api/v1/insurers/{$insurer}/prices", ['prices' => [['service_id' => $service, 'price_minor' => 450000]]])->assertOk();
        $this->assertSame(1, DB::table('insurer_service_prices')->count(), 'Setting a price again replaces it.');

        $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/items", ['type' => 'service', 'source_id' => $service])->assertCreated();
        $this->assertSame(500000, (int) DB::table('invoices')->where('id', $inv)->value('total_minor'));

        $this->as($this->accountant)->putJson("/api/v1/invoices/{$inv}/price-list", ['insurer_id' => $insurer])->assertOk()->assertJsonPath('data.total_minor', 450000);
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/items", ['type' => 'service', 'source_id' => $service, 'quantity' => '2'])->assertCreated();
        $this->assertSame(450000 * 3, (int) DB::table('invoices')->where('id', $inv)->value('total_minor'), 'Lines added afterwards use the payer price too.');
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$inv}/price-list", ['insurer_id' => null])->assertOk()->assertJsonPath('data.total_minor', 1500000);

        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/issue")->assertOk();
        $this->as($this->accountant)->putJson("/api/v1/invoices/{$inv}/price-list", ['insurer_id' => $insurer])->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_draft');
    }

    // ------------------------------------------------------------ deductible and co-payment

    private function insurerAndPolicy(array $policy = []): array
    {
        $insurer = $this->as($this->officer)->postJson('/api/v1/insurers', ['code' => 'HMO1', 'name' => 'Acme HMO', 'type' => 'hmo'])->json('data.id');
        $pol = $this->as($this->officer)->postJson('/api/v1/patient-policies', $policy + ['patient_id' => $this->patient->id, 'insurer_id' => $insurer, 'member_number' => 'ACM-12345678', 'coverage_percent' => 80])->assertCreated()->json('data.id');

        return [$insurer, $pol];
    }

    private function claim(string $inv, string $pol, array $extra = [])
    {
        return $this->as($this->officer)->postJson('/api/v1/claims', ['invoice_id' => $inv, 'policy_id' => $pol] + $extra);
    }

    public function test_the_yearly_deductible_and_the_fixed_copay_come_off_what_the_insurer_shares(): void
    {
        [, $pol] = $this->insurerAndPolicy(['annual_deductible_minor' => 200000, 'copay_fixed_minor' => 50000]);
        $inv = $this->invoice([['Surgery', 1000000]]);
        // (1,000,000 - 200,000 deductible - 50,000 copay) x 80 percent = 600,000 is the most the insurer can be asked for
        $this->claim($inv, $pol, ['amount_minor' => 600001])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_cover')->assertJsonPath('error.details.claimable_minor', 600000)
            ->assertJsonPath('error.details.deductible_minor', 200000)->assertJsonPath('error.details.copay_minor', 50000);
        $c = $this->claim($inv, $pol, ['amount_minor' => 600000])->assertCreated()->json('data');
        $this->assertSame([200000, 50000], [$c['deductible_applied_minor'], $c['copay_applied_minor']]);

        // the deductible is used up for the year: the next invoice carries only the copay
        $second = $this->invoice([['Procedure', 1000000]]);
        $this->claim($second, $pol, ['amount_minor' => 760001])->assertStatus(422)->assertJsonPath('error.details.deductible_minor', 0)->assertJsonPath('error.details.claimable_minor', 760000);
        $c2 = $this->claim($second, $pol, ['amount_minor' => 760000])->assertCreated()->json('data');
        $this->assertSame([0, 50000], [$c2['deductible_applied_minor'], $c2['copay_applied_minor']]);

        // a second claim on the first invoice does not charge the deductible again, and a cancelled claim gives its share back
        $this->as($this->officer)->postJson('/api/v1/claims/'.$c['id'].'/cancel')->assertOk();
        $this->claim($inv, $pol, ['amount_minor' => 600000])->assertCreated()->assertJsonPath('data.deductible_applied_minor', 200000);
    }

    public function test_a_policy_without_a_deductible_behaves_as_before(): void
    {
        [, $pol] = $this->insurerAndPolicy();
        $inv = $this->invoice([['Surgery', 1000000]]);
        $this->claim($inv, $pol, ['amount_minor' => 800001])->assertStatus(422)->assertJsonPath('error.details.claimable_minor', 800000);
        $this->claim($inv, $pol, ['amount_minor' => 800000])->assertCreated()->assertJsonPath('data.deductible_applied_minor', 0);
    }

    // ------------------------------------------------------------ claim lines

    public function test_a_claim_can_be_made_of_lines_and_decided_line_by_line(): void
    {
        [, $pol] = $this->insurerAndPolicy(['coverage_percent' => 100]);
        $inv = $this->invoice([['Surgery', 700000], ['Ward stay', 200000, '1', 'bed'], ['Extras', 100000, '1', 'other']]);
        [$surgery, $ward, $extras] = $this->items($inv);

        $this->claim($inv, $pol, ['lines' => [['invoice_item_id' => $surgery, 'amount_minor' => 800000]]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_line_amount');
        $this->claim($inv, $pol, ['amount_minor' => 5, 'lines' => [['invoice_item_id' => $surgery, 'amount_minor' => 700000]]])->assertStatus(422)->assertJsonPath('error.code', 'amount_mismatch');
        $c = $this->claim($inv, $pol, ['lines' => [['invoice_item_id' => $surgery, 'amount_minor' => 700000], ['invoice_item_id' => $ward, 'amount_minor' => 200000]]])->assertCreated()->json('data');
        $this->assertSame(900000, $c['claimed_minor']);
        $this->claim($inv, $pol, ['lines' => [['invoice_item_id' => $ward, 'amount_minor' => 100000]]])->assertStatus(409)->assertJsonPath('error.code', 'line_already_claimed');
        $this->as($this->officer)->postJson("/api/v1/claims/{$c['id']}/submit")->assertOk();

        $this->as($this->officer)->postJson("/api/v1/claims/{$c['id']}/adjudicate", ['approved_minor' => 900000])->assertStatus(422)->assertJsonPath('error.code', 'line_decisions_required');
        $this->as($this->officer)->postJson("/api/v1/claims/{$c['id']}/adjudicate", ['lines' => [['invoice_item_id' => $surgery, 'approved_minor' => 700000]]])->assertStatus(422)->assertJsonPath('error.code', 'line_decisions_mismatch');
        $this->as($this->officer)->postJson("/api/v1/claims/{$c['id']}/adjudicate", ['lines' => [['invoice_item_id' => $surgery, 'approved_minor' => 700000], ['invoice_item_id' => $ward, 'approved_minor' => 50000]]])->assertStatus(422)->assertJsonPath('error.code', 'rejection_reason_required');
        $done = $this->as($this->officer)->postJson("/api/v1/claims/{$c['id']}/adjudicate", ['authorization_code' => 'AUTH-9', 'lines' => [['invoice_item_id' => $surgery, 'approved_minor' => 700000],
            ['invoice_item_id' => $ward, 'approved_minor' => 50000, 'rejection_reason' => 'Only 2 ward days covered']]])->assertOk()->json('data');
        $this->assertSame(750000, $done['approved_minor']);
        $this->assertStringContainsString('Only 2 ward days covered', $done['rejection_reason']);
        $this->assertSame(50000, (int) DB::table('claim_lines')->where('invoice_item_id', $ward)->value('approved_minor'));
        $this->assertSame(150000, (int) DB::table('invoices')->where('id', $inv)->value('insurer_minor') ? 750000 - (int) DB::table('invoices')->where('id', $inv)->value('insurer_minor') + 150000 : 0, 'The rejected 150,000 went back to the patient.');
        $this->reconciled();

        // a claim without lines cannot take line decisions
        $plain = $this->invoice([['Consultation', 300000, '1', 'consultation']]);
        $p = $this->claim($plain, $pol, ['amount_minor' => 300000])->json('data.id');
        $this->as($this->officer)->postJson("/api/v1/claims/{$p}/submit")->assertOk();
        $this->as($this->officer)->postJson("/api/v1/claims/{$p}/adjudicate", ['lines' => [['invoice_item_id' => $this->items($plain)[0], 'approved_minor' => 1]]])->assertStatus(422)->assertJsonPath('error.code', 'not_a_lines_claim');
        $this->assertNotNull($extras);
    }

    // ------------------------------------------------------------ remittance and export

    private function submitted(string $pol, int $amount, $patientForInvoice = null): array
    {
        $inv = $this->invoice([['Procedure', $amount]], true, $patientForInvoice);
        $c = $this->claim($inv, $pol, ['amount_minor' => $amount])->assertCreated()->json('data');
        $this->as($this->officer)->postJson("/api/v1/claims/{$c['id']}/submit")->assertOk();

        return [$c['id'], $c['number'], $inv];
    }

    public function test_a_remittance_is_previewed_and_then_applied_row_by_row(): void
    {
        [, $pol] = $this->insurerAndPolicy(['coverage_percent' => 100]);
        [, $n1] = $this->submitted($pol, 500000);
        [, $n2] = $this->submitted($pol, 300000);
        [, $n3] = $this->submitted($pol, 200000);
        $rows = [
            ['claim_number' => $n1, 'approved_minor' => '500000', 'paid_minor' => '500000', 'reference' => 'REM-0001'],
            ['claim_number' => $n2, 'approved_minor' => '200000', 'paid_minor' => '100000', 'reference' => 'REM-0002', 'rejection_reason' => 'Part not covered'],
            ['claim_number' => 'CLM-999999', 'approved_minor' => '1'],
            ['claim_number' => $n3, 'approved_minor' => '200000', 'paid_minor' => '999999', 'reference' => 'REM-0003'],
            ['claim_number' => $n3, 'approved_minor' => '100000'],
        ];

        $preview = $this->as($this->officer)->postJson('/api/v1/claims/remittance/preview', ['rows' => $rows])->assertOk()->json('data');
        $this->assertSame(2, $preview['valid']);
        $this->assertSame(3, $preview['refused']);
        $this->assertSame('claim_not_found', $preview['rows'][2]['problems'][0]['code']);
        $this->assertSame('invalid_settlement_amount', $preview['rows'][3]['problems'][0]['code']);
        $this->assertSame('rejection_reason_required', $preview['rows'][4]['problems'][0]['code']);
        $this->assertSame(0, DB::table('claim_settlements')->count(), 'A preview changes nothing.');

        $result = $this->as($this->officer)->postJson('/api/v1/claims/remittance/apply', ['rows' => $rows])->assertOk()->json('data');
        $this->assertSame([2, 3], [$result['applied'], $result['failed']]);
        $this->assertSame('settled', DB::table('claims')->where('number', $n1)->value('status'));
        $this->assertSame('adjudicated', DB::table('claims')->where('number', $n2)->value('status'));
        $this->assertSame(100000, (int) DB::table('claims')->where('number', $n2)->value('settled_minor'));
        $this->assertSame('submitted', DB::table('claims')->where('number', $n3)->value('status'), 'A refused row leaves its claim alone.');
        $this->assertTrue(AuditLog::query()->where('action', 'remittance.applied')->exists());
        $this->reconciled();

        // applying the same file again is refused row by row (the references were recorded)
        $again = $this->as($this->officer)->postJson('/api/v1/claims/remittance/apply', ['rows' => [$rows[0], $rows[1]]])->json('data');
        $this->assertSame(0, $again['applied']);
        $this->assertSame(1, DB::table('claim_settlements')->where('reference', 'REM-0002')->count());
    }

    public function test_a_csv_file_can_be_uploaded_and_is_checked(): void
    {
        [, $pol] = $this->insurerAndPolicy(['coverage_percent' => 100]);
        [, $n1] = $this->submitted($pol, 400000);
        $csv = "claim_number,approved_minor,paid_minor,reference,rejection_reason,authorization_code\n{$n1},400000,400000,REM-CSV-1,,AUTH-1\n";
        $file = UploadedFile::fake()->createWithContent('remittance.csv', $csv);

        $this->as($this->officer)->post('/api/v1/claims/remittance/preview', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.valid', 1);
        $this->as($this->officer)->post('/api/v1/claims/remittance/apply', ['file' => UploadedFile::fake()->createWithContent('remittance.csv', $csv)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.applied', 1);
        $this->assertSame('AUTH-1', DB::table('claims')->where('number', $n1)->value('authorization_code'));

        $this->as($this->officer)->post('/api/v1/claims/remittance/preview', ['file' => UploadedFile::fake()->createWithContent('bad.csv', "number,amount\nX,1\n")], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('error.code', 'bad_file');
        $this->as($this->officer)->postJson('/api/v1/claims/remittance/preview', ['rows' => [['claim_number' => $n1, 'paid_minor' => '12.5']]])->assertOk()->assertJsonPath('data.rows.0.problems.0.code', 'invalid_amount');
        $this->as($this->officer)->postJson('/api/v1/claims/remittance/preview', [])->assertStatus(422);
        $this->as($this->cashier)->postJson('/api/v1/claims/remittance/preview', ['rows' => []])->assertForbidden();
    }

    public function test_the_submission_file_lists_the_claims_to_send_with_full_member_numbers_and_is_audited(): void
    {
        [$insurer, $pol] = $this->insurerAndPolicy(['coverage_percent' => 100]);
        $inv = $this->invoice([['Procedure', 400000]]);
        $draft = $this->claim($inv, $pol, ['amount_minor' => 400000])->json('data');

        $res = $this->as($this->officer)->get("/api/v1/claims/export?insurer_id={$insurer}", ['Accept' => 'text/csv'])->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $body = $res->getContent();
        $this->assertStringContainsString('"claim_number","insurer_code","member_number"', $body);
        $this->assertStringContainsString("\"{$draft['number']}\",\"HMO1\",\"ACM-12345678\"", $body);
        $this->assertTrue(AuditLog::query()->where('action', 'claims.exported')->exists());
        $this->assertStringNotContainsString($draft['number'], $this->as($this->officer)->get("/api/v1/claims/export?insurer_id={$insurer}&status=submitted")->getContent(), 'Only claims in the chosen state.');
        $this->as($this->cashier)->get("/api/v1/claims/export?insurer_id={$insurer}")->assertForbidden();
    }
}
