<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Clinical\Services\ClinicalNoteService;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Operations\Models\EdResusEvent;
use App\Modules\Operations\Models\EdResuscitation;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Operations\Services\EmergencyService;
use App\Modules\Operations\Services\EmergencyVisitRecord;
use App\Modules\Patients\Models\Patient;
use Carbon\CarbonImmutable;

/**
 * A day in the demo's emergency department: somebody at every step, one whom nobody knows yet and who had to be resuscitated, and two who have left.
 * Everything is invented and no guide to treating anybody.
 */
class DemoEmergency
{
    /** Who is there: last name => [why they came, how, minutes ago, [[colour, what was found]], how far it is]. */
    private const HERE = [
        'Testcase' => ['Cut hand', 'walk_in', 6, [], 'arrived'],
        'Trialuser' => ['Severe asthma attack', 'walk_in', 14, [['red', 'Speaks single words, breathes 32 a minute, oxygen 89%. Sits upright, very anxious. (invented)']], 'triaged'],
        'Demoson' => ['Twisted ankle at football', 'walk_in', 48, [['green', 'Swollen, can put weight on it. Pain 4 of 10. (invented)']], 'triaged'],
        'Samplename' => ['Fell from a ladder', 'ambulance', 75, [['orange', 'Awake, strong pain in the left hip, pale. (invented)'], ['yellow', 'Pain is better after medicine, colour is back. (invented)']], 'treated'],
    ];

    /** Who has left today: last name => [why they came, colour, what was found, how it ended, note]. */
    private const LEFT = [
        'Demopatient' => ['Nose would not stop bleeding', 'yellow', 'Bleeding from the right side for an hour. (invented)', 'discharged', 'The bleeding stopped with pressure. Knows how to press the nose and when to come back. (invented)'],
        'Samplewoman' => ['Earache', 'blue', 'No fever, slept badly. (invented)', 'lwbs', 'Not in the waiting room when called twice. (invented)'],
    ];

    private const STRANGER = 'Man, about 30, blue shirt (invented)';

    /** What was done for the stranger: [minutes after it began, kind, what]. */
    private const RESUS = [
        [0, 'rhythm', 'Ventricular fibrillation (invented)'], [0, 'compressions', 'Started (invented)'], [2, 'shock', '200 J (invented)'], [3, 'access', 'Drip in the arm (invented)'],
        [4, 'compressions', 'Changed over (invented)'], [5, 'airway', 'Bag and mask (invented)'], [7, 'rhythm', 'Pulse is back (invented)'],
    ];

    private Facility $facility;

    /** @var array<string, User> */
    private array $staff;

    /** @var callable(string): ?Patient */
    private $patient;

    private CarbonImmutable $today;

    private string $doctor;

    public function __construct(private readonly EmergencyService $emergency, private readonly EmergencyVisitRecord $record, private readonly ClinicalNoteService $notes) {}

