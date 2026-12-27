<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\AnaesthesiaEvent;
use App\Modules\Operations\Models\AnaesthesiaRecord;
use App\Modules\Operations\Models\CaseImplant;
use App\Modules\Operations\Models\CaseSupply;
use App\Modules\Operations\Models\RecoveryObservation;
use App\Modules\Operations\Models\RecoveryRecord;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Models\Theatre;
use App\Modules\Operations\Services\TheatreService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The demo's operating theatre: a list for today with somebody at every step, and what is planned for the next days. Everything is invented and no guide to
 * treating anybody.
 *
 * An operation has a plan, and each of its steps happens at a time that follows from it. bring() does the steps whose time has come, with the clock set to that
 * moment. So where somebody stands depends only on when the operation was planned: over, running, or still to come.
 */
class DemoTheatre
{
    private const ROOMS = ['DEMO Theatre 1', 'DEMO Theatre 2'];

    /** Today: [first name, last name, sex, born, room, what, side, begins in so many minutes, takes, anaesthetic, implant?]. */
    private const TODAY = [
        ['Bola', 'Demowell', 'female', '1971-03-08', 0, 'Hernia repair', 'left', -240, 60, 'spinal', true],
        ['Kemi', 'Trialgood', 'female', '1990-08-24', 1, 'Removal of a lump on the arm', 'right', -120, 45, 'general', false],
        ['Grace', 'Testfield', 'female', '1984-06-17', 0, 'Removal of the gall bladder', 'na', -40, 90, 'general', false],
        ['Idris', 'Sampleman', 'male', '1966-11-02', 0, 'Hernia repair', 'right', 75, 60, 'spinal', true],
        ['Musa', 'Placewell', 'male', '1978-01-29', 1, 'Setting a broken wrist', 'left', 150, 60, 'regional', false],
    ];

    /** Called off today: the same, and why. */
    private const OFF = ['Ngozi', 'Mocklane', 'female', '1958-05-13', 0, 'Removal of a cyst', 'na', 240, 45, 'local', false, 'Has a fever today. Planned again when well (invented).'];

    /** The next days: the same, with [in how many days, at what hour] in place of the minutes. */
    private const LATER = [
        ['Peter', 'Fictionwell', 'male', '1969-09-21', 0, 'Hernia repair', 'right', [1, 9], 60, 'spinal', true],
        ['Rukayat', 'Exampledale', 'female', '1995-12-04', 1, 'Removal of the tonsils', 'na', [1, 11], 45, 'general', false],
        ['Tunde', 'Samplecase', 'male', '1975-11-02', 0, 'Cleaning of a wound on the foot', 'right', [2, 9], 45, 'spinal', false],       // lies in the general ward, and must not have aspirin
    ];

    /** What was operated in the weeks before: [what, side, minutes, anaesthetic, implant?]. */
    private const BEFORE = [
        ['Hernia repair', 'left', 60, 'spinal', true], ['Removal of a cyst', 'na', 35, 'local', false], ['Setting a broken wrist', 'left', 50, 'regional', false],
        ['Hernia repair', 'right', 70, 'spinal', true], ['Removal of a lump on the arm', 'right', 40, 'general', false], ['Removal of the gall bladder', 'na', 95, 'general', false],
    ];

    /** What the anaesthetist writes: [minutes from the beginning, kind, what, how much, unit]. */
    private const TIMELINE = [
        'general' => [[-14, 'drug', 'Propofol (invented)', 120, 'mg'], [-12, 'event', 'Tube in place, both lungs heard (invented)', null, null], [-11, 'drug', 'Oxygen with sevoflurane (invented)', 2, '%']],
        'spinal' => [[-14, 'event', 'Needle between the 3rd and 4th lumbar bone (invented)', null, null], [-13, 'drug', 'Bupivacaine, heavy (invented)', 12.5, 'mg'], [-6, 'event', 'Does not feel cold below the navel (invented)', null, null]],
        'regional' => [[-14, 'drug', 'Lidocaine around the nerves of the arm (invented)', 200, 'mg'], [-5, 'event', 'The arm is numb (invented)', null, null]],
        'local' => [[-6, 'drug', 'Lidocaine under the skin (invented)', 80, 'mg']],
    ];

