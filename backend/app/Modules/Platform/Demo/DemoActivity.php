<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\MedicationAdministration;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Clinical\Models\Referral;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Clinical\Services\ClinicalNoteService;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Clinical\Services\MedicineRecord;
use App\Modules\Clinical\Services\PrescriptionService;
use App\Modules\Clinical\Services\ReferralService;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\BillingService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Laboratory\Models\CriticalResultAlert;
use App\Modules\Laboratory\Models\LabQualityControl;
use App\Modules\Laboratory\Models\LabReferenceRange;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabSample;
use App\Modules\Laboratory\Models\LabTest;
use App\Modules\Laboratory\Models\LabTestParameter;
use App\Modules\Laboratory\Services\LabReleaseService;
use App\Modules\Laboratory\Services\LabWorkflow;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Models\WardHandover;
use App\Modules\Operations\Models\WardRound;
use App\Modules\Operations\Services\AdmissionService;
use App\Modules\Operations\Services\BedDayService;
use App\Modules\Operations\Services\WardCareService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Services\PharmacyService;
use App\Modules\Platform\Models\Organization;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Models\QueueEntry;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Modules\Scheduling\Services\AppointmentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A working day in the demo hospital: people waiting, visits, laboratory work at every step, bills, beds and emergencies. All of it is invented, and all of it
 * goes through the services the real screens use, so numbers, histories and audit entries are what a hospital would get.
 *
 * Every part looks first at what is there and adds only what is missing. Loading twice changes nothing; loading on another day finishes the visits that were
 * left open and starts new ones, so that no screen is empty when a client looks at it.
 */
class DemoActivity
{
    private const PEOPLE = [
        ['Adaeze', 'Demopatient', 'female', '1988-03-14'], ['Tunde', 'Samplecase', 'male', '1975-11-02'], ['Hauwa', 'Fictional', 'female', '2015-07-21'],
        ['Bolaji', 'Testperson', 'male', '1979-02-11'], ['Chiamaka', 'Samplewoman', 'female', '1994-07-30'], ['Danladi', 'Examplecase', 'male', '1961-11-05'],
        ['Efua', 'Placeholder', 'female', '2019-04-22'], ['Farouk', 'Trialuser', 'male', '1985-09-17'], ['Grace', 'Mockpatient', 'female', '1957-01-08'],
        ['Hassan', 'Demoson', 'male', '2001-12-03'], ['Ifeoma', 'Testcase', 'female', '1990-06-14'], ['Jide', 'Samplename', 'male', '1972-08-26'],
        ['Kemi', 'Exampleton', 'female', '1998-10-19'],
    ];

    /** The laboratory's list: code => [name, specimen, container, instructions, kind, hours, price, [parameter: code, name, unit, options, low, high, critical low, critical high, control]]. */
    private const TESTS = [
        'K' => ['Potassium', 'blood', 'Lithium heparin tube', null, 'standard', 4, 350000, [['K', 'Potassium', 'mmol/L', null, 3.5, 5.1, 2.8, 6.2, 4.0]]],
        'FBC' => ['Full blood count', 'blood', 'EDTA tube', null, 'standard', 4, 350000, [['HB', 'Haemoglobin', 'g/dL', null, 12, 16, 7, 20, 13.0], ['WBC', 'White cells', '10^9/L', null, 4, 11, 1, 30, 7.0]]],
        'MP' => ['Malaria film', 'blood', 'EDTA tube', null, 'standard', 1, 150000, [['MP', 'Parasites', null, ['Not seen', 'Seen +', 'Seen ++', 'Seen +++'], null, null, null, null, 1]]],
        'UCS' => ['Urine culture', 'urine', 'Sterile container', 'Midstream sample, before any antibiotic', 'microbiology', 72, 600000, []],
    ];

    /** Who is in a bed: last name => [ward, nights they stay, why they came, how it ended]. Different lengths, so that a later day shows stays that go on beside stays that ended. */
    private const STAYS = [
        'Samplecase' => ['DEMO General Ward', 3, 'Very high blood sugar. For insulin and fluids into a vein, and hourly readings (invented).', 'Blood sugar steady for two days. Goes home with tablets, diabetes check in two weeks (invented).'],
        'Placeholder' => ['DEMO Children\'s Ward', 3, 'Severe malaria with vomiting. For treatment into a vein until able to drink (invented).', 'No fever for a day, eating and playing. Goes home with tablets for three days (invented).'],
        'Fictional' => ['DEMO Children\'s Ward', 1, 'Asthma attack, better after the inhaler. To be watched overnight (invented).', 'Breathing easily all night. Goes home with an inhaler (invented).'],
        'Exampleton' => ['DEMO Maternity Ward', 1, 'Labour started at full term (invented).', 'Mother and baby are well and go home. Check in six weeks (invented).'],
    ];

    /**
     * What the people in a bed get: last name => [[medicine, dose, route, how often, days, quantity]]. Invented like everything else here: not a guide to treating anybody.
     */
    private const MEDICINES = [
        'Samplecase' => [['DEMO Insulin', '8 units', 'sc', 'before every meal', 5, 3], ['DEMO Paracetamol', '2 tablets', 'oral', 'when in pain, up to 4 times a day', 5, 20], ['DEMO Amoxicillin', '1 capsule', 'oral', 'twice a day', 5, 10]],
        'Placeholder' => [['DEMO Artesunate', '60 mg', 'iv', 'every 12 hours', 2, 4], ['DEMO Paracetamol', 'half a tablet', 'oral', 'when the fever is high, up to 4 times a day', 3, 6]],
        'Fictional' => [['DEMO Salbutamol', '2 puffs', 'inhaled', 'every 4 hours', 2, 1]],
        'Exampleton' => [['DEMO Morphine', '5 mg', 'im', 'once, when the pain is strong', 1, 1], ['DEMO Paracetamol', '2 tablets', 'oral', '3 times a day', 3, 18]],
    ];

