<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The visit that notes, vital signs and orders for a patient in the emergency department are written on. It is opened when the first of them is needed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ed_visits', function (Blueprint $t) {
            $t->char('encounter_id', 26)->nullable();
            $t->index(['organization_id', 'encounter_id'], 'ed_encounter_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ed_visits', function (Blueprint $t) {
            $t->dropIndex('ed_encounter_idx');
            $t->dropColumn('encounter_id');
        });
    }
};
