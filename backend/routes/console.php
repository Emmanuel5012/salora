<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Illuminate\Support\Facades\Schedule::command('marketplace:maintain-requests')->dailyAt('02:30');
Illuminate\Support\Facades\Schedule::command('patient-bookings:expire')->everyFiveMinutes()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('patient-bookings:find-late-payments')->hourlyAt(20)->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('marketplace:refresh-availability')->hourly();
Illuminate\Support\Facades\Schedule::command('sync:prune')->dailyAt('03:00');
Illuminate\Support\Facades\Schedule::command('platform:expire-demos')->hourly()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('platform:bill-subscriptions')->dailyAt('01:30')->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('domains:upkeep verify-pending')->everyFiveMinutes()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('domains:upkeep check-certificates')->hourly()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('domains:upkeep maintain')->dailyAt('03:30');
Illuminate\Support\Facades\Schedule::command('integration:upkeep dispatch')->everyMinute()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('integration:upkeep monitor')->everyMinute()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('admissions:accrue-bed-days')->dailyAt('00:15')->withoutOverlapping();

Illuminate\Support\Facades\Schedule::command('messages:dispatch')->everyMinute()->withoutOverlapping();
