<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The visit that what a doctor orders during a stay belongs to, when the visit that led to the admission is already closed (or there was none). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admissions', fn (Blueprint $t) => $t->char('ward_encounter_id', 26)->nullable());
    }

    public function down(): void
    {
        Schema::table('admissions', fn (Blueprint $t) => $t->dropColumn('ward_encounter_id'));
    }
};
