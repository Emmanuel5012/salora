<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Clinical\Models\DiagnosisCatalogue;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\EncounterDiagnosis;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Clinical\Services\ClinicalNoteService;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Clinical\Services\PrescriptionService;
use App\Modules\Clinical\Services\ReferralService;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Finance\Services\BillingService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Services\AdmissionService;
use App\Modules\Operations\Services\EmergencyService;
use App\Modules\Operations\Services\EmergencyVisitRecord;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Pharmacy\Models\DispensationItem;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\MedicationIngredient;
use App\Modules\Pharmacy\Services\PharmacyService;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Services\AppointmentService;
use App\Modules\Sync\Services\SyncRecorder;
use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * The weeks before today, so that the reports have something to show: visits with a diagnosis, appointments that were kept and missed, tests, medicines, stays,
 * emergencies, operations, bills and payments of invented people who appear nowhere else in the demo.
 *
 * Each step runs through the service the real screens use, with the clock set to the moment it would have happened. A day that has a visit is finished and
 * never touched again, so a later load only adds the days since the last one. What happens on a day follows from its date alone: no two demos differ.
 */
class DemoHistory
{
    private const PEOPLE = [
        ['Amara', 'Sampleton', 'female', '1991-05-12'], ['Bamidele', 'Testwell', 'male', '1968-09-30'], ['Comfort', 'Demoville', 'female', '1983-02-17'], ['David', 'Fictionson', 'male', '2009-12-05'],
        ['Ebere', 'Placeham', 'female', '1996-08-08'], ['Festus', 'Mockridge', 'male', '1954-04-21'], ['Gloria', 'Examplewood', 'female', '1977-10-02'], ['Habib', 'Trialson', 'male', '1989-01-26'],
        ['Isioma', 'Samplefield', 'female', '2013-06-19'], ['Joseph', 'Demobridge', 'male', '1962-07-07'], ['Khadija', 'Testbury', 'female', '1993-11-15'], ['Lanre', 'Fictionham', 'male', '1981-03-03'],
        ['Maryam', 'Mockfield', 'female', '1999-09-09'], ['Nnamdi', 'Exampleford', 'male', '1972-12-28'], ['Ovie', 'Placeworth', 'male', '2005-05-25'], ['Patience', 'Trialwood', 'female', '1959-08-14'],
        ['Rasheed', 'Samplestone', 'male', '1986-06-06'], ['Sade', 'Demofield', 'female', '1995-02-02'], ['Terna', 'Testham', 'male', '1979-04-11'], ['Uche', 'Fictionfield', 'female', '2017-10-23'],
        ['Victor', 'Mockwell', 'male', '1965-01-19'], ['Wuraola', 'Examplebridge', 'female', '1988-07-27'], ['Yakubu', 'Placeford', 'male', '1970-11-11'], ['Zainab', 'Trialham', 'female', '2002-03-31'],
    ];

    /** The medicines given out in these weeks. Nothing else in the demo uses them, so the stock pages keep what they show. [code, name, form, strength, only with a prescription, price]. */
    private const MEDICINES = [
        'act' => ['DEMO-ACT', 'DEMO Artemether with lumefantrine', 'tablet', '20/120 mg', true, 15000], 'pressure' => ['DEMO-LISIN10', 'DEMO Lisinopril', 'tablet', '10 mg', true, 12000],
        'sugar' => ['DEMO-METF500', 'DEMO Metformin', 'tablet', '500 mg', true, 6000], 'stomach' => ['DEMO-OMEP20', 'DEMO Omeprazole', 'capsule', '20 mg', true, 10000],
        'pain' => ['DEMO-IBU400', 'DEMO Ibuprofen', 'tablet', '400 mg', false, 5000], 'salts' => ['DEMO-ORS', 'DEMO Oral rehydration salts', 'sachet', '20.5 g', false, 25000],
    ];

