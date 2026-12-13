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
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The facility's side of the marketplace: edit the listing, submit it for review, answer booking requests. */
class MarketplaceController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly MarketplaceService $market, private readonly BookingRequestService $bookings) {}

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

        return response()->json(['data' => $p ? $p->toArray() + ['services' => ServiceListing::query()->where('profile_id', $p->id)->get(), 'providers' => MarketplaceProvider::query()->where('profile_id', $p->id)->get()] : null]);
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
            'accepts_booking_requests' => ['sometimes', 'boolean'],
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
        ]);

        return response()->json(['data' => ServiceListing::query()->create($data + ['profile_id' => $p->id])->refresh()], 201);
    }

    public function updateService(Request $request, string $id, string $serviceId): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $p = $this->profileOr404($id);
        $s = ServiceListing::query()->where('profile_id', $p->id)->findOrFail($serviceId);
        $s->update($request->validate(['name' => ['sometimes', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:500'], 'price_from_minor' => ['nullable', 'integer', 'min:1', 'max:100000000000'], 'is_active' => ['sometimes', 'boolean']]));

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
        $provider->update($request->validate(['specialty' => ['sometimes', 'string', 'max:80'], 'bio' => ['nullable', 'string', 'max:2000'], 'is_active' => ['sometimes', 'boolean']]));

        return response()->json(['data' => $provider->refresh()]);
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

    public function requests(Request $request): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $in = $request->validate(['status' => ['nullable', Rule::in(['new', 'confirmed', 'declined', 'cancelled', 'expired'])], 'before' => ['nullable', 'string', 'size:26'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $status = $in['status'] ?? null;
        $facilityIds = $this->tenant->membership()->accessibleFacilityIds();
        $q = BookingRequest::query()->latest('id');
        if ($facilityIds !== null) {
            $q->whereIn('profile_id', MarketplaceProfile::query()->whereIn('facility_id', $facilityIds)->select('id'));
        }
        $status && $q->where('status', $status);
        isset($in['before']) && $q->where('id', '<', $in['before']);   // page through older requests with the last id seen

        return response()->json(['data' => $q->limit((int) ($in['limit'] ?? 50))->get()->map(fn ($r) => $this->presentRequest($r))]);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        Gate::authorize('marketplace.manage');
        $r = BookingRequest::query()->findOrFail($id);
        $this->profileOr404($r->profile_id);
        $data = $request->validate(['decision' => ['required', Rule::in(['confirm', 'decline'])], 'confirmed_for' => ['required_if:decision,confirm', 'nullable', 'date', 'after:now', 'before:2037-12-31'], 'note' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->presentRequest($this->bookings->decide($r->id, $data['decision'] === 'confirm', $data['confirmed_for'] ?? null, $data['note'] ?? null, $request->user()))]);
    }

    private function presentRequest(BookingRequest $r): array
    {
        $out = $r->toArray();
        unset($out['phone_hash']);

        return $out;
    }
}
