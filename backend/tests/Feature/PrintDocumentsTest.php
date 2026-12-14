<?php

namespace Tests\Feature;

use App\Support\PrintRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** The print layouts: the same record as the JSON, as a plain page that cannot run anything. */
class PrintDocumentsTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    public function test_the_renderer_escapes_everything_and_formats_money(): void
    {
        $html = PrintRenderer::render('sale_receipt', ['sale_number' => 'OTC-1', 'patient_name' => '<script>alert(1)</script>', 'total_minor' => 1234567, 'items' => [['name' => 'Ibuprofen <b>', 'quantity' => 2, 'line_minor' => 3000, 'id' => 'x']], 'id' => 'secret-id']);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('₦12,345.67', $html);
        $this->assertStringContainsString('Ibuprofen &lt;b&gt;', $html);
        $this->assertStringNotContainsString('secret-id', $html, 'Internal ids are not printed.');
        $this->assertStringContainsString('Sales receipt', $html);
    }

    public function test_a_counter_receipt_prints_with_a_locked_down_policy_and_is_still_audited_and_authorised(): void
    {
        $this->seedReferenceData();
        $org = $this->makeOrg('Print Org', 'professional');
        $f1 = $this->makeFacility($org, 'F1');
        $pharmacist = $this->member($org, 'Pharmacist', [$f1->id]);
        $nurse = $this->member($org, 'Nurse', [$f1->id]);
        $as = fn ($u) => $this->actingAsMember($u, $org);
        $shelf = $as($pharmacist)->postJson('/api/v1/stock-locations', ['facility_id' => $f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->json('data.id');
        $med = $as($pharmacist)->postJson('/api/v1/medications', ['code' => 'IBU', 'generic_name' => 'Ibuprofen', 'form' => 'tablet', 'strength' => '400 mg', 'requires_prescription' => false, 'sale_price_minor' => 15000])->json('data.id');
        $this->inTenant($org, function () use ($med, $shelf, $pharmacist) {
            $item = \App\Modules\Inventory\Models\InventoryItem::query()->findOrFail(\App\Modules\Pharmacy\Models\Medication::query()->findOrFail($med)->inventory_item_id);
            $batch = \App\Modules\Inventory\Models\InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => 'B1'], ['expiry_date' => now()->addYear()->format('Y-m-d')]);
            app(\App\Modules\Inventory\Services\InventoryService::class)->receive($item, \App\Modules\Inventory\Models\StockLocation::query()->findOrFail($shelf), '10', $batch, 'opening', $pharmacist);
        });
        $sale = $as($pharmacist)->postJson('/api/v1/pharmacy/sales', ['location_id' => $shelf, 'payment_method' => 'cash', 'items' => [['medication_id' => $med, 'quantity' => 2]]])->assertCreated()->json('data.id');

        $json = $as($pharmacist)->getJson("/api/v1/pharmacy/sales/{$sale}/receipt")->assertOk();
        $this->assertStringContainsString('application/json', $json->headers->get('Content-Type'));
        $page = $as($pharmacist)->get("/api/v1/pharmacy/sales/{$sale}/receipt?format=html", ['Accept' => 'text/html'])->assertOk();
        $this->assertStringContainsString('text/html', $page->headers->get('Content-Type'));
        $this->assertStringContainsString("style-src 'unsafe-inline'", $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('script-src', $page->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('₦300.00', $page->getContent());
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'pharmacy.sale_receipt_viewed')->count() + 1, 'Two views so far are in the audit log.');

        $as($nurse)->get("/api/v1/pharmacy/sales/{$sale}/receipt?format=html", ['Accept' => 'text/html'])->assertForbidden();
    }
}
