<?php

use App\Support\Database\AppendOnly;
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
        Schema::create('medication_categories', function (Blueprint $t) {
            $this->base($t);
            $t->string('name');
            $t->timestamps();
            $t->unique(['organization_id', 'name']);
        });

        // A medication is a clinical description sitting on top of an inventory item (stock is never duplicated).
        Schema::create('medications', function (Blueprint $t) {
            $this->base($t);
            $t->char('inventory_item_id', 26);
            $t->char('category_id', 26)->nullable();
            $t->string('code', 40);
            $t->string('generic_name');
            $t->string('brand_name')->nullable();
            $t->string('form', 30);                                  // tablet|capsule|syrup|injection|cream|drops|inhaler|suppository|other
            $t->string('strength', 60)->nullable();
            $t->string('default_route', 30)->nullable();
            $t->boolean('is_controlled')->default(false);
            $t->boolean('requires_prescription')->default(true);
            $t->unsignedBigInteger('sale_price_minor')->nullable();
            $t->char('currency', 3)->default('NGN');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
            $t->unique(['organization_id', 'id']);
            $t->unique('inventory_item_id');
            $t->foreign(['organization_id', 'inventory_item_id'], 'med_item_fk')->references(['organization_id', 'id'])->on('inventory_items')->restrictOnDelete();
        });

        Schema::create('medication_ingredients', function (Blueprint $t) {
            $this->base($t);
            $t->char('medication_id', 26);
            $t->string('name', 150);                                 // stored lower-case; used for allergy and interaction matching
            $t->string('strength', 60)->nullable();
            $t->index(['organization_id', 'name'], 'med_ing_org_name_idx');
            $t->foreign(['organization_id', 'medication_id'], 'ing_med_fk')->references(['organization_id', 'id'])->on('medications')->restrictOnDelete();
        });

        // Interaction knowledge is NOT bundled (it is licensed clinical content). Each organization loads its own.
        Schema::create('medication_interactions', function (Blueprint $t) {
            $this->base($t);
            $t->string('ingredient_a', 150);                         // alphabetical pair so (a,b) and (b,a) are one row
            $t->string('ingredient_b', 150);
            $t->string('severity', 20);                              // minor|moderate|major|contraindicated
            $t->string('description', 1000);
            $t->string('source', 150)->nullable();                   // where the rule came from (reference, licence)
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'ingredient_a', 'ingredient_b'], 'interaction_pair_unique');
        });

        Schema::table('prescriptions', function (Blueprint $t) {
            $t->char('dispensing_facility_id', 26)->nullable();       // where the prescriber sent it (defaults to the encounter facility)
        });
        // Phase 3 left prescription_items.medication_id as an unused bigint; the catalogue uses ULIDs.
        Schema::table('prescription_items', function (Blueprint $t) {
            $t->dropColumn('medication_id');
        });
        Schema::table('prescription_items', function (Blueprint $t) {
            $t->char('medication_id', 26)->nullable();
        });

        Schema::create('prescription_verifications', function (Blueprint $t) {
            $this->base($t);
            $t->char('prescription_id', 26);
            $t->string('outcome', 10);                               // approved|rejected
            $t->unsignedBigInteger('pharmacist_user_id');
            $t->text('notes')->nullable();                           // encrypted
            $t->json('warnings')->nullable();                        // [{type, severity, detail}] shown to the pharmacist
            $t->text('override_reason')->nullable();                 // encrypted; required to approve through a serious warning
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['organization_id', 'prescription_id'], 'ver_rx_fk')->references(['organization_id', 'id'])->on('prescriptions')->restrictOnDelete();
        });

        Schema::create('dispensations', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('location_id', 26);
            $t->string('type', 15);                                  // prescription|otc
            $t->char('prescription_id', 26)->nullable();
            $t->char('patient_id', 26)->nullable();                  // OTC walk-in sales may be anonymous
            $t->unsignedBigInteger('dispensed_by');
            $t->char('currency', 3)->default('NGN');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'patient_id'], 'disp_org_patient_idx');
            $t->foreign(['organization_id', 'facility_id'], 'disp_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $t->foreign(['organization_id', 'location_id'], 'disp_location_fk')->references(['organization_id', 'id'])->on('stock_locations')->restrictOnDelete();
        });

        Schema::create('dispensation_items', function (Blueprint $t) {
            $this->base($t);
            $t->char('dispensation_id', 26);
            $t->char('prescription_item_id', 26)->nullable();
            $t->char('medication_id', 26);
            $t->char('batch_id', 26);
            $t->decimal('quantity', 14, 3);
            $t->unsignedBigInteger('unit_price_minor')->nullable();    // snapshot for billing (Phase 6)
            $t->unsignedBigInteger('witness_user_id')->nullable();     // second person for controlled medicines
            $t->index(['organization_id', 'prescription_item_id'], 'ditem_org_rxitem_idx');
            $t->foreign(['organization_id', 'dispensation_id'], 'ditem_disp_fk')->references(['organization_id', 'id'])->on('dispensations')->restrictOnDelete();
            $t->foreign(['organization_id', 'batch_id'], 'ditem_batch_fk')->references(['organization_id', 'id'])->on('inventory_batches')->restrictOnDelete();
            $t->foreign(['organization_id', 'medication_id'], 'ditem_med_fk')->references(['organization_id', 'id'])->on('medications')->restrictOnDelete();
        });

        foreach (['prescription_verifications', 'dispensations', 'dispensation_items'] as $table) {
            AppendOnly::protect($table);
        }
    }

    public function down(): void
    {
        foreach (['prescription_verifications', 'dispensations', 'dispensation_items'] as $table) {
            AppendOnly::unprotect($table);
        }
        foreach (['dispensation_items', 'dispensations', 'prescription_verifications'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('prescription_items', fn (Blueprint $t) => $t->dropColumn('medication_id'));
        Schema::table('prescription_items', fn (Blueprint $t) => $t->unsignedBigInteger('medication_id')->nullable());
        Schema::table('prescriptions', fn (Blueprint $t) => $t->dropColumn('dispensing_facility_id'));
        foreach (['medication_interactions', 'medication_ingredients', 'medications', 'medication_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