    /** Pulse, upper pressure and oxygen, taken again and again. */
    private const READINGS = [[-10, 82, 132, 99], [5, 76, 118, 99], [15, 74, 112, 98], [30, 78, 109, 98], [45, 75, 116, 99], [60, 73, 119, 99]];

    /** @var array<string, User> */
    private array $staff;

    private Facility $facility;

    private string $surgeon;

    private string $anaesthetist;

    /** @var array<int, Theatre> */
    private array $rooms = [];

    /** @var array<int, InventoryItem> what is used in every operation */
    private array $items = [];

    private StockLocation $shelf;

    public function __construct(private readonly TheatreService $theatre, private readonly PatientService $patients, private readonly InventoryService $stock) {}

    /** @param array<string, User> $staff */
    public function at(Facility $facility, array $staff): void
    {
        [$this->facility, $this->staff, $this->rooms] = [$facility, $staff, []];
        $membership = fn (string $who) => OrganizationMembership::query()->where('user_id', $staff[$who]->id)->value('id');
        [$this->surgeon, $this->anaesthetist] = [$membership('Surgeon'), $membership('Nurse Anaesthetist')];
    }

    /**
     * @param  CarbonImmutable  $today  the start of the hospital's own day, on its own clock
     * @param  callable(string, callable): void  $part
     */
    public function load(CarbonImmutable $today, callable $part): void
    {
        $part('Operating theatre', function () use ($today) {
            $now = now()->toImmutable();
            $this->rooms();
            foreach ($this->ours() as $c) {                       // what an earlier load planned
                if ($c->scheduled_start->lt($today)) {
                    $this->bring($c, $now);
                }
            }
            foreach (array_reverse(self::LATER) as $d) {           // the furthest first, so that each finds its new time free
                $start = $today->addDays($d[7][0])->setTime($d[7][1], 0)->utc();
                $c = $this->ours($d)->first();
                if (! $c) {
                    $this->plan($d, $start, $now->subDay());
                } elseif (! $c->scheduled_start->equalTo($start) && ! DB::table('case_checklists')->where('case_id', $c->id)->exists()) {
                    $this->as('Nurse', fn (User $by) => $this->theatre->move($c->id, ['scheduled_start' => $start, 'scheduled_end' => $start->addMinutes($d[8])], $by));       // always still to come
                }
            }
            $base = $now->setTime($now->hour, intdiv($now->minute, 5) * 5);
            $since = $today->utc()->min($now->subHours(6));
            $had = array_map(fn (array $d) => $this->ofDay($d, $since), self::TODAY);
            foreach (array_filter($had) as $c) {
                $this->bring($c, $now);                           // before anything new is planned: what is over takes no room any more
            }
            foreach (self::TODAY as $n => $d) {
                $had[$n] || $this->bring($this->plan($d, $base->addMinutes($d[7]), $now->subDay()), $now);
            }
            if (! $this->ofDay(self::OFF, $since)) {
                $c = $this->plan(self::OFF, $base->addMinutes(self::OFF[7]), $now->subDay());
                $this->when($now->subMinutes(50), 'Surgeon', fn (User $by) => $this->theatre->cancel($c->id, self::OFF[11], $by));
            }
        });
    }

    /** An operation of an earlier week, from the plan to the way home. */
    public function past(Patient $p, CarbonImmutable $start, int $n): void
    {
        $this->rooms();
        [$what, $side, $takes, $technique, $implant] = self::BEFORE[$n % count(self::BEFORE)];
        $this->bring($this->book($p, $n % 2, $what, $side, $start, $takes, $technique, $implant, $start->subDay()), $start->addDay());
    }