    /** One medicine of a prescription that the doctor ended after the first dose, while the others go on: last name => [medicine, why]. */
    private const STOPPED = ['Samplecase' => ['DEMO Amoxicillin', 'The urine test was clear, so no antibiotic is needed (invented).']];

    /** One more prescription on two of today's visits: last name => [[medicine, dose, route, how often, days, quantity], repeats, days between them, why the pharmacy sent it back]. */
    private const MORE = [
        'Samplewoman' => [['DEMO Amlodipine', '1 tablet', 'oral', 'once a day, in the morning', 28, 28], 3, 28, null],
        'Examplecase' => [['DEMO Amoxicillin', '2 capsules', 'oral', '5 times a day', 10, 100], 0, null, 'Ten capsules a day is far more than usual. Please check the dose and send it again (invented).'],
    ];

    /** Today on the ward: last name => [[minutes ago, who, medicine, what happened, dose, reason]]. An entry with a dose AND "instead of" is written wrong first and then corrected. */
    private const DOSES = [
        'Samplecase' => [[240, 'Night Nurse', 'DEMO Insulin', 'given', '8 units', null, null], [235, 'Night Nurse', 'DEMO Amoxicillin', 'given', '1 capsule', null, null], [150, 'Nurse', 'DEMO Paracetamol', 'refused', null, 'No pain at the moment (invented)', null], [45, 'Nurse', 'DEMO Insulin', 'given', '8 units', 'One zero too many when it was typed (invented)', '80 units']],
        'Placeholder' => [[230, 'Night Nurse', 'DEMO Artesunate', 'given', '60 mg', null, null], [200, 'Night Nurse', 'DEMO Paracetamol', 'given', 'half a tablet', null, null], [30, 'Nurse', 'DEMO Paracetamol', 'held', null, 'Asleep, no fever (invented)', null]],
        'Fictional' => [[215, 'Night Nurse', 'DEMO Salbutamol', 'given', '2 puffs', null, null], [35, 'Nurse', 'DEMO Salbutamol', 'missed', null, 'Inhaler not on the ward, asked the pharmacy (invented)', null]],
        'Exampleton' => [[90, 'Nurse', 'DEMO Morphine', 'given', '5 mg', 'Alone on the ward, nobody could watch (invented)', null]],
    ];

    /** What the doctor found today: last name => [found, plan, to be seen again]. */
    private const FOUND = [
        'Samplecase' => ['Blood sugar is coming down. Drinks and eats a little (invented).', 'Go on with insulin before meals. Reading before every meal and at 22:00.', true],
        'Placeholder' => ['Fever is lower, no vomiting since the morning (invented).', 'Second dose tonight. Start to drink, then tablets when that goes well.', true],
    ];

    /** What the night shift passed on: last name => [risk, situation, background, assessment, what to do]. All invented. */
    private const PASSED_ON = [
        'Samplecase' => ['high', 'Blood sugar was 18 at 05:00 and 14 after insulin (invented).', 'Diabetes for ten years. Came in with a very high blood sugar.', 'Better, but it can drop quickly after the next dose.', 'Reading before breakfast, then insulin. Call the doctor below 4 or above 20.'],
        'Placeholder' => ['watch', 'Slept from 02:00. Vomited once at midnight (invented).', 'Severe malaria, first dose into a vein has been given.', 'Tired, but answers and drinks small sips.', 'Temperature every four hours. Second dose tonight.'],
        'Fictional' => ['none', 'Breathes easily, no wheeze when asleep (invented).', 'Asthma attack yesterday, better after the inhaler.', 'Stable.', 'Two puffs every four hours. Show the mother how to use the inhaler.'],
        'Exampleton' => ['watch', 'Contractions every five minutes since 04:00 (invented).', 'First baby, full term, no problems in pregnancy.', 'Doing well. Tired.', 'Call the midwife when they come every three minutes.'],
    ];

    /** Given where a rule asks for a clinical reason, for example when a patient already has the same test open from an earlier day. */
    private const REASON = 'DEMO DATA: invented work for a new demonstration day';

    private Facility $facility;

    /** @var array<string, User> the demo staff by role, and the second nurse by name */
    private array $staff;

    private string $doctorMembership;

    /** The start of the hospital's own day. What was left open before it belongs to an earlier day. */
    private CarbonImmutable $today;

    /** @var array<string, Patient> by last name; a patient a visitor deactivated or merged is left out */
    private array $people = [];

