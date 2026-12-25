<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Integration\Models\ProviderPublicProfile;
use App\Modules\Integration\Models\ProviderServicePublication;
use App\Modules\Integration\Services\PublicProviderDirectory;
use App\Modules\Marketplace\Models\MarketplaceMedicine;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Finding doctors, and suggestions while a visitor types. PUBLIC, with the same safety rules as PublicMarketplaceController: only the published
 * marketplace and publication tables are read, only listings that are visible count, a doctor appears only with recorded consent, and every
 * answer is built from the allow-lists here.
 */
class PublicDiscoveryController extends Controller
{
    public function __construct(private readonly PublicProviderDirectory $external) {}

    /** Doctors whose hospital lists them, with their consent. Without a search term this is simply the whole list. */
    public function doctors(Request $request): JsonResponse
    {
        $c = config('salora.marketplace');
        $f = $request->validate(['q' => ['nullable', 'string', 'min:2', 'max:80'], 'specialty' => ['nullable', 'string', 'max:100'], 'state' => ['nullable', Rule::in($c['states'])], 'city' => ['nullable', 'string', 'max:80'],
            'verified' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:20']]);
        $perPage = (int) ($f['per_page'] ?? 10);
        $number = (int) ($f['page'] ?? 1);

        $union = $this->localDoctors($f)->select(['marketplace_providers.id as id', 'marketplace_providers.full_name as name', DB::raw("'m' as src")])
            ->unionAll($this->external->doctorsQuery($f)->select(['provider_service_publications.id as id', 'provider_service_publications.name as name', DB::raw("'p' as src")]));
        $merged = DB::query()->fromSub($union, 'u');
        $total = (clone $merged)->count();
        $page = $merged->orderBy('name')->orderBy('id')->forPage($number, $perPage)->get();

        $local = MarketplaceProvider::withoutGlobalScopes()->whereIn('id', $page->where('src', 'm')->pluck('id'))->get()->keyBy('id');
        $localAt = MarketplaceProfile::withoutGlobalScopes()->whereIn('id', $local->pluck('profile_id'))->get()->keyBy('id');
        $remote = ProviderServicePublication::query()->whereIn('id', $page->where('src', 'p')->pluck('id'))->get()->keyBy('id');
        $remoteAt = ProviderPublicProfile::query()->whereIn('id', $remote->pluck('profile_id'))->get()->keyBy('id');

        $data = $page->map(function ($row) use ($local, $localAt, $remote, $remoteAt) {
            if ($row->src === 'm') {
                $d = $local[$row->id];
                $p = $localAt[$d->profile_id];

                return ['doctor' => ['id' => $d->id, 'full_name' => $d->full_name, 'title' => $d->title, 'specialty' => $d->specialty, 'bio' => $d->bio, 'languages' => $d->languages, 'years_experience' => $d->years_experience, 'licence_body' => $d->licence_body],
                    'facility' => $this->facility($p->slug, $p, (bool) $p->accepts_booking_requests, (bool) $p->online_booking)];
            }
            $d = $remote[$row->id];
            $p = $remoteAt[$d->profile_id];

            return ['doctor' => $this->external->doctor($d), 'facility' => $this->facility($p->public_slug, $p, $this->external->acceptsRequests($p), false)];
        })->values();

        return response()->json(['data' => $data, 'meta' => ['total' => $total, 'page' => $number, 'per_page' => $perPage, 'specialties' => $this->specialties()]]);
    }

    /** The insurers that visible listings say they accept, so people choose from a list instead of guessing the exact spelling the filter needs. */
    public function insurers(): JsonResponse
    {
        $names = MarketplaceProfile::withoutGlobalScopes()->listed()->whereNotNull('insurers_accepted')->pluck('insurers_accepted')
            ->concat(ProviderPublicProfile::query()->listed()->whereNotNull('insurers_accepted')->pluck('insurers_accepted'))
            ->flatten()->filter(fn ($n) => is_string($n) && trim($n) !== '')->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->take(300)->values();

        return response()->json(['data' => $names]);
    }

    /** Up to a few matches of each kind for a search box. Names only: the page the visitor then opens does the real search. */
    public function suggest(Request $request): JsonResponse
    {
        $c = config('salora.marketplace');
        $f = $request->validate(['q' => ['required', 'string', 'min:2', 'max:80'], 'state' => ['nullable', Rule::in($c['states'])]]);
        $like = PublicProviderDirectory::like($f['q']);
        $state = $f['state'] ?? null;
        $each = 4;

        $listed = fn () => MarketplaceProfile::withoutGlobalScopes()->listed()->when($state, fn ($q) => $q->where('marketplace_profiles.state', $state));
        $published = fn () => ProviderPublicProfile::query()->listed()->when($state, fn ($q) => $q->where('provider_public_profiles.state', $state));

        $facilities = $listed()->where('display_name', 'like', $like)->orderByDesc('verified')->orderBy('display_name')->limit($each)->get(['slug', 'display_name', 'facility_type', 'city', 'state', 'verified'])->toBase()
            ->concat($published()->where('display_name', 'like', $like)->orderByDesc('verified')->orderBy('display_name')->limit($each)->get(['public_slug as slug', 'display_name', 'facility_type', 'city', 'state', 'verified'])->toBase())
            ->sortBy([['verified', 'desc'], ['display_name', 'asc']])->take($each)
            ->map(fn ($p) => ['slug' => $p->slug, 'name' => $p->display_name, 'facility_type' => $p->facility_type, 'city' => $p->city, 'state' => $p->state, 'verified' => (bool) $p->verified])->values();

        $doctors = $this->localDoctors($f)->select(['marketplace_providers.full_name as name', 'marketplace_providers.title as title', 'marketplace_providers.specialty as specialty', 'marketplace_profiles.slug as slug', 'marketplace_profiles.display_name as facility'])->orderBy('full_name')->limit($each)->get()
            ->concat($this->external->doctorsQuery($f)->orderBy('provider_service_publications.name')->limit($each)->get(['provider_service_publications.name as name', 'provider_service_publications.details as details', 'provider_public_profiles.public_slug as slug', 'provider_public_profiles.display_name as facility']))
            ->sortBy('name')->take($each)->map(function ($d) {
                $details = isset($d->details) ? (json_decode($d->details, true) ?: []) : ['title' => $d->title, 'specialty' => $d->specialty];

                return ['name' => $d->name, 'title' => $details['title'] ?? null, 'specialty' => $details['specialty'] ?? null, 'facility' => $d->facility, 'slug' => $d->slug];
            })->values();

        $services = ServiceListing::withoutGlobalScopes()->whereIn('profile_id', $listed()->select('marketplace_profiles.id'))->where('is_active', true)->where('name', 'like', $like)->distinct()->orderBy('name')->limit($each)->get(['name', 'category'])->toBase()
            ->concat($this->external->servicesQuery($f)->distinct()->orderBy('provider_service_publications.name')->limit($each)->get(['provider_service_publications.name', 'provider_service_publications.category']))
            ->unique(fn ($s) => mb_strtolower($s->name))->sortBy('name')->take($each)->map(fn ($s) => ['name' => $s->name, 'category' => $s->category])->values();

        $medicines = MarketplaceMedicine::withoutGlobalScopes()->whereIn('profile_id', $listed()->select('marketplace_profiles.id'))->where('status', '<>', 'unknown')->where('public_name', 'like', $like)
            ->distinct()->orderBy('public_name')->limit($each)->pluck('public_name');

        $needle = mb_strtolower($f['q']);
        $specialties = collect($this->specialties())->filter(fn ($s) => str_contains(mb_strtolower($s), $needle))->take($each)->values();
        $states = collect($c['states'])->filter(fn ($s) => str_starts_with(mb_strtolower($s), $needle))->take($each)->map(fn ($s) => ['city' => null, 'state' => $s]);
        $cities = $listed()->where('city', 'like', $like)->distinct()->orderBy('city')->limit($each)->get(['city', 'state'])->toBase()
            ->concat($published()->where('city', 'like', $like)->distinct()->orderBy('city')->limit($each)->get(['city', 'state'])->toBase())
            ->unique(fn ($p) => mb_strtolower($p->city.'|'.$p->state))->map(fn ($p) => ['city' => $p->city, 'state' => $p->state]);

        return response()->json(['data' => ['facilities' => $facilities, 'doctors' => $doctors, 'specialties' => $specialties, 'services' => $services, 'medicines' => $medicines, 'locations' => $states->concat($cities)->take($each)->values()]]);
    }

    /** @param array<string, mixed> $f */
    private function localDoctors(array $f): \Illuminate\Database\Query\Builder
    {
        $q = DB::table('marketplace_providers')->join('marketplace_profiles', 'marketplace_profiles.id', '=', 'marketplace_providers.profile_id')
            ->where('marketplace_providers.is_active', true)->where('marketplace_providers.consent_recorded', true)
            ->whereIn('marketplace_profiles.id', MarketplaceProfile::withoutGlobalScopes()->listed()->select('marketplace_profiles.id'));
        isset($f['state']) && $q->where('marketplace_profiles.state', $f['state']);
        isset($f['city']) && $q->where('marketplace_profiles.city', $f['city']);
        ! empty($f['verified']) && $q->where('marketplace_profiles.verified', true);
        isset($f['specialty']) && $q->where('marketplace_providers.specialty', $f['specialty']);
        if (! empty($f['q'])) {
            $like = PublicProviderDirectory::like(PublicProviderDirectory::withoutTitle($f['q']));
            $q->where(fn ($w) => $w->where('marketplace_providers.full_name', 'like', $like)->orWhere('marketplace_providers.specialty', 'like', $like));
        }

        return $q;
    }

    /** The specialties of the doctors people can see now, for the filter. @return list<string> */
    private function specialties(): array
    {
        return $this->localDoctors([])->whereNotNull('marketplace_providers.specialty')->distinct()->limit(200)->pluck('marketplace_providers.specialty')
            ->concat($this->external->specialties())->map(fn ($s) => trim((string) $s))->filter()->unique(fn ($s) => mb_strtolower($s))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** @return array<string, mixed> */
    private function facility(string $slug, MarketplaceProfile|ProviderPublicProfile $p, bool $requests, bool $online): array
    {
        return ['slug' => $slug, 'display_name' => $p->display_name, 'city' => $p->city, 'state' => $p->state, 'verified' => (bool) $p->verified, 'accepts_booking_requests' => $requests, 'online_booking' => $online];
    }
}
