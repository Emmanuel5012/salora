<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A result (or MAR entry) can be superseded at most once. Check-then-insert alone would race; these unique
 * indexes make a second concurrent correction fail at the database instead of creating two "current" rows.
 * NULLs are allowed many times, so ordinary first entries are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_results', fn (Blueprint $t) => $t->unique('supersedes_id', 'lab_results_supersedes_unique'));
        Schema::table('medication_administrations', fn (Blueprint $t) => $t->unique('corrects_id', 'mar_corrects_unique'));
    }

    public function down(): void
    {
        Schema::table('lab_results', fn (Blueprint $t) => $t->dropUnique('lab_results_supersedes_unique'));
        Schema::table('medication_administrations', fn (Blueprint $t) => $t->dropUnique('mar_corrects_unique'));
    }
};