    /** Why people came: [diagnosis, how often, complaint, found, [medicine, dose, how often, days, quantity], [test => values]]. Invented, and no guide to treating anybody. */
    private const CASES = [
        ['B54', 5, 'Fever and headache for two days', 'Temperature 38.6. No danger signs.', ['act', '4 tablets', 'twice a day', 3, 24], ['MP' => ['MP' => 'Seen ++']]],
        ['I10', 4, 'Blood pressure review', 'Pressure is still a little high. Feels well.', ['pressure', '1 tablet', 'once a day', 28, 28], null],
        ['J06.9', 4, 'Cough and running nose', 'Throat is red, chest is clear.', null, null],
        ['A09', 2, 'Loose stools since yesterday', 'Drinks well, not dehydrated.', ['salts', '1 sachet in a litre of water', 'after every loose stool', 2, 6], null],
        ['E11.9', 3, 'Diabetes check', 'No new problems. Feet are healthy.', ['sugar', '1 tablet', 'twice a day', 28, 56], ['K' => ['K' => '4.2']]],
        ['M54.5', 2, 'Back pain after lifting', 'Pain when bending. Legs are strong.', ['pain', '1 tablet', '3 times a day, after food', 5, 15], null],
        ['K29.7', 2, 'Burning pain in the stomach', 'Soft belly, a little sore at the top.', ['stomach', '1 capsule', 'once a day, before breakfast', 14, 14], null],
        ['D64.9', 1, 'Tired and pale for a month', 'Pale inside the eyelids. Heart sounds are normal.', null, ['FBC' => ['HB' => '9.8', 'WBC' => '6.2']]],
        ['R51', 2, 'Headache since the morning', 'No stiffness of the neck, sees well.', ['pain', '1 tablet', 'when in pain, up to 3 times a day', 3, 9], null],
        ['Z00.0', 1, 'Check-up for a new job', 'Healthy.', null, ['FBC' => ['HB' => '13.4', 'WBC' => '6.8']]],
    ];

    /** [diagnosis, complaint, how they came, colour, found, how it ended, note] */
    private const EMERGENCIES = [
        ['T14.9', 'Fell from a motorcycle', 'walk_in', 'yellow', 'Grazes on both arms, moves everything.', 'discharged', 'Wounds cleaned and dressed. Comes back in two days.'],
        ['J45.9', 'Cannot get enough air', 'walk_in', 'orange', 'Wheezes, speaks in short sentences.', 'discharged', 'Breathes easily after the inhaler.'],
        ['R10.4', 'Strong pain in the belly', 'ambulance', 'orange', 'Pain low on the right side.', 'transferred', 'Sent to a hospital with a surgeon on duty.'],
        ['R50.9', 'High fever at night', 'walk_in', 'yellow', 'Temperature 39.4, awake and drinking.', 'discharged', 'Fever went down. Clinic tomorrow morning.'],
        ['S06.0', 'Hit the head at football', 'walk_in', 'yellow', 'Awake, remembers everything.', 'discharged', 'Watched for three hours, no change. Knows what to look out for.'],
        [null, 'Sore toe', 'walk_in', 'blue', 'Walks well, no wound.', 'lwbs', 'Not in the waiting room when called twice.'],
    ];

    private const REASON = 'DEMO DATA: invented work for an earlier day';

    private Facility $facility;

    /** @var array<string, User> */
    private array $staff;

    private string $doctor;

    private DemoActivity $day;

    private DemoTheatre $theatre;

    /** The start of the day being filled, on the hospital's own clock. */
    private CarbonImmutable $date;

    /** @var array<int, Patient> */
    private array $people = [];

    /** @var array<string, Medication> */
    private array $medicines = [];

