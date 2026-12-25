<?php

namespace App\Modules\Marketplace\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use App\Modules\Communication\Services\MessagingService;
use App\Modules\Communication\Services\Notifier;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A booking REQUEST from a member of the public. It creates no patient and no appointment: facility staff decide, and
 * the requester follows up with their reference and phone number. Personal details are encrypted, capped per phone,
 * expire if nobody answers, and are erased after the retention period (data minimisation).
 */
class BookingRequestService
{
    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    /** Nigerian mobile numbers only; returns the national 11-digit form (0803...) or null. */
    public static function normalizePhone(string $raw): ?string
    {
        $d = preg_replace('/[\s\-()]+/', '', $raw);
        if (str_starts_with($d, '+234')) {
            $d = '0'.substr($d, 4);
        } elseif (str_starts_with($d, '234') && strlen($d) === 13) {
            $d = '0'.substr($d, 3);
        }

        return preg_match('/^0[789][01]\d{8}$/', $d) ? $d : null;
    }

    /** Public entry point: runs inside the facility's organization context. */
    public function create(MarketplaceProfile $profile, array $d): BookingRequest
    {
        return $this->tenant->runAs($profile->organization_id, function () use ($profile, $d) {
            return DB::transaction(function () use ($profile, $d) {
                MarketplaceProfile::query()->whereKey($profile->id)->lockForUpdate()->first();   // serialises the caps below
                $hash = BlindIndex::phone($d['phone']);
                if (BookingRequest::query()->where('profile_id', $profile->id)->where('created_at', '>=', now()->subDay())->count() >= (int) config('salora.marketplace.max_requests_per_facility_per_day', 100)) {
                    throw new MarketplaceException('facility_busy', 'This facility cannot take more online requests today. Please call them.', 429);
                }
                $recent = BookingRequest::query()->where('profile_id', $profile->id)->where('phone_hash', $hash)->where('created_at', '>=', now()->subDay())->count();
                if ($recent >= (int) config('salora.marketplace.max_requests_per_phone_per_day', 3)) {
                    throw new MarketplaceException('too_many_requests', 'Too many requests today. Please call the facility.', 429);
                }
                if (! empty($d['provider_id']) && ! MarketplaceProvider::query()->where('profile_id', $profile->id)->where('is_active', true)->where('consent_recorded', true)->whereKey($d['provider_id'])->exists()) {
                    throw new MarketplaceException('provider_not_found', 'That doctor is not listed at this facility.', 422);
                }
                if (! empty($d['service_id']) && ! ServiceListing::query()->where('profile_id', $profile->id)->where('is_active', true)->whereKey($d['service_id'])->exists()) {
                    throw new MarketplaceException('service_not_found', 'That service is not offered at this facility.', 422);
                }
                for ($i = 0; ; $i++) {
                    try {
                        $r = new BookingRequest(['profile_id' => $profile->id, 'provider_id' => $d['provider_id'] ?? null, 'service_id' => $d['service_id'] ?? null,
                            'requester_name' => $d['name'], 'phone' => $d['phone'], 'phone_hash' => $hash, 'note' => $d['note'] ?? null,
                            'preferred_date' => $d['preferred_date'], 'preferred_window' => $d['preferred_window'], 'notice_version' => config('salora.marketplace.notice_version')]);
                        $r->reference = 'BK-'.Str::upper(Str::random(8));
                        $r->status = 'new';
                        $r->consent_at = now();
                        $r->save();

                        return $r->refresh();
                    } catch (UniqueConstraintViolationException $e) {
                        if ($i >= 3) {
                            throw $e;
                        }
                    }
                }
            });
        });
    }

