<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_requests', function (Blueprint $t) {
            $t->unsignedTinyInteger('reschedule_count')->default(0)->after('preferred_window');
        });
    }

    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $t) {
            $t->dropColumn('reschedule_count');
        });
    }
};
