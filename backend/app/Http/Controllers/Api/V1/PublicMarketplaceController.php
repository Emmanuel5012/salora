<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Integration\Services\PublicProviderDirectory;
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
    public function __construct(private readonly BookingRequestService $bookings, private readonly PublicProviderDirectory $external, private readonly \App\Modules\Integration\Services\ProviderBookingService $providerBookings) {}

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
            'bookable' => ['nullable', 'boolean'], 'emergency' => ['nullable', 'boolean'], 'verified' => ['nullable', 'boolean'], 'insurer' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\pN .&\-\']+$/u'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);
        $q = MarketplaceProfile::withoutGlobalScopes()->listed();
        foreach (['state', 'lga', 'city'] as $col) {
            isset($f[$col]) && $q->where($col, $f[$col]);
        }
        isset($f['type']) && $q->where('facility_type', $f['type']);
        isset($f['emergency']) && $q->where('emergency_services', (bool) $f['emergency']);
        ! empty($f['verified']) && $q->where('verified', true);
        ! empty($f['bookable']) && $q->where(fn ($w) => $w->where('accepts_booking_requests', true)->orWhere('online_booking', true));
        isset($f['insurer']) && $q->whereJsonContains('insurers_accepted', $f['insurer']);
        if (isset($f['service_category'])) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('marketplace_services')->whereColumn('marketplace_services.profile_id', 'marketplace_profiles.id')->where('marketplace_services.is_active', true)->where('marketplace_services.category', $f['service_category']));
        }
        if (! empty($f['q'])) {
            $like = '%'.addcslashes($f['q'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('display_name', 'like', $like)->orWhere('summary', 'like', $like)->orWhere('city', 'like', $like)->orWhere('lga', 'like', $like)->orWhere('state', 'like', $like)
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('marketplace_services')->whereColumn('marketplace_services.profile_id', 'marketplace_profiles.id')->where('marketplace_services.is_active', true)->where('marketplace_services.name', 'like', $like)));
        }
        $perPage = (int) ($f['per_page'] ?? 10);
        // Local listings and providers hosted elsewhere (published through the integration gateway) form one list, ordered and paged together.
        $union = (clone $q)->toBase()->select(['marketplace_profiles.id as id', 'marketplace_profiles.verified as verified', 'marketplace_profiles.display_name as display_name', \Illuminate\Support\Facades\DB::raw("'m' as src")])
            ->unionAll($this->external->query($f)->toBase()->select(['provider_public_profiles.id as id', 'provider_public_profiles.verified as verified', 'provider_public_profiles.display_name as display_name', \Illuminate\Support\Facades\DB::raw("'p' as src")]));
        $merged = \Illuminate\Support\Facades\DB::query()->fromSub($union, 'u');
        $total = (clone $merged)->count();
        $page = $merged->orderByDesc('verified')->orderBy('display_name')->orderBy('id')->forPage((int) ($f['page'] ?? 1), $perPage)->get();
        $local = MarketplaceProfile::withoutGlobalScopes()->whereIn('id', $page->where('src', 'm')->pluck('id'))->get()->keyBy('id');
        $remote = \App\Modules\Integration\Models\ProviderPublicProfile::query()->whereIn('id', $page->where('src', 'p')->pluck('id'))->get()->keyBy('id');
        $offers = $this->offers($local->keys()->all()) + $this->external->offers($remote->keys()->all());
        $cards = $page->map(fn ($r) => ($r->src === 'm' ? $this->card($local[$r->id]) + ['opening_hours' => $local[$r->id]->opening_hours] : $this->external->card($remote[$r->id]) + ['opening_hours' => $remote[$r->id]->opening_hours])
            + ($offers[$r->id] ?? PublicProviderDirectory::summarise([])))->values();

        return response()->json(['data' => $cards, 'meta' => ['total' => $total, 'page' => (int) ($f['page'] ?? 1), 'per_page' => $perPage]]);
    }

    /** What each listing on a page of results offers, in one query. @param list<string> $ids @return array<string, array<string, mixed>> */
    private function offers(array $ids): array
    {
        return ServiceListing::withoutGlobalScopes()->whereIn('profile_id', $ids)->where('is_active', true)->orderBy('name')->get(['profile_id', 'name', 'category', 'price_from_minor'])
            ->groupBy('profile_id')->map(fn ($rows) => PublicProviderDirectory::summarise($rows))->all();
    }

    /** Which listed pharmacies advertise a medicine, and the coarse status they last reported. Never quantities or prices. */
    public function medicines(Request $request): JsonResponse
    {
        $c = config('salora.marketplace');
        $f = $request->validate(['q' => ['required', 'string', 'min:2', 'max:80'], 'state' => ['nullable', Rule::in($c['states'])], 'city' => ['nullable', 'string', 'max:80'],
            'in_stock' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:20']]);
        $q = \App\Modules\Marketplace\Models\MarketplaceMedicine::withoutGlobalScopes()->join('marketplace_profiles', 'marketplace_profiles.id', '=', 'marketplace_medicines.profile_id')
            ->whereIn('marketplace_profiles.id', MarketplaceProfile::withoutGlobalScopes()->listed()->select('marketplace_profiles.id'))
            ->where('marketplace_medicines.public_name', 'like', '%'.addcslashes($f['q'], '%_\\').'%')
            ->where('marketplace_medicines.status', '<>', 'unknown');
        isset($f['state']) && $q->where('marketplace_profiles.state', $f['state']);
        isset($f['city']) && $q->where('marketplace_profiles.city', $f['city']);
        ! empty($f['in_stock']) && $q->whereIn('marketplace_medicines.status', ['in_stock', 'low']);
        $perPage = (int) ($f['per_page'] ?? 10);
        $total = (clone $q)->count();
        $rows = $q->orderByRaw("case marketplace_medicines.status when 'in_stock' then 0 when 'low' then 1 else 2 end")->orderBy('marketplace_profiles.display_name')->orderBy('marketplace_medicines.id')
            ->forPage((int) ($f['page'] ?? 1), $perPage)
            ->get(['marketplace_medicines.public_name', 'marketplace_medicines.requires_prescription', 'marketplace_medicines.status', 'marketplace_medicines.checked_at', 'marketplace_profiles.slug', 'marketplace_profiles.display_name',
                'marketplace_profiles.city', 'marketplace_profiles.state', 'marketplace_profiles.phone', 'marketplace_profiles.verified']);

        return response()->json(['data' => $rows->map(fn ($r) => ['medicine' => $r->public_name, 'requires_prescription' => (bool) $r->requires_prescription, 'availability' => $r->status,
            'as_of' => \Carbon\Carbon::parse($r->checked_at)->toIso8601String(), 'facility' => ['slug' => $r->slug, 'display_name' => $r->display_name, 'city' => $r->city, 'state' => $r->state, 'phone' => $r->phone, 'verified' => (bool) $r->verified]]),
            'meta' => ['total' => $total, 'page' => (int) ($f['page'] ?? 1), 'per_page' => $perPage, 'notice' => 'Availability is a guide that may be out of date. Please call the pharmacy to confirm before travelling. Prescription medicines need a valid prescription.']]);
    }

    /** Find a test, scan or other service across listed facilities (this is also how people find a lab to request a booking from). */
    public function services(Request $request): JsonResponse
    {
        $c = config('salora.marketplace');
        $f = $request->validate(['q' => ['nullable', 'string', 'min:2', 'max:80'], 'category' => ['nullable', Rule::in($c['service_categories'])], 'state' => ['nullable', Rule::in($c['states'])], 'city' => ['nullable', 'string', 'max:80'],
            'max_price_minor' => ['nullable', 'integer', 'min:1', 'max:100000000000'], 'sort' => ['nullable', Rule::in(['name', 'price'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:20']]);
        abort_if(empty($f['q']) && empty($f['category']), 422, 'Give a search term or a category.');
        $q = ServiceListing::withoutGlobalScopes()->join('marketplace_profiles', 'marketplace_profiles.id', '=', 'marketplace_services.profile_id')->where('marketplace_services.is_active', true)
            ->whereIn('marketplace_profiles.id', MarketplaceProfile::withoutGlobalScopes()->listed()->select('marketplace_profiles.id'));
        isset($f['category']) && $q->where('marketplace_services.category', $f['category']);
        isset($f['state']) && $q->where('marketplace_profiles.state', $f['state']);
        isset($f['city']) && $q->where('marketplace_profiles.city', $f['city']);
        ! empty($f['q']) && $q->where('marketplace_services.name', 'like', '%'.addcslashes($f['q'], '%_\\').'%');
        isset($f['max_price_minor']) && $q->where('marketplace_services.price_from_minor', '<=', (int) $f['max_price_minor']);        // one without a listed price cannot be promised to be under it
        $perPage = (int) ($f['per_page'] ?? 10);
        $DB = \Illuminate\Support\Facades\DB::class;
        $union = (clone $q)->toBase()->select(['marketplace_services.id as id', 'marketplace_services.name as name', 'marketplace_services.price_from_minor as price', 'marketplace_profiles.display_name as display_name', $DB::raw("'m' as src")])
            ->unionAll($this->external->servicesQuery($f)->select(['provider_service_publications.id as id', 'provider_service_publications.name as name', 'provider_service_publications.price_from_minor as price', 'provider_public_profiles.display_name as display_name', $DB::raw("'p' as src")]));
        $merged = $DB::query()->fromSub($union, 'u');
        $total = (clone $merged)->count();
        if (($f['sort'] ?? 'name') === 'price') {
            $merged->orderByRaw('case when price is null then 1 else 0 end')->orderBy('price');                                      // unpriced ones last
        }
        $page = $merged->orderBy('name')->orderBy('display_name')->orderBy('id')->forPage((int) ($f['page'] ?? 1), $perPage)->get();
        $local = ServiceListing::withoutGlobalScopes()->join('marketplace_profiles', 'marketplace_profiles.id', '=', 'marketplace_services.profile_id')->whereIn('marketplace_services.id', $page->where('src', 'm')->pluck('id'))
            ->get(['marketplace_services.id', 'marketplace_services.name', 'marketplace_services.category', 'marketplace_services.description', 'marketplace_services.price_from_minor',
                'marketplace_services.prep_instructions', 'marketplace_services.turnaround_hours', 'marketplace_profiles.slug', 'marketplace_profiles.display_name', 'marketplace_profiles.city', 'marketplace_profiles.state',
                'marketplace_profiles.accepts_booking_requests', 'marketplace_profiles.online_booking', 'marketplace_profiles.verified'])->keyBy('id');
        $remote = \App\Modules\Integration\Models\ProviderServicePublication::query()->whereIn('id', $page->where('src', 'p')->pluck('id'))->get()->keyBy('id');
        $profiles = \App\Modules\Integration\Models\ProviderPublicProfile::query()->whereIn('id', $remote->pluck('profile_id'))->get()->keyBy('id');

        $data = $page->map(function ($row) use ($local, $remote, $profiles) {
            if ($row->src === 'm') {
                $r = $local[$row->id];

                return ['service' => ['id' => $r->id, 'name' => $r->name, 'category' => $r->category, 'description' => $r->description, 'price_from_minor' => $r->price_from_minor, 'currency' => 'NGN',
                    'prep_instructions' => $r->prep_instructions, 'turnaround_hours' => $r->turnaround_hours],
                    'facility' => ['slug' => $r->slug, 'display_name' => $r->display_name, 'city' => $r->city, 'state' => $r->state, 'accepts_booking_requests' => (bool) $r->accepts_booking_requests, 'online_booking' => (bool) $r->online_booking, 'verified' => (bool) $r->verified]];
            }
            $s = $remote[$row->id];
            $p = $profiles[$s->profile_id];

            return ['service' => ['id' => $s->id, 'name' => $s->name, 'category' => $s->category, 'description' => $s->description, 'price_from_minor' => $s->price_from_minor, 'currency' => 'NGN',
                'prep_instructions' => $s->details['prep_instructions'] ?? null, 'turnaround_hours' => $s->details['turnaround_hours'] ?? null],
                'facility' => ['slug' => $p->public_slug, 'display_name' => $p->display_name, 'city' => $p->city, 'state' => $p->state, 'accepts_booking_requests' => $this->external->acceptsRequests($p), 'online_booking' => false, 'verified' => (bool) $p->verified]];
        })->values();

        return response()->json(['data' => $data, 'meta' => ['total' => $total, 'page' => (int) ($f['page'] ?? 1), 'per_page' => $perPage]]);
    }

    public function show(string $slug): JsonResponse
    {
        if ($remote = $this->external->find($slug)) {
            if (! MarketplaceProfile::withoutGlobalScopes()->listed()->where('slug', $slug)->exists()) {
                return response()->json(['data' => $this->external->detail($remote)]);
            }
        }
        $p = $this->listed($slug);
        $services = ServiceListing::withoutGlobalScopes()->where('profile_id', $p->id)->where('is_active', true)->orderBy('name')->get();
        $providers = MarketplaceProvider::withoutGlobalScopes()->where('profile_id', $p->id)->where('is_active', true)->where('consent_recorded', true)->orderBy('full_name')->get();

        $payable = $p->online_booking && app(\App\Modules\PatientPortal\Services\BookingPaymentService::class)->available($p);

        return response()->json(['data' => $this->card($p) + [
            'description' => $p->description, 'address_line' => $p->address_line, 'email' => $p->email, 'website' => $p->website, 'opening_hours' => $p->opening_hours,
            'latitude' => $p->latitude, 'longitude' => $p->longitude,
            'services' => $services->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'category' => $s->category, 'description' => $s->description, 'price_from_minor' => $s->price_from_minor, 'online_price_minor' => $payable ? $s->online_price_minor : null, 'currency' => 'NGN', 'prep_instructions' => $s->prep_instructions, 'turnaround_hours' => $s->turnaround_hours]),
            'providers' => $providers->map(fn ($d) => ['id' => $d->id, 'full_name' => $d->full_name, 'title' => $d->title, 'specialty' => $d->specialty, 'bio' => $d->bio, 'languages' => $d->languages, 'years_experience' => $d->years_experience, 'licence_body' => $d->licence_body]),
        ]]);
    }

    public function requestBooking(Request $request, string $slug): JsonResponse
    {
        $remote = MarketplaceProfile::withoutGlobalScopes()->listed()->where('slug', $slug)->exists() ? null : $this->external->find($slug);
        $p = $remote ? null : $this->listed($slug);
        if ($remote ? ! $this->external->acceptsRequests($remote) : ! $p->accepts_booking_requests) {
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
            return response()->json(['data' => ['reference' => 'BK-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(8)), 'status' => 'new', 'facility' => $remote?->display_name ?? $p->display_name, 'message' => 'Your request was sent.']], 201);
        }
        $phone = BookingRequestService::normalizePhone($data['phone']);
        if ($phone === null) {
            throw new MarketplaceException('invalid_phone', 'Enter a Nigerian mobile number, for example 0803 123 4567.', 422);
        }
        $r = $remote ? $this->providerBookings->create($remote, ['phone' => $phone] + $data) : $this->bookings->create($p, ['phone' => $phone] + $data);

        return response()->json(['data' => ['reference' => $r->reference, 'status' => 'new', 'facility' => $remote?->display_name ?? $p->display_name,
            'message' => 'Your request was sent. The facility will contact you on the number you gave. This is not a confirmed appointment. Do not use this form in an emergency.']], 201);
    }

    /** POST (not GET) so the phone number never appears in a URL or a server log. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:16'], 'phone' => ['required', 'string', 'max:20']]);
        $phone = BookingRequestService::normalizePhone($data['phone']);
        $found = $phone ? ($this->bookings->lookup($data['reference'], $phone) ?? $this->providerBookings->lookup($data['reference'], $phone)) : null;
        abort_if($found === null, 404, 'No request matches that reference and phone number.');

        return response()->json(['data' => $found]);
    }

    /** The requester withdraws a request, proving it with the reference and phone number. POST so the number is never in a URL. */
    public function cancel(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:16'], 'phone' => ['required', 'string', 'max:20']]);
        $phone = BookingRequestService::normalizePhone($data['phone']);
        $found = $phone ? $this->providerBookings->cancelByVisitor($data['reference'], $phone) : null;
        abort_if($found === null, 404, 'No request matches that reference and phone number.');

        return response()->json(['data' => $found]);
    }

    /** The requester asks for another day or time. POST so the number is never in a URL. */
    public function reschedule(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:16'], 'phone' => ['required', 'string', 'max:20'],
            'preferred_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before:'.now()->addDays(90)->format('Y-m-d')], 'preferred_window' => ['required', Rule::in(['morning', 'afternoon', 'evening', 'any'])]]);
        $phone = BookingRequestService::normalizePhone($data['phone']);
        $found = $phone ? $this->bookings->visitorReschedule($data['reference'], $phone, $data['preferred_date'], $data['preferred_window']) : null;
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
            'phone' => $p->phone, 'emergency_services' => $p->emergency_services, 'insurers_accepted' => $p->insurers_accepted ?? [], 'verified' => $p->verified, 'accepts_booking_requests' => $p->accepts_booking_requests, 'online_booking' => $p->online_booking];
    }
}