    /** The requester's own view: reference AND phone must match, and a wrong guess looks exactly like "not found". */
    public function lookup(string $reference, string $phone): ?array
    {
        $r = BookingRequest::withoutGlobalScopes()->where('reference', $reference)->first();
        if (! $r || ! hash_equals((string) $r->phone_hash, (string) BlindIndex::phone($phone)) || $r->purged_at) {
            return null;
        }
        $profile = MarketplaceProfile::withoutGlobalScopes()->find($r->profile_id);

        return ['reference' => $r->reference, 'status' => $r->status, 'preferred_date' => $r->preferred_date->format('Y-m-d'), 'confirmed_for' => $r->confirmed_for?->toIso8601String(),
            'facility' => $profile?->display_name, 'message' => $r->status === 'declined' ? $r->decision_note : null];
    }

    /**
     * The requester asks for a different day or time, proving it with the reference and phone number. The request goes back to "new" so staff answer it again (a
     * time already offered is withdrawn), and staff who handle the booking inbox are told. Limited in number so a request cannot be pushed around forever.
     * A wrong reference or number looks exactly like "not found".
     *
     * @return array<string, mixed>|null
     */
    public function visitorReschedule(string $reference, string $phone, string $date, string $window): ?array
    {
        $found = BookingRequest::withoutGlobalScopes()->where('reference', $reference)->first();
        if (! $found || ! hash_equals((string) $found->phone_hash, (string) BlindIndex::phone($phone)) || $found->purged_at) {
            return null;
        }

        return $this->tenant->runAs($found->organization_id, function () use ($found, $date, $window) {
            return DB::transaction(function () use ($found, $date, $window) {
                $r = BookingRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
                if (! in_array($r->status, ['new', 'confirmed'], true)) {
                    throw new MarketplaceException('not_reschedulable', 'This request can no longer be changed. Please make a new request.', 409);
                }
                if ($r->status === 'confirmed' && $r->confirmed_for !== null && $r->confirmed_for->isPast()) {
                    throw new MarketplaceException('already_passed', 'That appointment time has passed. Please make a new request.', 409);
                }
                if ($r->slot_id) {
                    throw new MarketplaceException('use_account', 'This booking holds a set time. Sign in to cancel it and pick another.', 409);
                }
                $max = (int) config('salora.marketplace.max_visitor_reschedules', 2);
                if ((int) $r->reschedule_count >= $max) {
                    throw new MarketplaceException('reschedule_limit', 'This request has already been changed '.$max.' times. Please call the facility.', 422);
                }
                $was = $r->status;
                $r->preferred_date = $date;
                $r->preferred_window = $window;
                $r->status = 'new';
                $r->confirmed_for = null;
                $r->decision_note = null;
                $r->decided_by = null;
                $r->decided_at = null;
                $r->reschedule_count = (int) $r->reschedule_count + 1;
                $r->save();
                $this->audit->record('booking_request.rescheduled_by_visitor', ['entity_type' => 'booking_request', 'entity_id' => $r->id, 'facility_id' => null, 'changes' => ['was' => $was]]);
                $profile = MarketplaceProfile::query()->find($r->profile_id);
                if ($profile) {
                    // A public request has no signed-in user, so the permission check needs the organization's role scope set by hand.
                    $registrar = app(\Spatie\Permission\PermissionRegistrar::class);
                    $previous = $registrar->getPermissionsTeamId();
                    $registrar->setPermissionsTeamId($r->organization_id);
                    try {
                        Notifier::safely(fn () => app(Notifier::class)->toPermission('marketplace.manage', $profile->facility_id, 'booking_rescheduled', 'A booking request was moved to a new day',
                            'The person asked for a different time. Open the booking inbox to answer it again.', 'booking_request', $r->id));
                    } finally {
                        $registrar->setPermissionsTeamId($previous);
                    }
                }

                return ['reference' => $r->reference, 'status' => $r->status, 'preferred_date' => $r->preferred_date->format('Y-m-d'), 'preferred_window' => $r->preferred_window,
                    'changes_left' => max(0, $max - (int) $r->reschedule_count)];
            });
        });
    }

