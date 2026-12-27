<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A doctor can end one medicine of a prescription at any time, also after the pharmacy has given it out. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescription_items', function (Blueprint $t) {
            $t->timestamp('stopped_at')->nullable();
            $t->unsignedBigInteger('stopped_by')->nullable();
            $t->text('stop_reason')->nullable();                      // encrypted
        });
    }

    public function down(): void
    {
        Schema::table('prescription_items', fn (Blueprint $t) => $t->dropColumn(['stopped_at', 'stopped_by', 'stop_reason']));
    }
};
