<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\Models\ProviderPublicProfile;
use App\Modules\Integration\Models\ProviderServicePublication;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read side of the publication tables for the PUBLIC API: filters that mirror the marketplace_* queries, and the allow-listed shapes the public
 * gets. Internal ids (connection, organization) never leave here. A hospital that has gone silent (offline) stays listed but stops advertising
 * online requests; one that is suspended or revoked disappears.
 */
class PublicProviderDirectory
{
    public const CATALOGUE_KINDS = ['service', 'lab_test', 'diagnostic', 'pharmacy'];

    /** Connections that can receive an online request now. */
    public const REACHABLE = ['active', 'degraded'];

    /** @param array<string, mixed> $f the same validated filters the marketplace index uses */
    public function query(array $f): Builder
    {
        $q = ProviderPublicProfile::query()->listed();
        foreach (['state', 'lga', 'city'] as $col) {
            isset($f[$col]) && $q->where("provider_public_profiles.$col", $f[$col]);
        }
        isset($f['type']) && $q->where('provider_public_profiles.facility_type', $f['type']);
        isset($f['emergency']) && $q->where('provider_public_profiles.emergency_services', (bool) $f['emergency']);
        ! empty($f['verified']) && $q->where('provider_public_profiles.verified', true);
        ! empty($f['bookable']) && $q->where('provider_public_profiles.accepts_booking_requests', true)
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('integration_connections')->whereColumn('integration_connections.id', 'provider_public_profiles.connection_id')->whereIn('integration_connections.status', self::REACHABLE));
        isset($f['insurer']) && $q->whereJsonContains('provider_public_profiles.insurers_accepted', $f['insurer']);
        if (isset($f['service_category'])) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('provider_service_publications')->whereColumn('provider_service_publications.profile_id', 'provider_public_profiles.id')
                ->where('provider_service_publications.is_active', true)->whereIn('provider_service_publications.kind', self::CATALOGUE_KINDS)->where('provider_service_publications.category', $f['service_category']));
        }
        if (! empty($f['q'])) {
            $like = '%'.addcslashes($f['q'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('provider_public_profiles.display_name', 'like', $like)->orWhere('provider_public_profiles.summary', 'like', $like)->orWhere('provider_public_profiles.city', 'like', $like)
                ->orWhere('provider_public_profiles.lga', 'like', $like)->orWhere('provider_public_profiles.state', 'like', $like)
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('provider_service_publications')->whereColumn('provider_service_publications.profile_id', 'provider_public_profiles.id')
                    ->where('provider_service_publications.is_active', true)->whereIn('provider_service_publications.kind', self::CATALOGUE_KINDS)->where('provider_service_publications.name', 'like', $like)));
        }

        return $q;
    }

    /** Published catalogue items matching a services search, joined to their listed profile (same filters as the marketplace search). */
    public function servicesQuery(array $f): \Illuminate\Database\Query\Builder
    {
        $q = \Illuminate\Support\Facades\DB::table('provider_service_publications')->join('provider_public_profiles', 'provider_public_profiles.id', '=', 'provider_service_publications.profile_id')
            ->where('provider_service_publications.is_active', true)->whereIn('provider_service_publications.kind', self::CATALOGUE_KINDS)
            ->whereIn('provider_public_profiles.id', ProviderPublicProfile::query()->listed()->select('provider_public_profiles.id'));
        isset($f['category']) && $q->where('provider_service_publications.category', $f['category']);
        isset($f['state']) && $q->where('provider_public_profiles.state', $f['state']);
        isset($f['city']) && $q->where('provider_public_profiles.city', $f['city']);
        ! empty($f['q']) && $q->where('provider_service_publications.name', 'like', '%'.addcslashes($f['q'], '%_\\').'%');
        isset($f['max_price_minor']) && $q->where('provider_service_publications.price_from_minor', '<=', (int) $f['max_price_minor']);

        return $q;
    }

    /** Doctors published with consent by a hospital people can see. The specialty lives in a JSON field, compared in lower case because MySQL compares JSON text exactly. */
    public function doctorsQuery(array $f): \Illuminate\Database\Query\Builder
    {
        $q = \Illuminate\Support\Facades\DB::table('provider_service_publications')->join('provider_public_profiles', 'provider_public_profiles.id', '=', 'provider_service_publications.profile_id')
            ->where('provider_service_publications.is_active', true)->where('provider_service_publications.kind', 'doctor')->where('provider_service_publications.details->consent_recorded', true)
            ->whereIn('provider_public_profiles.id', ProviderPublicProfile::query()->listed()->select('provider_public_profiles.id'));
        isset($f['state']) && $q->where('provider_public_profiles.state', $f['state']);
        isset($f['city']) && $q->where('provider_public_profiles.city', $f['city']);
        ! empty($f['verified']) && $q->where('provider_public_profiles.verified', true);
        $specialty = 'lower('.$q->getGrammar()->wrap('provider_service_publications.details->specialty').')';
        isset($f['specialty']) && $q->whereRaw("$specialty = ?", [mb_strtolower($f['specialty'])]);
        if (! empty($f['q'])) {
            $like = self::like(self::withoutTitle($f['q']));
            $q->where(fn ($w) => $w->where('provider_service_publications.name', 'like', $like)->orWhereRaw("$specialty like ?", [mb_strtolower($like)]));
        }

        return $q;
    }

    /** @return list<string> */
    public function specialties(): array
    {
        $q = $this->doctorsQuery([]);

        return $q->selectRaw($q->getGrammar()->wrap('provider_service_publications.details->specialty').' as specialty_name')->distinct()->limit(200)->pluck('specialty_name')->filter()->values()->all();
    }

    /** @return array<string, mixed> */
    public function doctor(ProviderServicePublication $d): array
    {
        return ['id' => $d->id, 'full_name' => $d->name, 'title' => $d->details['title'] ?? null, 'specialty' => $d->details['specialty'] ?? null, 'bio' => $d->details['bio'] ?? null,
            'languages' => $d->details['languages'] ?? null, 'years_experience' => $d->details['years_experience'] ?? null, 'licence_body' => $d->details['licence_body'] ?? null];
    }

    /** What each listing on a page of results offers, in one query. @param list<string> $ids @return array<string, array<string, mixed>> */
    public function offers(array $ids): array
    {
        return ProviderServicePublication::query()->whereIn('profile_id', $ids)->where('is_active', true)->whereIn('kind', self::CATALOGUE_KINDS)->orderBy('name')->get(['profile_id', 'name', 'category', 'price_from_minor'])
            ->groupBy('profile_id')->map(fn ($rows) => self::summarise($rows))->all();
    }

    /** The few words about services a result card shows: some names, how many there are, and the lowest price given for a consultation. @param iterable<object> $services @return array<string, mixed> */
    public static function summarise(iterable $services): array
    {
        $services = collect($services);
        $price = $services->where('category', 'consultation')->whereNotNull('price_from_minor')->min('price_from_minor');

        return ['service_names' => $services->take(4)->pluck('name')->values()->all(), 'service_count' => $services->count(), 'consultation_from_minor' => $price === null ? null : (int) $price];
    }

    public static function like(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }

    /** People type "Dr Obi", but the title is not part of the stored name. */
    public static function withoutTitle(string $term): string
    {
        $bare = trim((string) preg_replace('/^(dr|doctor|prof|professor)\b\.?\s*/iu', '', trim($term)));

        return $bare === '' ? trim($term) : $bare;
    }

    public function find(string $slug): ?ProviderPublicProfile
    {
        return ProviderPublicProfile::query()->listed()->where('public_slug', $slug)->first();
    }

    public function acceptsRequests(ProviderPublicProfile $p): bool
    {
        if (! $p->accepts_booking_requests) {
            return false;
        }
        $status = \Illuminate\Support\Facades\DB::table('integration_connections')->where('id', $p->connection_id)->value('status');

        return in_array($status, self::REACHABLE, true);          // an offline hospital is shown as not taking online requests
    }

    /** @return array<string, mixed> */
    public function card(ProviderPublicProfile $p): array
    {
        return ['slug' => $p->public_slug, 'display_name' => $p->display_name, 'facility_type' => $p->facility_type, 'summary' => $p->summary, 'state' => $p->state, 'lga' => $p->lga, 'city' => $p->city,
            'phone' => $p->phone, 'emergency_services' => $p->emergency_services, 'insurers_accepted' => $p->insurers_accepted ?? [], 'verified' => $p->verified, 'accepts_booking_requests' => $this->acceptsRequests($p),
            'online_booking' => false];   // set-time booking needs the hospital's own schedule, which an externally hosted hospital keeps to itself
    }

    /** @return array<string, mixed> */
    public function detail(ProviderPublicProfile $p): array
    {
        $items = ProviderServicePublication::query()->where('profile_id', $p->id)->where('is_active', true)->orderBy('name')->get();
        $services = $items->whereIn('kind', self::CATALOGUE_KINDS)->values();
        $doctors = $items->where('kind', 'doctor')->filter(fn ($d) => ($d->details['consent_recorded'] ?? false) === true)->values();

        return $this->card($p) + [
            'description' => $p->description, 'address_line' => $p->address_line, 'email' => $p->email, 'website' => $p->website, 'opening_hours' => $p->opening_hours,
            'latitude' => $p->latitude, 'longitude' => $p->longitude,
            'services' => $services->map(fn ($s) => $this->service($s))->all(),
            'providers' => $doctors->map(fn ($d) => $this->doctor($d))->all(),
            'departments' => $items->where('kind', 'department')->map(fn ($d) => ['name' => $d->name, 'phone' => $d->details['phone'] ?? null, 'hours' => $d->details['hours'] ?? null])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function service(ProviderServicePublication $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'category' => $s->category, 'description' => $s->description, 'price_from_minor' => $s->price_from_minor, 'currency' => 'NGN',
            'prep_instructions' => $s->details['prep_instructions'] ?? null, 'turnaround_hours' => $s->details['turnaround_hours'] ?? null, 'availability' => $this->availability($s)];
    }

    /** A hint is shown only while fresh, always with its timestamp and a reminder that it is not a confirmation; otherwise the public is told to ask. */
    public function availability(ProviderServicePublication $s): ?array
    {
        $h = $s->availability_hint;
        if (! $h) {
            return null;
        }
        $fresh = \Carbon\Carbon::parse($h['as_of'])->gt(now()->subHours((int) config('salora.integration.availability_freshness_hours', 6)));
        if (! $fresh) {
            return ['status' => 'ask_the_hospital', 'as_of' => $h['as_of']];
        }

        return ['status' => 'hint', 'as_of' => $h['as_of'], 'granularity' => $h['granularity'], 'days' => $h['days'], 'notice' => 'A guide only. The hospital confirms every request.'];
    }
}