    /** Facility staff answer a request. Confirming does not create a patient or an appointment; staff do that in the normal flow. */
    public function decide(string $id, bool $confirm, ?string $confirmedFor, ?string $note, User $actor): BookingRequest
    {
        return DB::transaction(function () use ($id, $confirm, $confirmedFor, $note, $actor) {
            $r = BookingRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($r->status === 'unpaid') {
                throw new MarketplaceException('not_paid', 'The patient has not paid for this booking yet.', 409);
            }
            // A confirmed set time can still be called off until it has an appointment; after that the appointment is what staff cancel.
            $callOff = ! $confirm && $r->slot_id && $r->status === 'confirmed' && ! $r->appointment_id;
            if ($r->status !== 'new' && ! $callOff) {
                throw new MarketplaceException('already_decided', 'This request was already answered.', 409);
            }
            if ($confirm && MarketplaceProfile::query()->whereKey($r->profile_id)->value('status') !== 'published') {
                throw new MarketplaceException('listing_not_active', 'This listing is not published, so requests cannot be confirmed.', 409);
            }
            if ($r->slot_id) {
                $confirmedFor = $r->slot_starts_at->toIso8601String();          // the patient picked one of the hospital's own open times: that is the time
                if ($confirm && $r->slot_starts_at->isPast()) {
                    throw new MarketplaceException('already_passed', 'That time has passed.', 409);
                }
            }
            if ($confirm && ! $confirmedFor) {
                throw new MarketplaceException('time_required', 'Give the date and time you are offering.', 422);
            }
            $r->status = $confirm ? 'confirmed' : 'declined';
            $r->confirmed_for = $confirm ? \Carbon\Carbon::parse($confirmedFor)->utc() : null;
            $r->decision_note = $note;
            $r->decided_by = $actor->id;
            $r->decided_at = now();
            $r->save();
            if ($r->slot_id && ! $confirm) {
                app(\App\Modules\PatientPortal\Services\SlotBookingService::class)->close($r, 'declined', 'declined_by_hospital');
            }
            $this->audit->record('booking_request.'.($confirm ? 'confirmed' : 'declined'), ['entity_type' => 'booking_request', 'entity_id' => $r->id, 'facility_id' => null]);
            // The requester is told by SMS. The text carries the reference and the time, never the reason for the visit; a declined request says only that it was.
            Notifier::safely(function () use ($r, $confirm) {
                $name = MarketplaceProfile::query()->whereKey($r->profile_id)->value('display_name') ?? 'the facility';
                $body = $confirm ? "{$name}: your request {$r->reference} is confirmed for ".$r->confirmed_for->utc()->format('D j M Y, H:i').' UTC. To change it, use your reference and phone number on the website.'
                    : "{$name}: your request {$r->reference} could not be accepted. Check its status on the website or call the facility.";
                app(MessagingService::class)->toAddress('sms', (string) $r->phone, 'booking_decision', 'Booking request', $body, 'transactional', null, "booking:{$r->id}:{$r->status}:".($r->decided_at?->timestamp));
            });

            return $r->refresh();
        });
    }

    /** Scheduled: unanswered requests lapse. @return int rows changed */
    public function expireStale(): int
    {
        return DB::table('booking_requests')->whereNull('slot_id')->where('status', 'new')->where('created_at', '<', now()->subDays((int) config('salora.marketplace.request_ttl_days', 14)))
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }

    /** Scheduled: erase the personal details of requests that were closed long ago. @return int rows changed */
    public function purgeOld(): int
    {
        $placeholder = Crypt::encryptString('[removed]');

        $cutoff = now()->subDays((int) config('salora.marketplace.purge_after_days', 90));

        // A confirmed appointment in the future keeps its details until 90 days after the appointment date.
        return DB::table('booking_requests')->whereNull('purged_at')->whereIn('status', ['confirmed', 'declined', 'cancelled', 'expired'])
            ->where('updated_at', '<', $cutoff)->where(fn ($q) => $q->whereNull('confirmed_for')->orWhere('confirmed_for', '<', $cutoff))
            ->update(['requester_name' => $placeholder, 'phone' => $placeholder, 'note' => null, 'decision_note' => null, 'phone_hash' => str_repeat('0', 64), 'purged_at' => now()]);
    }
}