    public function __construct(
        private readonly PatientService $patients, private readonly AppointmentService $appointments, private readonly EncounterService $encounters, private readonly ClinicalNoteService $notes,
        private readonly PrescriptionService $prescriptions, private readonly PharmacyService $pharmacy, private readonly ReferralService $referrals, private readonly InventoryService $stock,
        private readonly BillingService $billing, private readonly PaymentService $payments, private readonly AdmissionService $admissions, private readonly EmergencyService $emergency,
        private readonly EmergencyVisitRecord $emergencyRecord, private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, User>  $staff
     * @param  CarbonImmutable  $today  the start of the hospital's own day
     * @param  callable(string, callable): void  $part
     */
    public function load(Facility $facility, array $staff, string $doctorMembership, DemoActivity $day, DemoTheatre $theatre, CarbonImmutable $today, callable $part): void
    {
        [$this->facility, $this->staff, $this->doctor, $this->day, $this->theatre] = [$facility, $staff, $doctorMembership, $day, $theatre];
        $days = (int) config('salora.demo.history_days', 56);
        if ($days < 1) {
            return;
        }
        $left = 0;
        $part('Earlier weeks', function () use ($days, $today, &$left) {
            $clock = Carbon::getTestNow();
            try {
                $missing = $this->missing($today, $days);
                if ($missing) {
                    $this->date = $missing[0];
                    $this->prepare();
                }
                // The staff phones hear about the people, who can be looked up, and not about every step of weeks ago.
                SyncRecorder::quietly(function () use ($missing, $today, &$left) {
                    $until = microtime(true) + (float) config('salora.demo.history_seconds', 75);
                    foreach ($missing as $n => $date) {
                        $this->date = $date;
                        $this->fill($today);
                        if (microtime(true) > $until && $left = count($missing) - $n - 1) {
                            break;
                        }
                    }
                });
            } finally {
                Carbon::setTestNow($clock);          // whatever happens, the clock is right again
            }
        });
        // Kept, and said: a slow server stops in good time instead of being cut off with nothing to show for it.
        $left && $part('Earlier weeks', fn () => throw new DemoException('more_to_load', "{$left} of the days before today are still to come. Load the demo data again to add them.", 409));
    }

    /** @return array<int, CarbonImmutable> the days before today on which none of these people was seen: first the last 30, which the reports open with, then those before; each oldest first, so that numbers rise with time */
    private function missing(CarbonImmutable $today, int $days): array
    {
        $ids = [];
        foreach (self::PEOPLE as [$first, $last]) {
            $ids[] = Patient::query()->where('search_name', Patient::searchName($first, null, $last))->value('id');
        }
        $zone = $today->getTimezone();
        $seen = Encounter::query()->whereIn('patient_id', array_filter($ids))->where('started_at', '>=', $today->subDays($days)->utc())->pluck('started_at')->map(fn ($at) => $at->copy()->setTimezone($zone)->toDateString())->flip();

        return array_values(array_filter(array_map(fn (int $ago) => $today->subDays($ago), [...range(min($days, 30), 1), ...($days > 30 ? range($days, 31) : [])]), fn (CarbonImmutable $d) => ! isset($seen[$d->toDateString()])));
    }

    /** The people, their medicines, and the room they wait in. */
    private function prepare(): void
    {
        $this->at(7);
        $this->people = [];
        foreach (self::PEOPLE as [$first, $last, $sex, $born]) {
            $p = Patient::query()->where('search_name', Patient::searchName($first, null, $last))->first()
                ?? $this->as('Receptionist', fn (User $by) => $this->patients->register(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => $born, 'sex' => $sex, 'registered_facility_id' => $this->facility->id], $by, true));
            if ($p->status === 'active') {
                $this->people[] = $p;           // one a visitor deactivated or merged is left alone
            }
        }
        foreach (self::MEDICINES as $key => [$code, $name, $form, $strength, $prescribed, $price]) {
            $item = InventoryItem::query()->firstOrCreate(['code' => $code], ['name' => "{$name} {$strength}", 'type' => 'medication', 'unit' => $form, 'reorder_level' => 40, 'track_expiry' => true]);
            $m = Medication::query()->firstOrCreate(['code' => $code], ['generic_name' => $name, 'form' => $form, 'strength' => $strength, 'is_controlled' => false, 'requires_prescription' => $prescribed, 'sale_price_minor' => $price, 'inventory_item_id' => $item->id, 'is_active' => true]);
            if ($m->wasRecentlyCreated) {
                MedicationIngredient::query()->create(['medication_id' => $m->id, 'name' => mb_strtolower($name), 'strength' => $strength]);
            }
            $this->medicines[$key] = $m->refresh();
        }
        Queue::query()->firstOrCreate(['facility_id' => $this->facility->id, 'name' => 'General outpatient'], ['status' => 'open']);
        $this->day->laboratoryList();
    }

