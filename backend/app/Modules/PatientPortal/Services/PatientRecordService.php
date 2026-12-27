<?php

namespace App\Modules\PatientPortal\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\BillingService;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabResultRelease;
use App\Modules\Laboratory\Models\LabTestParameter;
use App\Modules\Laboratory\Models\MicroIsolate;
use App\Modules\Laboratory\Models\MicroReport;
use App\Modules\Laboratory\Services\LabReleaseService;
use App\Modules\Laboratory\Services\LabWorkflow;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\PatientPortal\Models\PatientAccount;
use App\Modules\Patients\Models\Patient;
use App\Modules\Platform\Models\Organization;
use App\Modules\Scheduling\Models\Appointment;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a patient may read about themselves, from every hospital that connected their account. Every answer is an explicit allow-list: no internal notes, no diagnoses,
 * no cancelled reasons, no staff ids. Each hospital is read inside its own tenant context, and each read is written to that hospital's audit trail.
 */
class PatientRecordService
{
    public const LIMIT = 100;

    /** Anything else (a text result, or a test without a usual range) is neither inside nor outside. */
    private const OUTSIDE = ['normal' => false, 'low' => true, 'high' => true, 'critical_low' => true, 'critical_high' => true];

    public function __construct(private readonly TenantContext $tenant, private readonly PatientLinkService $links, private readonly SlotBookingService $bookings, private readonly AuditLogger $audit) {}

    /** @return Collection<int, array<string, mixed>> */
    public function hospitals(PatientAccount $account): Collection
    {
        return $this->links->linksOf($account)->map(fn ($l) => ['name' => Organization::query()->whereKey($l->organization_id)->value('name'), 'connected_at' => $l->created_at->toIso8601String()])->sortBy('name')->values();
    }

    /** Bookings made online plus appointments the hospital made, newest first. A booking and its appointment are one entry. */
    public function appointments(PatientAccount $account): Collection
    {
        $booked = BookingRequest::withoutGlobalScopes()->where('patient_account_id', $account->id)->whereNotNull('slot_id')->whereNull('purged_at')->latest('slot_starts_at')->limit(self::LIMIT)->get()->map(fn ($b) => $this->bookings->present($b));
        $made = $this->each($account, 'appointments', function (array $patientIds) use ($account) {
            $mine = BookingRequest::query()->where('patient_account_id', $account->id)->whereNull('purged_at')->whereNotNull('appointment_id')->select('appointment_id');
            $rows = Appointment::query()->whereIn('patient_id', $patientIds)->where('type', '!=', 'walk_in')->whereNotIn('id', $mine)->latest('starts_at')->limit(self::LIMIT)->get();
            $facilities = Facility::query()->whereIn('id', $rows->pluck('facility_id'))->get()->keyBy('id');
            $doctors = $this->staffNames($rows->pluck('provider_membership_id'));

            return $rows->map(fn (Appointment $a) => ['kind' => 'appointment', 'reference' => null, 'status' => $a->status, 'starts_at' => $a->starts_at?->toIso8601String(), 'ends_at' => $a->ends_at?->toIso8601String(),
                'hospital' => ['name' => $facilities[$a->facility_id]?->name, 'slug' => null, 'phone' => $facilities[$a->facility_id]?->phone, 'address' => implode(', ', array_filter([$facilities[$a->facility_id]?->address_line, $facilities[$a->facility_id]?->city]))],
                'service' => null, 'doctor' => $doctors[$a->provider_membership_id] ?? null, 'message' => null, 'can_cancel' => false, 'payment' => null, 'created_at' => $a->created_at->toIso8601String()]);
        });

        return $booked->concat($made)->sortByDesc(fn ($r) => strtotime((string) $r['starts_at']))->take(self::LIMIT)->values();
    }

    public function prescriptions(PatientAccount $account): Collection
    {
        return $this->each($account, 'prescriptions', function (array $patientIds) {
            $rows = Prescription::query()->with('items')->whereIn('patient_id', $patientIds)->latest('created_at')->limit(self::LIMIT)->get();
            $facilities = Facility::query()->pluck('name', 'id');
            $where = Encounter::query()->whereIn('id', $rows->pluck('encounter_id'))->pluck('facility_id', 'id');
            $names = DB::table('users')->whereIn('id', $rows->pluck('prescriber_user_id'))->pluck('name', 'id');

            return $rows->map(fn (Prescription $p) => ['number' => $p->prescription_number, 'status' => $p->status === 'issued' && $p->isExpired() ? 'expired' : $p->status, 'hospital' => $facilities[$where[$p->encounter_id] ?? ''] ?? null,
                'prescribed_by' => $names[$p->prescriber_user_id] ?? null, 'date' => $p->created_at->toIso8601String(), 'valid_until' => $p->valid_until?->toIso8601String(),
                'items' => $p->items->map(fn ($i) => ['medicine' => $i->medication_name, 'dose' => $i->dose, 'route' => $i->route, 'frequency' => $i->frequency, 'duration_days' => $i->duration_days, 'quantity' => $i->quantity, 'instructions' => $i->instructions, 'stopped_at' => $i->stopped_at?->toIso8601String()])->all()]);
        })->sortByDesc('date')->take(self::LIMIT)->values();
    }

