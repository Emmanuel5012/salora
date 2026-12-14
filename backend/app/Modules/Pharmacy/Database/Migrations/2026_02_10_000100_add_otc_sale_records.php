<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dispensations are append-only, so everything about the sale itself is written when it is made; a later void is its own row.
        Schema::table('dispensations', function (Blueprint $t) {
            $t->string('sale_number', 30)->nullable();               // OTC sales only; null on sales made before numbers existed
            $t->string('payment_method', 20)->nullable();            // cash|card_pos|bank_transfer: how the customer paid at the counter
            $t->string('payment_reference', 100)->nullable();
            $t->unsignedBigInteger('paid_minor')->nullable();        // equals the sale total; a record of the counter tender, NOT a ledger posting
            $t->unique(['organization_id', 'sale_number'], 'disp_sale_number_uq');
            $t->index(['organization_id', 'facility_id', 'created_at'], 'disp_facility_time_ix');
        });

        Schema::create('dispensation_voids', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('dispensation_id', 26);
            $t->string('reason', 500);
            $t->string('disposition', 10);                           // restock: the goods went back on the shelf; write_off: returned but not resellable
            $t->string('refund_method', 20)->nullable();
            $t->string('refund_reference', 100)->nullable();
            $t->unsignedBigInteger('refunded_minor')->default(0);
            $t->unsignedBigInteger('voided_by');
            $t->timestamp('voided_at')->useCurrent();
            $t->unique('dispensation_id', 'disp_void_once_uq');       // a sale can be voided only once, enforced by the database
            $t->foreign(['organization_id', 'dispensation_id'], 'disp_void_disp_fk')->references(['organization_id', 'id'])->on('dispensations')->restrictOnDelete();
        });
        AppendOnly::protect('dispensation_voids');
    }

    public function down(): void
    {
        AppendOnly::unprotect('dispensation_voids');
        Schema::dropIfExists('dispensation_voids');
        Schema::table('dispensations', function (Blueprint $t) {
            $t->dropIndex('disp_facility_time_ix');
            $t->dropUnique('disp_sale_number_uq');
            $t->dropColumn(['sale_number', 'payment_method', 'payment_reference', 'paid_minor']);
        });
    }
};
