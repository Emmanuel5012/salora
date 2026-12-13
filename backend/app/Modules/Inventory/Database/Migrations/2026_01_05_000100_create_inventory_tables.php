<?php

use App\Support\Database\AppendOnly;
use App\Support\Database\NonNegative;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function base(Blueprint $t): void
    {
        $t->char('id', 26)->primary();
        $t->char('organization_id', 26);
    }

    public function up(): void
    {
        Schema::create('inventory_categories', function (Blueprint $t) {
            $this->base($t);
            $t->string('name');
            $t->timestamps();
            $t->unique(['organization_id', 'name']);
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('inventory_items', function (Blueprint $t) {
            $this->base($t);
            $t->char('category_id', 26)->nullable();
            $t->string('code', 40);
            $t->string('name');
            $t->string('type', 15)->default('consumable');          // medication|consumable|equipment|other
            $t->string('unit', 30);                                  // tablet, box, ml, vial ...
            $t->decimal('reorder_level', 14, 3)->default(0);
            $t->boolean('track_expiry')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
            $t->unique(['organization_id', 'id']);
            $t->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
        });

        Schema::create('stock_locations', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->string('name');
            $t->string('type', 15)->default('store');                // store|pharmacy|ward|theatre|other
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['facility_id', 'name']);
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'facility_id'], 'stock_loc_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('suppliers', function (Blueprint $t) {
            $this->base($t);
            $t->string('name');
            $t->string('contact_name')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'name']);
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('inventory_batches', function (Blueprint $t) {
            $this->base($t);
            $t->char('item_id', 26);
            $t->string('batch_number', 60);
            $t->date('expiry_date')->nullable();
            $t->char('supplier_id', 26)->nullable();
            $t->unsignedBigInteger('unit_cost_minor')->nullable();
            $t->timestamps();
            $t->unique(['item_id', 'batch_number']);
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'expiry_date'], 'batches_org_expiry_idx');
            $t->foreign(['organization_id', 'item_id'], 'batch_item_fk')->references(['organization_id', 'id'])->on('inventory_items')->restrictOnDelete();
        });

        // Derived from the movement ledger and maintained in the same transaction. Can be re-derived any time.
        Schema::create('stock_balances', function (Blueprint $t) {
            $this->base($t);
            $t->char('item_id', 26);
            $t->char('batch_id', 26);
            $t->char('location_id', 26);
            $t->decimal('quantity', 14, 3)->default(0);
            $t->timestamps();
            $t->unique(['batch_id', 'location_id']);
            $t->index(['organization_id', 'item_id', 'location_id'], 'balances_org_item_loc_idx');
            $t->foreign(['organization_id', 'batch_id'], 'bal_batch_fk')->references(['organization_id', 'id'])->on('inventory_batches')->restrictOnDelete();
            $t->foreign(['organization_id', 'location_id'], 'bal_location_fk')->references(['organization_id', 'id'])->on('stock_locations')->restrictOnDelete();
        });

        // THE ledger. Quantities are never overwritten: every change is a signed row.
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('item_id', 26);
            $t->char('batch_id', 26);
            $t->char('location_id', 26);
            $t->decimal('quantity_delta', 14, 3);
            $t->string('reason', 20);        // receipt|dispense|sale|adjustment|transfer_in|transfer_out|expiry_writeoff|opening
            $t->string('reference_type', 40)->nullable();
            $t->string('reference_id', 26)->nullable();
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'item_id', 'created_at'], 'moves_org_item_time_idx');
            $t->index(['batch_id', 'location_id'], 'moves_batch_loc_idx');
            $t->foreign(['organization_id', 'batch_id'], 'move_batch_fk')->references(['organization_id', 'id'])->on('inventory_batches')->restrictOnDelete();
            $t->foreign(['organization_id', 'location_id'], 'move_location_fk')->references(['organization_id', 'id'])->on('stock_locations')->restrictOnDelete();
        });

        Schema::create('stock_adjustments', function (Blueprint $t) {
            $this->base($t);
            $t->char('location_id', 26);
            $t->char('item_id', 26);
            $t->char('batch_id', 26);
            $t->decimal('quantity_delta', 14, 3);
            $t->string('reason_code', 20);   // count_correction|damage|expiry|theft|loss|found|other
            $t->string('note', 500);
            $t->unsignedBigInteger('actor_user_id');
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['organization_id', 'batch_id'], 'adj_batch_fk')->references(['organization_id', 'id'])->on('inventory_batches')->restrictOnDelete();
        });

        // ---- procurement
        Schema::create('purchase_requests', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->unsignedBigInteger('requested_by');
            $t->string('status', 15)->default('submitted');          // submitted|approved|rejected|ordered|cancelled
            $t->string('notes', 1000)->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'facility_id'], 'pr_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('purchase_request_items', function (Blueprint $t) {
            $this->base($t);
            $t->char('request_id', 26);
            $t->char('item_id', 26);
            $t->decimal('quantity', 14, 3);
            $t->string('notes', 500)->nullable();
            $t->foreign(['organization_id', 'request_id'], 'pri_request_fk')->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
            $t->foreign(['organization_id', 'item_id'], 'pri_item_fk')->references(['organization_id', 'id'])->on('inventory_items')->restrictOnDelete();
        });

        Schema::create('purchase_orders', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('supplier_id', 26);
            $t->char('request_id', 26)->nullable();
            $t->string('po_number', 30);
            $t->string('status', 20)->default('draft');              // draft|approved|partially_received|received|cancelled
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->date('expected_date')->nullable();
            $t->char('currency', 3)->default('NGN');
            $t->unsignedBigInteger('total_minor')->default(0);
            $t->string('notes', 1000)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'po_number']);
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'facility_id'], 'po_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $t->foreign(['organization_id', 'supplier_id'], 'po_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
        });

        Schema::create('purchase_order_items', function (Blueprint $t) {
            $this->base($t);
            $t->char('purchase_order_id', 26);
            $t->char('item_id', 26);
            $t->decimal('quantity_ordered', 14, 3);
            $t->decimal('quantity_received', 14, 3)->default(0);
            $t->unsignedBigInteger('unit_cost_minor');
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'purchase_order_id'], 'poi_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $t->foreign(['organization_id', 'item_id'], 'poi_item_fk')->references(['organization_id', 'id'])->on('inventory_items')->restrictOnDelete();
        });

        Schema::create('goods_received_notes', function (Blueprint $t) {
            $this->base($t);
            $t->char('purchase_order_id', 26);
            $t->char('location_id', 26);
            $t->string('grn_number', 30);
            $t->unsignedBigInteger('received_by');
            $t->string('notes', 1000)->nullable();
            $t->timestamp('received_at')->useCurrent();
            $t->unique(['organization_id', 'grn_number']);
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'purchase_order_id'], 'grn_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
        });

        Schema::create('goods_received_items', function (Blueprint $t) {
            $this->base($t);
            $t->char('grn_id', 26);
            $t->char('po_item_id', 26);
            $t->char('item_id', 26);
            $t->char('batch_id', 26);
            $t->decimal('quantity', 14, 3);
            $t->unsignedBigInteger('unit_cost_minor');
            $t->foreign(['organization_id', 'grn_id'], 'gri_grn_fk')->references(['organization_id', 'id'])->on('goods_received_notes')->restrictOnDelete();
            $t->foreign(['organization_id', 'batch_id'], 'gri_batch_fk')->references(['organization_id', 'id'])->on('inventory_batches')->restrictOnDelete();
        });

        NonNegative::protect('stock_balances', 'quantity');
        foreach (['stock_movements', 'stock_adjustments', 'goods_received_notes', 'goods_received_items'] as $table) {
            AppendOnly::protect($table);
        }
    }

    public function down(): void
    {
        foreach (['stock_movements', 'stock_adjustments', 'goods_received_notes', 'goods_received_items'] as $table) {
            AppendOnly::unprotect($table);
        }
        NonNegative::unprotect('stock_balances', 'quantity');
        foreach (['goods_received_items', 'goods_received_notes', 'purchase_order_items', 'purchase_orders', 'purchase_request_items', 'purchase_requests',
            'stock_adjustments', 'stock_movements', 'stock_balances', 'inventory_batches', 'suppliers', 'stock_locations', 'inventory_items', 'inventory_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