    public function __construct(
        private readonly PatientService $patients, private readonly AppointmentService $appointments, private readonly EncounterService $encounters,
        private readonly ClinicalNoteService $notes, private readonly PrescriptionService $prescriptions, private readonly PharmacyService $pharmacy, private readonly ReferralService $referrals,
        private readonly LabWorkflow $lab, private readonly LabReleaseService $releases, private readonly BillingService $billing, private readonly PaymentService $payments,
        private readonly MedicineRecord $medicines, private readonly WardCareService $wardCare,
        private readonly AdmissionService $admissions, private readonly BedDayService $bedDays, private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, User>  $staff
     * @return CarbonImmutable the start of the hospital's own day, on its own clock
     */
    public function at(Facility $facility, array $staff, string $doctorMembership): CarbonImmutable
    {
        [$this->facility, $this->staff, $this->doctorMembership] = [$facility, $staff, $doctorMembership];
        $today = CarbonImmutable::parse($this->appointments->localDate($facility->id, now()), $facility->timezone ?: Organization::query()->find($facility->organization_id)->timezone);
        $this->today = $today->utc();

        return $today;
    }

    /** @param  callable(string, callable): void  $part  runs one named part; if it cannot be loaded the others still are, and it is reported */
    public function load(callable $part): void
    {
        $part('Patients', $this->registerPeople(...));
        $part('Earlier days', $this->finishEarlierDays(...));
        $part('Waiting room', $this->fillQueues(...));
        $part('Appointments', $this->fillAppointments(...));
        $part('Visits and prescriptions', $this->fillVisits(...));
        $part('Laboratory', $this->fillLaboratory(...));
        $part('Bills and payments', $this->fillBilling(...));
        $part('Beds', $this->fillBeds(...));
        $part('Medicines on the wards', $this->fillMedicines(...));
        $part('Rounds and handovers', $this->fillShifts(...));
    }

    public function patient(string $lastName): ?Patient
    {
        return $this->people[$lastName] ?? null;
    }

    public function startOfToday(): CarbonImmutable
    {
        return $this->today;
    }

    /** Runs a step as the member of staff who would do it, so the demo hospital's audit trail names them. Who loaded the demo is on the platform's own trail. */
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

    private function registerPeople(): void
    {
        $this->people = [];
        foreach (self::PEOPLE as [$first, $last, $sex, $born]) {
            $patient = Patient::query()->where('search_name', Patient::searchName($first, null, $last))->first()
                ?? $this->as('Receptionist', fn (User $by) => $this->patients->register(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => $born, 'sex' => $sex, 'registered_facility_id' => $this->facility->id], $by, true));
            if ($patient->status === 'active') {
                $this->people[$last] = $patient;
            }
        }
        foreach ([['Testperson', 'Penicillin', 'severe', 'Anaphylaxis'], ['Examplecase', 'Latex', 'mild', 'Rash'], ['Samplecase', 'Aspirin', 'severe', 'Swelling of the face']] as [$last, $allergen, $severity, $reaction]) {
            $patient = $this->patient($last);
            if ($patient && ! $patient->allergies()->exists()) {
                $this->as('Doctor', fn (User $by) => $patient->allergies()->create(['allergen' => $allergen, 'severity' => $severity, 'reaction' => $reaction, 'recorded_by' => $by->id]));
            }
        }
    }

    /** @return array<int, string> the invented patients. Work on an earlier day is finished for them only, never for someone a visitor registered. */
    private function ours(): array
    {
        return array_map(fn (Patient $p) => $p->id, array_values($this->people));
    }

    /** What was left open on an earlier day is closed the ordinary way. */
    private function finishEarlierDays(): void
    {
        $this->as('Doctor', function (User $by) {
            foreach (WardRound::query()->whereIn('ward_id', $this->wards()->pluck('id'))->whereNull('ended_at')->where('started_at', '<', $this->today)->get() as $round) {
                $this->wardCare->endRound($round, null, $by);
            }
            // A visit that belongs to a stay goes on for as long as the stay does.
            $inBed = fn () => Admission::query()->whereIn('patient_id', $this->ours())->where('status', 'admitted')->get(['encounter_id', 'ward_encounter_id'])->flatMap(fn ($s) => [$s->encounter_id, $s->ward_encounter_id])->filter()->values();
            foreach (Encounter::query()->whereIn('patient_id', $this->ours())->where('status', 'open')->where('started_at', '<', $this->today)->whereNotIn('id', $inBed())->get() as $visit) {
                $this->encounters->complete($visit, 'discharged', 'Come back if it does not get better.');
            }
            $names = array_flip(array_map(fn (Patient $p) => $p->id, $this->people));
            foreach (Admission::query()->whereIn('patient_id', $this->ours())->where('status', 'admitted')->where('admitted_at', '<', $this->today)->get() as $stay) {
                [, $nights, , $summary] = self::STAYS[$names[$stay->patient_id]] ?? [null, 1, null, 'Better after a night of observation (invented).'];
                if ($stay->admitted_at->lt($this->today->subDays($nights - 1))) {
                    $this->admissions->discharge($stay->id, 'discharged', $summary, $by);
                    if ($stay->encounter_id && ($visit = Encounter::query()->where('status', 'open')->find($stay->encounter_id))) {
                        $this->encounters->complete($visit, 'discharged', $summary);
                    }
                    $this->admissions->setBedStatus($stay->bed_id, 'available', null);
                }
            }
            // Whatever was being cleaned yesterday is clean by now.
            foreach (Bed::query()->whereIn('ward_id', $this->wards()->pluck('id'))->where('status', 'cleaning')->where('updated_at', '<', $this->today)->get() as $bed) {
                $this->admissions->setBedStatus($bed->id, 'available', null);
            }
            foreach (CriticalResultAlert::query()->whereIn('patient_id', $this->ours())->where('status', 'open')->where('created_at', '<', $this->today)->get() as $alert) {
                $alert->forceFill(['status' => 'acknowledged', 'acknowledged_by' => $by->id, 'acknowledged_at' => now(), 'acknowledgement_note' => 'Patient called back and treated (invented).'])->save();
                $this->audit->record('critical_result.acknowledged', ['entity_type' => 'critical_result_alert', 'entity_id' => $alert->id, 'facility_id' => $alert->facility_id, 'justification' => $alert->acknowledgement_note]);
            }
        });
        $this->as('Receptionist', function (User $by) {
            foreach (Appointment::query()->whereIn('patient_id', $this->ours())->where('status', 'requested')->where('starts_at', '<', $this->today)->get() as $old) {
                $this->appointments->cancel($old, $by, 'The day has passed.');
            }
        });
    }

