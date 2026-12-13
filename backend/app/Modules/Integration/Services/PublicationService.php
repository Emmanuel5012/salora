<?php

namespace App\Modules\Integration\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\ProviderPublicProfile;
use App\Modules\Integration\Models\ProviderServicePublication;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * What a hospital deployment publishes about itself (INTEGRATION_API.md section 4). The hub stores ONLY allow-listed public fields: anything else
 * is refused, never silently kept. Versions make replays and reordering safe: a lower version is "stale", the same version "unchanged".
 * A new or materially changed profile waits for platform review before the public can see it.
 */
class PublicationService
{
    /** Fields that name or locate the provider: changing one on an approved profile sends it back to review and drops the verified mark. */
    public const IDENTITY_FIELDS = ['display_name', 'facility_type', 'state', 'lga', 'city', 'address_line', 'phone', 'email', 'website'];

    private const PROFILE_FIELDS = ['version', 'parent_external_id', 'display_name', 'facility_type', 'summary', 'description', 'state', 'lga', 'city', 'address_line', 'latitude', 'longitude',
        'phone', 'email', 'website', 'opening_hours', 'emergency_services', 'accepts_booking_requests', 'booking_response_window_hours', 'insurers_accepted', 'source_updated_at'];

    /** Names that are never accepted anywhere in a publication, whatever the kind. */
    private const FORBIDDEN = ['licence_number', 'license_number', 'licence_no', 'bank_account', 'account_number', 'bank_details', 'patient', 'patient_id', 'patients', 'patient_name', 'mrn', 'staff_id', 'national_id', 'nin', 'bvn', 'password', 'organization_id', 'facility_id', 'internal_id'];

    private const ITEM_COMMON = ['kind', 'external_id', 'profile_external_id', 'version', 'name', 'category', 'description', 'is_active'];

    private const KIND_FIELDS = [
        'service' => ['price_from_minor', 'prep_instructions', 'turnaround_hours'],
        'lab_test' => ['price_from_minor', 'specimen', 'prep_instructions', 'turnaround_hours'],
        'diagnostic' => ['modality', 'price_from_minor', 'prep_instructions', 'turnaround_hours'],
        'pharmacy' => [],
        'department' => ['phone', 'hours'],
        'doctor' => ['full_name', 'title', 'specialty', 'bio', 'languages', 'years_experience', 'licence_body', 'consent_recorded'],
        'insurer' => [],
    ];

    public function __construct(private readonly AuditLogger $audit, private readonly EventOutbox $outbox) {}

    // ---------------------------------------------------------------- profiles

    /** @return array{external_id: string, public_slug: string, status: string, version: int, outcome: string} */
    public function upsertProfile(IntegrationConnection $c, string $externalId, array $input): array
    {
        $this->assertExternalId($externalId);
        $data = $this->validateProfile($input);
        $existing = ProviderPublicProfile::query()->where('connection_id', $c->id)->where('external_id', $externalId)->first();

        if ($existing && (int) $data['version'] <= (int) $existing->version && $existing->status !== 'withdrawn') {
            return $this->profileResult($existing, (int) $data['version'] === (int) $existing->version ? 'unchanged' : 'stale');
        }
        if (! empty($data['parent_external_id']) && ! ProviderPublicProfile::query()->where('connection_id', $c->id)->where('external_id', $data['parent_external_id'])->exists()) {
            throw new IntegrationException('unknown_profile', 'The parent profile has not been published.', 422);
        }
        $fields = Arr::only($data, array_diff(self::PROFILE_FIELDS, ['version']));
        $fields['version'] = (int) $data['version'];

        $profile = DB::transaction(function () use ($c, $externalId, $existing, $fields) {
            if (! $existing) {
                $profile = new ProviderPublicProfile($fields + ['connection_id' => $c->id, 'organization_id' => $c->organization_id, 'external_id' => $externalId,
                    'public_slug' => $this->uniqueSlug($fields['display_name']), 'status' => 'pending_review', 'verified' => false]);
                $profile->save();
                $this->audited('provider_profile.submitted', $c, $profile, ['version' => $fields['version']]);

                return $profile;
            }
            $material = $existing->status === 'withdrawn' || collect(self::IDENTITY_FIELDS)->contains(fn ($f) => array_key_exists($f, $fields) && $this->differs($existing->{$f}, $fields[$f]));
            $existing->fill($fields);
            if ($material) {
                $wasLive = $existing->status === 'published';
                $existing->status = in_array($existing->status, ['suspended'], true) ? 'suspended' : 'pending_review';
                $existing->verified = false;
                $existing->verified_at = null;
                $this->audited($wasLive ? 'provider_profile.returned_to_review' : 'provider_profile.resubmitted', $c, $existing, ['version' => $fields['version']]);
            } else {
                $this->audited('provider_profile.updated', $c, $existing, ['version' => $fields['version']]);
            }
            $existing->save();

            return $existing;
        });

        return $this->profileResult($profile, 'applied');
    }

