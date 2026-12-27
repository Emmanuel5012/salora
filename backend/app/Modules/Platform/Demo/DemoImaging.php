<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Patients\Models\Patient;
use App\Modules\Radiology\Models\ImagingFile;
use App\Modules\Radiology\Models\ImagingReport;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Radiology\Models\ImagingService;
use App\Modules\Radiology\Models\ImagingStudy;
use App\Modules\Radiology\Services\ImagingWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * A day in the demo's X-ray department: one request at every step, a report the doctor can read, and one that was changed after it was signed. Everything is
 * invented; the picture says that it is not a real examination.
 */
class DemoImaging
{
    /** code => [name, kind, body part, how to prepare, price] */
    private const SERVICES = [
        'DEMO-CXR' => ['DEMO Chest X-ray', 'xray', 'chest', 'Remove necklaces and anything metal from the chest.', 1200000],
        'DEMO-CTH' => ['DEMO CT scan of the head', 'ct', 'head', 'Remove hearing aids, glasses and hair clips.', 9500000],
        'DEMO-USA' => ['DEMO Ultrasound of the abdomen', 'ultrasound', 'abdomen', 'Nothing to eat for six hours before. Water is allowed.', 1800000],
        'DEMO-USP' => ['DEMO Ultrasound in pregnancy', 'ultrasound', 'abdomen', 'Drink half a litre of water an hour before, and do not empty the bladder.', 1500000],
        'DEMO-ECG' => ['DEMO Heart tracing (ECG)', 'ecg', 'chest', null, 700000],
    ];

    /** Today's requests: last name => [service, urgency, why, how far it is]. */
    private const TODAY = [
        'Mockpatient' => ['DEMO-CXR', 'stat', 'Chest pain since this morning. Is there air or fluid around the lungs? (invented)', 'asked'],
        'Samplewoman' => ['DEMO-USA', 'routine', 'Pain under the right ribs after meals. Are there gallstones? (invented)', 'booked'],
        'Examplecase' => ['DEMO-CXR', 'urgent', 'Short of breath when walking, swollen feet. Is the heart enlarged? (invented)', 'started'],
        'Testperson' => ['DEMO-CTH', 'urgent', 'Headache for three days, worse in the morning. Is there bleeding or pressure? Penicillin allergy. (invented)', 'examined'],
        'Samplecase' => ['DEMO-USA', 'routine', 'Pain in the abdomen with very high blood sugar. Is the pancreas swollen? (invented)', 'drafted'],
    ];

    /** What the invented reports say: service => [what was seen, what it means]. */
    private const REPORTS = [
        'DEMO-CXR' => ['Both lungs are clear. No fluid and no air around them. The heart is of normal size. Ribs and collar bones are whole. (invented)', 'Normal chest X-ray. (invented)'],
        'DEMO-CTH' => ['No bleeding. The spaces that hold fluid are of normal size. No swelling and no shift. (invented)', 'No reason for the headache is seen. (invented)'],
        'DEMO-USA' => ['Liver, kidneys and spleen look normal. No gallstones. The pancreas is slightly swollen, without fluid around it. (invented)', 'Slightly swollen pancreas. Compare with the blood tests. (invented)'],
        'DEMO-USP' => ['One baby, head down. Heartbeat 142 a minute. The amount of water is normal. The placenta lies high. (invented)', 'One healthy baby, 38 weeks. (invented)'],
        'DEMO-ECG' => ['Regular rhythm, 74 a minute. Normal intervals. (invented)', 'Normal heart tracing. (invented)'],
    ];

    private Facility $facility;

    /** @var array<string, User> */
    private array $staff;

    /** @var callable(string): ?Patient */
    private $patient;

    private CarbonImmutable $today;

    public function __construct(private readonly ImagingWorkflow $imaging) {}