    /**
     * @param  array<string, User>  $staff
     * @param  callable(string): ?Patient  $patient  an invented patient by last name
     * @param  callable(string, callable): void  $part
     */
    public function load(Facility $facility, array $staff, string $doctorMembership, callable $patient, CarbonImmutable $today, callable $part): void
    {
        [$this->facility, $this->staff, $this->doctor, $this->patient, $this->today] = [$facility, $staff, $doctorMembership, $patient, $today];
        $part('Emergency', function () {
            $this->finishEarlierDays();
            foreach (self::HERE as $last => [$why, $mode, $ago, $triage, $until]) {
                if ($p = ($this->patient)($last)) {
                    $this->bring($this->open(['patient_id' => $p->id]) ?? $this->arrive($p->id, null, $mode, $why, $ago), $triage, $until);
                }
            }
            $this->stranger();
            foreach (self::LEFT as $last => [$why, $colour, $found, $outcome, $note]) {
                $p = ($this->patient)($last);
                if ($p && ! EdVisit::query()->where('patient_id', $p->id)->where('arrived_at', '>=', $this->today)->exists()) {
                    $v = $this->bring($this->arrive($p->id, null, 'walk_in', $why, 170), [[$colour, $found]], $outcome === 'lwbs' ? 'triaged' : 'treated', true);
                    $this->as('Nurse', fn (User $by) => $this->emergency->close($v->id, $outcome, $note, [], $by))->forceFill(['closed_at' => $this->earlier(95)])->save();
                }
            }
        });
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

    /** Some minutes ago, but never yesterday. */
    private function earlier(int $minutes): CarbonImmutable
    {
        return now()->toImmutable()->subMinutes($minutes)->max($this->today);
    }

    private function open(array $who): ?EdVisit
    {
        return EdVisit::query()->where($who)->whereIn('status', EmergencyService::OPEN)->first();
    }

    private function arrive(?string $patientId, ?string $label, string $mode, string $why, int $ago): EdVisit
    {
        $v = $this->as('Nurse', fn (User $by) => $this->emergency->register($this->facility->id, $patientId, $label, $mode, $why, $by));
        $v->forceFill(['arrived_at' => $this->earlier($ago)])->save();

        return $v;
    }

    /** From where it stands to where it should be, one step after the other. */
    private function bring(EdVisit $v, array $triage, string $until, bool $signed = false, bool $write = true): EdVisit
    {
        if ($v->status === 'waiting_triage') {
            foreach ($triage as $n => [$colour, $found]) {
                $at = $v->arrived_at->copy()->addMinutes(3 + $n * 12)->min(now());        // looked at soon after they came, and again a little later
                $v = $this->as('Nurse', fn (User $by) => $this->emergency->triage($v->id, $colour, $found, $by, $at));
            }
        }
        if ($until === 'treated' && $v->status === 'waiting') {
            $v = $this->as('Doctor', fn (User $by) => $this->emergency->startTreatment($v->id, $this->doctor, $by));
            $v->forceFill(['treatment_started_at' => $this->earlier(25)->max($v->arrived_at)])->save();
            $v->patient_id && $write && $this->write($v, $signed);
        }

        return $v;
    }

    /** What was measured and found, on the visit that belongs to it. */
    private function write(EdVisit $v, bool $signed): void
    {
        $visit = $this->as('Nurse', fn (User $by) => $this->record->open($v->id, $by));
        foreach ([[45, 118, 104, 78, 24, 95], [15, 96, 122, 80, 18, 97]] as [$ago, $pulse, $high, $low, $breaths, $oxygen]) {
            $this->as('Nurse', fn (User $by) => VitalSign::query()->create(['encounter_id' => $visit->id, 'patient_id' => $v->patient_id, 'recorded_by' => $by->id, 'recorded_at' => $this->earlier($ago),
                'pulse_bpm' => $pulse, 'systolic_mmhg' => $high, 'diastolic_mmhg' => $low, 'respiratory_rate' => $breaths, 'spo2_percent' => $oxygen]));
        }
        $this->as('Doctor', function (User $by) use ($visit, $signed) {
            $note = $this->notes->create($visit, 'soap', 'Invented demo note. Examined at the bedside. Better after treatment. To be looked at again in an hour.', $by);
            $signed && $this->notes->sign($note, $by);
        });
    }

    /** Somebody nobody knows: brought in, resuscitated, with a doctor. Who it is can be said on the page of the visit. */
    private function stranger(): void
    {
        $told = ['Found lying by the road, does not answer', [['red', 'No pulse. Resuscitation started at once. (invented)'], ['orange', 'Pulse is back, breathes by himself, does not answer yet. (invented)']]];
        $v = EdVisit::query()->where('temp_label', self::STRANGER)->where('arrived_at', '>=', $this->today)->first();
        if ($v) {
            return;
        }
        $v = $this->bring($this->arrive(null, self::STRANGER, 'police', $told[0], 40), $told[1], 'treated');
        $begin = $this->earlier(38);
        $doctor = $this->staff['Doctor'];
        $resus = EdResuscitation::query()->create(['visit_id' => $v->id, 'started_at' => $begin, 'started_by' => $doctor->id, 'ended_at' => $begin->addMinutes(8), 'ended_by' => $doctor->id, 'outcome' => 'rosc']);
        foreach (self::RESUS as [$after, $kind, $what]) {
            EdResusEvent::query()->create(['resus_id' => $resus->id, 'occurred_at' => $begin->addMinutes($after), 'kind' => $kind, 'detail' => $what, 'recorded_by' => $this->staff['Nurse']->id]);
        }
    }

    /** Whoever was still there on an earlier day has gone home the ordinary way. Only the demo's own people, never somebody a visitor put on the board. */
    private function finishEarlierDays(): void
    {
        $ours = collect([...array_keys(self::HERE), ...array_keys(self::LEFT)])->map(fn (string $last) => ($this->patient)($last)?->id)->filter();
        $left = EdVisit::query()->where(fn ($q) => $q->whereIn('patient_id', $ours)->orWhere('temp_label', self::STRANGER))->whereIn('status', EmergencyService::OPEN)->where('arrived_at', '<', $this->today)->get();
        foreach ($left as $v) {
            $v = $this->bring($v, [['green', 'Invented findings, for demonstration.']], 'treated', write: false);
            $known = $v->patient_id !== null;
            $this->as('Doctor', fn (User $by) => $this->emergency->close($v->id, $known ? 'discharged' : 'transferred', $known ? 'Treated and sent home (invented).' : 'Taken to a hospital with intensive care (invented).', [], $by));
        }
    }
}
