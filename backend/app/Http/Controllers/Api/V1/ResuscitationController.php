<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Models\EdResuscitation;
use App\Modules\Operations\Models\EdResusEvent;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Operations\Services\EmergencyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Emergency resuscitation record: a timestamped, append-only log of what was done (rhythm, compressions, airway, drugs, shocks, access) from the
 * moment it starts until an outcome is given. Ending it as `deceased` does not record the death or close the visit: a doctor does that, with the time
 * of death, by closing the visit as deceased (the response says so). The detail text is clinical and returned only to clinical staff.
 */
class ResuscitationController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    public function start(Request $request, string $visitId): JsonResponse
    {
        $this->clinician();
        $visit = $this->visit($visitId);
        if (! in_array($visit->status, EmergencyService::OPEN, true)) {
            return $this->error('visit_closed', 'This emergency visit is closed.', 409);
        }
        try {
            $r = EdResuscitation::query()->create(['visit_id' => $visit->id, 'started_at' => now(), 'started_by' => $request->user()->id, 'open_key' => $visit->id]);
        } catch (UniqueConstraintViolationException) {
            return $this->error('resuscitation_running', 'A resuscitation is already running for this visit.', 409);
        }
        $this->audit->record('resuscitation.started', ['entity_type' => 'ed_resuscitation', 'entity_id' => $r->id, 'facility_id' => $visit->facility_id]);

        return response()->json(['data' => $this->present($r)], 201);
    }

    public function addEvent(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $r = EdResuscitation::query()->findOrFail($id);
        $this->visit($r->visit_id);
        $data = $request->validate(['kind' => ['required', Rule::in(['rhythm', 'compressions', 'airway', 'drug', 'shock', 'access', 'note'])], 'detail' => ['required', 'string', 'min:2', 'max:1000'], 'occurred_at' => ['nullable', 'date']]);
        if ($r->ended_at !== null) {
            return $this->error('resuscitation_ended', 'This resuscitation has ended.', 409);
        }
        $at = isset($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();
        if ($at->gt(now()->addMinutes(2)) || $at->lt($r->started_at->copy()->subMinutes(5))) {
            return $this->error('bad_time', 'The time must be within the resuscitation (up to five minutes before it was started).', 422);
        }
        $e = EdResusEvent::query()->create(['resus_id' => $r->id, 'occurred_at' => $at, 'kind' => $data['kind'], 'detail' => $data['detail'], 'recorded_by' => $request->user()->id]);

        return response()->json(['data' => $this->event($e)], 201);
    }

    public function end(Request $request, string $id): JsonResponse
    {
        $this->clinician();
        $outcome = $request->validate(['outcome' => ['required', Rule::in(['rosc', 'deceased', 'transferred', 'stopped'])]])['outcome'];
        $r = DB::transaction(function () use ($id, $outcome, $request) {
            $r = EdResuscitation::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->visit($r->visit_id);
            abort_if($r->ended_at !== null, 409, 'This resuscitation has already ended.');
            $r->forceFill(['ended_at' => now(), 'ended_by' => $request->user()->id, 'outcome' => $outcome, 'open_key' => null])->save();

            return $r;
        });
        $this->audit->record('resuscitation.ended', ['entity_type' => 'ed_resuscitation', 'entity_id' => $r->id, 'changes' => ['outcome' => $outcome]]);

        return response()->json(['data' => $this->present($r) + ($outcome === 'deceased'
            ? ['next_step' => 'A doctor records the death by closing the visit as deceased, with the time of death.'] : [])]);
    }

    public function forVisit(string $visitId): JsonResponse
    {
        $this->clinician();
        $visit = $this->visit($visitId);
        $this->audit->record('resuscitation.viewed', ['entity_type' => 'ed_visit', 'entity_id' => $visit->id, 'facility_id' => $visit->facility_id]);

        return response()->json(['data' => EdResuscitation::query()->where('visit_id', $visit->id)->orderBy('started_at')->get()->map(fn ($r) => $this->present($r))]);
    }

    private function clinician(): void
    {
        Gate::authorize('emergency.manage');
        Gate::authorize('encounters.manage');
    }

    private function visit(string $id): EdVisit
    {
        $v = EdVisit::query()->findOrFail($id);
        $this->facilityOr404($v->facility_id);

        return $v;
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function present(EdResuscitation $r): array
    {
        $events = EdResusEvent::query()->where('resus_id', $r->id)->orderBy('occurred_at')->orderBy('id')->get();
        $names = $this->staffNames($events->pluck('recorded_by')->push($r->started_by));

        return ['id' => $r->id, 'visit_id' => $r->visit_id, 'started_at' => $r->started_at, 'started_by' => $r->started_by, 'started_by_name' => $names[$r->started_by] ?? null, 'ended_at' => $r->ended_at, 'outcome' => $r->outcome,
            'status' => $r->ended_at ? 'ended' : 'running', 'events' => $events->map(fn ($e) => $this->event($e) + ['recorded_by_name' => $names[$e->recorded_by] ?? null])->values()];
    }

    private function event(EdResusEvent $e): array
    {
        return ['id' => $e->id, 'occurred_at' => $e->occurred_at, 'kind' => $e->kind, 'detail' => $this->canReadClinical() ? $e->detail : null, 'recorded_by' => $e->recorded_by];
    }
}
