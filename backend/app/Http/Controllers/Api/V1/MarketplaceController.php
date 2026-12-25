<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\Marketplace\Models\MarketplaceMedicine;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Services\MedicineAvailabilityService;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use App\Modules\Marketplace\Services\BookingRequestService;
use App\Modules\Marketplace\Services\MarketplaceService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\PatientPortal\Models\BookingPayment;
use App\Modules\PatientPortal\Services\BookingPaymentService;
use App\Modules\PatientPortal\Services\SlotBookingService;
use App\Modules\Patients\Exceptions\PossibleDuplicates;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\DuplicateDetector;
use App\Modules\Patients\Services\PatientService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The facility's side of the marketplace: edit the listing, submit it for review, answer booking requests. */
class MarketplaceController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly MarketplaceService $market, private readonly BookingRequestService $bookings, private readonly SlotBookingService $slots, private readonly BookingPaymentService $payments) {}

    private function profileOr404(string $id): MarketplaceProfile
    {
        $p = MarketplaceProfile::query()->findOrFail($id);
        $this->facilityOr404($p->facility_id);

        return $p;
    }

    public function show(string $facilityId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $this->facilityOr404($facilityId);
        $p = MarketplaceProfile::query()->where('facility_id', $facilityId)->first();

        return response()->json(['data' => $p ? $p->toArray() + ['services' => ServiceListing::query()->where('profile_id', $p->id)->get(), 'providers' => MarketplaceProvider::query()->where('profile_id', $p->id)->get(),
            'takes_online_payment' => $this->payments->available($p), 'scheduled_staff' => $this->scheduledStaff($facilityId)] : null]);
    }

    /** People with an active schedule at the facility, so a listed doctor can be linked to their free times. */
    private function scheduledStaff(string $facilityId): \Illuminate\Support\Collection
    {
        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.organization_id', $this->tenant->requireId())->where('m.status', 'active')
            ->whereIn('m.id', \App\Modules\Scheduling\Models\DoctorSchedule::query()->where('facility_id', $facilityId)->where('is_active', true)->select('provider_membership_id'))
            ->orderBy('u.name')->get(['m.id as membership_id', 'u.name']);
    }

    /** Turns picking a set time on or off, without resending the whole listing. */
    public function onlineBooking(Request $request, string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $p->update($request->validate(['online_booking' => ['required', 'boolean']]));

        return response()->json(['data' => $p->refresh()]);
    }

    public function upsert(Request $request, string $facilityId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $this->facilityOr404($facilityId);
        abort_unless(\App\Modules\Facilities\Models\Facility::query()->whereKey($facilityId)->exists(), 404);
        $cfg = config('salora.marketplace');
        $data = $request->validate([
            'display_name' => ['required', 'string', 'min:3', 'max:255'], 'facility_type' => ['required', Rule::in($cfg['facility_types'])],
            'summary' => ['nullable', 'string', 'max:300'], 'description' => ['nullable', 'string', 'max:5000'],
            'state' => ['required', Rule::in($cfg['states'])], 'lga' => ['nullable', 'string', 'max:80'], 'city' => ['required', 'string', 'max:80'], 'address_line' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:4,14'], 'longitude' => ['nullable', 'numeric', 'between:2.5,15'],   // roughly Nigeria's bounding box
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\s\-()]{7,20}$/'], 'email' => ['nullable', 'email', 'max:255'], 'website' => ['nullable', 'url:http,https', 'max:255'],
            'opening_hours' => ['nullable', 'array'], 'opening_hours.*' => ['nullable', 'string', 'max:40'],
            'emergency_services' => ['sometimes', 'boolean'], 'insurers_accepted' => ['nullable', 'array', 'max:30'], 'insurers_accepted.*' => ['string', 'max:100'],
            'accepts_booking_requests' => ['sometimes', 'boolean'], 'online_booking' => ['sometimes', 'boolean'],
        ]);
        $existing = MarketplaceProfile::query()->where('facility_id', $facilityId)->exists();

        return response()->json(['data' => $this->market->upsert($facilityId, $data)], $existing ? 200 : 201);
    }

    public function submit(string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');

        return response()->json(['data' => $this->market->submit($this->profileOr404($id)->id)]);
    }

    public function unpublish(string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');

        return response()->json(['data' => $this->market->unpublish($this->profileOr404($id)->id)]);
    }

    // ---------------------------------------------------------------- services and doctors

    public function addService(Request $request, string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'category' => ['required', Rule::in(config('salora.marketplace.service_categories'))],
            'description' => ['nullable', 'string', 'max:500'], 'price_from_minor' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
            'prep_instructions' => ['nullable', 'string', 'max:300'], 'turnaround_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'online_price_minor' => ['nullable', 'integer', 'min:10000', 'max:100000000000'],      // exact amount to pay online when booking
        ]);

        return response()->json(['data' => ServiceListing::query()->create($data + ['profile_id' => $p->id])->refresh()], 201);
    }

    public function updateService(Request $request, string $id, string $serviceId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $s = ServiceListing::query()->where('profile_id', $p->id)->findOrFail($serviceId);
        $s->update($request->validate(['name' => ['sometimes', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:500'], 'price_from_minor' => ['nullable', 'integer', 'min:1', 'max:100000000000'], 'online_price_minor' => ['nullable', 'integer', 'min:10000', 'max:100000000000'], 'is_active' => ['sometimes', 'boolean']]));

        return response()->json(['data' => $s->refresh()]);
    }

    public function addProvider(Request $request, string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'], 'title' => ['nullable', 'string', 'max:30'], 'specialty' => ['required', 'string', 'max:80'], 'bio' => ['nullable', 'string', 'max:2000'],
            'languages' => ['nullable', 'array', 'max:10'], 'languages.*' => ['string', 'max:30'], 'years_experience' => ['nullable', 'integer', 'min:0', 'max:70'], 'licence_body' => ['nullable', 'string', 'max:30'],
            'consent_recorded' => ['required', 'accepted'],      // the doctor agreed to be listed
            'membership_id' => $this->staffRule(),               // links the card to their schedule, so open times carry their name
        ]);
        $provider = new MarketplaceProvider($data + ['profile_id' => $p->id]);
        $provider->consent_recorded_at = now();
        $provider->save();

        return response()->json(['data' => $provider->refresh()], 201);
    }

    public function updateProvider(Request $request, string $id, string $providerId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $provider = MarketplaceProvider::query()->where('profile_id', $p->id)->findOrFail($providerId);
        $provider->update($request->validate(['specialty' => ['sometimes', 'string', 'max:80'], 'bio' => ['nullable', 'string', 'max:2000'], 'is_active' => ['sometimes', 'boolean'], 'membership_id' => $this->staffRule()]));

        return response()->json(['data' => $provider->refresh()]);
    }

    /** @return list<mixed> */
    private function staffRule(): array
    {
        return ['sometimes', 'nullable', 'string', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->requireId())->where('status', 'active')];
    }

    /** Hard delete: a doctor can ask to be removed, and their card should not linger. */
    public function removeProvider(string $id, string $providerId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        MarketplaceProvider::query()->where('profile_id', $p->id)->findOrFail($providerId)->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------- medicines (opt-in availability)

    public function medicines(string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');

        return response()->json(['data' => MarketplaceMedicine::query()->where('profile_id', $this->profileOr404($id)->id)->orderBy('public_name')->get()]);
    }

    public function addMedicine(Request $request, string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $data = $request->validate(['medication_id' => ['required', \Illuminate\Validation\Rule::exists('medications', 'id')->where('organization_id', $this->tenant->id())->where('is_active', true)]]);
        $med = \App\Modules\Pharmacy\Models\Medication::query()->findOrFail($data['medication_id']);
        // Controlled medicines are never advertised; the facility must also hold stock at its own locations to list one.
        abort_if($med->is_controlled, 422, 'Controlled medicines cannot be listed on the public marketplace.');
        abort_if(MarketplaceMedicine::query()->where('profile_id', $p->id)->where('medication_id', $med->id)->exists(), 422, 'That medicine is already listed.');
        $m = new MarketplaceMedicine(['profile_id' => $p->id, 'medication_id' => $med->id, 'public_name' => trim($med->generic_name.' '.$med->strength), 'requires_prescription' => $med->requires_prescription]);
        try {
            $m->save();
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(422, 'That medicine is already listed.');
        }
        app(MedicineAvailabilityService::class)->refreshProfile($p);

        return response()->json(['data' => $m->refresh()], 201);
    }

    public function removeMedicine(string $id, string $medicineId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        MarketplaceMedicine::query()->where('profile_id', $this->profileOr404($id)->id)->findOrFail($medicineId)->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------- booking requests

    /** People who run the listing see every request. Reception (appointments.manage) sees and answers only the set-time bookings: those are appointments. */
    private function authorizeInbox(): bool
    {
        $all = Gate::allows('marketplace.manage');
        $all || Gate::authorize('appointments.manage');

        return $all;
    }

    public function requests(Request $request): JsonResponse
    {
        $all = $this->authorizeInbox();
        $in = $request->validate(['status' => ['nullable', Rule::in(['unpaid', 'new', 'confirmed', 'declined', 'cancelled', 'expired'])], 'before' => ['nullable', 'string', 'size:26'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $status = $in['status'] ?? null;
        $facilityIds = $this->tenant->membership()->accessibleFacilityIds();
        $q = BookingRequest::query()->latest('id');
        if ($facilityIds !== null) {
            $q->whereIn('profile_id', MarketplaceProfile::query()->whereIn('facility_id', $facilityIds)->select('id'));
        }
        $all || $q->whereNotNull('slot_id');
        $status && $q->where('status', $status);
        isset($in['before']) && $q->where('id', '<', $in['before']);   // page through older requests with the last id seen

        return response()->json(['data' => $q->limit((int) ($in['limit'] ?? 50))->get()->map(fn ($r) => $this->presentRequest($r))]);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $all = $this->authorizeInbox();
        $r = BookingRequest::query()->when(! $all, fn ($q) => $q->whereNotNull('slot_id'))->findOrFail($id);
        $this->profileOr404($r->profile_id);
        $data = $request->validate(['decision' => ['required', Rule::in(['confirm', 'decline'])], 'confirmed_for' => ['nullable', 'date', 'after:now', 'before:2037-12-31'], 'note' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->presentRequest($this->bookings->decide($r->id, $data['decision'] === 'confirm', $data['confirmed_for'] ?? null, $data['note'] ?? null, $request->user()))]);
    }

    // ---------------------------------------------------------------- set-time bookings: which patient is it, and money to return

    private function slotBookingOr404(string $id): BookingRequest
    {
        $r = BookingRequest::query()->whereNotNull('slot_id')->findOrFail($id);
        $this->profileOr404($r->profile_id);

        return $r;
    }

    /** Patient records that could be this person, so staff do not create a second one. */
    public function patientMatches(string $id): JsonResponse
    {
        Gate::authorize('patients.view');
        Gate::authorize('appointments.manage');
        $r = $this->slotBookingOr404($id);
        $a = \App\Modules\PatientPortal\Models\PatientAccount::query()->findOrFail($r->patient_account_id);
        $connected = \App\Modules\PatientPortal\Models\PatientAccountLink::query()->where('patient_account_id', $a->id)->value('patient_id');
        $found = app(DuplicateDetector::class)->find(['first_name' => $a->first_name, 'last_name' => $a->last_name, 'date_of_birth' => $a->date_of_birth, 'phone' => $a->phone])
            ->map(fn ($c) => ['patient' => $c['patient'], 'reasons' => $c['reasons']]);
        if ($connected && ! $found->contains(fn ($c) => $c['patient']->id === $connected) && ($p = Patient::query()->find($connected))) {
            $found->prepend(['patient' => $p, 'reasons' => []]);
        }
        app(AuditLogger::class)->record('booking_request.patient_matches_viewed', ['entity_type' => 'booking_request', 'entity_id' => $r->id]);

        return response()->json(['data' => $found->map(fn ($c) => ['patient_id' => $c['patient']->id, 'mrn' => $c['patient']->mrn, 'name' => $c['patient']->fullName(), 'date_of_birth' => $c['patient']->date_of_birth->format('Y-m-d'),
            'reasons' => $c['patient']->id === $connected ? ['connected to this person\'s app'] : $c['reasons']])->values()]);
    }

    /** Gives a confirmed booking its patient: an existing record (by id or MRN) or a new one made from the account's details. Creates the appointment. */
    public function attach(Request $request, string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $r = $this->slotBookingOr404($id);
        $data = $request->validate(['patient_id' => ['nullable', 'string', 'size:26'], 'mrn' => ['nullable', 'string', 'max:30'], 'register_new' => ['nullable', 'boolean'], 'confirm_not_duplicate' => ['nullable', 'boolean']]);
        $new = $request->boolean('register_new');
        abort_unless($new || ! empty($data['patient_id']) || ! empty($data['mrn']), 422, 'Choose a patient record, or register a new one.');
        Gate::authorize($new ? 'patients.register' : 'patients.view');
        try {
            $booking = DB::transaction(function () use ($new, $data, $r, $request) {
                if ($new) {
                    $a = \App\Modules\PatientPortal\Models\PatientAccount::query()->findOrFail($r->patient_account_id);
                    if ($a->status !== 'active') {                          // a closed account no longer holds the person's details
                        throw new MarketplaceException('account_closed', 'This person has closed their account, so their details are gone. Register them in the normal way, then use their patient number here.', 409);
                    }
                    $patientId = app(PatientService::class)->register(['first_name' => $a->first_name, 'last_name' => $a->last_name, 'date_of_birth' => $a->date_of_birth, 'sex' => $a->sex, 'phone' => $a->phone, 'email' => $a->email,
                        'registered_facility_id' => MarketplaceProfile::query()->whereKey($r->profile_id)->value('facility_id')], $request->user(), $request->boolean('confirm_not_duplicate'))->id;
                } else {
                    $patientId = $data['patient_id'] ?? Patient::query()->where('mrn', mb_strtoupper(trim((string) ($data['mrn'] ?? ''))))->value('id') ?? abort(404, 'No patient has that number.');
                }

                return $this->slots->attach($r->id, $patientId, $request->user());
            });
        } catch (PossibleDuplicates) {
            throw new MarketplaceException('possible_duplicates', 'A similar patient is already registered. Check the suggested records, or confirm this is a different person.', 409);
        }

        return response()->json(['data' => $this->presentRequest($booking)]);
    }

    /** Payments of bookings that did not go ahead. Salora does not send the money back; this records that a person did. */
    public function refundsDue(): JsonResponse
    {
        Gate::authorize('refunds.approve');
        $ids = $this->tenant->membership()->accessibleFacilityIds();
        $bookings = BookingRequest::query()->whereNotNull('slot_id');
        $ids !== null && $bookings->whereIn('profile_id', MarketplaceProfile::query()->whereIn('facility_id', $ids)->select('id'));
        $rows = BookingPayment::query()->whereIn('status', ['refund_due', 'needs_review'])->whereIn('booking_request_id', (clone $bookings)->select('id'))->orderBy('id')->limit(100)->get();
        $names = BookingRequest::query()->whereIn('id', $rows->pluck('booking_request_id'))->get()->keyBy('id');

        return response()->json(['data' => $rows->map(fn ($p) => $p->only(['id', 'status', 'amount_minor', 'currency', 'gateway', 'reference', 'note', 'completed_at']) + ['booking' => $names[$p->booking_request_id]?->reference, 'name' => $names[$p->booking_request_id]?->requester_name])]);
    }

    public function recordRefund(Request $request, string $paymentId): JsonResponse
    {
        Gate::authorize('refunds.approve');
        $this->slotBookingOr404(BookingPayment::query()->findOrFail($paymentId)->booking_request_id);
        $data = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:100']]);

        return response()->json(['data' => $this->payments->recordRefund($paymentId, $data['reference'], $request->user())->only(['id', 'status', 'amount_minor', 'refund_reference'])]);
    }

    private function presentRequest(BookingRequest $r): array
    {
        $out = $r->toArray();
        unset($out['phone_hash'], $out['patient_account_id']);
        if ($r->slot_id) {
            $payment = $this->payments->current($r->id);
            $service = ServiceListing::query()->whereKey($r->service_id)->value('name');
            $account = \App\Modules\PatientPortal\Models\PatientAccount::query()->find($r->patient_account_id);
            $out += ['service' => $service, 'date_of_birth' => $r->purged_at ? null : $account?->date_of_birth, 'sex' => $r->purged_at ? null : $account?->sex,
                'payment' => $payment ? $payment->only(['id', 'status', 'amount_minor', 'currency', 'reference', 'note', 'refund_reference']) : null];
        }

        return $out;
    }
}