    public function withdrawProfile(IntegrationConnection $c, string $externalId): array
    {
        $profile = $this->profile($c, $externalId);
        $profile->forceFill(['status' => 'withdrawn', 'verified' => false, 'verified_at' => null])->save();
        $this->audited('provider_profile.withdrawn', $c, $profile, []);

        return $this->profileResult($profile, 'applied');
    }

    // ---------------------------------------------------------------- catalogue items

    /** @return array{kind: string, external_id: string, outcome: string} */
    public function upsertItem(IntegrationConnection $c, string $kind, string $externalId, array $input): array
    {
        $this->assertExternalId($externalId);
        $data = $this->validateItem($kind, $input);
        $profile = $this->profile($c, $data['profile_external_id']);
        if ($profile->status === 'withdrawn') {
            throw new IntegrationException('unknown_profile', 'That profile is withdrawn.', 422);
        }
        $existing = ProviderServicePublication::query()->where('profile_id', $profile->id)->where('kind', $kind)->where('external_id', $externalId)->first();
        if ($existing && (int) $data['version'] <= (int) $existing->version) {
            return ['kind' => $kind, 'external_id' => $externalId, 'outcome' => (int) $data['version'] === (int) $existing->version ? 'unchanged' : 'stale'];
        }
        $details = Arr::only($data, array_diff(self::KIND_FIELDS[$kind], ['price_from_minor']));
        if ($kind === 'doctor') {
            $details['consent_recorded_at'] = ($existing?->details['consent_recorded_at'] ?? null) ?: now()->toIso8601String();
        }
        $row = $existing ?? new ProviderServicePublication(['profile_id' => $profile->id, 'connection_id' => $c->id, 'kind' => $kind, 'external_id' => $externalId]);
        $row->fill(['name' => $kind === 'doctor' ? ($data['full_name'] ?? $data['name']) : $data['name'], 'category' => $data['category'] ?? null, 'description' => $data['description'] ?? null,
            'price_from_minor' => $data['price_from_minor'] ?? null, 'details' => $details ?: null, 'is_active' => $data['is_active'] ?? true, 'version' => (int) $data['version']])->save();

        return ['kind' => $kind, 'external_id' => $externalId, 'outcome' => 'applied'];
    }

    public function withdrawItem(IntegrationConnection $c, string $kind, string $externalId, string $profileExternalId): array
    {
        $profile = $this->profile($c, $profileExternalId);
        $n = ProviderServicePublication::query()->where('profile_id', $profile->id)->where('kind', $kind)->where('external_id', $externalId)->update(['is_active' => false]);
        if (! $n) {
            throw new IntegrationException('unknown_profile', 'No such published item.', 404);
        }

        return ['kind' => $kind, 'external_id' => $externalId, 'outcome' => 'applied'];
    }

