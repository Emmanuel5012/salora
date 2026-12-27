<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Exceptions\InventoryException;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Operations\Models\AnaesthesiaEvent;
use App\Modules\Operations\Models\AnaesthesiaRecord;
use App\Modules\Operations\Models\CaseImplant;
use App\Modules\Operations\Models\CaseSupply;
use App\Modules\Operations\Models\RecoveryObservation;
use App\Modules\Operations\Models\RecoveryRecord;
use App\Modules\Operations\Models\SurgicalCase;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What is recorded around an operation: the anaesthesia record (a timeline of drugs, fluids, vitals and events, locked when finalized), the recovery
 * stage (observations with an Aldrete score, and a score check before the patient leaves), implants (traceable by serial or lot for a recall) and the
 * consumables drawn from stock (traceable by batch). Anything clinical needs `encounters.manage` as well as `theatre.manage`; text is hidden from others.
 */
class TheatreRecordsController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly InventoryService $inventory, private readonly AuditLogger $audit) {}

    // ------------------------------------------------------------ anaesthesia

    public function startAnaesthesia(Request $request, string $caseId): JsonResponse
    {
        $this->clinician();
        $case = $this->case($caseId);
        abort_if($case->status === 'cancelled', 409, 'This case was cancelled.');
        $data = $request->validate(['technique' => ['required', Rule::in(['general', 'spinal', 'epidural', 'regional', 'local', 'sedation'])], 'asa_class' => ['required', 'integer', 'between:1,6'],
            'emergency' => ['sometimes', 'boolean'], 'pre_op_assessment' => ['nullable', 'string', 'max:4000'], 'airway' => ['nullable', 'string', 'max:2000']]);
        try {
            $rec = AnaesthesiaRecord::query()->create($data + ['case_id' => $case->id, 'started_at' => now(), 'recorded_by' => $request->user()->id]);
        } catch (UniqueConstraintViolationException) {
            return $this->error('already_recorded', 'This case already has an anaesthesia record.', 409);
        }
        $this->audit->record('anaesthesia.started', ['entity_type' => 'anaesthesia_record', 'entity_id' => $rec->id, 'facility_id' => $case->facility_id]);

        return response()->json(['data' => $this->anaesthesia($rec)], 201);
    }

    public function showAnaesthesia(string $caseId): JsonResponse
    {
        $this->clinician();
        $case = $this->case($caseId);
        $rec = AnaesthesiaRecord::query()->where('case_id', $case->id)->first();
        abort_if($rec === null, 404);
        $this->audit->record('anaesthesia.viewed', ['entity_type' => 'anaesthesia_record', 'entity_id' => $rec->id, 'facility_id' => $case->facility_id]);

        return response()->json(['data' => $this->anaesthesia($rec)]);
    }

    public function addAnaesthesiaEvent(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $rec = AnaesthesiaRecord::query()->findOrFail($id);
        $case = $this->case($rec->case_id);
        $data = $request->validate(['kind' => ['required', Rule::in(['drug', 'fluid', 'vital', 'event'])], 'label' => ['required', 'string', 'max:100'], 'value' => ['nullable', 'numeric'],
            'unit' => ['nullable', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:1000'], 'occurred_at' => ['nullable', 'date']]);
        if ($rec->finalized_at !== null) {
            return $this->error('record_finalized', 'This anaesthesia record is finalized.', 409);
        }
        // The anaesthetic begins between the sign-in and the first cut.
        if ($case->status === 'cancelled' || $case->status === 'scheduled' && ! DB::table('case_checklists')->where('organization_id', $case->organization_id)->where('case_id', $case->id)->where('phase', 'sign_in')->exists()) {
            return $this->error('case_not_started', 'Nothing can be written down before the patient has been signed in.', 409);
        }
        $at = isset($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();
        if ($at->gt(now()->addMinutes(5))) {
            return $this->error('in_future', 'An event cannot be in the future.', 422);
        }
        $event = AnaesthesiaEvent::query()->create(['record_id' => $rec->id, 'occurred_at' => $at, 'kind' => $data['kind'], 'label' => $data['label'], 'value' => $data['value'] ?? null,
            'unit' => $data['unit'] ?? null, 'note' => $data['note'] ?? null, 'recorded_by' => $request->user()->id]);

        return response()->json(['data' => $this->event($event)], 201);
    }

    /** Lock the record. Events are never edited or deleted, and none can be added after this. */
    public function finalizeAnaesthesia(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $rec = DB::transaction(function () use ($id, $request) {
            $rec = AnaesthesiaRecord::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->case($rec->case_id);
            abort_if($rec->finalized_at !== null, 409, 'Already finalized.');
            $rec->forceFill(['finalized_at' => now(), 'finalized_by' => $request->user()->id])->save();

            return $rec;
        });
        $this->audit->record('anaesthesia.finalized', ['entity_type' => 'anaesthesia_record', 'entity_id' => $rec->id]);

        return response()->json(['data' => $this->anaesthesia($rec)]);
    }

    // ------------------------------------------------------------ recovery

    public function startRecovery(Request $request, string $caseId): JsonResponse
    {
        $this->clinician();
        $case = $this->case($caseId);
        if ($case->status !== 'completed') {
            return $this->error('case_not_completed', 'A patient enters recovery after the operation is completed.', 409);
        }
        try {
            $rec = RecoveryRecord::query()->create(['case_id' => $case->id, 'arrived_at' => now(), 'arrived_by' => $request->user()->id]);
        } catch (UniqueConstraintViolationException) {
            return $this->error('already_in_recovery', 'This patient already has a recovery record.', 409);
        }

        return response()->json(['data' => $this->recovery($rec)], 201);
    }

    public function showRecovery(string $caseId): JsonResponse
    {
        $this->clinician();
        $rec = RecoveryRecord::query()->where('case_id', $this->case($caseId)->id)->first();
        abort_if($rec === null, 404);

        return response()->json(['data' => $this->recovery($rec)]);
    }

    public function addRecoveryObservation(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $rec = RecoveryRecord::query()->findOrFail($id);
        $this->case($rec->case_id);
        $data = $request->validate(['aldrete_score' => ['required', 'integer', 'between:0,10'], 'pain_score' => ['nullable', 'integer', 'between:0,10'], 'note' => ['nullable', 'string', 'max:1000']]);
        if ($rec->discharged_at !== null) {
            return $this->error('left_recovery', 'The patient has left recovery.', 409);
        }
        $obs = RecoveryObservation::query()->create($data + ['recovery_id' => $rec->id, 'observed_at' => now(), 'recorded_by' => $request->user()->id]);

        return response()->json(['data' => $this->observation($obs)], 201);
    }

    /** Leave recovery. The latest Aldrete score must reach the minimum (default 9) unless a reason is given for leaving sooner. */
    public function dischargeRecovery(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $data = $request->validate(['to' => ['required', Rule::in(['ward', 'icu', 'home', 'ed', 'theatre'])], 'override_reason' => ['nullable', 'string', 'min:10', 'max:500']]);
        $rec = DB::transaction(function () use ($id, $data, $request) {
            $rec = RecoveryRecord::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->case($rec->case_id);
            abort_if($rec->discharged_at !== null, 409, 'Already left recovery.');
            $latest = RecoveryObservation::query()->where('recovery_id', $rec->id)->orderByDesc('observed_at')->orderByDesc('id')->first();
            abort_if($latest === null, 422, 'Record at least one observation before the patient leaves recovery.');
            $min = (int) config('salora.theatre.recovery_min_score', 9);
            $override = null;
            if ($latest->aldrete_score < $min) {
                abort_if(empty($data['override_reason']), 409, "The latest Aldrete score is {$latest->aldrete_score}; the patient needs at least {$min} to leave, or a reason for leaving sooner.");
                $override = $data['override_reason'];
            }
            $rec->forceFill(['discharged_at' => now(), 'discharged_by' => $request->user()->id, 'discharged_to' => $data['to'], 'override_reason' => $override])->save();

            return $rec;
        });
        $this->audit->record('recovery.discharged', ['entity_type' => 'recovery_record', 'entity_id' => $rec->id, 'justification' => $rec->override_reason, 'changes' => ['to' => $rec->discharged_to]]);

        return response()->json(['data' => $this->recovery($rec)]);
    }

    // ------------------------------------------------------------ implants

    public function addImplant(Request $request, string $caseId): JsonResponse
    {
        $this->clinician();
        $case = $this->case($caseId);
        abort_unless(in_array($case->status, ['in_progress', 'completed'], true), 409, 'Implants are recorded once surgery has started.');
        $data = $request->validate(['device_name' => ['required', 'string', 'max:255'], 'manufacturer' => ['nullable', 'string', 'max:120'], 'model_number' => ['nullable', 'string', 'max:80'],
            'serial_number' => ['nullable', 'string', 'max:80'], 'lot_number' => ['nullable', 'string', 'max:80'], 'expiry_date' => ['nullable', 'date'], 'site' => ['nullable', 'string', 'max:100']]);
        if (empty($data['serial_number']) && empty($data['lot_number'])) {
            return $this->error('identifier_required', 'Record the serial number or the lot number: without one the device cannot be traced.', 422);
        }
        if (! empty($data['expiry_date']) && Carbon::parse($data['expiry_date'])->lt(now()->startOfDay())) {
            return $this->error('expired_device', 'This device is past its expiry date.', 422);
        }
        $implant = CaseImplant::query()->create($data + ['case_id' => $case->id, 'patient_id' => $case->patient_id, 'facility_id' => $case->facility_id, 'implanted_by' => $request->user()->id, 'implanted_at' => now()]);
        $this->audit->record('implant.recorded', ['entity_type' => 'case_implant', 'entity_id' => $implant->id, 'facility_id' => $case->facility_id]);

        return response()->json(['data' => $this->implant($implant)], 201);
    }

    public function removeImplant(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $implant = CaseImplant::query()->findOrFail($id);
        $this->facilityOr404($implant->facility_id);
        $note = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note'];
        abort_if($implant->removed_at !== null, 409, 'Already recorded as removed.');
        $implant->forceFill(['removed_at' => now(), 'removed_by' => $request->user()->id, 'removal_note' => $note])->save();
        $this->audit->record('implant.removed', ['entity_type' => 'case_implant', 'entity_id' => $implant->id, 'facility_id' => $implant->facility_id, 'justification' => $note]);

        return response()->json(['data' => $this->implant($implant)]);
    }

    public function caseImplants(string $caseId): JsonResponse
    {
        Gate::authorize('theatre.manage');

        $rows = CaseImplant::query()->where('case_id', $this->case($caseId)->id)->orderBy('implanted_at')->get();
        $names = $this->staffNames($rows->pluck('implanted_by'));

        return response()->json(['data' => $rows->map(fn ($i) => $this->implant($i) + ['implanted_by_name' => $names[$i->implanted_by] ?? null])]);
    }

    /** For a recall: which patients have a device with this serial or lot number? */
    public function searchImplants(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $f = $request->validate(['serial' => ['nullable', 'string', 'max:80'], 'lot' => ['nullable', 'string', 'max:80'], 'manufacturer' => ['nullable', 'string', 'max:120']]);
        abort_if(empty($f['serial']) && empty($f['lot']), 422, 'Give a serial number or a lot number.');
        $q = CaseImplant::query()->orderByDesc('implanted_at');
        $this->limitFacilities($q);
        isset($f['serial']) && $q->where('serial_number', $f['serial']);
        isset($f['lot']) && $q->where('lot_number', $f['lot']);
        isset($f['manufacturer']) && $q->where('manufacturer', $f['manufacturer']);
        $rows = $q->limit(200)->get();
        $people = $this->patientSummaries($rows->pluck('patient_id'));
        $this->audit->record('implant.searched', ['entity_type' => 'case_implant', 'entity_id' => 'search', 'changes' => ['results' => $rows->count()]]);

        return response()->json(['data' => $rows->map(fn ($i) => $this->implant($i) + ['patient' => $people[$i->patient_id] ?? null])]);
    }

    // ------------------------------------------------------------ supplies

    /** Issue consumables to a case from stock (first expiry first out). Each batch used is recorded, so a recalled batch leads to its patients. */
    public function addSupply(Request $request, string $caseId): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $case = $this->case($caseId);
        abort_unless(in_array($case->status, ['in_progress', 'completed'], true), 409, 'Supplies are recorded once surgery has started.');
        $org = $this->tenant->id();
        $data = $request->validate(['location_id' => ['required', Rule::exists('stock_locations', 'id')->where('organization_id', $org)], 'item_id' => ['required', Rule::exists('inventory_items', 'id')->where('organization_id', $org)],
            'quantity' => ['required', 'numeric', 'min:0.001', 'max:100000']]);
        $location = StockLocation::query()->where('is_active', true)->findOrFail($data['location_id']);
        abort_unless($location->facility_id === $case->facility_id, 422, 'Issue from a stock location at the facility where the operation is.');
        $item = InventoryItem::query()->findOrFail($data['item_id']);

        $rows = DB::transaction(function () use ($location, $item, $data, $case, $request) {
            try {
                $allocations = $this->inventory->issue($item, $location, $this->inventory->fmt($data['quantity']), 'theatre_use', $request->user(), 'surgical_case', $case->id);
            } catch (InventoryException $e) {
                abort(response()->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]], $e->status));
            }

            return collect($allocations)->map(fn ($a) => CaseSupply::query()->create(['case_id' => $case->id, 'item_id' => $item->id, 'batch_id' => $a['batch']->id,
                'location_id' => $location->id, 'quantity' => $a['quantity'], 'issued_by' => $request->user()->id]));
        });

        return response()->json(['data' => $rows->map(fn ($r) => $this->supply($r, $item))], 201);
    }

    public function caseSupplies(string $caseId): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $rows = CaseSupply::query()->where('case_id', $this->case($caseId)->id)->orderBy('created_at')->get();
        $items = InventoryItem::query()->whereIn('id', $rows->pluck('item_id'))->get()->keyBy('id');

        $batches = InventoryBatch::query()->whereIn('id', $rows->pluck('batch_id'))->pluck('batch_number', 'id');
        $names = $this->staffNames($rows->pluck('issued_by'));

        return response()->json(['data' => $rows->map(fn ($r) => $this->supply($r, $items[$r->item_id] ?? null) + ['unit' => $items[$r->item_id]?->unit ?? null, 'batch_number' => $batches[$r->batch_id] ?? null, 'issued_by_name' => $names[$r->issued_by] ?? null])]);
    }

    // ------------------------------------------------------------ helpers

    private function clinician(): void
    {
        Gate::authorize('theatre.manage');
        Gate::authorize('encounters.manage');
    }

    private function case(string $id): SurgicalCase
    {
        $case = SurgicalCase::query()->findOrFail($id);
        $this->facilityOr404($case->facility_id);

        return $case;
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function anaesthesia(AnaesthesiaRecord $r): array
    {
        $clinical = $this->canReadClinical();
        $events = AnaesthesiaEvent::query()->where('record_id', $r->id)->orderBy('occurred_at')->orderBy('id')->get();
        $names = $this->staffNames($events->pluck('recorded_by')->push($r->recorded_by, $r->finalized_by));

        return ['id' => $r->id, 'case_id' => $r->case_id, 'technique' => $r->technique, 'asa_class' => $r->asa_class, 'emergency' => $r->emergency, 'started_at' => $r->started_at,
            'pre_op_assessment' => $clinical ? $r->pre_op_assessment : null, 'airway' => $clinical ? $r->airway : null, 'recorded_by' => $r->recorded_by,
            'recorded_by_name' => $names[$r->recorded_by] ?? null,
            'finalized_at' => $r->finalized_at, 'finalized_by' => $r->finalized_by, 'finalized_by_name' => $names[$r->finalized_by] ?? null,
            'events' => $events->map(fn ($e) => $this->event($e) + ['recorded_by_name' => $names[$e->recorded_by] ?? null])->values()];
    }

    private function event(AnaesthesiaEvent $e): array
    {
        return ['id' => $e->id, 'occurred_at' => $e->occurred_at, 'kind' => $e->kind, 'label' => $e->label, 'value' => $e->value, 'unit' => $e->unit,
            'note' => $this->canReadClinical() ? $e->note : null, 'recorded_by' => $e->recorded_by];
    }

    private function recovery(RecoveryRecord $r): array
    {
        $clinical = $this->canReadClinical();
        $seen = RecoveryObservation::query()->where('recovery_id', $r->id)->orderBy('observed_at')->orderBy('id')->get();
        $names = $this->staffNames($seen->pluck('recorded_by')->push($r->arrived_by, $r->discharged_by));

        return ['id' => $r->id, 'case_id' => $r->case_id, 'arrived_at' => $r->arrived_at, 'discharged_at' => $r->discharged_at, 'discharged_to' => $r->discharged_to,
            'arrived_by_name' => $names[$r->arrived_by] ?? null, 'discharged_by_name' => $names[$r->discharged_by] ?? null,
            'override_reason' => $clinical ? $r->override_reason : null, 'min_score' => (int) config('salora.theatre.recovery_min_score', 9),
            'observations' => $seen->map(fn ($o) => $this->observation($o) + ['recorded_by_name' => $names[$o->recorded_by] ?? null])->values()];
    }

    private function observation(RecoveryObservation $o): array
    {
        return ['id' => $o->id, 'observed_at' => $o->observed_at, 'aldrete_score' => $o->aldrete_score, 'pain_score' => $o->pain_score,
            'note' => $this->canReadClinical() ? $o->note : null, 'recorded_by' => $o->recorded_by];
    }

    private function implant(CaseImplant $i): array
    {
        return $i->only(['id', 'case_id', 'patient_id', 'device_name', 'manufacturer', 'model_number', 'serial_number', 'lot_number', 'site', 'implanted_at', 'removed_at', 'removal_note'])
            + ['expiry_date' => $i->expiry_date?->toDateString()];
    }

    private function supply(CaseSupply $s, ?InventoryItem $item): array
    {
        return ['id' => $s->id, 'item_id' => $s->item_id, 'item' => $item?->name, 'batch_id' => $s->batch_id, 'location_id' => $s->location_id, 'quantity' => $s->quantity, 'issued_by' => $s->issued_by, 'issued_at' => $s->created_at];
    }
}
