<?php

namespace App\Providers;

use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientAllergy;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Models\QueueEntry;
use App\Modules\Sync\Services\SyncRecorder;
use Illuminate\Support\ServiceProvider;

/** Hooks the change feed onto the models a device may hold, without touching the services that change them. */
class SyncServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $rec = fn () => app(SyncRecorder::class);
        Patient::saved(fn ($m) => $rec()->patient($m));
        PatientAllergy::saved(function ($m) use ($rec) {
            if ($p = Patient::query()->find($m->patient_id)) {
                $rec()->patient($p);
            }
        });
        VitalSign::saved(fn ($m) => $rec()->vital($m));
        \App\Modules\Clinical\Models\Encounter::saved(fn ($m) => $rec()->encounter($m));
        QueueEntry::saved(fn ($m) => $rec()->queueEntry($m));
        Queue::saved(fn ($m) => $rec()->queue($m));
        Appointment::saved(fn ($m) => $rec()->appointment($m));
    }
}
