<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time codes that let a person set a password without knowing the old one: an invitation (a new account) or a reset (a forgotten
 * password). Global, like users: a person is one identity across organizations. Only a keyed hash of the code is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_setup_codes', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('purpose', 10);                       // invite | reset
            $t->char('code_hash', 64);
            $t->timestamp('expires_at');
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('used_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'purpose'], 'psc_user_purpose_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_setup_codes');
    }
};
