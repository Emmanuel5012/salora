<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deployment instances and environments, and the domain registry.
 *
 *  - A deployment instance is one running installation: the shared cloud is ONE instance with many organizations; a dedicated
 *    cloud or hospital-owned installation is one instance per hospital. Environments (production, staging, training) hang off it
 *    and say where traffic for that environment is routed (the edge a domain must point at). No secrets are stored here.
 *  - tenant_domains replaces the unused organization_domains: one row per hostname, with the two proofs (ownership by a TXT
 *    record, routing by a CNAME or address) recorded separately. A domain routes only when its status is 'active'.
 *    See documentation/DEPLOYMENT_ARCHITECTURE.md section 5.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployment_instances', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->string('name', 100)->unique();
            $t->string('model', 20);                                  // shared_saas | dedicated_cloud | on_premises
            $t->string('region', 40)->nullable();
            $t->string('software_version', 30)->nullable();           // reported by the deployment (heartbeat, later phase)
            $t->timestamp('last_seen_at')->nullable();
            $t->string('status', 15)->default('active');              // active | maintenance | retired
            $t->string('hosting_contact', 255)->nullable();           // who to call about the hosting; never a secret
            $t->timestamps();
        });

        Schema::create('deployment_environments', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('instance_id', 26);
            $t->string('kind', 15);                                   // production | staging | training
            $t->string('base_url')->nullable();
            $t->string('api_base_url')->nullable();
            $t->string('edge_hostname')->nullable();                  // what a domain's CNAME must point at
            $t->json('edge_addresses')->nullable();                   // or the addresses an apex domain must resolve to
            $t->string('database_ref', 80)->nullable();               // a label, never a connection string
            $t->string('version', 30)->nullable();
            $t->string('status', 15)->default('active');
            $t->timestamps();
            $t->unique(['instance_id', 'kind']);
            $t->foreign('instance_id')->references('id')->on('deployment_instances')->cascadeOnDelete();
        });

        Schema::table('organizations', function (Blueprint $t) {
            $t->char('deployment_instance_id', 26)->nullable()->after('dedicated_connection');
            $t->index('deployment_instance_id', 'org_deployment_idx');
        });

        // The old table was never used; carry over anything that is there, then replace it.
        Schema::create('tenant_domains', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26)->nullable();
            $t->char('environment_id', 26)->nullable();
            $t->string('hostname')->unique();                          // normalized: lower case, ASCII (punycode), no trailing dot
            $t->string('purpose', 20)->default('staff_portal');       // staff_portal | patient_portal | appointments | public_profile
            $t->string('primary_slot', 60)->nullable()->unique();     // "<organization>:<purpose>" while primary, NULL otherwise: at most one primary per organization and purpose
            $t->string('status', 25)->default('pending_verification'); // pending_verification | ownership_verified | certificate_pending | active | suspended | failed | removed
            $t->text('verification_token')->nullable();                // encrypted; erased when ownership is verified
            $t->timestamp('verification_expires_at')->nullable();
            $t->timestamp('ownership_verified_at')->nullable();
            $t->timestamp('routing_verified_at')->nullable();
            $t->string('certificate_mode', 10)->default('managed');   // managed (the edge issues it) | manual (the hospital installs it)
            $t->string('certificate_status', 15)->default('unknown'); // unknown | valid | expiring | expired | mismatch | untrusted | unreachable
            $t->timestamp('certificate_expires_at')->nullable();
            $t->string('certificate_issuer')->nullable();
            $t->timestamp('certificate_checked_at')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('suspended_at')->nullable();
            $t->string('suspended_reason', 300)->nullable();
            $t->string('failed_reason', 300)->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamp('released_after')->nullable();              // a removed hostname cannot be taken by another organization before this
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'status'], 'td_org_status_idx');
            $t->index('status', 'td_status_idx');
            $t->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $t->foreign(['organization_id', 'facility_id'], 'td_facility_fk')->references(['organization_id', 'id'])->on('facilities');
            $t->foreign('environment_id')->references('id')->on('deployment_environments')->nullOnDelete();
        });

        foreach (DB::table('organization_domains')->get() as $old) {
            $verified = $old->verified_at !== null;
            DB::table('tenant_domains')->insert([
                'id' => $old->id, 'organization_id' => $old->organization_id, 'hostname' => mb_strtolower($old->domain),
                'status' => $verified ? 'certificate_pending' : 'pending_verification',
                'ownership_verified_at' => $old->verified_at, 'created_at' => $old->created_at, 'updated_at' => $old->updated_at,
            ]);
        }
        Schema::drop('organization_domains');
    }

    public function down(): void
    {
        Schema::create('organization_domains', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->string('domain')->unique();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });
        Schema::drop('tenant_domains');
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropIndex('org_deployment_idx');
            $t->dropColumn('deployment_instance_id');
        });
        Schema::drop('deployment_environments');
        Schema::drop('deployment_instances');
    }
};