    /** @return array<int, array> one result per item; an item that fails does not stop the others */
    public function batch(IntegrationConnection $c, array $items): array
    {
        if (count($items) < 1 || count($items) > 100) {
            throw new IntegrationException('validation_failed', 'A batch holds 1 to 100 items.', 422);
        }
        $out = [];
        foreach ($items as $i => $item) {
            try {
                $out[] = ['index' => $i] + $this->upsertItem($c, (string) ($item['kind'] ?? ''), (string) ($item['external_id'] ?? ''), (array) $item);
            } catch (IntegrationException $e) {
                $out[] = ['index' => $i, 'kind' => $item['kind'] ?? null, 'external_id' => $item['external_id'] ?? null, 'outcome' => 'error', 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]];
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- availability hints

    /** Replaces the hints for the listed targets. A hint is a guide with a timestamp; it is never a confirmation. */
    public function setAvailability(IntegrationConnection $c, array $input): array
    {
        $this->rejectForbidden($input);
        $v = Validator::make($input, [
            'profile_external_id' => ['required', 'string', 'max:64'], 'as_of' => ['required', 'date'], 'granularity' => ['required', Rule::in(['day', 'window'])],
            'targets' => ['required', 'array', 'min:1', 'max:100'], 'targets.*.kind' => ['required', Rule::in(['service', 'lab_test', 'diagnostic', 'doctor', 'department'])], 'targets.*.external_id' => ['required', 'string', 'max:64'],
            'targets.*.days' => ['required', 'array', 'max:31'], 'targets.*.days.*.date' => ['required', 'date_format:Y-m-d'], 'targets.*.days.*.open' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'targets.*.days.*.windows' => ['nullable', 'array', 'max:12'], 'targets.*.days.*.windows.*.from' => ['required', 'date_format:H:i'], 'targets.*.days.*.windows.*.to' => ['required', 'date_format:H:i'],
            'targets.*.days.*.windows.*.open' => ['required', 'integer', 'min:0', 'max:1000'],
        ]);
        $this->failIfInvalid($v);
        $this->assertKnownKeys($input, ['profile_external_id', 'as_of', 'granularity', 'targets']);
        $profile = $this->profile($c, $input['profile_external_id']);
        $asOf = \Carbon\Carbon::parse($input['as_of']);
        if ($asOf->isFuture() && now()->diffInMinutes($asOf, true) > 5) {
            throw new IntegrationException('clock_skew', 'as_of is in the future.', 422);
        }
        $applied = 0;
        $unknown = [];
        foreach ($input['targets'] as $t) {
            $row = ProviderServicePublication::query()->where('profile_id', $profile->id)->where('kind', $t['kind'])->where('external_id', $t['external_id'])->first();
            if (! $row) {
                $unknown[] = $t['kind'].':'.$t['external_id'];

                continue;
            }
            $days = collect($t['days'])->map(fn ($d) => $input['granularity'] === 'day' ? ['date' => $d['date'], 'has_capacity' => ($d['open'] ?? collect($d['windows'] ?? [])->sum('open')) > 0]
                : ['date' => $d['date'], 'windows' => collect($d['windows'] ?? [])->map(fn ($w) => ['from' => $w['from'], 'to' => $w['to'], 'has_capacity' => $w['open'] > 0])->all()])->all();
            $row->forceFill(['availability_hint' => ['as_of' => $asOf->utc()->toIso8601String(), 'granularity' => $input['granularity'], 'days' => $days]])->save();
            $applied++;
        }

        return ['applied' => $applied, 'unknown_targets' => $unknown];
    }

    // ---------------------------------------------------------------- platform review

    public function review(ProviderPublicProfile $p, string $decision, ?bool $verified, ?string $note, ?\App\Models\User $actor = null): ProviderPublicProfile
    {
        $map = ['approve' => 'published', 'reject' => 'rejected', 'suspend' => 'suspended'];
        if (! isset($map[$decision])) {
            throw new IntegrationException('validation_failed', 'Decision must be approve, reject or suspend.', 422);
        }
        if ($decision === 'approve' && ! in_array($p->status, ['pending_review', 'suspended', 'rejected'], true)) {
            throw new IntegrationException('invalid_state', 'Only a profile waiting for review, rejected or suspended can be approved.', 409);
        }
        if ($decision !== 'approve' && $p->status === 'withdrawn') {
            throw new IntegrationException('invalid_state', 'This profile was withdrawn by its owner.', 409);
        }
        if ($decision === 'reject' && ! $note) {
            throw new IntegrationException('validation_failed', 'Say why it was rejected, so the hospital can fix it.', 422);
        }
        $p->forceFill(['status' => $map[$decision], 'review_note' => $note ? mb_substr($note, 0, 500) : null,
            'published_at' => $decision === 'approve' ? ($p->published_at ?? now()) : $p->published_at,
            'verified' => $decision === 'approve' ? (bool) $verified : false, 'verified_at' => $decision === 'approve' && $verified ? now() : null])->save();
        $c = IntegrationConnection::query()->findOrFail($p->connection_id);
        $this->audit->record('provider_profile.'.$decision.'d', ['organization_id' => $c->organization_id, 'actor_user_id' => $actor?->id, 'entity_type' => 'provider_public_profile', 'entity_id' => $p->id, 'changes' => ['status' => $p->status, 'verified' => $p->verified]]);
        if ($c->status !== 'revoked') {
            $this->outbox->publish($c, 'profile.review_decided', ['external_id' => $p->external_id, 'status' => $p->status, 'review_note' => $p->review_note], 'provider_public_profile', $p->id);
        }

        return $p;
    }

    // ---------------------------------------------------------------- validation

    private function validateProfile(array $input): array
    {
        $this->rejectForbidden($input);
        $this->assertKnownKeys($input, self::PROFILE_FIELDS);
        $m = config('salora.marketplace');
        $v = Validator::make($input, [
            'version' => ['required', 'integer', 'min:1'], 'parent_external_id' => ['nullable', 'string', 'max:64'], 'display_name' => ['required', 'string', 'min:2', 'max:200'],
            'facility_type' => ['required', Rule::in($m['facility_types'])], 'summary' => ['nullable', 'string', 'max:300'], 'description' => ['nullable', 'string', 'max:5000'],
            'state' => ['required', Rule::in($m['states'])], 'lga' => ['nullable', 'string', 'max:80'], 'city' => ['required', 'string', 'max:80'], 'address_line' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'], 'phone' => ['nullable', 'string', 'max:20'], 'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'url:https,http', 'max:255'], 'opening_hours' => ['nullable', 'array', 'max:7'], 'opening_hours.*' => ['string', 'max:60'],
            'emergency_services' => ['nullable', 'boolean'], 'accepts_booking_requests' => ['nullable', 'boolean'], 'booking_response_window_hours' => ['nullable', 'integer', 'min:1', 'max:336'],
            'insurers_accepted' => ['nullable', 'array', 'max:50'], 'insurers_accepted.*' => ['string', 'max:100', "regex:/^[\pL\pN .&\-']+$/u"], 'source_updated_at' => ['nullable', 'date'],
        ]);
        $this->failIfInvalid($v);

        return $v->validated();
    }

    private function validateItem(string $kind, array $input): array
    {
        if (! isset(self::KIND_FIELDS[$kind])) {
            throw new IntegrationException('validation_failed', 'Unknown item kind.', 422, ['kinds' => array_keys(self::KIND_FIELDS)]);
        }
        $this->rejectForbidden($input);
        $this->assertKnownKeys($input, array_merge(self::ITEM_COMMON, self::KIND_FIELDS[$kind]));
        $cats = config('salora.marketplace.service_categories');
        $rules = ['profile_external_id' => ['required', 'string', 'max:64'], 'version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', Rule::in($cats)], 'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'], 'name' => [$kind === 'doctor' ? 'nullable' : 'required', 'string', 'min:2', 'max:200'],
            'price_from_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000'], 'prep_instructions' => ['nullable', 'string', 'max:500'], 'turnaround_hours' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'specimen' => ['nullable', 'string', 'max:80'], 'modality' => ['nullable', 'string', 'max:40'], 'phone' => ['nullable', 'string', 'max:20'], 'hours' => ['nullable', 'string', 'max:120']];
        if ($kind === 'doctor') {
            $rules += ['full_name' => ['required', 'string', 'min:2', 'max:200'], 'title' => ['nullable', 'string', 'max:30'], 'specialty' => ['required', 'string', 'max:80'], 'bio' => ['nullable', 'string', 'max:3000'],
                'languages' => ['nullable', 'array', 'max:10'], 'languages.*' => ['string', 'max:40'], 'years_experience' => ['nullable', 'integer', 'min:0', 'max:80'], 'licence_body' => ['nullable', 'string', 'max:30'],
                'consent_recorded' => ['required']];
        }
        $v = Validator::make($input, $rules);
        $this->failIfInvalid($v);
        $data = $v->validated();
        if ($kind === 'doctor' && ($data['consent_recorded'] ?? null) !== true) {
            throw new IntegrationException('consent_required', 'A doctor is published only with their recorded consent.', 422);
        }

        return $data;
    }

    private function rejectForbidden(array $input): void
    {
        $bad = [];
        $walk = function (array $a, string $path) use (&$walk, &$bad) {
            foreach ($a as $k => $v) {
                if (is_string($k) && in_array(strtolower($k), self::FORBIDDEN, true)) {
                    $bad[] = ltrim($path.'.'.$k, '.');
                }
                is_array($v) && $walk($v, $path.'.'.$k);
            }
        };
        $walk($input, '');
        if ($bad) {
            throw new IntegrationException('field_not_publishable', 'These fields can never be published.', 422, ['fields' => $bad]);
        }
    }

    private function assertKnownKeys(array $input, array $allowed): void
    {
        $extra = array_values(array_diff(array_keys($input), $allowed));
        if ($extra) {
            throw new IntegrationException('validation_failed', 'Unknown field(s) in the request.', 422, ['unknown' => $extra]);
        }
    }

    private function failIfInvalid(\Illuminate\Validation\Validator $v): void
    {
        if ($v->fails()) {
            throw new IntegrationException('validation_failed', 'The given data was invalid.', 422, $v->errors()->toArray());
        }
    }

    private function assertExternalId(string $id): void
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id)) {
            throw new IntegrationException('validation_failed', 'external_id must be 1 to 64 letters, digits, - _ or .', 422);
        }
    }

    private function profile(IntegrationConnection $c, string $externalId): ProviderPublicProfile
    {
        $p = ProviderPublicProfile::query()->where('connection_id', $c->id)->where('external_id', $externalId)->first();
        if (! $p) {
            throw new IntegrationException('unknown_profile', 'That profile has not been published by this connection.', 404);
        }

        return $p;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'provider';
        $base = mb_substr($base, 0, 60);
        $slug = $base;
        for ($i = 2; ProviderPublicProfile::query()->where('public_slug', $slug)->exists() || DB::table('marketplace_profiles')->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    private function differs(mixed $a, mixed $b): bool
    {
        return (string) $a !== (string) $b;
    }

    private function profileResult(ProviderPublicProfile $p, string $outcome): array
    {
        return ['external_id' => $p->external_id, 'public_slug' => $p->public_slug, 'status' => $p->status, 'version' => (int) $p->version, 'outcome' => $outcome];
    }

    private function audited(string $action, IntegrationConnection $c, ProviderPublicProfile $p, array $changes): void
    {
        $this->audit->record($action, ['organization_id' => $c->organization_id, 'actor_user_id' => null, 'entity_type' => 'provider_public_profile', 'entity_id' => $p->id, 'changes' => $changes]);
    }
}
