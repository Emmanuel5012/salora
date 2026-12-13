<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use App\Modules\Marketplace\Services\BookingRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The PUBLIC API. No authentication, no tenant context. Safety rules (enforced by tests):
 *  - it reads only the marketplace_* tables, never facilities, patients or any clinical table;
 *  - every response is built from an explicit allow-list below, never from a model's toArray();
 *  - internal identifiers (organization_id, facility_id) are never emitted; a listing is addressed by its slug.
 */
class PublicMarketplaceController extends Controller
{
    public function __construct(private readonly BookingRequestService $bookings) {}

    public function meta(): JsonResponse
    {
        $c = config('salora.marketplace');

        return response()->json(['data' => ['country' => 'NG', 'currency' => 'NGN', 'states' => $c['states'], 'facility_types' => $c['facility_types'], 'service_categories' => $c['service_categories'], 'privacy_notice_version' => $c['notice_version']]]);
    }

    public function index(Request $request): JsonResponse
    {
        $c = config('salora.marketplace');
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:80'], 'state' => ['nullable', Rule::in($c['states'])], 'lga' => ['nullable', 'string', 'max:80'], 'city' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', Rule::in($c['facility_types'])], 'service_category' => ['nullable', Rule::in($c['service_categories'])],
            'emergency' => ['nullable', 'boolean'], 'verified' => ['nullable', 'boolean'], 'insurer' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\pN .&\-\']+$/u'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);
        $q = MarketplaceProfile::withoutGlobalScopes()->listed();
        foreach (['state', 'lga', 'city'] as $col) {
            isset($f[$col]) && $q->where($col, $f[$col]);
        }
        isset($f['type']) && $q->where('facility_type', $f['type']);
        isset($f['emergency']) && $q->where('emergency_services', (bool) $f['emergency']);
        ! empty($f['verified']) && $q->where('verified', true);
        isset($f['insurer']) && $q->whereJsonContains('insurers_accepted', $f['insurer']);
        if (isset($f['service_category'])) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('marketplace_services')->whereColumn('marketplace_services.profile_id', 'marketplace_profiles.id')->where('marketplace_services.is_active', true)->where('marketplace_services.category', $f['service_category']));
        }
        if (! empty($f['q'])) {
            $like = '%'.addcslashes($f['q'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('display_name', 'like', $like)->orWhere('summary', 'like', $like)->orWhere('city', 'like', $like)
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('marketplace_services')->whereColumn('marketplace_services.profile_id', 'marketplace_profiles.id')->where('marketplace_services.is_active', true)->where('marketplace_services.name', 'like', $like)));
        }
        $perPage = (int) ($f['per_page'] ?? 10);
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('verified')->orderBy('display_name')->orderBy('id')->forPage((int) ($f['page'] ?? 1), $perPage)->get();

        return response()->json(['data' => $rows->map(fn ($p) => $this->card($p)), 'meta' => ['total' => $total, 'page' => (int) ($f['page'] ?? 1), 'per_page' => $perPage]]);
    }

    public function show(string $slug): JsonResponse
    {
        $p = $this->listed($slug);
        $services = ServiceListing::withoutGlobalScopes()->where('profile_id', $p->id)->where('is_active', true)->orderBy('name')->get();
        $providers = MarketplaceProvider::withoutGlobalScopes()->where('profile_id', $p->id)->where('is_active', true)->where('consent_recorded', true)->orderBy('full_name')->get();

        return response()->json(['data' => $this->card($p) + [
            'description' => $p->description, 'address_line' => $p->address_line, 'email' => $p->email, 'website' => $p->website, 'opening_hours' => $p->opening_hours,
            'latitude' => $p->latitude, 'longitude' => $p->longitude,
            'services' => $services->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'category' => $s->category, 'description' => $s->description, 'price_from_minor' => $s->price_from_minor, 'currency' => 'NGN']),
            'providers' => $providers->map(fn ($d) => ['id' => $d->id, 'full_name' => $d->full_name, 'title' => $d->title, 'specialty' => $d->specialty, 'bio' => $d->bio, 'languages' => $d->languages, 'years_experience' => $d->years_experience, 'licence_body' => $d->licence_body]),
        ]]);
    }

    public function requestBooking(Request $request, string $slug): JsonResponse
    {
        $p = $this->listed($slug);
        if (! $p->accepts_booking_requests) {
            throw new MarketplaceException('not_accepting', 'This facility is not taking online requests. Please call them.', 422);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'], 'phone' => ['required', 'string', 'max:20'],
            'preferred_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.now()->addDays(60)->format('Y-m-d')],
            'preferred_window' => ['required', Rule::in(['morning', 'afternoon', 'evening', 'any'])],
            'provider_id' => ['nullable', 'string', 'size:26'], 'service_id' => ['nullable', 'string', 'size:26'],
            'note' => ['nullable', 'string', 'max:300'], 'consent' => ['required', 'accepted'], 'company' => ['nullable', 'string', 'max:200'],
        ]);
        // 'company' is a honeypot field humans never see. A bot that fills it gets a convincing success and nothing is stored.
        if (! empty($data['company'])) {
            return response()->json(['data' => ['reference' => 'BK-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(8)), 'status' => 'new', 'facility' => $p->display_name, 'message' => 'Your request was sent.']], 201);
        }
        $phone = BookingRequestService::normalizePhone($data['phone']);
        if ($phone === null) {
            throw new MarketplaceException('invalid_phone', 'Enter a Nigerian mobile number, for example 0803 123 4567.', 422);
        }
        $r = $this->bookings->create($p, ['phone' => $phone] + $data);

        return response()->json(['data' => ['reference' => $r->reference, 'status' => 'new', 'facility' => $p->display_name,
            'message' => 'Your request was sent. The facility will contact you on the number you gave. This is not a confirmed appointment. Do not use this form in an emergency.']], 201);
    }

    /** POST (not GET) so the phone number never appears in a URL or a server log. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:16'], 'phone' => ['required', 'string', 'max:20']]);
        $phone = BookingRequestService::normalizePhone($data['phone']);
        $found = $phone ? $this->bookings->lookup($data['reference'], $phone) : null;
        abort_if($found === null, 404, 'No request matches that reference and phone number.');

        return response()->json(['data' => $found]);
    }

    private function listed(string $slug): MarketplaceProfile
    {
        return MarketplaceProfile::withoutGlobalScopes()->listed()->where('slug', $slug)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function card(MarketplaceProfile $p): array
    {
        return ['slug' => $p->slug, 'display_name' => $p->display_name, 'facility_type' => $p->facility_type, 'summary' => $p->summary, 'state' => $p->state, 'lga' => $p->lga, 'city' => $p->city,
            'phone' => $p->phone, 'emergency_services' => $p->emergency_services, 'insurers_accepted' => $p->insurers_accepted ?? [], 'verified' => $p->verified, 'accepts_booking_requests' => $p->accepts_booking_requests];
    }
}
