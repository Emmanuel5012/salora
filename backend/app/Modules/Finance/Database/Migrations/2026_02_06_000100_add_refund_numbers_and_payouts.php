<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Approving a refund fixes the books; these columns record the other half: that the money really went back, how, and the document given to the patient.
        Schema::table('refunds', function (Blueprint $t) {
            $t->string('refund_number', 30)->nullable();
            $t->string('payout_status', 10)->nullable();             // pending|paid; null until approved (and on refunds approved before this release)
            $t->string('payout_method', 20)->nullable();             // cash|card_pos|bank_transfer|provider_dashboard
            $t->string('payout_reference', 100)->nullable();
            $t->unsignedBigInteger('paid_out_by')->nullable();
            $t->timestamp('paid_out_at')->nullable();
            $t->unique(['organization_id', 'refund_number'], 'ref_number_uq');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $t) {
            $t->dropUnique('ref_number_uq');
            $t->dropColumn(['refund_number', 'payout_status', 'payout_method', 'payout_reference', 'paid_out_by', 'paid_out_at']);
        });
    }
};
