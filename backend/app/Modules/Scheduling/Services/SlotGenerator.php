<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Facilities\Models\Facility;
use App\Modules\Platform\Models\Organization;
use App\Modules\Scheduling\Models\DoctorSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Materialises a recurring schedule into concrete, individually bookable slots (stored in UTC). */
class SlotGenerator
{
    public const MAX_DAYS = 62;

    /** @return int number of NEW slots created (existing ones are left untouched) */
    public function generate(DoctorSchedule $schedule, CarbonImmutable $fromDate, CarbonImmutable $toDate): int
    {
        $facility = Facility::query()->findOrFail($schedule->facility_id);
        $tz = $facility->timezone ?: Organization::query()->find($schedule->organization_id)->timezone;
        $created = 0;

        for ($day = $fromDate->startOfDay(); $day <= $toDate->startOfDay(); $day = $day->addDay()) {
            if ($day->dayOfWeek !== (int) $schedule->weekday
                || $day->lt($schedule->valid_from->startOfDay())
                || ($schedule->valid_to && $day->gt($schedule->valid_to->startOfDay()))) {
                continue;
            }

            $date = $day->format('Y-m-d');
            $cursor = CarbonImmutable::parse("{$date} {$schedule->start_time}", $tz);
            $end = CarbonImmutable::parse("{$date} {$schedule->end_time}", $tz);

            while ($cursor->addMinutes($schedule->slot_minutes) <= $end) {
                $slotEnd = $cursor->addMinutes($schedule->slot_minutes);
                if ($cursor->isFuture()) {
                    $created += DB::table('schedule_slots')->insertOrIgnore([
                        'id' => (string) Str::ulid(), 'organization_id' => $schedule->organization_id, 'facility_id' => $schedule->facility_id,
                        'schedule_id' => $schedule->id, 'provider_membership_id' => $schedule->provider_membership_id,
                        'starts_at' => $cursor->utc()->format('Y-m-d H:i:s'), 'ends_at' => $slotEnd->utc()->format('Y-m-d H:i:s'),
                        'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $cursor = $slotEnd;
            }
        }

        return $created;
    }
}