    /** A number from 0 to below [$of] that is always the same for this day and this question. */
    private function pick(string $what, int $of): int
    {
        return crc32($this->date->toDateString().$what) % $of;
    }

    /** Sets the clock to a time on the day being filled. */
    private function at(int $hour, int $minutes = 0): CarbonImmutable
    {
        $at = $this->date->setTime($hour, 0)->addMinutes($minutes)->utc();
        Carbon::setTestNow($at);

        return $at;
    }

    private function as(string $role, callable $step): mixed
    {
        $before = auth()->user();
        auth()->setUser($this->staff[$role]);
        try {
            return $step($this->staff[$role]);
        } finally {
            $before ? auth()->setUser($before) : auth()->forgetUser();
        }
    }

    private function fill(CarbonImmutable $today): void
    {
        if (! $this->people) {
            return;
        }
        $number = (int) $this->date->startOfDay()->diffInDays($this->date->setDate(2026, 1, 5)->startOfDay(), true);       // days since a Monday: who comes and what recurs follows from it
        $ago = (int) round($this->date->diffInDays($today, true));
        $weekend = $this->date->isWeekend();
        $visits = match (true) {
            $this->date->isSunday() => 0,
            $weekend => 1 + $this->pick('visits', 2),
            default => 2 + $this->pick('visits', 3) + ($ago <= 30 ? $this->pick('busier', 2) : 0),
        };
        $who = fn (int $n) => $this->people[($number * 5 + $n) % count($this->people)];         // five a day in turn: nobody comes twice on one day

        $cases = [];
        foreach (self::CASES as $case) {
            array_push($cases, ...array_fill(0, $case[1], $case));
        }
        for ($n = 0; $n < $visits; $n++) {
            $this->seen($who($n), $cases[$this->pick("case{$n}", count($cases))], $n, booked: $this->pick("booked{$n}", 10) < 7, refund: $n === 0 && $number % 17 === 3, referred: $n === 1 && $number % 9 === 2);
        }
        if (! $weekend && $this->pick('missed', 5) < 3) {
            $this->missed($who(5), late: $this->pick('missed', 5) > 0);
        }
        if ($this->date->isSunday() || $this->pick('emergency', 5) < 2) {
            $this->emergency($who(6), self::EMERGENCIES[$this->date->isSunday() ? $this->pick('kind', 5) : $this->pick('kind', 6)]);
        }
        if ($number % 4 === 0 && $ago > 1) {
            $this->stay($who(23), min(1 + $this->pick('nights', 3), $ago - 1));        // the one who is next in turn only after they have gone home
        }
        if (! $weekend && $number % 3 === 0) {
            $start = $this->at(10);
            $this->at(20);                                      // by the evening it is over, and written down
            $this->theatre->past($who(7), $start, intdiv($number, 3));
        }
        if ($this->pick('counter', 5) < 3) {
            $this->overTheCounter($this->pick('counter', 5) === 0 ? ['salts', 5] : ['pain', 10]);
        }
    }

