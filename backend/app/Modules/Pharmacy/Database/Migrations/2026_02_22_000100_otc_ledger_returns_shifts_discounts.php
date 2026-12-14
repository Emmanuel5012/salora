<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispensations', function (Blueprint $t) {
            $t->unsignedBigInteger('gross_minor')->nullable();           // the price of the goods before discount and VAT
            $t->unsignedBigInteger('discount_minor')->default(0);
            $t->string('discount_reason', 300)->nullable();
            $t->unsignedBigInteger('vat_minor')->default(0);
            $t->unsignedBigInteger('approved_by')->nullable();           // the supervisor who approved a large discount
            $t->char('shift_id', 26)->nullable();                        // the cash shift the sale was rung up in
        });

        Schema::table('dispensation_voids', function (Blueprint $t) {
            $t->char('shift_id', 26)->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
        });

        Schema::create('cash_shifts', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26);
            $t->unsignedBigInteger('opened_by');
            $t->timestamp('opened_at');
            $t->unsignedBigInteger('opening_float_minor')->default(0);
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('counted_cash_minor')->nullable();
            $t->bigInteger('expected_cash_minor')->nullable();
            $t->bigInteger('variance_minor')->nullable();                // counted minus expected: negative is cash missing
            $t->string('close_note', 300)->nullable();
            $t->string('open_key', 60)->nullable();                      // "user:facility" while open: one open shift per person per facility
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'open_key'], 'shift_one_open_uq');
            $t->index(['organization_id', 'facility_id', 'opened_at'], 'shift_facility_ix');
            $t->foreign(['organization_id', 'facility_id'], 'cashshift_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        // Goods brought back from a sale, some or all of them. Each return is its own immutable row; the sale itself is never edited.
        Schema::create('dispensation_returns', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('dispensation_id', 26);
            $t->string('number', 30);
            $t->string('reason', 500);
            $t->string('disposition', 10);                               // restock|write_off
            $t->string('refund_method', 20)->nullable();
            $t->string('refund_reference', 100)->nullable();
            $t->unsignedBigInteger('refunded_minor')->default(0);
            $t->unsignedBigInteger('returned_by');
            $t->char('shift_id', 26)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number'], 'return_number_uq');
            $t->index(['organization_id', 'dispensation_id'], 'return_sale_ix');
            $t->foreign(['organization_id', 'dispensation_id'], 'return_sale_fk')->references(['organization_id', 'id'])->on('dispensations')->restrictOnDelete();
        });

        Schema::create('dispensation_return_lines', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('return_id', 26);
            $t->char('dispensation_item_id', 26);
            $t->decimal('quantity', 14, 3);
            $t->foreign(['organization_id', 'return_id'], 'return_line_fk')->references(['organization_id', 'id'])->on('dispensation_returns')->restrictOnDelete();
        });
        foreach (['dispensation_returns', 'dispensation_return_lines'] as $table) {
            AppendOnly::protect($table);
        }
    }

    public function down(): void
    {
        foreach (['dispensation_returns', 'dispensation_return_lines'] as $table) {
            AppendOnly::unprotect($table);
        }
        foreach (['dispensation_return_lines', 'dispensation_returns', 'cash_shifts'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('dispensation_voids', fn (Blueprint $t) => $t->dropColumn(['shift_id', 'approved_by']));
        Schema::table('dispensations', fn (Blueprint $t) => $t->dropColumn(['gross_minor', 'discount_minor', 'discount_reason', 'vat_minor', 'approved_by', 'shift_id']));
    }
};
