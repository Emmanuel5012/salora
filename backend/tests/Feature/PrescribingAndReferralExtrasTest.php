<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Communication\Models\OutboundMessage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Repeat prescriptions, controlled-medicine rules, drug-class and interaction checks at prescribing; referral consent, attachments and patient notice. */
class PrescribingAndReferralExtrasTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $doctor2;

    private $doctorF2;

    private $pharmacist;

    private $patient;

    private string $shelf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Rx Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1', 'General Hospital');
        $this->f2 = $this->makeFacility($this->org, 'F2', 'Cardiac Centre');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctor2 = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctorF2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->pharmacist = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->shelf = $this->as($this->pharmacist)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->json('data.id');
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function med(string $code, string $name, array $extra = []): string
    {
        return $this->as($this->pharmacist)->postJson('/api/v1/medications', array_merge(['code' => $code, 'generic_name' => $name, 'form' => 'tablet', 'strength' => '10 mg'], $extra))->assertCreated()->json('data.id');
    }

    private function encounter($patient = null): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
    }

    private function rx(string $enc, array $item, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [$item + ['dose' => '10 mg', 'route' => 'oral', 'frequency' => 'daily', 'duration_days' => 7, 'quantity' => 7]]] + $extra);
    }

    private function consent(): void
    {
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(['type' => 'data_sharing', 'granted' => true, 'granted_at' => now()]));
    }

    // ------------------------------------------------------------ controlled medicines

    public function test_a_controlled_medicine_needs_a_written_quantity_a_short_course_and_no_repeats(): void
    {
        $morphine = $this->med('MOR', 'Morphine', ['is_controlled' => true]);
        $enc = $this->encounter();
        $item = ['medication_name' => 'Morphine', 'medication_id' => $morphine];

        $this->rx($enc, $item + ['quantity' => null])->assertStatus(422)->assertJsonPath('error.code', 'controlled_rules');
        $this->rx($enc, $item + ['duration_days' => null])->assertStatus(422)->assertJsonPath('error.code', 'controlled_rules');
        $long = $this->rx($enc, $item + ['duration_days' => 45]);
        $long->assertStatus(422);
        $this->assertStringContainsString('limited to 30 days', implode(' ', $long->json('error.details.problems')));
        $this->rx($enc, $item, ['repeats_allowed' => 2])->assertStatus(422);
        $this->assertSame(0, DB::table('prescriptions')->count());

        $id = $this->rx($enc, $item)->assertCreated()->json('data.id');
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.controlled_issued')->where('entity_id', $id)->exists());

        config(['salora.prescribing.controlled_max_days' => 60]);
        $this->rx($this->encounter($this->makePatient($this->org, $this->f1)), $item + ['duration_days' => 45])->assertCreated();
    }

    // ------------------------------------------------------------ drug class and interactions

    public function test_an_allergy_to_a_drug_class_stops_a_medicine_in_that_class(): void
    {
        $cat = $this->as($this->pharmacist)->postJson('/api/v1/medication-categories', ['name' => 'Penicillins'])->assertCreated()->json('data.id');
        $amox = $this->med('AMOX', 'Amoxicillin', ['category_id' => $cat]);
        $para = $this->med('PARA', 'Paracetamol');
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Penicillins', 'severity' => 'severe']));
        $enc = $this->encounter();

        $blocked = $this->rx($enc, ['medication_name' => 'Amoxicillin', 'medication_id' => $amox])->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $this->assertSame('Penicillins', $blocked->json('error.details.conflicts.0.allergen'));
        $this->rx($enc, ['medication_name' => 'Paracetamol', 'medication_id' => $para])->assertCreated();
        $this->rx($enc, ['medication_name' => 'Amoxicillin', 'medication_id' => $amox], ['allergy_override_reason' => 'Tolerated penicillins safely in the past; supervised.'])->assertCreated();
    }

    public function test_a_contraindicated_interaction_needs_a_reason_and_lesser_ones_are_reported(): void
    {
        $warfarin = $this->med('WAR', 'Warfarin');
        $ibu = $this->med('IBU', 'Ibuprofen');
        $para = $this->med('PARA', 'Paracetamol');
        foreach ([$warfarin => 'warfarin', $ibu => 'ibuprofen', $para => 'paracetamol'] as $id => $name) {
            DB::table('medication_ingredients')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $this->org->id, 'medication_id' => $id, 'name' => $name]);
        }
        $enc = $this->encounter();

        // nothing loaded: nothing flagged
        $this->rx($enc, ['medication_name' => 'Warfarin', 'medication_id' => $warfarin])->assertCreated()->assertJsonPath('data.screening_warnings', []);

        $this->as($this->pharmacist)->postJson('/api/v1/medication-interactions', ['ingredient_a' => 'ibuprofen', 'ingredient_b' => 'warfarin', 'severity' => 'contraindicated', 'description' => 'Serious bleeding risk.', 'source' => 'Formulary committee'])->assertCreated();
        $this->as($this->pharmacist)->postJson('/api/v1/medication-interactions', ['ingredient_a' => 'paracetamol', 'ingredient_b' => 'warfarin', 'severity' => 'moderate', 'description' => 'Can raise INR at high doses.', 'source' => 'Formulary committee'])->assertCreated();

        // against what the patient is already taking (the earlier warfarin)
        $b = $this->rx($enc, ['medication_name' => 'Ibuprofen', 'medication_id' => $ibu])->assertStatus(409)->assertJsonPath('error.code', 'interaction_contraindicated');
        $this->assertSame('contraindicated', $b->json('error.details.interactions.0.severity'));
        $this->rx($enc, ['medication_name' => 'Ibuprofen', 'medication_id' => $ibu], ['interaction_override_reason' => 'too short'])->assertStatus(409);
        $id = $this->rx($enc, ['medication_name' => 'Ibuprofen', 'medication_id' => $ibu], ['interaction_override_reason' => 'Short course with gastric protection; INR monitored daily.'])->assertCreated()->json('data.id');
        $this->assertStringNotContainsString('gastric', (string) DB::table('prescriptions')->where('id', $id)->value('interaction_override_reason'), 'Encrypted at rest.');
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.interaction_override')->where('entity_id', $id)->exists());

        // a moderate interaction does not stop it, it is reported back
        $w = $this->rx($enc, ['medication_name' => 'Paracetamol', 'medication_id' => $para])->assertCreated();
        $this->assertSame('moderate', $w->json('data.screening_warnings.0.severity'));
    }

    // ------------------------------------------------------------ repeats

    /** A fully dispensed prescription that carries repeats. */
    private function dispensedWithRepeats(int $repeats = 2, int $interval = 28): array
    {
        $med = $this->med('METF', 'Metformin', ['requires_prescription' => true, 'sale_price_minor' => 1000]);
        DB::table('inventory_items')->where('id', DB::table('medications')->where('id', $med)->value('inventory_item_id'))->update(['track_expiry' => false]);
        $this->inTenant($this->org, function () use ($med) {
            $item = \App\Modules\Inventory\Models\InventoryItem::query()->findOrFail(\App\Modules\Pharmacy\Models\Medication::query()->findOrFail($med)->inventory_item_id);
            $batch = \App\Modules\Inventory\Models\InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => 'B1']);
            app(\App\Modules\Inventory\Services\InventoryService::class)->receive($item, \App\Modules\Inventory\Models\StockLocation::query()->findOrFail($this->shelf), '500', $batch, 'opening', $this->pharmacist);
        });
        $enc = $this->encounter();
        $rx = $this->rx($enc, ['medication_name' => 'Metformin', 'medication_id' => $med, 'quantity' => 10, 'duration_days' => 7], ['repeats_allowed' => $repeats, 'repeat_interval_days' => $interval])->assertCreated()->json('data');
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx['id']}/verify", ['outcome' => 'approved'])->assertOk();
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx['id']}/dispense", ['location_id' => $this->shelf, 'items' => [['prescription_item_id' => $rx['items'][0]['id'], 'quantity' => 10]]])->assertCreated();
        $this->assertSame('completed', DB::table('prescriptions')->where('id', $rx['id'])->value('status'));

        return [$rx['id'], $med, $enc];
    }

    public function test_a_dispensed_prescription_with_repeats_can_be_repeated_when_due(): void
    {
        [$first, $med] = $this->dispensedWithRepeats(2, 28);
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertStatus(409)->assertJsonPath('error.code', 'too_soon');
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(29));

        $this->as($this->doctor2)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertCreated()->assertJsonPath('data.repeat_number', 1)->assertJsonPath('data.status', 'issued');
        $second = DB::table('prescriptions')->where('repeat_of_id', $first)->first();
        $this->assertSame($first, $second->repeat_root_id);
        $this->assertSame((string) DB::table('prescriptions')->where('id', $first)->value('prescriber_user_id'), (string) $second->prescriber_user_id, 'It stays under the original prescriber.');
        $this->assertSame($this->doctor2->id, (int) $second->repeat_issued_by);
        $this->assertSame(1, (int) DB::table('prescriptions')->where('id', $first)->value('repeats_remaining'));
        $this->assertNotSame(DB::table('prescriptions')->where('id', $first)->value('prescription_number'), $second->prescription_number);
        $this->assertSame('Metformin', DB::table('prescription_items')->where('prescription_id', $second->id)->value('medication_name'));
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.repeated')->where('entity_id', $second->id)->exists());

        // the same one cannot be repeated twice; the new one must itself be dispensed first
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertStatus(409)->assertJsonPath('error.code', 'already_repeated');
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$second->id}/repeat")->assertStatus(409)->assertJsonPath('error.code', 'not_dispensed');

        // the pharmacy dispenses it like any other prescription, then the last repeat, then there are none left
        $item = DB::table('prescription_items')->where('prescription_id', $second->id)->value('id');
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$second->id}/verify", ['outcome' => 'approved'])->assertOk();
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$second->id}/dispense", ['location_id' => $this->shelf, 'items' => [['prescription_item_id' => $item, 'quantity' => 10]]])->assertCreated();
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(29));
        $third = $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$second->id}/repeat")->assertCreated()->json('data');
        $this->assertSame(2, $third['repeat_number']);
        $this->assertSame(0, (int) DB::table('prescriptions')->where('id', $first)->value('repeats_remaining'));
        $thirdItem = DB::table('prescription_items')->where('prescription_id', $third['id'])->value('id');
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$third['id']}/verify", ['outcome' => 'approved'])->assertOk();
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$third['id']}/dispense", ['location_id' => $this->shelf, 'items' => [['prescription_item_id' => $thirdItem, 'quantity' => 10]]])->assertCreated();
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(60));
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$third['id']}/repeat")->assertStatus(409)->assertJsonPath('error.code', 'no_repeats_left');
        $this->assertNotNull($med);
    }

    public function test_repeats_respect_facility_roles_allergies_and_the_patient_state(): void
    {
        [$first] = $this->dispensedWithRepeats(3, 7);
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(10));
        $nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->as($nurse)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertForbidden();
        $this->as($this->doctorF2)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertNotFound();

        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Metformin', 'severity' => 'moderate']));
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$first}/repeat", ['allergy_override_reason' => 'Reaction was mild nausea; benefit outweighs it.'])->assertCreated();
    }

    public function test_a_prescription_says_who_wrote_it_and_what_the_reader_may_do_with_it(): void
    {
        $med = $this->med('LIS', 'Lisinopril');
        $enc = $this->encounter();
        $id = $this->rx($enc, ['medication_name' => 'Lisinopril', 'medication_id' => $med], ['repeats_allowed' => 2])->assertCreated()->json('data.id');
        $see = fn ($user) => $this->as($user)->getJson("/api/v1/prescriptions/{$id}")->assertOk()->json('data');

        $mine = $see($this->doctor);
        $this->assertSame([$this->doctor->name, 2, true, 'tablet', false], [$mine['prescriber_name'], $mine['repeats_left'], $mine['items'][0]['is_current'], $mine['items'][0]['unit'], $mine['items'][0]['is_controlled']]);
        $this->assertSame(['cancel' => true, 'revise' => true, 'stop' => true, 'again' => false, 'repeat' => false], $mine['allowed']);
        $this->assertSame(['cancel' => false, 'revise' => false, 'stop' => true, 'again' => false, 'repeat' => false], $see($this->doctor2)['allowed'], 'Only the person who wrote it can cancel or change it; every doctor here can stop a medicine.');
        $this->assertSame(['cancel' => false, 'revise' => false, 'stop' => false, 'again' => false, 'repeat' => false], $see($this->pharmacist)['allowed']);

        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertOk();
        $this->assertSame([true, false], [$see($this->doctor)['allowed']['cancel'], $see($this->doctor)['allowed']['revise']], 'A changed prescription needs an open visit.');
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$id}/verify", ['outcome' => 'rejected', 'notes' => 'We have 5 mg only, please change it'])->assertOk();
        $listed = $this->as($this->doctor2)->getJson("/api/v1/patients/{$this->patient->id}/prescriptions")->assertOk()->json('data.0');
        $this->assertSame(['We have 5 mg only, please change it', false, false], [$listed['rejected_because'], $listed['allowed']['stop'], $listed['items'][0]['is_current']]);
        $this->as($this->doctor)->postJson("/api/v1/prescription-items/{$listed['items'][0]['id']}/stop", ['reason' => 'Refused anyway'])->assertStatus(409);
        $this->assertFalse($listed['allowed']['again'], 'Its visit is closed.');

        // While the visit is open, whoever may prescribe can answer the pharmacist with a new one.
        $second = $this->rx($this->encounter(), ['medication_name' => 'Zinc'])->assertCreated()->json('data.id');
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$second}/verify", ['outcome' => 'rejected', 'notes' => 'Which strength?'])->assertOk();
        $this->assertSame([true, false], [$this->as($this->doctor)->getJson("/api/v1/prescriptions/{$second}")->json('data.allowed.again'), $this->as($this->pharmacist)->getJson("/api/v1/prescriptions/{$second}")->json('data.allowed.again')]);
    }

    public function test_a_prescription_without_repeats_cannot_be_repeated(): void
    {
        [$first] = $this->dispensedWithRepeats(0);
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(60));
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertStatus(409)->assertJsonPath('error.code', 'no_repeats_left');
    }

    public function test_the_database_allows_a_prescription_to_be_repeated_once(): void
    {
        [$first] = $this->dispensedWithRepeats(2, 7);
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(10));
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$first}/repeat")->assertCreated();
        $row = (array) DB::table('prescriptions')->where('repeat_of_id', $first)->first();
        $row['id'] = (string) \Illuminate\Support\Str::ulid();
        $row['prescription_number'] = 'RX-999999';
        $this->expectException(QueryException::class);
        DB::table('prescriptions')->insert($row);
    }

    // ------------------------------------------------------------ referral consent, attachments, patient notice

    private function refer(string $enc, array $extra = [])
    {
        return $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/referrals", $extra + ['to_facility_id' => $this->f2->id, 'specialty' => 'cardiology', 'urgency' => 'routine', 'reason' => 'Palpitations on exertion']);
    }

    public function test_a_referral_needs_the_patients_consent_or_a_recorded_reason(): void
    {
        $enc = $this->encounter();
        $this->refer($enc)->assertStatus(409)->assertJsonPath('error.code', 'consent_required');
        $this->refer($enc, ['consent_override_reason' => 'short'])->assertStatus(409);
        $this->assertSame(0, DB::table('referrals')->count());

        $id = $this->refer($enc, ['consent_override_reason' => 'Patient unconscious; life-threatening arrhythmia, specialist needed now.'])->assertCreated()->json('data.id');
        $this->assertSame('override', DB::table('referrals')->where('id', $id)->value('consent_basis'));
        $this->assertStringNotContainsString('unconscious', (string) DB::table('referrals')->where('id', $id)->value('consent_override_reason'), 'Encrypted at rest.');
        $this->assertTrue(AuditLog::query()->where('action', 'referral.consent_override')->where('entity_id', $id)->exists());

        $this->consent();
        $second = $this->refer($enc, ['specialty' => 'nephrology'])->assertCreated()->json('data.id');
        $this->assertSame('consent', DB::table('referrals')->where('id', $second)->value('consent_basis'));
    }

    public function test_withdrawn_consent_closes_the_referral_to_the_receiving_side_only(): void
    {
        $this->consent();
        $enc = $this->encounter();
        $id = $this->refer($enc)->assertCreated()->json('data.id');
        $this->as($this->doctorF2)->getJson("/api/v1/referrals/{$id}")->assertOk();

        $this->inTenant($this->org, fn () => $this->patient->consents()->create(['type' => 'data_sharing', 'granted' => false, 'revoked_at' => now()]));
        $this->as($this->doctorF2)->getJson("/api/v1/referrals/{$id}")->assertForbidden();
        $this->as($this->doctorF2)->getJson("/api/v1/referrals/{$id}/letter")->assertForbidden();
        $this->as($this->doctorF2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'accepted'])->assertForbidden();
        $this->as($this->doctor)->getJson("/api/v1/referrals/{$id}")->assertOk();   // the sending side already holds the information
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Patient withdrew consent'])->assertOk();
    }

    public function test_an_override_referral_stays_readable_after_consent_is_withdrawn(): void
    {
        $enc = $this->encounter();
        $id = $this->refer($enc, ['consent_override_reason' => 'Emergency: arrhythmia, patient unable to consent.', 'urgency' => 'emergency'])->assertCreated()->json('data.id');
        $this->as($this->doctorF2)->getJson("/api/v1/referrals/{$id}")->assertOk();
    }

    public function test_documents_can_be_attached_and_read_by_both_sides_and_are_checked(): void
    {
        Storage::fake('local');
        $this->consent();
        $enc = $this->encounter();
        $id = $this->refer($enc)->json('data.id');
        $pdf = fn (string $name = 'ecg.pdf') => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $this->as($this->doctorF2)->post("/api/v1/referrals/{$id}/attachments", ['file' => $pdf()], ['Accept' => 'application/json'])->assertForbidden();   // the receiving side cannot attach
        $att = $this->as($this->doctor)->post("/api/v1/referrals/{$id}/attachments", ['file' => $pdf()], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->assertSame('application/pdf', $att['mime']);
        $this->assertArrayNotHasKey('storage_path', $att, 'The storage path is never returned.');
        $this->assertSame(64, strlen($att['sha256']));
        Storage::disk('local')->assertExists(DB::table('referral_attachments')->value('storage_path'));

        // a script renamed to .pdf is judged by its content, not its name
        $tmp = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($tmp, "<?php echo 'x';");
        $evil = new UploadedFile($tmp, 'letter.pdf', 'application/pdf', null, true);
        $this->as($this->doctor)->post("/api/v1/referrals/{$id}/attachments", ['file' => $evil], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertCount(1, $this->as($this->doctorF2)->getJson("/api/v1/referrals/{$id}/attachments")->json('data'));
        $dl = $this->as($this->doctorF2)->get("/api/v1/referrals/{$id}/attachments/{$att['id']}")->assertOk();
        $this->assertSame('nosniff', $dl->headers->get('X-Content-Type-Options'));
        $this->assertTrue(AuditLog::query()->where('action', 'referral.attachment_downloaded')->exists());

        $other = $this->member($this->org, 'Doctor', [$this->makeFacility($this->org, 'F3')->id]);
        $this->as($other)->getJson("/api/v1/referrals/{$id}/attachments")->assertNotFound();

        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Patient declined referral'])->assertOk();
        $this->as($this->doctor)->post("/api/v1/referrals/{$id}/attachments", ['file' => $pdf('late.pdf')], ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_the_patient_is_told_a_referral_was_made_without_any_clinical_detail(): void
    {
        $this->consent();
        $this->inTenant($this->org, fn () => $this->patient->contacts()->create(['kind' => 'self', 'phone' => '08031234567', 'is_primary' => true]));
        $enc = $this->encounter();
        $this->refer($enc, ['specialty' => 'oncology', 'reason' => 'Suspected lymphoma'])->assertCreated();

        $all = OutboundMessage::withoutGlobalScopes()->where('kind', 'referral_issued')->get();
        $this->assertSame(['skipped'], $all->where('channel', 'email')->pluck('status')->all(), 'There is no email address, and that is recorded.');
        $m = $all->where('channel', 'sms')->values();
        $this->assertCount(1, $m);
        $this->assertSame('08031234567', $m[0]->recipient);
        $this->assertStringContainsString('Cardiac Centre', $m[0]->body);
        $this->assertStringNotContainsString('lymphoma', $m[0]->body);
        $this->assertStringNotContainsString('oncology', $m[0]->body);
    }
}