    /** One visit from the waiting room to the bill. */
    private function seen(Patient $p, array $case, int $n, bool $booked, bool $refund, bool $referred): void
    {
        [$code, , $complaint, $found, $medicine, $tests] = $case;
        [$hour, $minute] = [8 + $n, 10 + $n * 8 + $this->pick("minute{$n}", 12)];
        $queue = Queue::query()->where('facility_id', $this->facility->id)->where('name', 'General outpatient')->where('status', 'open')->first();       // a visitor may have closed it
        $entry = null;
        if ($queue) {
            $entry = $this->as('Receptionist', function (User $by) use ($p, $queue, $complaint, $booked, $hour, $minute) {
                if (! $booked) {
                    $this->at($hour, $minute - 9);

                    return $this->appointments->walkIn($queue, $p->id, $by, $complaint);
                }
                $time = $this->at($hour, $minute);
                $this->at(-9);                                      // asked for in the afternoon of the day before
                $a = $this->appointments->confirm($this->appointments->request($this->facility->id, $p->id, $time, $by, $complaint), $by);
                $this->at($hour, $minute - 6);

                return $this->appointments->checkIn($a, $queue, $by);
            });
        }

        $this->at($hour, $minute);
        $visit = $this->as('Doctor', function (User $by) use ($entry, $p, $complaint) {
            $entry && $this->appointments->advanceEntry($entry, 'start', $by);

            return $this->encounters->start(['patient_id' => $p->id, 'facility_id' => $this->facility->id, 'type' => 'outpatient', 'chief_complaint' => $complaint] + ($entry ? ['appointment_id' => $entry->appointment_id] : []), $by, $this->doctor);
        });
        $this->measure($visit, $code === 'B54' ? 38.6 : 36.7, $code === 'I10' ? 148 : 122);
        $this->at($hour, $minute + 9);
        $rx = $this->as('Doctor', function (User $by) use ($visit, $code, $found, $medicine) {
            $this->diagnose($visit, $code, $by);
            $this->notes->sign($this->notes->create($visit, 'soap', "Invented demo note. {$found}", $by), $by);

            return $medicine ? $this->prescribe($visit, $medicine, $by) : null;
        });
        $request = $tests ? $this->day->labWork($p, $tests, $complaint, fn (int $later) => $this->at($hour, $minute + 10 + $later)) : null;
        if ($referred) {
            $this->refer($visit);
        }
        $this->at($hour, $minute + ($tests ? 75 : 14));
        $this->as('Doctor', function (User $by) use ($visit, $entry) {
            $this->encounters->complete($visit->refresh(), 'discharged', 'Come back if it does not get better (invented).');
            $entry && $this->appointments->advanceEntry($entry->refresh(), 'complete', $by);
        });

        $given = $rx ? $this->giveOut($rx, $medicine[0], $medicine[4]) : null;
        $this->at($hour, $minute + ($tests ? 85 : 25));
        $charges = array_map(fn ($id) => ['lab_request_item', $id], $request ? LabRequestItem::query()->where('request_id', $request->id)->pluck('id')->all() : []);
        $this->bill($p, $visit, [...$charges, ...($given ? [['dispensation_item', $given]] : [])], $n, $refund);
    }

    private function measure(Encounter $visit, float $temperature, int $pressure): void
    {
        $this->as('Nurse', fn (User $by) => VitalSign::query()->create(['encounter_id' => $visit->id, 'patient_id' => $visit->patient_id, 'recorded_by' => $by->id, 'recorded_at' => now(),
            'systolic_mmhg' => $pressure, 'diastolic_mmhg' => $pressure - 42, 'pulse_bpm' => 76, 'temperature_c' => $temperature, 'spo2_percent' => 98]));
    }

    private function diagnose(Encounter $visit, string $code, User $by): void
    {
        $c = DiagnosisCatalogue::query()->where('system', 'icd10')->where('code', $code)->where('is_active', true)->first();
        $c && EncounterDiagnosis::query()->create(['encounter_id' => $visit->id, 'patient_id' => $visit->patient_id, 'type' => 'confirmed', 'is_primary' => true, 'status' => 'active', 'recorded_by' => $by->id,
            'catalogue_id' => $c->id, 'system' => $c->system, 'code' => $c->code, 'description' => $c->title]);
    }

    private function prescribe(Encounter $visit, array $medicine, User $by)
    {
        [$key, $dose, $often, $days, $quantity] = $medicine;
        $m = $this->medicines[$key];

        return $m->is_active ? $this->prescriptions->issue($visit, [['medication_id' => $m->id, 'medication_name' => $m->generic_name, 'dose' => $dose, 'route' => 'oral', 'frequency' => $often, 'duration_days' => $days, 'quantity' => $quantity]],
            $by, self::REASON, null, self::REASON, null, ['interaction_override_reason' => self::REASON]) : null;
    }