    private function fillQueues(): void
    {
        foreach (['General outpatient', 'Antenatal clinic'] as $name) {
            Queue::query()->firstOrCreate(['facility_id' => $this->facility->id, 'name' => $name], ['status' => 'open']);
        }
        $queue = Queue::query()->where('facility_id', $this->facility->id)->where('name', 'General outpatient')->firstOrFail();
        $here = QueueEntry::query()->where('queue_id', $queue->id)->where('queue_date', $this->appointments->localDate($this->facility->id, now()))->whereIn('status', ['waiting', 'called', 'in_service'])->pluck('patient_id')->all();
        if ($queue->status !== 'open' || count($here) >= 3) {
            return;
        }
        $this->as('Receptionist', function (User $by) use ($queue, $here) {
            foreach ([['Testperson', 'normal', 'Headache for three days'], ['Examplecase', 'urgent', 'Short of breath'], ['Mockpatient', 'emergency', 'Chest pain'], ['Demoson', 'normal', 'Follow-up'], ['Testcase', 'normal', null]] as [$last, $priority, $reason]) {
                if (($p = $this->patient($last)) && ! in_array($p->id, $here, true)) {
                    $this->appointments->walkIn($queue, $p->id, $by, $reason, $priority);
                }
            }
        });
    }

    private function fillAppointments(): void
    {
        $this->as('Receptionist', function (User $by) {
            if (Appointment::query()->where('facility_id', $this->facility->id)->where('status', 'requested')->where('starts_at', '>', now())->count() < 3) {
                foreach ([['Samplewoman', 'Blood pressure review'], ['Placeholder', 'Immunisation'], ['Trialuser', 'Results'], ['Samplename', null], ['Exampleton', 'Antenatal visit'], ['Testperson', 'Wound dressing']] as $n => [$last, $reason]) {
                    if ($p = $this->patient($last)) {
                        $this->appointments->request($this->facility->id, $p->id, CarbonImmutable::now()->startOfMinute()->addMinutes(15 + $n * 25), $by, $reason);
                    }
                }
            }
            foreach ([['Demopatient', 'Blood pressure review'], ['Samplecase', 'Diabetes check']] as [$last, $reason]) {
                $p = $this->patient($last);
                if (! $p || Appointment::query()->where('patient_id', $p->id)->where('status', 'confirmed')->where('starts_at', '>', now())->exists()) {
                    continue;
                }
                $slot = ScheduleSlot::query()->where('facility_id', $this->facility->id)->where('status', 'open')->where('starts_at', '>', now()->addHours(2))->orderBy('starts_at')->first();
                $slot && $this->appointments->bookSlot($slot->id, $p->id, $by, $reason);
            }
        });
    }

    private function fillVisits(): void
    {
        foreach ([
            ['Testperson', 'outpatient', 'Headache for three days, worse in the morning.', 'DEMO Paracetamol'],
            ['Samplewoman', 'outpatient', 'Blood pressure review.', null],
            ['Examplecase', 'outpatient', 'Short of breath when walking.', 'DEMO Paracetamol'],
            ['Mockpatient', 'emergency', 'Chest pain since this morning.', 'DEMO Amoxicillin'],
        ] as $n => [$last, $type, $complaint, $medicine]) {
            if (($p = $this->patient($last)) && ! $this->openVisit($p)) {
                $this->visit($p, $type, $complaint, $medicine, signed: $n < 2, checked: $n === 0);
            }
        }
        // One gets tablets the pharmacy may give again every four weeks. For another the pharmacist has a question, so the doctor has something to answer.
        foreach (self::MORE as $last => [$medicine, $repeats, $every, $refused]) {
            $line = $this->line($medicine);
            $visit = ($p = $this->patient($last)) ? $this->openVisit($p) : null;
            if (! $visit || PrescriptionItem::query()->where('medication_id', $line['medication_id'])->whereIn('prescription_id', Prescription::query()->where('encounter_id', $visit->id)->select('id'))->exists()) {
                continue;
            }
            $rx = $this->as('Doctor', fn (User $by) => $this->prescriptions->issue($visit, [$line], $by, self::REASON, null, self::REASON, null, ['interaction_override_reason' => self::REASON, 'repeats_allowed' => $repeats, 'repeat_interval_days' => $every]));
            if ($refused) {
                $this->as('Pharmacist', fn (User $by) => $this->pharmacy->verify($rx, 'rejected', $refused, null, false, [], $by));
            }
        }
        // One of them needs a specialist. In an emergency a referral may go out before consent is recorded, with the reason written down.
        $p = $this->patient('Mockpatient');
        if ($p && ($visit = $this->openVisit($p)) && ! Referral::query()->where('patient_id', $p->id)->whereIn('status', ['issued', 'accepted'])->exists()) {
            $this->as('Doctor', fn (User $by) => $this->referrals->issue($visit, ['to_name' => 'DEMO Heart Centre (invented)', 'specialty' => 'Cardiology', 'urgency' => 'urgent',
                'reason' => 'Chest pain since this morning. Please see the patient today and advise on treatment.', 'consent_override_reason' => 'Chest pain: the heart centre needs the record at once (invented).'], $by));
        }
        // The person whose patient app is shown: a finished visit with a prescription that can still be collected.
        $p = $this->patient('Demopatient');
        if ($p && ! Prescription::query()->where('patient_id', $p->id)->whereIn('status', ['issued', 'verified'])->where('valid_until', '>', now()->addDays(2))->exists()) {
            $visit = $this->visit($p, 'outpatient', 'Sore throat and fever for two days.', 'DEMO Amoxicillin', signed: true, checked: true);
            $this->as('Doctor', fn () => $this->encounters->complete($visit, 'follow_up', 'Finish all the capsules. Come back in two weeks for the blood pressure review.'));
        }
    }

    private function openVisit(Patient $p): ?Encounter
    {
        return Encounter::query()->where('patient_id', $p->id)->where('facility_id', $this->facility->id)->where('status', 'open')->orderByDesc('started_at')->first();
    }