    /** The operations of the demo's own people that have not happened yet. @return \Illuminate\Support\Collection<int, SurgicalCase> */
    private function ours(?array $who = null)
    {
        $ids = array_map(fn (array $d) => $this->person($d)?->id, $who ? [$who] : [...self::TODAY, self::OFF, ...self::LATER]);

        return SurgicalCase::query()->whereIn('patient_id', array_filter($ids))->where(fn ($q) => $q->whereIn('status', ['scheduled', 'in_progress'])
            ->orWhere(fn ($q) => $q->where('status', 'completed')->whereIn('id', RecoveryRecord::query()->whereNull('discharged_at')->select('case_id'))))->orderBy('scheduled_start')->get();
    }

    private function ofDay(array $who, CarbonImmutable $since): ?SurgicalCase
    {
        return ($p = $this->person($who)) ? SurgicalCase::query()->where('patient_id', $p->id)->where('scheduled_start', '>=', $since)->first() : null;
    }

    private function person(array $d): ?Patient
    {
        return Patient::query()->where('search_name', Patient::searchName($d[0], null, $d[1]))->first();
    }

    private function plan(array $d, CarbonImmutable $start, CarbonImmutable $planned): SurgicalCase
    {
        $p = $this->person($d) ?? $this->as('Receptionist', fn (User $by) => $this->patients->register(['first_name' => $d[0], 'last_name' => $d[1], 'sex' => $d[2], 'date_of_birth' => $d[3], 'registered_facility_id' => $this->facility->id], $by, true));

        return $this->book($p, $d[4], $d[5], $d[6], $start, $d[8], $d[9], $d[10], $planned);
    }

    private function book(Patient $p, int $room, string $what, string $side, CarbonImmutable $start, int $takes, string $technique, bool $implant, CarbonImmutable $planned): SurgicalCase
    {
        // The anaesthetic and the implant are in the notes, where bring() finds them again on a later day.
        return $this->when($planned, 'Nurse', fn (User $by) => $this->theatre->schedule(['facility_id' => $this->facility->id, 'patient_id' => $p->id, 'theatre_id' => $this->rooms[$room]->id, 'procedure_name' => $what, 'laterality' => $side,
            'scheduled_start' => $start, 'scheduled_end' => $start->addMinutes($takes), 'surgeon_membership_id' => $this->surgeon, 'anaesthetist_membership_id' => $this->anaesthetist,
            'notes' => "Planned anaesthetic: {$technique}.".($implant ? ' Mesh from the shelf.' : '').' Nothing to eat for six hours before (invented).'], $by));
    }

