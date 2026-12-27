<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\RecoveryRecord;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Models\Theatre;
use App\Modules\Operations\Services\TheatreBook;
use App\Modules\Operations\Services\TheatreService;
use App\Modules\Platform\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TheatreController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly TheatreService $theatre, private readonly TheatreBook $book) {}

    /** The rooms. Whoever sets up the hospital sees them too, without the operations. */
    public function theatres(): JsonResponse
    {
        abort_unless(Gate::any(['theatre.manage', 'facilities.manage']), 403);
        $q = Theatre::query()->orderBy('name');
        $this->limitFacilities($q);

        return response()->json(['data' => $q->get()]);
    }

    public function createTheatre(Request $request): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'name' => ['required', 'string', 'max:255'],
        ]);
        $this->facilityOr404($data['facility_id']);
        abort_if(Theatre::query()->where('facility_id', $data['facility_id'])->where('name', $data['name'])->exists(), 422, 'A theatre with that name already exists.');

        return response()->json(['data' => Theatre::query()->create($data)->refresh()], 201);
    }

    /** Another name, or closed for operations. What is planned in a room that closes stays planned until somebody moves it. */
    public function updateTheatre(Request $request, string $id): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $room = Theatre::query()->findOrFail($id);
        $this->facilityOr404($room->facility_id);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:255'], 'is_active' => ['sometimes', 'boolean']]);
        abort_if(isset($data['name']) && Theatre::query()->where('facility_id', $room->facility_id)->where('name', $data['name'])->whereKeyNot($room->id)->exists(), 422, 'A theatre with that name already exists.');
        $room->fill($data)->save();

        return response()->json(['data' => $room->refresh()]);
    }

    /**
     * One day in the theatre: the operations in the order of their time, how many there are on each day of that week, and, for today, what an earlier day has
     * left open (still running, still in recovery, or never begun).
     */
    public function board(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $f = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'facility_id' => ['nullable', 'string', 'size:26']]);
        $today = CarbonImmutable::now($this->zone())->startOfDay();
        $day = isset($f['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $f['date'], $this->zone()) : $today;
        $cases = function () use ($f) {
            $q = SurgicalCase::query();
            $this->limitFacilities($q);

            return $q->when($f['facility_id'] ?? null, fn ($q, $id) => $q->where('facility_id', $id));
        };
        $rows = $cases()->where('scheduled_start', '>=', $day->utc())->where('scheduled_start', '<', $day->addDay()->utc())->orderBy('scheduled_start')->orderBy('id')->limit(200)->get();
        $earlier = $day->equalTo($today) ? $cases()->where('scheduled_start', '<', $day->utc())->where(fn ($q) => $q->whereIn('status', ['scheduled', 'in_progress'])
            ->orWhere(fn ($q) => $q->where('status', 'completed')->whereIn('id', RecoveryRecord::query()->whereNull('discharged_at')->select('case_id'))))->orderByDesc('scheduled_start')->limit(50)->get() : collect();
        $monday = $day->startOfWeek(CarbonImmutable::MONDAY);
        $week = $cases()->where('status', '<>', 'cancelled')->where('scheduled_start', '>=', $monday->utc())->where('scheduled_start', '<', $monday->addWeek()->utc())->pluck('scheduled_start')
            ->countBy(fn ($at) => $at->copy()->setTimezone($this->zone())->toDateString());
        $read = $this->book->rows($rows->concat($earlier), $request->user())->values();

        return response()->json(['data' => ['date' => $day->toDateString(), 'today' => $today->toDateString(), 'operations' => $read->take($rows->count())->values(), 'earlier' => $read->skip($rows->count())->values(),
            'days' => array_map(fn (int $n) => ['date' => $d = $monday->addDays($n)->toDateString(), 'operations' => $week[$d] ?? 0], range(0, 6))]]);
    }

    /** Who can be planned: everybody who works in the theatre of a place, doctors first. An anaesthetic is often given by a nurse who is trained for it. */
    public function staff(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $place = $request->validate(['facility_id' => ['required', 'string', 'size:26']])['facility_id'];
        $this->facilityOr404($place);
        $people = OrganizationMembership::query()->where('status', 'active')->with('user')->get()->filter(fn ($m) => $m->user?->can('theatre.manage') && $m->canAccessFacility($place))
            ->map(fn ($m) => ['membership_id' => $m->id, 'name' => $m->user->name, 'doctor' => $m->user->can('clinical-notes.sign'), 'is_you' => $m->user_id === $request->user()->id]);

        return response()->json(['data' => $people->sortBy([['doctor', 'desc'], ['name', 'asc']])->values()]);
    }

    /** What can be taken from the shelves of a place for an operation. Medicines are not among it: they come from the pharmacy. */
    public function stock(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $f = $request->validate(['facility_id' => ['required', 'string', 'size:26'], 'q' => ['nullable', 'string', 'max:80']]);
        $this->facilityOr404($f['facility_id']);
        $rows = DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->join('inventory_items as i', 'i.id', '=', 'b.item_id')->join('inventory_batches as x', 'x.id', '=', 'b.batch_id')
            ->where('b.organization_id', $this->tenant->requireId())->where('l.facility_id', $f['facility_id'])->where('l.is_active', true)->where('i.is_active', true)->where('i.type', '<>', 'medication')->where('b.quantity', '>', 0)
            ->where(fn ($q) => $q->whereNull('x.expiry_date')->orWhere('x.expiry_date', '>=', now()->toDateString()))
            ->when($f['q'] ?? null, fn ($q, $words) => $q->where('i.name', 'like', '%'.addcslashes($words, '%_\\').'%'))
            ->groupBy('i.id', 'i.name', 'i.unit', 'l.id', 'l.name', 'l.type')->orderByRaw("case when l.type = 'theatre' then 0 else 1 end")->orderBy('i.name')->limit(50)
            ->get(['i.id as item_id', 'i.name', 'i.unit', 'l.id as location_id', 'l.name as location', DB::raw('sum(b.quantity) as quantity')]);

        return response()->json(['data' => $rows->map(fn ($r) => ['quantity' => (float) $r->quantity] + (array) $r)]);
    }

    /** Operations by theatre, state, day or patient. Those of one patient come newest first. */
    public function cases(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $f = $request->validate(['facility_id' => ['nullable', 'string', 'size:26'], 'theatre_id' => ['nullable', 'string', 'size:26'], 'patient_id' => ['nullable', 'string', 'size:26'],
            'status' => ['nullable', Rule::in(['scheduled', 'in_progress', 'completed', 'cancelled'])], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $q = SurgicalCase::query()->orderBy('scheduled_start', isset($f['patient_id']) ? 'desc' : 'asc');
        $this->limitFacilities($q);
        foreach (['facility_id', 'theatre_id', 'patient_id', 'status'] as $c) {
            isset($f[$c]) && $q->where($c, $f[$c]);
        }
        if (isset($f['date'])) {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $f['date'], $this->zone());
            $q->where('scheduled_start', '>=', $day->utc())->where('scheduled_start', '<', $day->addDay()->utc());
        }

        return response()->json(['data' => $this->book->rows($q->limit(200)->get(), $request->user())]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->book->one($this->caseOr404($id), $request->user())]);
    }

    /** Another time, room or team, until the patient has been signed in. */
    public function move(Request $request, string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $data = $request->validate(['theatre_id' => ['sometimes', Rule::exists('theatres', 'id')->where('organization_id', $this->tenant->id())],
            'scheduled_start' => ['sometimes', 'date', 'after:2000-01-01', 'before:2037-12-31'], 'scheduled_end' => ['required_with:scheduled_start', 'date', 'after:2000-01-01', 'before:2037-12-31'],
            'surgeon_membership_id' => ['sometimes', 'string', 'size:26'], 'anaesthetist_membership_id' => ['sometimes', 'nullable', 'string', 'size:26']]);

        return response()->json(['data' => $this->present($this->theatre->move($this->caseOr404($id)->id, $data, $request->user()))]);
    }

    public function schedule(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $org)],
            'patient_id' => ['required', Rule::exists('patients', 'id')->where('organization_id', $org)],
            'theatre_id' => ['required', Rule::exists('theatres', 'id')->where('organization_id', $org)],
            'procedure_name' => ['required', 'string', 'max:255'], 'laterality' => ['nullable', Rule::in(['left', 'right', 'bilateral', 'na'])],
            'scheduled_start' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'], 'scheduled_end' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'],
            'surgeon_membership_id' => ['required', 'string', 'size:26'], 'anaesthetist_membership_id' => ['nullable', 'string', 'size:26'], 'notes' => ['nullable', 'string', 'max:3000'],
        ]);
        $this->facilityOr404($data['facility_id']);

        return response()->json(['data' => $this->present($this->theatre->schedule($data, $request->user()))], 201);
    }

    public function consent(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->present($this->theatre->confirmConsent($this->caseOr404($id)->id, request()->user()))]);
    }

    public function checklist(Request $request, string $id, string $phase): JsonResponse
    {
        Gate::authorize('theatre.manage');
        abort_unless(isset(TheatreService::CHECKLIST[$phase]), 404);
        $data = $request->validate(['items' => ['required', 'array'], 'items.*' => ['boolean']]);

        return response()->json(['data' => $this->present($this->theatre->checklist($this->caseOr404($id)->id, $phase, $data['items'], $request->user()))], 201);
    }

    public function start(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->present($this->theatre->start($this->caseOr404($id)->id))]);
    }

    public function complete(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->present($this->theatre->complete($this->caseOr404($id)->id))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return response()->json(['data' => $this->present($this->theatre->cancel($this->caseOr404($id)->id, $data['reason'], $request->user()))]);
    }

    /** A day on the operating list is the hospital's own day. */
    private function zone(): string
    {
        return Organization::query()->find($this->tenant->requireId())?->timezone ?: config('app.timezone');
    }

    private function caseOr404(string $id): SurgicalCase
    {
        $c = SurgicalCase::query()->findOrFail($id);
        $this->facilityOr404($c->facility_id);

        return $c;
    }

    private function present(SurgicalCase $c): array
    {
        $out = $c->toArray();
        if (! $this->canReadClinical()) {
            $out['notes'] = null;
        }

        return $out;
    }
}