    private function visit(Patient $p, string $type, string $complaint, ?string $medicine, bool $signed, bool $checked): Encounter
    {
        $visit = $this->as('Doctor', fn (User $by) => $this->encounters->start(['patient_id' => $p->id, 'facility_id' => $this->facility->id, 'type' => $type, 'chief_complaint' => $complaint], $by, $this->doctorMembership));
        $visit->forceFill(['started_at' => now()->toImmutable()->subMinutes(45)->max($this->today)])->save();      // the first readings were taken after the patient came in, today
        $this->as('Nurse', function (User $by) use ($visit) {
            foreach ([[128, 82, 74, 36.8, 98], [134, 86, 81, 37.4, 97], [141, 90, 96, 38.1, 93]] as $n => [$systolic, $diastolic, $pulse, $temperature, $oxygen]) {
                VitalSign::query()->create(['encounter_id' => $visit->id, 'patient_id' => $visit->patient_id, 'recorded_by' => $by->id, 'recorded_at' => now()->subMinutes(40 - $n * 20),
                    'systolic_mmhg' => $systolic, 'diastolic_mmhg' => $diastolic, 'pulse_bpm' => $pulse, 'temperature_c' => $temperature, 'spo2_percent' => $oxygen, 'weight_kg' => 72.5, 'height_cm' => 171]);
            }
        });
        $this->as('Doctor', function (User $by) use ($visit, $signed, $medicine) {
            $note = $this->notes->create($visit, 'soap', 'Invented demo note. Seen in clinic, examined, and the plan explained to the patient. Review in two weeks with the readings.', $by);
            $signed && $this->notes->sign($note, $by);
            if ($medicine && $m = Medication::query()->where('generic_name', $medicine)->where('is_active', true)->first()) {
                $this->prescriptions->issue($visit, [['medication_id' => $m->id, 'medication_name' => $m->generic_name, 'dose' => '1 '.$m->form, 'route' => 'oral', 'frequency' => 'twice daily', 'duration_days' => 5, 'quantity' => 10]],
                    $by, self::REASON, null, self::REASON, null, ['interaction_override_reason' => self::REASON]);
            }
        });
        $rx = Prescription::query()->where('encounter_id', $visit->id)->first();
        if ($checked && $rx) {
            $this->as('Pharmacist', fn (User $by) => $this->pharmacy->verify($rx, 'approved', null, self::REASON, true, [], $by));
        }

        return $visit;
    }

    // ---------------------------------------------------------------- laboratory

    private function fillLaboratory(): void
    {
        $this->laboratoryList();
        $this->controls();
        $this->finishEarlierLaboratory();

        // One request at every step of the bench, two of them with a value that is dangerous, and one the patient can read in the app.
        if (($p = $this->patient('Demopatient')) && ! $this->hasVerified($p)) {
            $r = $this->order($p, ['FBC'], 'routine', 'Fever for two days');
            $this->toBench($r);
            $item = $this->enter($r, 'FBC', ['HB' => '13.2', 'WBC' => '7.4']);
            $this->approve($item);
            $this->as('Doctor', fn (User $by) => $this->releases->release($item->refresh(), 'Your blood count is normal.', $by));
        }
        if (($p = $this->patient('Testperson')) && ! CriticalResultAlert::query()->where('patient_id', $p->id)->where('status', 'open')->exists()) {
            $r = $this->order($p, ['K', 'FBC'], 'routine', 'Tired and pale');
            $this->toBench($r);
            $this->approve($this->enter($r, 'K', ['K' => '4.1']));
            $this->approve($this->enter($r, 'FBC', ['HB' => '6.1', 'WBC' => '7.4']));
        }
        if (($p = $this->patient('Samplewoman')) && ! $this->waiting($p, 'verify')) {
            $r = $this->order($p, ['FBC'], 'urgent', 'Before a small operation');
            $this->toBench($r);
            $this->enter($r, 'FBC', ['HB' => '11.2', 'WBC' => '7.4']);
        }
        if (($p = $this->patient('Trialuser')) && ! $this->waiting($p, 'collect')) {
            $this->order($p, ['K', 'FBC'], 'stat', 'Severe asthma attack');
        }
        if (($p = $this->patient('Mockpatient')) && ! $this->waiting($p, 'enter')) {
            $this->toBench($this->order($p, ['K', 'FBC'], 'stat', 'Chest pain since this morning'));
        }
        if (($p = $this->patient('Demoson')) && ! $this->waiting($p, 'enter')) {
            $r = $this->order($p, ['FBC', 'MP'], 'stat', 'High fever and confusion since last night');
            $this->toBench($r);
            $this->enter($r, 'FBC', ['HB' => '5.2', 'WBC' => '6.4']);
        }
        if (($p = $this->patient('Examplecase')) && ! $this->waiting($p, 'receive')) {
            $this->toBench($this->order($p, ['MP', 'UCS'], 'urgent', 'Pain when passing urine for three days'), only: 'urine');
        }
    }

    /** The tests the laboratory does, with their normal values. */
    public function laboratoryList(): void
    {
        foreach (self::TESTS as $code => [$name, $specimen, $container, $instructions, $kind, $hours, $price, $parameters]) {
            if (LabTest::query()->where('code', $code)->exists()) {
                continue;
            }
            $test = LabTest::query()->create(['code' => $code, 'name' => $name, 'specimen_type' => $specimen, 'container' => $container, 'collection_instructions' => $instructions, 'kind' => $kind, 'turnaround_hours' => $hours, 'price_minor' => $price, 'is_active' => true]);
            foreach ($parameters as $n => [$c, $label, $unit, $options, $low, $high, $criticalLow, $criticalHigh]) {
                $p = LabTestParameter::query()->create(['test_id' => $test->id, 'code' => $c, 'name' => $label, 'unit' => $unit, 'result_type' => $options ? 'option' : 'numeric', 'options' => $options, 'sort_order' => $n]);
                if (! $options) {
                    LabReferenceRange::query()->create(['parameter_id' => $p->id, 'sex' => 'any', 'low' => $low, 'high' => $high, 'critical_low' => $criticalLow, 'critical_high' => $criticalHigh]);
                }
            }
        }
    }