    /** Does every step whose time has come by [$now]. Where a visitor went another way, the operation is left as they made it. */
    private function bring(SurgicalCase $c, CarbonImmutable $now): void
    {
        $start = $c->scheduled_start->toImmutable();
        $end = $c->scheduled_end->toImmutable();
        preg_match('/Planned anaesthetic: (\w+)\./', (string) $c->notes, $m);
        $technique = $m[1] ?? 'general';
        $did = fn (string $phase) => DB::table('case_checklists')->where('organization_id', $c->organization_id)->where('case_id', $c->id)->where('phase', $phase)->exists();
        $check = fn (string $phase) => fn (User $by) => $did($phase) || $this->theatre->checklist($c->id, $phase, array_fill_keys(TheatreService::CHECKLIST[$phase], true), $by);
        $record = fn () => AnaesthesiaRecord::query()->where('case_id', $c->id)->whereNull('finalized_at')->first();
        $room = fn () => RecoveryRecord::query()->where('case_id', $c->id)->whereNull('discharged_at')->first();
        $is = fn (string $status) => $c->refresh()->status === $status;

        foreach ([
            [$start->subMinutes(120), 'Surgeon', fn (User $by) => $is('scheduled') && ! $c->consent_confirmed && $this->theatre->confirmConsent($c->id, $by)],
            [$start->subMinutes(20), 'Nurse', fn (User $by) => $is('scheduled') && $c->consent_confirmed && $check('sign_in')($by)],
            [$start->subMinutes(16), 'Nurse Anaesthetist', fn (User $by) => $did('sign_in') && $this->asleep($c, $technique, $start, $now->min($end), $by)],
            [$start->subMinutes(3), 'Nurse', fn (User $by) => $is('scheduled') && $did('sign_in') && $check('time_out')($by)],
            [$start->addMinutes(2), 'Nurse', fn () => $is('scheduled') && $did('time_out') && ! SurgicalCase::query()->where('theatre_id', $c->theatre_id)->where('status', 'in_progress')->exists() && $this->theatre->start($c->id)],
            [$start->addMinutes(12), 'Nurse', fn (User $by) => $is('in_progress') && $this->use($c, $by)],
            [$end->subMinutes(6), 'Nurse', fn (User $by) => $is('in_progress') && $check('sign_out')($by)],
            [$end, 'Nurse', fn () => $is('in_progress') && $this->theatre->complete($c->id)],
            [$end->addMinutes(3), 'Nurse Anaesthetist', fn (User $by) => $is('completed') && ($r = $record()) && $r->forceFill(['finalized_at' => now(), 'finalized_by' => $by->id])->save()],
            [$end->addMinutes(5), 'Nurse', fn (User $by) => $is('completed') && RecoveryRecord::query()->firstOrCreate(['case_id' => $c->id], ['arrived_at' => now(), 'arrived_by' => $by->id])],
            [$end->addMinutes(10), 'Nurse', fn (User $by) => ($r = $room()) && $this->look($r->id, 6, 5, 'Sleepy, answers when called. (invented)', $by)],
            [$end->addMinutes(35), 'Nurse', fn (User $by) => ($r = $room()) && $this->look($r->id, 8, 3, 'Awake, moves the arms well. Pain is less. (invented)', $by)],
            [$end->addMinutes(95), 'Nurse', fn (User $by) => ($r = $room()) && $this->look($r->id, 10, 2, 'Awake and warm, the dressing is dry. (invented)', $by)],
            [$end->addMinutes(100), 'Nurse', fn (User $by) => ($r = $room()) && $r->forceFill(['discharged_at' => now(), 'discharged_by' => $by->id,
                'discharged_to' => Admission::query()->where('patient_id', $c->patient_id)->where('status', 'admitted')->exists() ? 'ward' : 'home'])->save()],
        ] as [$at, $who, $step]) {
            if ($at->gt($now)) {
                return;
            }
            $this->when($at, $who, $step);
        }
    }

    /** The record of the anaesthetic, written up to now. */
    private function asleep(SurgicalCase $c, string $technique, CarbonImmutable $start, CarbonImmutable $until, User $by): void
    {
        $r = AnaesthesiaRecord::query()->firstOrCreate(['case_id' => $c->id], ['technique' => $technique, 'asa_class' => 2, 'started_at' => now(), 'recorded_by' => $by->id,
            'pre_op_assessment' => 'Walks up two floors without stopping. No trouble with anaesthetics before. (invented)', 'airway' => 'Opens the mouth wide, neck moves freely. (invented)']);
        if ($r->finalized_at !== null) {
            return;
        }
        $written = AnaesthesiaEvent::query()->where('record_id', $r->id)->max('occurred_at');
        $lines = self::TIMELINE[$technique] ?? [];
        foreach (self::READINGS as [$after, $pulse, $pressure, $oxygen]) {
            array_push($lines, [$after, 'vital', 'Pulse', $pulse, '/min'], [$after, 'vital', 'Systolic pressure', $pressure, 'mmHg'], [$after, 'vital', 'Oxygen', $oxygen, '%']);
        }
        foreach ($lines as [$after, $kind, $label, $value, $unit]) {
            $at = $start->addMinutes($after);
            if ($at->lte($until) && ($written === null || $at->gt(Carbon::parse($written)))) {
                AnaesthesiaEvent::query()->create(['record_id' => $r->id, 'occurred_at' => $at, 'kind' => $kind, 'label' => $label, 'value' => $value, 'unit' => $unit, 'recorded_by' => $by->id]);
            }
        }
    }

