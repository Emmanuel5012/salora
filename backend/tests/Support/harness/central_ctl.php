<?php

/*
 * A control script for the two-instance test harness: runs inside the CENTRAL instance's environment (its own database, storage and cache),
 * never the developer's. Usage: php central_ctl.php init | approve-profile <external_id> | booking <reference>
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$out = static fn (array $d) => print json_encode($d)."\n";
switch ($argv[1] ?? '') {
    case 'init':
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('db:seed', ['--force' => true]);
        $owner = new App\Models\User(['name' => 'Harness Owner', 'email' => 'owner@harness.invalid', 'password' => bin2hex(random_bytes(12))]);
        $owner->save();
        $org = app(App\Modules\Platform\Services\OrganizationProvisioner::class)->provision(['name' => 'Harness Hospital Ltd', 'owner_user_id' => $owner->id, 'plan_code' => 'professional']);
        $r = app(App\Modules\Integration\Services\ConnectionRegistry::class)->create($org, 'pull_connector', ['profile:write', 'catalogue:write', 'availability:write', 'events:read', 'bookings:read', 'bookings:write', 'health:write']);
        $out(['client_id' => $r['connection']->client_id, 'client_secret' => $r['client_secret'], 'organization_id' => $org->id]);
        break;
    case 'approve-profile':
        $p = App\Modules\Integration\Models\ProviderPublicProfile::query()->where('external_id', $argv[2])->firstOrFail();
        app(App\Modules\Integration\Services\PublicationService::class)->review($p, 'approve', true, null);
        $out(['status' => $p->refresh()->status]);
        break;
    case 'booking':
        $r = App\Modules\Integration\Models\ProviderBookingRequest::query()->where('reference', $argv[2])->firstOrFail();
        $history = App\Modules\Integration\Models\BookingRequestHistory::query()->where('request_id', $r->id)->orderBy('occurred_at')->orderBy('id')->get(['status', 'source'])->map(fn ($h) => $h->status.'/'.$h->source)->all();
        $out(['status' => $r->status, 'hospital_reference' => $r->hospital_reference, 'history' => $history,
            'events' => App\Modules\Integration\Models\IntegrationEvent::query()->where('aggregate_id', $r->id)->orderBy('sequence')->get(['type', 'status'])->map(fn ($e) => $e->type.'/'.$e->status)->all()]);
        break;
    case 'counts':
        $out(['webhooks' => DB::table('integration_webhooks')->count(), 'connections' => DB::table('integration_connections')->count(), 'inbox' => Schema::hasTable('connector_booking_inbox') ? DB::table('connector_booking_inbox')->count() : null,
            'checkpoint' => (int) DB::table('integration_sync_checkpoints')->value('last_acked_sequence'), 'patients' => DB::table('patients')->count()]);
        break;
    default:
        fwrite(STDERR, "unknown action\n");
        exit(2);
}