    /** Results may be entered only after a control that passed in the last 24 hours, and then still in [$minutes]. A test read in words is kept as 1 for "gave the expected answer". */
    private function controls(int $minutes = 0): void
    {
        $since = now()->subHours((int) config('salora.lab.qc_max_age_hours', 24))->addMinutes($minutes);
        $fresh = LabQualityControl::query()->where('facility_id', $this->facility->id)->where('performed_at', '>=', $since)->pluck('parameter_id')->flip();
        $tests = LabTest::query()->whereIn('code', array_keys(self::TESTS))->pluck('id', 'code');
        $parameters = LabTestParameter::query()->whereIn('test_id', $tests->values())->get()->keyBy(fn (LabTestParameter $p) => $p->test_id.$p->code);
        $this->as('Laboratory Scientist', function (User $by) use ($fresh, $tests, $parameters) {
            foreach (self::TESTS as $code => $test) {
                foreach ($test[7] as [$c, , , $options, , , , , $control]) {
                    $p = $parameters[($tests[$code] ?? '').$c] ?? null;
                    if ($p && (! isset($fresh[$p->id]) || $this->lab->qcProblem($p, $this->facility->id))) {
                        $this->lab->recordQc(['facility_id' => $this->facility->id, 'parameter_id' => $p->id, 'level' => 'normal', 'lot_number' => 'DEMO-LOT', 'measured_value' => $control,
                            'acceptable_low' => $options ? 1 : $control - 0.5, 'acceptable_high' => $options ? 1 : $control + 0.5], $by);
                    }
                }
            }
        });
    }

    /** Requests of an earlier day go through the bench to a normal result. A culture that never got its report is cancelled, as when a new sample is asked for. */
    private function finishEarlierLaboratory(): void
    {
        $tests = LabTest::query()->whereIn('code', array_keys(self::TESTS))->get()->keyBy('id');
        $items = fn (LabRequest $r, string $status) => LabRequestItem::query()->where('request_id', $r->id)->where('status', $status)->whereIn('test_id', $tests->keys())->get();

        foreach (LabRequest::query()->whereIn('patient_id', $this->ours())->whereIn('status', ['ordered', 'collected', 'in_progress'])->where('created_at', '<', $this->today)->get() as $r) {
            foreach ($items($r, 'pending')->filter(fn (LabRequestItem $i) => $tests[$i->test_id]->kind === 'microbiology') as $culture) {
                $this->as('Laboratory Scientist', fn () => $this->lab->cancelItem($culture, 'No report in time. A new sample was asked for (invented).'));
            }
            if ($items($r, 'pending')->isNotEmpty()) {
                if (LabRequest::query()->whereKey($r->id)->needing('collect')->exists()) {
                    $this->as('Nurse', fn (User $by) => $this->lab->collectSamples($r->refresh(), $by));
                }
                foreach (LabSample::query()->where('request_id', $r->id)->where('status', 'collected')->get() as $tube) {
                    $this->as('Laboratory Scientist', fn (User $by) => $this->lab->receiveSample($tube, $by));
                }
            }
            foreach ($items($r, 'pending') as $item) {
                $this->enter($r, $tests[$item->test_id]->code, ['K' => '4.3', 'HB' => '12.6', 'WBC' => '7.4']);
            }
            foreach ($items($r, 'resulted') as $item) {
                $this->approve($item);
            }
        }
    }

    /**
     * Tests from the request to the checked result, with the clock moved on between the steps.
     *
     * @param  array<string, array<string, string>>  $tests  what was measured, by test
     * @param  callable(int): mixed  $clock  sets the time to so many minutes after the request
     */
    public function labWork(Patient $p, array $tests, string $why, callable $clock): LabRequest
    {
        $clock(0);
        $r = $this->order($p, array_keys($tests), 'routine', $why);
        $clock(6);
        $this->toBench($r);
        $clock(40);
        $this->controls(60);
        foreach ($tests as $code => $values) {
            $clock(45);
            $item = $this->enter($r, $code, $values);
            $clock(55);
            $this->approve($item);
        }

        return $r->refresh();
    }

    /** @param array<int, string> $codes */
    private function order(Patient $p, array $codes, string $priority, string $why): LabRequest
    {
        $tests = LabTest::query()->whereIn('code', $codes)->pluck('id')->all();      // one that was switched off is refused by the service, which says so

        return $this->as('Doctor', fn (User $by) => $this->lab->createRequest(['patient_id' => $p->id, 'facility_id' => $this->facility->id, 'encounter_id' => $this->openVisit($p)?->id, 'priority' => $priority, 'clinical_notes' => $why], $tests, $by, self::REASON));
    }

    private function toBench(LabRequest $r, ?string $only = null): void
    {
        $tubes = $this->as('Nurse', fn (User $by) => $this->lab->collectSamples($r, $by));
        $this->as('Laboratory Scientist', fn (User $by) => $tubes->filter(fn (LabSample $s) => $only === null || $s->specimen_type === $only)->each(fn (LabSample $s) => $this->lab->receiveSample($s, $by)));
    }

    /** @param array<string, string> $values by the parameter's code */
    private function enter(LabRequest $r, string $code, array $values): LabRequestItem
    {
        $item = LabRequestItem::query()->where('request_id', $r->id)->whereIn('test_id', LabTest::query()->where('code', $code)->select('id'))->firstOrFail();
        $entries = LabTestParameter::query()->where('test_id', $item->test_id)->get()->map(fn (LabTestParameter $p) => ['parameter_id' => $p->id, 'value' => $values[$p->code] ?? $p->options[0] ?? '1'])->all();
        $this->as('Laboratory Scientist', fn (User $by) => $this->lab->enterResults($item, $entries, $by));

        return $item->refresh();
    }