    /**
     * @param  array<string, User>  $staff
     * @param  callable(string): ?Patient  $patient  an invented patient by last name
     * @param  callable(string, callable): void  $part
     */
    public function load(Facility $facility, array $staff, callable $patient, CarbonImmutable $today, callable $part): void
    {
        [$this->facility, $this->staff, $this->patient, $this->today] = [$facility, $staff, $patient, $today];
        $part('X-ray and scans', function () {
            foreach (self::SERVICES as $code => [$name, $kind, $where, $prepare, $price]) {
                ImagingService::query()->firstOrCreate(['code' => $code], ['name' => $name, 'modality' => $kind, 'body_part' => $where, 'preparation_instructions' => $prepare, 'price_minor' => $price]);
            }
            $this->finishEarlierDays();
            $this->reported();
            $this->fillToday();
            $this->putPicturesBack();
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

    /** What was left open on an earlier day is examined and reported the ordinary way. Only what the demo asked for, never what a visitor did. */
    private function finishEarlierDays(): void
    {
        $services = ImagingService::query()->whereIn('code', array_keys(self::SERVICES))->pluck('code', 'id');
        $patients = collect(self::TODAY)->keys()->map(fn (string $last) => ($this->patient)($last)?->id)->filter();
        foreach (ImagingRequest::query()->whereIn('patient_id', $patients)->whereIn('service_id', $services->keys())->needing('open')->where('created_at', '<', $this->today)->get() as $r) {
            $this->bring($r, 'reported', $services[$r->service_id]);
        }
    }

    /** Two reports that are ready: one with its picture, and one that was corrected, so that both versions can be read. */
    private function reported(): void
    {
        foreach (['Demopatient' => ['DEMO-CXR', 'Cough and fever for two days. Is there an infection of the lungs? (invented)'], 'Exampleton' => ['DEMO-USP', 'Full term. How does the baby lie? (invented)']] as $last => [$code, $why]) {
            $p = ($this->patient)($last);
            if (! $p || ImagingRequest::query()->where('patient_id', $p->id)->needing('reported')->exists()) {
                continue;
            }
            $this->bring($this->ask($p, $code, 'routine', $why), 'reported', $code);
            if ($last === 'Exampleton') {
                $report = ImagingReport::query()->whereIn('study_id', ImagingStudy::query()->whereIn('request_id', ImagingRequest::query()->where('patient_id', $p->id)->select('id'))->select('id'))->firstOrFail();
                $this->as('Radiologist', fn (User $by) => $this->imaging->amend($report, self::REPORTS[$code][0], 'One healthy baby, 39 weeks. (invented)', 'The number of weeks was one too low: counted again from the first scan (invented).', $by));
            }
        }
    }

    private function fillToday(): void
    {
        foreach (self::TODAY as $last => [$code, $urgency, $why, $until]) {
            $step = ['asked' => 'examine', 'booked' => 'examine', 'started' => 'finish', 'examined' => 'report', 'drafted' => 'sign'][$until];
            $p = ($this->patient)($last);
            if ($p && ! ImagingRequest::query()->where('patient_id', $p->id)->needing($step)->exists()) {
                $this->bring($this->ask($p, $code, $urgency, $why), $until, $code);
            }
        }
    }

    private function ask(Patient $p, string $code, string $urgency, string $why): ImagingRequest
    {
        $service = ImagingService::query()->where('code', $code)->firstOrFail();
        $visit = Encounter::query()->where('patient_id', $p->id)->where('facility_id', $this->facility->id)->where('status', 'open')->orderByDesc('started_at')->value('id');

        return $this->as('Doctor', fn (User $by) => $this->imaging->createRequest(['facility_id' => $this->facility->id, 'patient_id' => $p->id, 'encounter_id' => $visit, 'priority' => $urgency,
            'clinical_indication' => $why, 'pregnancy_checked' => $this->imaging->needsPregnancyCheck($service, $p)], $service, $p, $by));
    }

    /** From where it stands to where it should be, one step after the other. */
    private function bring(ImagingRequest $r, string $until, string $code): void
    {
        $this->as('Radiologist', function (User $by) use ($r, $until, $code) {
            if ($until === 'booked') {
                $this->imaging->schedule($r, $this->today->addDay()->addHours(10));
            }
            if (in_array($until, ['asked', 'booked'], true)) {
                return;
            }
            $study = ImagingStudy::query()->where('request_id', $r->id)->first() ?? $this->imaging->startStudy($r->refresh(), $by, null, 'Standard views (invented).');
            if ($until === 'started') {
                return;
            }
            if (! $study->completed_at) {
                $this->imaging->attach($study, self::picture(), 'DEMO picture, not a real examination.png', 'image/png', $by);
                $this->imaging->completeStudy($study);
            }
            if ($until === 'examined') {
                return;
            }
            $report = ImagingReport::query()->where('study_id', $study->id)->first() ?? $this->imaging->startReport($study->refresh(), self::REPORTS[$code][0], self::REPORTS[$code][1], $by);
            if ($until === 'reported' && $report->radiologist_user_id === $by->id) {
                $this->imaging->finalise($report, $by);
            }
        });
    }

    /** A test server keeps its files only until it is started again. The entries stay, so the picture is put back where they point to. */
    private function putPicturesBack(): void
    {
        foreach (ImagingFile::query()->where('sha256', hash_file('sha256', self::picture()))->get() as $file) {
            if (! Storage::disk('local')->exists($file->storage_path)) {
                Storage::disk('local')->put($file->storage_path, file_get_contents(self::picture()));
            }
        }
    }

    private static function picture(): string
    {
        return resource_path('demo/picture.png');
    }
}