    /** What is taken from the shelf, and what stays in the body. */
    private function use(SurgicalCase $c, User $by): void
    {
        if (CaseSupply::query()->where('case_id', $c->id)->exists()) {
            return;
        }
        foreach ($this->items as $n => $item) {
            if ((float) $this->stock->onHand($item->id, $this->facility->id) < 10) {
                $this->fillShelf($item, $by);
            }
            foreach ($this->stock->issue($item, $this->shelf, (string) ($n + 1), 'theatre_use', $by, 'surgical_case', $c->id) as $a) {
                CaseSupply::query()->create(['case_id' => $c->id, 'item_id' => $item->id, 'batch_id' => $a['batch']->id, 'location_id' => $this->shelf->id, 'quantity' => $a['quantity'], 'issued_by' => $by->id]);
            }
        }
        if (str_contains((string) $c->notes, 'Mesh')) {
            CaseImplant::query()->create(['case_id' => $c->id, 'patient_id' => $c->patient_id, 'facility_id' => $c->facility_id, 'device_name' => 'DEMO Mesh, 10 x 15 cm', 'manufacturer' => 'DEMO Devices (invented)', 'model_number' => 'DM-1015',
                'lot_number' => 'DEMO-MESH-'.$c->scheduled_start->format('ym'), 'expiry_date' => now()->addYears(3)->toDateString(), 'site' => ucfirst((string) $c->laterality).' groin', 'implanted_by' => $by->id, 'implanted_at' => now()]);
        }
    }

    private function look(string $recovery, int $score, int $pain, string $note, User $by): void
    {
        if (! RecoveryObservation::query()->where('recovery_id', $recovery)->where('aldrete_score', '>=', $score)->exists()) {
            RecoveryObservation::query()->create(['recovery_id' => $recovery, 'observed_at' => now(), 'aldrete_score' => $score, 'pain_score' => $pain, 'note' => $note, 'recorded_by' => $by->id]);
        }
    }

    /** The two rooms and the shelf between them. */
    private function rooms(): void
    {
        if ($this->rooms) {
            return;
        }
        foreach (self::ROOMS as $name) {
            $this->rooms[] = Theatre::query()->firstOrCreate(['facility_id' => $this->facility->id, 'name' => $name])->refresh();
        }
        $this->shelf = StockLocation::query()->firstOrCreate(['facility_id' => $this->facility->id, 'name' => 'DEMO Theatre shelf'], ['type' => 'theatre'])->refresh();
        $this->items = array_map(fn (array $i) => InventoryItem::query()->firstOrCreate(['code' => $i[0]], ['name' => $i[1], 'type' => 'consumable', 'unit' => $i[2], 'reorder_level' => 5, 'track_expiry' => true])->refresh(),
            [['DEMO-DRAPE', 'DEMO Surgical drapes, sterile', 'set'], ['DEMO-VICRYL', 'DEMO Thread that dissolves, 2-0', 'piece']]);
        foreach ($this->items as $item) {
            if ((float) $this->stock->onHand($item->id, $this->facility->id) < 10) {
                $this->as('Inventory Manager', fn (User $by) => $this->fillShelf($item, $by));
            }
        }
    }

    private function fillShelf(InventoryItem $item, User $by): void
    {
        $until = now()->addMonths(20);
        $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => $item->code.'-'.$until->format('ymd')], ['expiry_date' => $until->format('Y-m-d')]);
        $this->stock->receive($item, $this->shelf, '120', $batch, 'opening', $by);
    }

    /** Does something as one of the staff, with the clock set to when it happened. */
    private function when(CarbonImmutable $at, string $who, callable $step): mixed
    {
        $clock = Carbon::getTestNow();
        Carbon::setTestNow($at->min(now()));
        try {
            return $this->as($who, $step);
        } finally {
            Carbon::setTestNow($clock);
        }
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
}