    /** Someone other than the person who entered the values has to verify them. */
    private function approve(LabRequestItem $item): void
    {
        $role = $this->lab->needsSecondPerson($item, $this->staff['Organization Owner']) ? 'Laboratory Scientist' : 'Organization Owner';
        $this->as($role, fn (User $by) => $this->lab->verify($item->refresh(), 'approved', null, $by, true));
    }

    private function hasVerified(Patient $p): bool
    {
        return LabRequestItem::query()->where('status', 'verified')->whereIn('request_id', LabRequest::query()->where('patient_id', $p->id)->select('id'))->exists();
    }

    private function waiting(Patient $p, string $step): bool
    {
        return LabRequest::query()->where('patient_id', $p->id)->needing($step)->exists();
    }

    // ------------------------------------------------------ bills, beds

    private function fillBilling(): void
    {
        $service = BillableService::query()->where('code', 'DEMO-CONSULT')->where('is_active', true)->first();
        if (! $service) {
            return;
        }
        $price = (int) $service->price_minor;
        $paidToday = Invoice::query()->where('paid_minor', '>', 0)->whereColumn('paid_minor', '>=', 'total_minor')->where('created_at', '>=', $this->today)->exists();
        $owes = fn (Patient $p) => Invoice::query()->where('patient_id', $p->id)->where('status', 'issued')->whereColumn('paid_minor', '<', 'total_minor')->exists();

        foreach ([
            ['Testperson', 'cash', $price, fn () => $paidToday], ['Trialuser', 'bank_transfer', $price, fn () => $paidToday],
            ['Demoson', 'card_pos', intdiv($price * 3, 5), $owes], ['Samplewoman', null, 0, $owes], ['Demopatient', null, 0, $owes],
        ] as [$last, $method, $amount, $there]) {
            if (($p = $this->patient($last)) && ! $there($p)) {
                $id = $this->draft($p, $service);
                $this->as('Accountant', fn (User $by) => $this->billing->issue($id, $by));
                $method && $this->as('Cashier', fn (User $by) => $this->payments->record($id, $method, $amount, $method === 'cash' ? null : 'DEMO', 'demo-'.$id, $by));
            }
        }
        if (($p = $this->patient('Samplename')) && ! Invoice::query()->where('patient_id', $p->id)->where('status', 'draft')->exists()) {
            $this->draft($p, $service);
        }
    }

    private function draft(Patient $p, BillableService $service): string
    {
        return $this->as('Accountant', function (User $by) use ($p, $service) {
            $id = $this->billing->create($this->facility->id, $p->id, null, $by)->id;
            $this->billing->addService($id, $service->id, '1');

            return $id;
        });
    }

    /** The demo's own wards that are open. A ward a visitor made is left as it is, and one they closed stays closed. */
    private function wards(): Collection
    {
        return Ward::query()->where('facility_id', $this->facility->id)->where('is_active', true)->whereIn('name', array_unique(array_column(self::STAYS, 0)))->get();
    }

    /** Patients in every ward, one bed being cleaned and one out of use, always leaving beds free so that admitting and moving can be shown. */
    private function fillBeds(): void
    {
        $wards = $this->wards()->keyBy('name');
        $beds = fn (string $ward, string $status) => Bed::query()->where('ward_id', $wards[$ward]->id ?? '')->where('status', $status)->orderBy('label');
        $stayOf = fn (string $last) => ($p = $this->patient($last)) ? Admission::query()->where('patient_id', $p->id)->where('status', 'admitted')->first() : null;

        $this->as('Doctor', function (User $by) use ($beds, $stayOf) {
            foreach (self::STAYS as $last => [$ward, , $reason]) {
                if (($p = $this->patient($last)) && ! $stayOf($last) && $beds($ward, 'available')->count() > 1) {
                    $this->admissions->admit($this->facility->id, $p->id, $beds($ward, 'available')->value('id'), 'direct', $reason, $this->doctorMembership, null, null, $by);
                }
            }
        });
        $this->as('Nurse', function (User $by) use ($beds, $stayOf) {
            [$ward] = self::STAYS['Samplecase'];
            if (! $beds($ward, 'out_of_service')->exists() && $beds($ward, 'available')->count() > 2) {
                $this->admissions->setBedStatus($beds($ward, 'available')->get()->last()->id, 'out_of_service', 'Side rail broken, waiting for the workshop (invented)');
            }
            // Moving someone leaves a bed behind that has to be cleaned, and a stay with two beds in its history.
            $stay = $stayOf('Samplecase');
            if ($stay && ! $beds($ward, 'cleaning')->exists() && $beds($ward, 'available')->exists()) {
                $this->admissions->transfer($stay->id, $beds($ward, 'available')->value('id'), $by);
            }
            // The days so far, as the nightly schedule charges them.
            foreach (Admission::query()->whereIn('patient_id', $this->ours())->where('status', 'admitted')->get() as $open) {
                $this->bedDays->accrue($open);
            }
        });
    }

    /** The demo's own patients who are in a bed now, by last name. @return array<string, Admission> */
    private function inBed(): array
    {
        $stays = Admission::query()->whereIn('patient_id', $this->ours())->where('status', 'admitted')->get()->keyBy('patient_id');

        return array_filter(array_map(fn (string $last) => $stays[$this->patient($last)?->id] ?? null, array_combine($names = array_keys(self::STAYS), $names)));
    }

    /** So many minutes before now, but never before this day began. */
    private function earlier(int $minutes): CarbonImmutable
    {
        return now()->toImmutable()->subMinutes($minutes)->max($this->today);
    }

