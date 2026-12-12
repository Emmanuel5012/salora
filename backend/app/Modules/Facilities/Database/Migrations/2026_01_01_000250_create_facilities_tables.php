<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facilities', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('parent_facility_id', 26)->nullable();
            $table->string('name');
            $table->string('code', 30);
            $table->string('type', 30)->default('hospital'); // hospital|clinic|laboratory|pharmacy|diagnostic_centre
            $table->string('address_line')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('lga', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->char('country_code', 2)->default('NG');
            $table->decimal('latitude', 10, 7)->nullable();  // spatial POINT column is added with the marketplace (Phase 8)
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'id']);        // enables composite same-tenant FKs
            $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
            $table->foreign('parent_facility_id')->references('id')->on('facilities')->nullOnDelete();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->string('name');
            $table->string('code', 30);
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['facility_id', 'code']);
            $table->index('organization_id');
            // Composite FK: a department can only belong to a facility of the SAME organization.
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
        Schema::dropIfExists('facilities');
    }
};
