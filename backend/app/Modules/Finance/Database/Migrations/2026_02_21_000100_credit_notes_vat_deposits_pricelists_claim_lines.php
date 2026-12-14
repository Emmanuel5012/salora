<?php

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
        Schema::table('invoices', function (Blueprint $t) {
            $t->unsignedBigInteger('credited_minor')->default(0);       // reduced by credit notes after issue
            $t->unsignedBigInteger('taxable_minor')->default(0);        // lines in VAT categories, before discount
            $t->unsignedBigInteger('vat_minor')->default(0);            // VAT included in total_minor
            $t->decimal('vat_rate_percent', 5, 2)->default(0);          // the rate used, so an old invoice always explains itself
            $t->char('price_list_insurer_id', 26)->nullable();          // service lines were priced from this payer's price list where it has a price
        });

        Schema::create('credit_notes', function (Blueprint $t) {
            $this->base($t);
            $t->char('invoice_id', 26);
            $t->char('facility_id', 26);
            $t->string('number', 30);
            $t->unsignedBigInteger('net_minor');                         // the lines credited
            $t->unsignedBigInteger('vat_minor')->default(0);
            $t->unsignedBigInteger('amount_minor');                      // net + VAT: what comes off the invoice
            $t->string('reason', 500);
            $t->unsignedBigInteger('issued_by');
            $t->timestamp('issued_at');
            $t->char('journal_entry_id', 26)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number'], 'credit_note_number_uq');
            $t->index(['organization_id', 'invoice_id'], 'credit_note_invoice_ix');
            $t->foreign(['organization_id', 'invoice_id'], 'credit_note_invoice_fk')->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });

        Schema::create('credit_note_lines', function (Blueprint $t) {
            $this->base($t);
            $t->char('credit_note_id', 26);
            $t->char('invoice_item_id', 26);
            $t->decimal('quantity', 14, 3);
            $t->unsignedBigInteger('amount_minor');
            $t->foreign(['organization_id', 'credit_note_id'], 'cn_line_note_fk')->references(['organization_id', 'id'])->on('credit_notes')->restrictOnDelete();
        });

        Schema::create('insurer_service_prices', function (Blueprint $t) {
            $this->base($t);
            $t->char('insurer_id', 26);
            $t->char('service_id', 26);
            $t->unsignedBigInteger('price_minor');
            $t->timestamps();
            $t->unique(['insurer_id', 'service_id'], 'insurer_service_price_uq');
        });

        Schema::table('patient_policies', function (Blueprint $t) {
            $t->unsignedBigInteger('annual_deductible_minor')->default(0);   // the patient pays the first part of each policy year's claimable charges
            $t->unsignedBigInteger('copay_fixed_minor')->default(0);         // and this fixed amount on each claim
        });

        Schema::table('claims', function (Blueprint $t) {
            $t->unsignedBigInteger('deductible_applied_minor')->default(0);
            $t->unsignedBigInteger('copay_applied_minor')->default(0);
        });

        Schema::create('claim_lines', function (Blueprint $t) {
            $this->base($t);
            $t->char('claim_id', 26);
            $t->char('invoice_item_id', 26);
            $t->string('description');
            $t->unsignedBigInteger('claimed_minor');
            $t->unsignedBigInteger('approved_minor')->nullable();
            $t->string('rejection_reason', 300)->nullable();
            $t->unique(['claim_id', 'invoice_item_id'], 'claim_line_once_uq');
            $t->foreign(['organization_id', 'claim_id'], 'claim_line_claim_fk')->references(['organization_id', 'id'])->on('claims')->restrictOnDelete();
        });

        Schema::create('patient_deposits', function (Blueprint $t) {
            $this->base($t);
            $t->char('patient_id', 26);
            $t->char('facility_id', 26);
            $t->string('number', 30);
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedBigInteger('applied_minor')->default(0);
            $t->unsignedBigInteger('refunded_minor')->default(0);
            $t->string('method', 20);                                    // cash|card_pos|bank_transfer
            $t->string('reference', 100)->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->unsignedBigInteger('received_by');
            $t->timestamp('received_at');
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number'], 'deposit_number_uq');
            $t->unique(['organization_id', 'idempotency_key'], 'deposit_idem_uq');
            $t->index(['organization_id', 'patient_id'], 'deposit_patient_ix');
            $t->foreign(['organization_id', 'patient_id'], 'deposit_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });

        Schema::create('deposit_applications', function (Blueprint $t) {
            $this->base($t);
            $t->char('deposit_id', 26);
            $t->char('invoice_id', 26);
            $t->char('payment_id', 26);
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedBigInteger('applied_by');
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['organization_id', 'deposit_id'], 'dep_app_deposit_fk')->references(['organization_id', 'id'])->on('patient_deposits')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['deposit_applications', 'patient_deposits', 'claim_lines', 'insurer_service_prices', 'credit_note_lines', 'credit_notes'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('claims', fn (Blueprint $t) => $t->dropColumn(['deductible_applied_minor', 'copay_applied_minor']));
        Schema::table('patient_policies', fn (Blueprint $t) => $t->dropColumn(['annual_deductible_minor', 'copay_fixed_minor']));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['credited_minor', 'taxable_minor', 'vat_minor', 'vat_rate_percent', 'price_list_insurer_id']));
    }
};