    /** What was ordered for the people in a bed, and what they were given today. */
    private function fillMedicines(): void
    {
        foreach ($this->inBed() as $last => $stay) {
            // The orders belong to a visit. A stay from before the wards had medicines gets one now.
            if (! $stay->encounter_id) {
                $visit = $this->as('Doctor', fn (User $by) => $this->encounters->start(['patient_id' => $stay->patient_id, 'facility_id' => $this->facility->id, 'type' => 'inpatient', 'chief_complaint' => $stay->reason], $by, $this->doctorMembership));
                $visit->forceFill(['started_at' => $this->earlier(300)])->save();
                $stay->forceFill(['encounter_id' => $visit->id])->save();
            }
            if (! Prescription::query()->where('encounter_id', $stay->encounter_id)->exists()) {
                $this->orderFor($last, Encounter::query()->findOrFail($stay->encounter_id));
            }
            $items = PrescriptionItem::query()->goingOn()->whereIn('prescription_id', Prescription::query()->where('encounter_id', $stay->encounter_id)->whereIn('status', ['issued', 'verified'])->select('id'))->get()->keyBy('medication_name');
            if (MedicationAdministration::query()->whereIn('prescription_item_id', $items->pluck('id'))->where('administered_at', '>=', $this->today)->exists()) {
                continue;
            }
            foreach (self::DOSES[$last] as [$ago, $who, $medicine, $status, $dose, $reason, $wrong]) {
                if (! isset($items[$medicine])) {
                    continue;
                }
                $entry = ['status' => $status, 'dose_given' => $dose, 'administered_at' => $this->earlier($ago)->toIso8601String(), 'reason' => $wrong ? null : $reason];
                $this->as($who, function (User $by) use ($items, $medicine, $entry, $wrong, $reason) {
                    $made = $this->medicines->record($items[$medicine], $wrong ? ['dose_given' => $wrong] + $entry : $entry, $by);
                    $wrong && $this->medicines->correct($made, ['reason' => $reason] + $entry, $by);
                });
            }
            [$medicine, $why] = self::STOPPED[$last] ?? [null, null];
            if ($medicine && isset($items[$medicine])) {
                $this->as('Doctor', fn (User $by) => $this->prescriptions->stop($items[$medicine], $why, $by));
            }
        }
    }

    /** One line of a prescription, from the short form of the lists above. */
    private function line(array $m): array
    {
        [$name, $dose, $route, $often, $days, $quantity] = $m;

        return ['medication_id' => Medication::query()->where('generic_name', $name)->where('is_active', true)->value('id'), 'medication_name' => $name, 'dose' => $dose, 'route' => $route, 'frequency' => $often, 'duration_days' => $days, 'quantity' => $quantity];
    }

    private function orderFor(string $last, Encounter $visit): void
    {
        $rx = $this->as('Doctor', fn (User $by) => $this->prescriptions->issue($visit, array_map($this->line(...), self::MEDICINES[$last]), $by, self::REASON, null, self::REASON, null, ['interaction_override_reason' => self::REASON]));
        $rx->refresh()->forceFill(['created_at' => $this->earlier(290)])->save();
        // The pharmacy has looked at all of them but one, which shows what an unchecked order looks like.
        if ($last !== 'Fictional') {
            $this->as('Pharmacist', fn (User $by) => $this->pharmacy->verify($rx->refresh(), 'approved', null, self::REASON, true, [], $by));
        }
    }

    /** A handover from the night on every ward with patients, one of them waiting for the nurse, and a round: finished on one ward, going on in another. */
    private function fillShifts(): void
    {
        $stays = collect($this->inBed());
        $waits = ($stays['Samplecase'] ?? $stays->last())?->ward_id;          // on this ward the handover is still to be received
        foreach ($this->wards() as $ward) {
            $here = $stays->filter(fn (Admission $a) => $a->ward_id === $ward->id);
            if ($here->isEmpty()) {
                continue;
            }
            if (! WardHandover::query()->where('ward_id', $ward->id)->where('handed_over_at', '>=', $this->today)->exists()) {
                $items = $here->map(fn (Admission $a, string $last) => ['admission_id' => $a->id] + array_combine(['risk', 'situation', 'background', 'assessment', 'recommendation'], self::PASSED_ON[$last]))->values()->all();
                $said = $this->as('Night Nurse', fn (User $by) => $this->wardCare->handOver($ward, ['shift' => 'night', 'summary' => 'One oxygen cylinder is nearly empty, a new one has been asked for (invented).', 'items' => $items], $by));
                $said->forceFill(['handed_over_at' => $this->earlier(180)])->save();
                if ($ward->id !== $waits) {
                    $this->as('Nurse', fn (User $by) => $this->wardCare->receive($said, $by));
                    $said->refresh()->forceFill(['acknowledged_at' => $this->earlier(170)])->save();
                }
            }
            $seen = $here->intersectByKeys(self::FOUND);
            if ($seen->isEmpty() || WardRound::query()->where('ward_id', $ward->id)->where(fn ($q) => $q->where('started_at', '>=', $this->today)->orWhereNull('ended_at'))->exists()) {
                continue;
            }
            $this->as('Doctor', function (User $by) use ($ward, $seen, $here) {
                $round = $this->wardCare->startRound($ward, $by);
                $round->forceFill(['started_at' => $this->earlier(120)])->save();
                foreach ($seen as $last => $stay) {
                    [$note, $plan, $again] = self::FOUND[$last];
                    $this->wardCare->seeOnRound($round, ['admission_id' => $stay->id, 'note' => $note, 'plan' => $plan, 'needs_review' => $again], $by)->forceFill(['seen_at' => $this->earlier(110)])->save();
                }
                if ($seen->count() === $here->count()) {
                    $this->wardCare->endRound($round, 'Everybody was seen. Beds are clean and ready (invented).', $by)->forceFill(['ended_at' => $this->earlier(100)])->save();
                }
            });
        }
    }
}