    /** @return string the line of the supply, for the bill */
    private function giveOut($rx, string $medicine, int $quantity): string
    {
        return $this->as('Pharmacist', function (User $by) use ($rx, $medicine, $quantity) {
            $this->pharmacy->verify($rx->refresh(), 'approved', null, self::REASON, true, [], $by);
            $d = $this->pharmacy->dispense($rx->refresh(), $this->shelf($medicine, $quantity, $by), [['prescription_item_id' => $rx->items()->value('id'), 'quantity' => (string) $quantity]], self::REASON, $by);

            return DispensationItem::query()->where('dispensation_id', $d->id)->value('id');
        });
    }

    /** The dispensary, with enough of a medicine on its shelf: a new box is brought when it runs low. */
    private function shelf(string $medicine, int $needed, User $by): StockLocation
    {
        $location = StockLocation::query()->where('facility_id', $this->facility->id)->where('name', 'DEMO Dispensary')->firstOrFail();
        $m = $this->medicines[$medicine];
        if ((float) $this->stock->onHand($m->inventory_item_id, $this->facility->id) < $needed + 20) {
            $expiry = now()->addMonths(18);
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $m->inventory_item_id, 'batch_number' => $m->code.'-'.$expiry->format('ymd')], ['expiry_date' => $expiry->format('Y-m-d')]);
            $this->stock->receive(InventoryItem::query()->findOrFail($m->inventory_item_id), $location, '200', $batch, 'opening', $by);
        }

        return $location;
    }

    /** Most pay at once, some a part, and a few still owe it. */
    private function bill(Patient $p, Encounter $visit, array $charges, int $n, bool $refund, ?string $stay = null): void
    {
        $service = BillableService::query()->where('code', 'DEMO-CONSULT')->where('is_active', true)->first();
        if (! $service && ! $charges && ! $stay) {
            return;
        }
        $invoice = $this->as('Accountant', function (User $by) use ($p, $visit, $service, $charges, $stay) {
            $id = $this->billing->create($this->facility->id, $p->id, $visit->id, $by)->id;
            $service && $this->billing->addService($id, $service->id, '1');
            foreach ($charges as [$type, $source]) {
                $this->billing->addCharge($id, $type, $source);
            }
            $stay && $this->billing->addBedDays($id, $stay);

            return $this->billing->issue($id, $by);
        });
        $way = $refund ? 0 : $this->pick("pays{$n}", 12);
        $method = match (true) {
            $way < 5 => 'cash', $way < 8 => 'bank_transfer', $way < 11 => 'card_pos', default => null
        };
        if ($method === null) {
            return;
        }
        $total = (int) $invoice->refresh()->total_minor;
        $amount = $way === 10 ? intdiv($total, 200000) * 100000 : $total;          // about half of it, in whole thousands
        [$payment] = $this->as('Cashier', fn (User $by) => $this->payments->record($invoice->id, $method, max($amount, 100000), $method === 'cash' ? null : 'DEMO', 'demo-'.$invoice->id, $by));
        if ($refund) {
            $r = $this->as('Cashier', fn (User $by) => $this->payments->requestRefund($payment->id, 200000, 'Charged for a dressing that was not done (invented)', $by));
            $this->as('Accountant', fn (User $by) => $this->payments->decideRefund($r->id, true, 'Checked with the nurse (invented)', $by));
            $this->as('Cashier', fn (User $by) => $this->payments->recordPayout($r->id, 'cash', null, $by));
        }
    }

    /** Asked for a time and did not come, or called it off. */
    private function missed(Patient $p, bool $late): void
    {
        $this->as('Receptionist', function (User $by) use ($p, $late) {
            $time = $this->at(14, 30);
            $this->at(-10);
            $a = $this->appointments->confirm($this->appointments->request($this->facility->id, $p->id, $time, $by, 'Check-up'), $by);
            if ($late) {
                $this->at(15, 10);
                $this->appointments->markNoShow($a, $by);
            } else {
                $this->at(8, 5);
                $this->appointments->cancel($a, $by, 'Called to say it does not suit today (invented)');
            }
        });
    }

    private function refer(Encounter $visit): void
    {
        $r = $this->as('Doctor', fn (User $by) => $this->referrals->issue($visit, ['to_name' => 'DEMO Eye Clinic (invented)', 'specialty' => 'Eye care', 'urgency' => 'urgent', 'reason' => 'Sees less well since last week. Please examine the eyes and advise.',
            'consent_override_reason' => 'The patient asked for it and is waiting for the form (invented).'], $by));
        if ($this->pick('answered', 3) > 0) {
            // Only the side that may answer can do this, so the service has to know whose place the doctor is in.
            $this->tenant->set($this->facility->organization_id, OrganizationMembership::query()->findOrFail($this->doctor));
            try {
                foreach (['accepted' => null, 'completed' => 'New glasses. No other problem found (invented).'] as $to => $outcome) {
                    $r = $this->as('Doctor', fn (User $by) => $this->referrals->transition($r, $to, $by, null, $outcome));
                }
            } finally {
                $this->tenant->set($this->facility->organization_id);
            }
        }
    }

    private function emergency(Patient $p, array $case): void
    {
        [$code, $why, $mode, $colour, $found, $ends, $note] = $case;
        $minute = $this->pick('arrived', 100);
        $this->at(17, $minute);
        $v = $this->as('Nurse', fn (User $by) => $this->emergency->register($this->facility->id, $p->id, null, $mode, $why, $by));
        $visit = $this->as('Nurse', fn (User $by) => $this->emergencyRecord->open($v->id, $by));
        $this->at(17, $minute + 5);
        $this->as('Nurse', fn (User $by) => $this->emergency->triage($v->id, $colour, "{$found} (invented)", $by));
        $this->measure($visit, 37.0, 128);
        if ($ends !== 'lwbs') {
            $this->at(17, $minute + 8 + $this->pick('wait', 50));
            $this->as('Doctor', function (User $by) use ($v, $visit, $code) {
                $this->emergency->startTreatment($v->id, $this->doctor, $by);
                $code && $this->diagnose($visit, $code, $by);
            });
        }
        $this->at(17, $minute + 150);
        $this->as('Doctor', fn (User $by) => $this->emergency->close($v->id, $ends, "{$note} (invented)", [], $by));
    }

    /** Some nights in the general ward, with the bill on the day they go home. */
    private function stay(Patient $p, int $nights): void
    {
        $ward = Ward::query()->where('facility_id', $this->facility->id)->where('name', 'DEMO General Ward')->where('is_active', true)->first();
        $bed = $ward ? Bed::query()->where('ward_id', $ward->id)->where('status', 'available')->orderByDesc('label')->first() : null;
        if (! $bed) {
            return;
        }
        $this->at(13);
        $visit = $this->as('Doctor', fn (User $by) => $this->encounters->start(['patient_id' => $p->id, 'facility_id' => $this->facility->id, 'type' => 'inpatient', 'chief_complaint' => 'Pneumonia, for treatment in a bed'], $by, $this->doctor));
        $this->as('Doctor', fn (User $by) => $this->diagnose($visit, 'J18.9', $by));
        $stay = $this->as('Doctor', fn (User $by) => $this->admissions->admit($this->facility->id, $p->id, $bed->id, 'direct', 'Pneumonia. For treatment and oxygen (invented).', $this->doctor, $visit->id, null, $by));
        $this->at($nights * 24 + 11);
        $this->as('Doctor', function (User $by) use ($stay, $visit) {
            $this->admissions->discharge($stay->id, 'discharged', 'Breathes easily, no fever for a day. Goes home (invented).', $by);
            $visit->refresh()->status === 'open' && $this->encounters->complete($visit, 'discharged', 'Clinic in one week (invented).');
        });
        $this->as('Nurse', fn () => $this->admissions->setBedStatus($bed->id, 'available', null));
        $this->bill($p, $visit, [], 9, false, $stay->id);
    }

    private function overTheCounter(array $what): void
    {
        [$medicine, $quantity] = $what;
        $m = $this->medicines[$medicine];
        if (! $m->is_active) {
            return;
        }
        $this->at(16, $this->pick('counter time', 50));
        $this->as('Pharmacist', fn (User $by) => $this->pharmacy->sell($this->shelf($medicine, $quantity, $by), [['medication_id' => $m->id, 'quantity' => (string) $quantity]], null, null, $by));
    }
}
