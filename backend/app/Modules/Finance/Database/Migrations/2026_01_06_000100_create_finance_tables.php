<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function base(Blueprint $t): void
    {
        $t->char('id', 26)->primary();
        $t->char('organization_id', 26);
    }

    private function fk(Blueprint $t, string $col, string $table, string $name): void
    {
        $t->foreign(['organization_id', $col], $name)->references(['organization_id', 'id'])->on($table)->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('billable_services', function (Blueprint $t) {
            $this->base($t);
            $t->string('code', 40);
            $t->string('name');
            $t->string('category', 15);                              // consultation|procedure|bed|other
            $t->unsignedBigInteger('price_minor');
            $t->char('currency', 3)->default('NGN');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('invoices', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('patient_id', 26);
            $t->char('encounter_id', 26)->nullable();
            $t->string('number', 30)->nullable();                    // assigned when issued
            $t->string('status', 10)->default('draft');              // draft|issued|void
            $t->char('currency', 3)->default('NGN');
            $t->unsignedBigInteger('subtotal_minor')->default(0);
            $t->unsignedBigInteger('discount_minor')->default(0);
            $t->string('discount_reason', 300)->nullable();
            $t->unsignedBigInteger('total_minor')->default(0);
            $t->unsignedBigInteger('paid_minor')->default(0);        // payments received minus approved refunds
            $t->unsignedBigInteger('insurer_minor')->default(0);     // currently allocated to insurer claims
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('issued_by')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->unsignedBigInteger('voided_by')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 500)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number']);
            $t->index(['organization_id', 'facility_id', 'status'], 'inv_org_fac_status_idx');
            $t->index(['organization_id', 'patient_id'], 'inv_org_patient_idx');
            $this->fk($t, 'facility_id', 'facilities', 'inv_facility_fk');
            $this->fk($t, 'patient_id', 'patients', 'inv_patient_fk');
        });

        Schema::create('invoice_items', function (Blueprint $t) {
            $this->base($t);
            $t->char('invoice_id', 26);
            $t->string('source_type', 25);                           // lab_request_item|imaging_request|dispensation_item|service|manual
            $t->char('source_id', 26)->nullable();
            $t->string('source_key', 80)->nullable();                // one billable thing is billed on one live invoice
            $t->string('category', 15);                              // consultation|lab|imaging|pharmacy|procedure|bed|other
            $t->string('description');
            $t->decimal('quantity', 14, 3);
            $t->unsignedBigInteger('unit_price_minor');
            $t->unsignedBigInteger('line_total_minor');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'source_key'], 'inv_item_source_uq');
            $t->index(['organization_id', 'invoice_id'], 'inv_item_invoice_idx');
            $this->fk($t, 'invoice_id', 'invoices', 'inv_item_invoice_fk');
        });

        // ---------------------------------------------------------------- general ledger
        Schema::create('ledger_accounts', function (Blueprint $t) {
            $this->base($t);
            $t->string('code', 10);
            $t->string('name');
            $t->string('type', 15);                                  // asset|liability|equity|revenue|contra_revenue|expense
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26)->nullable();
            $t->string('description');
            $t->string('source_type', 25);
            $t->char('source_id', 26);
            $t->string('idempotency_key', 90);                       // posting the same business event twice is impossible
            $t->char('reverses_entry_id', 26)->nullable();
            $t->unsignedBigInteger('total_minor');                   // sum of debits (= sum of credits)
            $t->unsignedBigInteger('posted_by')->nullable();
            $t->timestamp('posted_at')->useCurrent();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'idempotency_key'], 'je_idem_uq');
            $t->unique(['organization_id', 'reverses_entry_id'], 'je_reverses_uq');
            $t->index(['organization_id', 'source_type', 'source_id'], 'je_source_idx');
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('entry_id', 26);
            $t->char('account_id', 26);
            $t->char('facility_id', 26)->nullable();
            $t->unsignedBigInteger('debit_minor')->default(0);
            $t->unsignedBigInteger('credit_minor')->default(0);
            $t->index(['organization_id', 'account_id'], 'jl_account_idx');
            $t->index(['organization_id', 'entry_id'], 'jl_entry_idx');
            $this->fk($t, 'entry_id', 'journal_entries', 'jl_entry_fk');
            $this->fk($t, 'account_id', 'ledger_accounts', 'jl_account_fk');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT jl_one_side CHECK ((debit_minor = 0 AND credit_minor > 0) OR (credit_minor = 0 AND debit_minor > 0))');
        }

        // ---------------------------------------------------------------- payments
        Schema::create('payment_intents', function (Blueprint $t) {
            $this->base($t);
            $t->char('invoice_id', 26);
            $t->string('gateway', 30);
            $t->string('reference', 64)->unique();                   // global: gateway callbacks arrive without tenant context
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->string('status', 15)->default('pending');            // pending|succeeded|failed|needs_review
            $t->string('checkout_url', 500)->nullable();
            $t->string('gateway_event_id', 100)->nullable();
            $t->string('note', 300)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'invoice_id'], 'pi_invoice_idx');
            $this->fk($t, 'invoice_id', 'invoices', 'pi_invoice_fk');
        });

        Schema::create('payments', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('invoice_id', 26);
            $t->char('patient_id', 26);
            $t->string('receipt_number', 30);
            $t->string('method', 20);                                // cash|card_pos|bank_transfer|gateway
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->string('reference', 100)->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->char('intent_id', 26)->nullable()->unique();         // a gateway intent can become at most one payment
            $t->unsignedBigInteger('received_by')->nullable();       // null = gateway callback
            $t->timestamp('received_at')->useCurrent();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'receipt_number'], 'pay_receipt_uq');
            $t->unique(['organization_id', 'idempotency_key'], 'pay_idem_uq');
            $t->index(['organization_id', 'invoice_id'], 'pay_invoice_idx');
            $this->fk($t, 'invoice_id', 'invoices', 'pay_invoice_fk');
        });

        Schema::create('refunds', function (Blueprint $t) {
            $this->base($t);
            $t->char('payment_id', 26);
            $t->char('invoice_id', 26);
            $t->unsignedBigInteger('amount_minor');
            $t->string('reason', 500);
            $t->string('status', 10)->default('requested');          // requested|approved|rejected
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->char('journal_entry_id', 26)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'payment_id'], 'ref_payment_idx');
            $this->fk($t, 'payment_id', 'payments', 'ref_payment_fk');
            $this->fk($t, 'invoice_id', 'invoices', 'ref_invoice_fk');
        });

        // ---------------------------------------------------------------- insurance
        Schema::create('insurers', function (Blueprint $t) {
            $this->base($t);
            $t->string('code', 30);
            $t->string('name');
            $t->string('type', 15);                                  // hmo|insurer|corporate|government
            $t->string('contact_email')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('patient_policies', function (Blueprint $t) {
            $this->base($t);
            $t->char('patient_id', 26);
            $t->char('insurer_id', 26);
            $t->string('plan_name')->nullable();
            $t->text('member_number');                               // encrypted
            $t->char('member_number_index', 64);                     // blind index
            $t->unsignedSmallInteger('coverage_percent')->default(100);
            $t->date('valid_from')->nullable();
            $t->date('valid_to')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'patient_id'], 'pol_patient_idx');
            $t->unique(['organization_id', 'insurer_id', 'member_number_index', 'patient_id'], 'pol_member_uq');
            $this->fk($t, 'patient_id', 'patients', 'pol_patient_fk');
            $this->fk($t, 'insurer_id', 'insurers', 'pol_insurer_fk');
        });

        Schema::create('claims', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('invoice_id', 26);
            $t->char('patient_id', 26);
            $t->char('policy_id', 26);
            $t->char('insurer_id', 26);
            $t->string('number', 30);
            $t->string('status', 12)->default('draft');              // draft|submitted|adjudicated|rejected|settled|cancelled
            $t->unsignedBigInteger('claimed_minor');
            $t->unsignedBigInteger('approved_minor')->nullable();
            $t->unsignedBigInteger('settled_minor')->default(0);
            $t->string('authorization_code', 60)->nullable();
            $t->string('rejection_reason', 500)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('adjudicated_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number']);
            $t->index(['organization_id', 'invoice_id'], 'claim_invoice_idx');
            $t->index(['organization_id', 'status'], 'claim_status_idx');
            $this->fk($t, 'invoice_id', 'invoices', 'claim_invoice_fk');
            $this->fk($t, 'policy_id', 'patient_policies', 'claim_policy_fk');
            $this->fk($t, 'insurer_id', 'insurers', 'claim_insurer_fk');
        });

        Schema::create('claim_settlements', function (Blueprint $t) {
            $this->base($t);
            $t->char('claim_id', 26);
            $t->unsignedBigInteger('amount_minor');
            $t->string('reference', 100);
            $t->unsignedBigInteger('recorded_by');
            $t->char('journal_entry_id', 26)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'claim_id', 'reference'], 'settle_ref_uq');
            $this->fk($t, 'claim_id', 'claims', 'settle_claim_fk');
        });

        foreach (['journal_entries', 'journal_lines', 'payments', 'claim_settlements'] as $table) {
            AppendOnly::protect($table);
        }
    }

    public function down(): void
    {
        foreach (['journal_entries', 'journal_lines', 'payments', 'claim_settlements'] as $table) {
            AppendOnly::unprotect($table);
        }
        foreach (['claim_settlements', 'claims', 'patient_policies', 'insurers', 'refunds', 'payments', 'payment_intents', 'journal_lines', 'journal_entries', 'ledger_accounts', 'invoice_items', 'invoices', 'billable_services'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
