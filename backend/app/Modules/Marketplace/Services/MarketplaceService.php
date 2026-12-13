<?php

namespace App\Modules\Marketplace\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Listing lifecycle: draft -> pending_review -> published, with the PLATFORM (not the facility) deciding. A published
 * facility can withdraw itself; only the platform can suspend or verify. Nothing here touches clinical data.
 */
class MarketplaceService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function upsert(string $facilityId, array $data): MarketplaceProfile
    {
        return DB::transaction(function () use ($facilityId, $data) {
            $profile = MarketplaceProfile::query()->where('facility_id', $facilityId)->lockForUpdate()->first();
            if (! $profile) {
                $profile = new MarketplaceProfile(['facility_id' => $facilityId]);
                $profile->slug = $this->uniqueSlug($data['display_name']);
                $profile->status = 'draft';
            }
            if ($profile->exists) {
                $identityChanged = ($data['display_name'] ?? $profile->display_name) !== $profile->display_name || ($data['facility_type'] ?? $profile->facility_type) !== $profile->facility_type;
                $contactChanged = false;
                foreach (['phone', 'email', 'website', 'address_line', 'latitude', 'longitude'] as $f) {
                    $contactChanged = $contactChanged || (array_key_exists($f, $data) && (string) $data[$f] !== (string) $profile->{$f});
                }
                // Anti-impersonation, in EVERY state: a new name or type needs a new review, and any change to who the public would
                // call or visit removes the verified badge until the platform checks again.
                if ($identityChanged || $contactChanged) {
                    $profile->verified = false;
                    $profile->verified_at = null;
                }
                if ($identityChanged && $profile->status === 'published') {
                    $profile->status = 'pending_review';
                }
            }
            $profile->fill($data);
            try {
                $profile->save();
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                throw new MarketplaceException('conflict', 'The listing was just created or changed by someone else. Reload and try again.', 409);
            }

            return $profile->refresh();
        });
    }

    public function submit(string $profileId): MarketplaceProfile
    {
        return DB::transaction(function () use ($profileId) {
            $p = MarketplaceProfile::query()->whereKey($profileId)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['draft', 'rejected'], true)) {
                throw new MarketplaceException('invalid_state', "A {$p->status} listing cannot be submitted.", 409);
            }
            $missing = [];
            foreach (['summary', 'city', 'state'] as $f) {
                if (blank($p->{$f})) {
                    $missing[] = $f;
                }
            }
            if (blank($p->phone) && blank($p->email)) {
                $missing[] = 'phone_or_email';
            }
            if (! ServiceListing::query()->where('profile_id', $p->id)->where('is_active', true)->exists()) {
                $missing[] = 'at_least_one_service';
            }
            if ($missing) {
                throw new MarketplaceException('profile_incomplete', 'The listing is not complete enough to review.', 422, ['missing' => $missing]);
            }
            $p->status = 'pending_review';
            $p->verified = false;                                       // whatever is submitted must be checked again
            $p->verified_at = null;
            $p->review_note = null;
            $p->save();

            return $p->refresh();
        });
    }

    public function unpublish(string $profileId): MarketplaceProfile
    {
        return DB::transaction(function () use ($profileId) {
            $p = MarketplaceProfile::query()->whereKey($profileId)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['published', 'pending_review'], true)) {
                throw new MarketplaceException('invalid_state', "A {$p->status} listing cannot be withdrawn.", 409);
            }
            $p->status = 'draft';
            $p->save();

            return $p->refresh();
        });
    }

    /** Platform decision. Runs outside any tenant context: it only touches the public listing. */
    public function review(string $profileId, string $action, ?string $note, ?bool $verified, User $actor): MarketplaceProfile
    {
        return DB::transaction(function () use ($profileId, $action, $note, $verified, $actor) {
            $p = MarketplaceProfile::withoutGlobalScopes()->whereKey($profileId)->lockForUpdate()->firstOrFail();
            $allowed = ['approve' => ['pending_review'], 'reject' => ['pending_review'], 'suspend' => ['published', 'pending_review'], 'reinstate' => ['suspended']];
            if (! in_array($p->status, $allowed[$action], true)) {
                throw new MarketplaceException('invalid_state', "Cannot {$action} a {$p->status} listing.", 409);
            }
            if (in_array($action, ['reject', 'suspend'], true) && blank($note)) {
                throw new MarketplaceException('note_required', 'Give the facility a reason.', 422);
            }
            if (in_array($action, ['approve', 'reinstate'], true)) {
                $p->status = 'published';
                $p->published_at ??= now();
            } else {
                $p->status = $action === 'reject' ? 'rejected' : 'suspended';
            }
            if ($verified !== null && $action === 'approve') {
                $p->verified = $verified;
                $p->verified_at = $verified ? now() : null;
            }
            $p->review_note = $note;
            $p->save();
            $this->audit->record("marketplace.profile.{$action}", ['organization_id' => $p->organization_id, 'facility_id' => $p->facility_id, 'entity_type' => 'marketplace_profile', 'entity_id' => $p->id, 'actor_user_id' => $actor->id, 'changes' => ['verified' => $p->verified]]);

            return $p->refresh();
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'facility', 60, '');
        for ($i = 0; $i < 6; $i++) {
            $slug = $i === 0 ? $base : $base.'-'.Str::lower(Str::random(4));
            if (! MarketplaceProfile::withoutGlobalScopes()->where('slug', $slug)->exists() && ! \Illuminate\Support\Facades\DB::table('provider_public_profiles')->where('public_slug', $slug)->exists()) {
                return $slug;
            }
        }

        return $base.'-'.Str::lower(Str::random(10));
    }
}