    public function bills(PatientAccount $account): Collection
    {
        return $this->each($account, 'bills', function (array $patientIds) {
            $rows = Invoice::query()->whereIn('patient_id', $patientIds)->where('status', 'issued')->latest('issued_at')->limit(self::LIMIT)->get();      // drafts are still being written; void bills are not owed
            $items = DB::table('invoice_items')->whereIn('invoice_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('invoice_id');
            $payments = Payment::query()->whereIn('invoice_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('invoice_id');
            $facilities = Facility::query()->pluck('name', 'id');

            return $rows->map(fn (Invoice $i) => ['number' => $i->number, 'hospital' => $facilities[$i->facility_id] ?? null, 'date' => $i->issued_at?->toIso8601String(), 'currency' => $i->currency, 'total_minor' => (int) $i->total_minor,
                'credited_minor' => (int) $i->credited_minor, 'insurer_minor' => (int) $i->insurer_minor, 'paid_minor' => (int) $i->paid_minor, 'balance_minor' => BillingService::balance($i),
                'items' => ($items[$i->id] ?? collect())->map(fn ($x) => ['description' => $x->description, 'quantity' => (float) $x->quantity, 'total_minor' => (int) $x->line_total_minor])->values()->all(),
                'payments' => ($payments[$i->id] ?? collect())->map(fn ($x) => ['receipt' => $x->receipt_number, 'method' => $x->method, 'amount_minor' => (int) $x->amount_minor, 'date' => $x->created_at?->toIso8601String()])->values()->all()]);
        })->sortByDesc('date')->take(self::LIMIT)->values();
    }

    /** Only tests a clinician released, and only while the verification they released still stands: a corrected result disappears until it is released again. */
    public function labResults(PatientAccount $account): Collection
    {
        return $this->each($account, 'lab_results', function (array $patientIds) {
            $requests = LabRequest::query()->whereIn('patient_id', $patientIds)->get()->keyBy('id');
            $items = LabRequestItem::query()->whereIn('request_id', $requests->keys())->where('status', 'verified')->whereIn('id', LabResultRelease::query()->select('request_item_id'))->get();
            $facilities = Facility::query()->pluck('name', 'id');

            return $items->map(function (LabRequestItem $item) use ($requests, $facilities) {
                if (! $release = app(LabReleaseService::class)->standing($item)) {
                    return null;
                }
                $request = $requests[$item->request_id];
                $results = app(LabWorkflow::class)->currentResults($item);
                $parameters = LabTestParameter::query()->whereIn('id', $results->pluck('parameter_id'))->pluck('name', 'id');

                return ['number' => $request->request_number, 'test' => $item->test_name, 'hospital' => $facilities[$request->facility_id] ?? null, 'requested_at' => $request->created_at->toIso8601String(), 'released_at' => $release->released_at->toIso8601String(), 'message' => $release->message,
                    'results' => $results->map(fn ($r) => ['name' => $parameters[$r->parameter_id] ?? '', 'value' => $r->value, 'unit' => $r->unit, 'usual_range' => $r->reference_text, 'outside_range' => self::OUTSIDE[$r->flag] ?? null])->values()->all(),
                    'culture' => $this->culture($item)];
            })->filter()->values();
        })->sortByDesc('released_at')->take(self::LIMIT)->values();
    }

    // ---------------------------------------------------------------- internals

    /** Runs $read once per connected hospital, inside that hospital, with the ids of this person's record there (their own, plus duplicates merged into it). */
    private function each(PatientAccount $account, string $what, callable $read): Collection
    {
        $out = collect();
        foreach ($this->links->linksOf($account) as $link) {
            $out = $out->concat($this->tenant->runAs($link->organization_id, function () use ($link, $what, $read) {
                $patient = Patient::query()->find($link->patient_id);
                for ($hops = 0; $patient?->status === 'merged' && $hops < 10; $hops++) {
                    $patient = Patient::query()->find($patient->merged_into_id);
                }
                if ($patient?->status !== 'active') {
                    return [];
                }
                $this->audit->record("patient_portal.{$what}_viewed", ['entity_type' => 'patient', 'entity_id' => $patient->id]);

                return $read($this->withMerged($patient->id));
            }));
        }

        return $out;
    }

    /** @return list<string> */
    private function withMerged(string $patientId): array
    {
        $all = $next = [$patientId];
        while ($next = Patient::query()->whereIn('merged_into_id', $next)->whereNotIn('id', $all)->pluck('id')->all()) {
            $all = array_merge($all, $next);
        }

        return $all;
    }

    /** @return Collection<string, string> staff names by membership */
    private function staffNames(Collection $membershipIds): Collection
    {
        return OrganizationMembership::query()->with('user')->whereIn('id', $membershipIds->filter()->unique())->get()->mapWithKeys(fn ($m) => [$m->id => (string) $m->user?->name]);
    }

    /** @return array<string, mixed>|null */
    private function culture(LabRequestItem $item): ?array
    {
        $r = MicroReport::query()->where('request_item_id', $item->id)->orderByDesc('version')->first();

        return $r ? ['growth' => $r->growth, 'organisms' => MicroIsolate::query()->where('report_id', $r->id)->orderBy('position')->pluck('organism')->all()] : null;
    }
}
