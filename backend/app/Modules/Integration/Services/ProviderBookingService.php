<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\BookingRequestHistory;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\ProviderBookingRequest;
use App\Modules\Integration\Models\ProviderPublicProfile;
use App\Modules\Integration\Models\ProviderServicePublication;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Services\BookingRequestService;
use App\Support\BlindIndex;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Online booking REQUESTS to a provider hosted elsewhere (INTEGRATION_API.md section 5; sequence diagrams in INTEGRATION_SEQUENCES.md).
 * The visitor's request is stored here, encrypted, and reaches the hospital as an outbox event written in the SAME transaction. The hospital's own
 * scheduler is authoritative: only its decision confirms anything, and a decision can be recorded once. No patient is created at the hospital.
 */
class ProviderBookingService
{
    private const OPEN = ['new', 'proposed'];

    public function __construct(private readonly EventOutbox $outbox) {}

    // ---------------------------------------------------------------- the visitor's side

    public function create(ProviderPublicProfile $profile, array $d): ProviderBookingRequest
    {
        $service = ! empty($d['service_id']) ? ProviderServicePublication::query()->where('profile_id', $profile->id)->where('is_active', true)->whereIn('kind', PublicProviderDirectory::CATALOGUE_KINDS)->whereKey($d['service_id'])->first() : null;
        if (! empty($d['service_id']) && ! $service) {
            throw new MarketplaceException('service_not_found', 'That service is not offered at this facility.', 422);
        }
        $doctor = ! empty($d['provider_id']) ? ProviderServicePublication::query()->where('profile_id', $profile->id)->where('is_active', true)->where('kind', 'doctor')->whereKey($d['provider_id'])->first() : null;
        if (! empty($d['provider_id']) && (! $doctor || ($doctor->details['consent_recorded'] ?? false) !== true)) {
            throw new MarketplaceException('provider_not_found', 'That doctor is not listed at this facility.', 422);
        }
        $connection = IntegrationConnection::query()->findOrFail($profile->connection_id);

        return DB::transaction(function () use ($profile, $connection, $d, $service, $doctor) {
            ProviderPublicProfile::query()->whereKey($profile->id)->lockForUpdate()->first();          // serialises the caps below
            $hash = BlindIndex::phone($d['phone']);
            if (ProviderBookingRequest::query()->where('profile_id', $profile->id)->where('created_at', '>=', now()->subDay())->count() >= (int) config('salora.marketplace.max_requests_per_facility_per_day', 100)) {
                throw new MarketplaceException('facility_busy', 'This facility cannot take more online requests today. Please call them.', 429);
            }
            if (ProviderBookingRequest::query()->where('profile_id', $profile->id)->where('phone_hash', $hash)->where('created_at', '>=', now()->subDay())->count() >= (int) config('salora.marketplace.max_requests_per_phone_per_day', 3)) {
                throw new MarketplaceException('too_many_requests', 'Too many requests today. Please call the facility.', 429);
            }
            $windowHours = min((int) ($profile->booking_response_window_hours ?: 24 * (int) config('salora.marketplace.request_ttl_days', 14)), 24 * (int) config('salora.marketplace.request_ttl_days', 14));
            for ($i = 0; ; $i++) {
                try {
                    $r = new ProviderBookingRequest(['connection_id' => $connection->id, 'profile_id' => $profile->id, 'service_item_id' => $service?->id, 'doctor_item_id' => $doctor?->id,
                        'reference' => 'BK-'.Str::upper(Str::random(8)), 'requester_name' => $d['name'], 'phone' => $d['phone'], 'phone_hash' => $hash, 'note' => $d['note'] ?? null,
                        'preferred_date' => $d['preferred_date'], 'preferred_window' => $d['preferred_window'], 'status' => 'new', 'consent_at' => now(),
                        'notice_version' => config('salora.marketplace.notice_version'), 'expires_at' => now()->addHours($windowHours)]);
                    $r->save();
                    break;
                } catch (UniqueConstraintViolationException $e) {
                    if ($i >= 3) {
                        throw $e;
                    }
                }
            }
            $event = $this->outbox->publish($connection, 'booking.requested', [
                'booking_id' => $r->id, 'reference' => $r->reference, 'requester' => ['name' => $d['name'], 'phone' => $d['phone']], 'preferred_date' => $r->preferred_date->format('Y-m-d'), 'preferred_window' => $r->preferred_window,
                'service' => $service ? ['external_id' => $service->external_id, 'name' => $service->name] : null, 'doctor' => $doctor ? ['external_id' => $doctor->external_id, 'name' => $doctor->name] : null,
                'note' => $d['note'] ?? null, 'consent' => ['at' => $r->consent_at->utc()->toIso8601String(), 'notice_version' => $r->notice_version], 'expires_at' => $r->expires_at->utc()->toIso8601String(),
            ], 'provider_booking_request', $r->id, 'booking-'.$r->id.'-requested');
            $this->history($r, 'new', 'visitor', null, null, $event->event_id);

            return $r->refresh();
        });
    }

    /** The requester's view: reference AND phone must match; a wrong guess looks exactly like "not found". */
    public function lookup(string $reference, string $phone): ?array
    {
        $r = ProviderBookingRequest::query()->where('reference', $reference)->first();
        if (! $r || ! hash_equals((string) $r->phone_hash, (string) BlindIndex::phone($phone)) || $r->purged_at) {
            return null;
        }
        $profile = ProviderPublicProfile::query()->find($r->profile_id);
        $publicStatus = $r->status === 'proposed' ? 'new' : $r->status;                     // the site knows new, confirmed, declined, cancelled, expired

        return ['reference' => $r->reference, 'status' => $publicStatus, 'preferred_date' => $r->preferred_date->format('Y-m-d'), 'confirmed_for' => $r->confirmed_for?->toIso8601String(),
            'proposed_for' => $r->status === 'proposed' ? $r->proposed_for?->toIso8601String() : null, 'facility' => $profile?->display_name,
            'message' => in_array($r->status, ['declined', 'proposed', 'cancelled', 'expired'], true) ? $r->public_message : null,
            'payment' => ($p = $this->latestPayment($r->id)) ? ['status' => $p['status'], 'amount_minor' => $p['amount_minor'], 'currency' => $p['currency']] : null,
            'notices' => DB::table('provider_booking_notices')->where('request_id', $r->id)->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => ['message' => $n->message, 'at' => Carbon::parse($n->created_at)->utc()->toIso8601String()])->all(),
            'history' => BookingRequestHistory::query()->where('request_kind', 'provider')->where('request_id', $r->id)->orderBy('occurred_at')->orderBy('id')->get()
                ->map(fn ($h) => ['status' => $h->status === 'proposed' ? 'new' : $h->status, 'at' => $h->occurred_at->toIso8601String(), 'message' => $h->public_message])->all()];
    }

    /** The visitor withdraws a request. Tells the hospital by event. */
    public function cancelByVisitor(string $reference, string $phone): ?array
    {
        $r = ProviderBookingRequest::query()->where('reference', $reference)->first();
        if (! $r || ! hash_equals((string) $r->phone_hash, (string) BlindIndex::phone($phone)) || $r->purged_at) {
            return null;
        }
        DB::transaction(function () use ($r) {
            $row = ProviderBookingRequest::query()->whereKey($r->id)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, ['new', 'proposed', 'confirmed'], true)) {
                throw new MarketplaceException('not_cancellable', 'This request can no longer be cancelled here. Please call the facility.', 409);
            }
            $row->forceFill(['status' => 'cancelled', 'decided_at' => now(), 'public_message' => 'You cancelled this request.'])->save();
            $c = IntegrationConnection::query()->findOrFail($row->connection_id);
            $event = $c->status === 'revoked' ? null : $this->outbox->publish($c, 'booking.cancelled_by_visitor', ['booking_id' => $row->id, 'reference' => $row->reference, 'occurred_at' => now()->utc()->toIso8601String()], 'provider_booking_request', $row->id, 'booking-'.$row->id.'-cancelled-by-visitor');
            $this->history($row, 'cancelled', 'visitor', 'cancelled_by_visitor', 'You cancelled this request.', $event?->event_id);
        });

        return $this->lookup($reference, $phone);
    }

    // ---------------------------------------------------------------- the hospital's side

    /** @return array<string, mixed> the minimal current record */
    public function show(IntegrationConnection $c, string $bookingId): array
    {
        return $this->record($this->mine($c, $bookingId));
    }

    /** accept | reject | propose. A decision is recorded once; afterwards the request is closed to decisions. */
    public function decide(IntegrationConnection $c, string $bookingId, array $in): array
    {
        $this->assertKeys($in, ['decision', 'confirmed_for', 'proposed_for', 'hospital_reference', 'reason_code', 'public_message']);
        $decision = (string) ($in['decision'] ?? '');
        if (! in_array($decision, ['accept', 'reject', 'propose'], true)) {
            throw new IntegrationException('validation_failed', 'decision must be accept, reject or propose.', 422);
        }
        $message = $this->cleanText($in['public_message'] ?? null, 300, 'public_message');
        $ref = isset($in['hospital_reference']) ? $this->cleanRef($in['hospital_reference']) : null;
        $when = null;
        if ($decision !== 'reject') {
            $field = $decision === 'accept' ? 'confirmed_for' : 'proposed_for';
            $when = $this->futureTime($in[$field] ?? null, $field);
        } elseif (empty($in['reason_code']) || ! preg_match('/^[a-z0-9_]{2,40}$/', (string) $in['reason_code'])) {
            throw new IntegrationException('validation_failed', 'A rejection needs a reason_code (lowercase letters, digits, underscore).', 422);
        }

        return DB::transaction(function () use ($c, $bookingId, $decision, $message, $ref, $when, $in) {
            $r = $this->mine($c, $bookingId, true);
            if (! in_array($r->status, self::OPEN, true)) {
                throw new IntegrationException('booking_closed', 'This request already has an outcome ('.$r->status.').', 409);
            }
            $status = ['accept' => 'confirmed', 'reject' => 'declined', 'propose' => 'proposed'][$decision];
            $public = $message ?? match ($decision) {
                'accept' => null, 'reject' => 'The facility could not offer this request.', 'propose' => 'The facility suggested another time.'};
            $r->forceFill(['status' => $status, 'confirmed_for' => $decision === 'accept' ? $when : null, 'proposed_for' => $decision === 'propose' ? $when : null, 'hospital_reference' => $ref,
                'reason_code' => $decision === 'reject' ? $in['reason_code'] : null, 'public_message' => $public, 'decided_at' => now()])->save();
            $this->history($r, $status, 'hospital', $decision === 'reject' ? $in['reason_code'] : null, $public);

            return $this->record($r);
        });
    }

    /** cancelled_by_hospital | completed | no_show */
    public function changeStatus(IntegrationConnection $c, string $bookingId, array $in): array
    {
        $this->assertKeys($in, ['status', 'reason_code', 'public_message']);
        $map = ['cancelled_by_hospital' => ['cancelled', ['new', 'proposed', 'confirmed']], 'completed' => [ 'completed', ['confirmed']], 'no_show' => ['no_show', ['confirmed']]];
        $req = (string) ($in['status'] ?? '');
        if (! isset($map[$req])) {
            throw new IntegrationException('validation_failed', 'status must be cancelled_by_hospital, completed or no_show.', 422);
        }
        $message = $this->cleanText($in['public_message'] ?? null, 300, 'public_message');
        if (isset($in['reason_code']) && ! preg_match('/^[a-z0-9_]{2,40}$/', (string) $in['reason_code'])) {
            throw new IntegrationException('validation_failed', 'reason_code must be lowercase letters, digits, underscore.', 422);
        }

        return DB::transaction(function () use ($c, $bookingId, $map, $req, $message, $in) {
            $r = $this->mine($c, $bookingId, true);
            [$to, $from] = $map[$req];
            if (! in_array($r->status, $from, true)) {
                throw new IntegrationException('booking_closed', "A request that is {$r->status} cannot become {$to}.", 409);
            }
            $public = $message ?? ($to === 'cancelled' ? 'The facility cancelled this request. Please call them.' : null);
            $r->forceFill(['status' => $to, 'reason_code' => $in['reason_code'] ?? $r->reason_code, 'public_message' => $public ?? $r->public_message, 'decided_at' => now()])->save();
            $this->history($r, $to, 'hospital', $in['reason_code'] ?? null, $public);

            return $this->record($r);
        });
    }

    /** The payment status the hospital records for a booking: pending | paid | failed | refunded. Only the status, amount (naira) and the hospital's own reference; never card or bank details. */
    public function reportPayment(IntegrationConnection $c, array $in): array
    {
        $this->assertKeys($in, ['booking_id', 'status', 'amount_minor', 'currency', 'reference']);
        if (! in_array($in['status'] ?? null, ['pending', 'paid', 'failed', 'refunded'], true)) {
            throw new IntegrationException('validation_failed', 'status must be pending, paid, failed or refunded.', 422);
        }
        if (! isset($in['amount_minor']) || ! is_int($in['amount_minor']) || $in['amount_minor'] < 0 || $in['amount_minor'] > 100000000000) {
            throw new IntegrationException('validation_failed', 'amount_minor must be a whole number of kobo, 0 or more.', 422);
        }
        if (($in['currency'] ?? 'NGN') !== 'NGN') {
            throw new IntegrationException('validation_failed', 'Only NGN is supported.', 422);
        }
        $ref = isset($in['reference']) ? $this->cleanRef($in['reference']) : null;

        return DB::transaction(function () use ($c, $in, $ref) {
            $r = $this->mine($c, (string) ($in['booking_id'] ?? ''), true);
            if ($r->purged_at) {
                throw new IntegrationException('booking_closed', 'This booking record has been erased.', 409);
            }
            DB::table('provider_booking_payments')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'request_id' => $r->id, 'connection_id' => $c->id, 'status' => $in['status'],
                'amount_minor' => $in['amount_minor'], 'currency' => 'NGN', 'reference' => $ref, 'reported_at' => now()]);

            return ['booking_id' => $r->id, 'payment' => $this->latestPayment($r->id)];
        });
    }

    /** @var array<string, string> the only texts a visitor can be shown; the hospital picks a template and fills the whitelisted variables, never writes free text */
    private const NOTICES = [
        'booking_confirmed' => 'Your booking is confirmed for {when}.',
        'booking_rejected' => 'The facility could not accept your booking request. You can call them{phone} or make another request.',
        'booking_reminder' => 'Reminder: you have a booking on {when}.',
        'booking_changed' => 'Your booking was changed. It is now for {when}.',
    ];

    /** Records a request to tell the visitor something. It appears on the visitor's status page; no SMS or email provider is connected, so nothing is sent (delivery stays 'shown'). */
    public function notify(IntegrationConnection $c, array $in): array
    {
        $this->assertKeys($in, ['booking_id', 'template', 'variables']);
        $template = (string) ($in['template'] ?? '');
        if (! isset(self::NOTICES[$template])) {
            throw new IntegrationException('validation_failed', 'template must be one of '.implode(', ', array_keys(self::NOTICES)).'.', 422);
        }
        $vars = (array) ($in['variables'] ?? []);
        $this->assertKeys($vars, ['when', 'facility_phone']);
        $when = $vars['when'] ?? null;
        if (str_contains(self::NOTICES[$template], '{when}') && (! is_string($when) || ! preg_match('/^[A-Za-z0-9 ,:.\/+-]{3,40}$/', $when))) {
            throw new IntegrationException('validation_failed', 'variables.when is needed for this template: a date and time of 3 to 40 plain characters.', 422);
        }
        $phone = $vars['facility_phone'] ?? null;
        if ($phone !== null && (! is_string($phone) || ! preg_match('/^[0-9+ ()-]{7,20}$/', $phone))) {
            throw new IntegrationException('validation_failed', 'variables.facility_phone must be a phone number.', 422);
        }
        $message = str_replace(['{when}', '{phone}'], [(string) $when, $phone ? ' on '.$phone : ''], self::NOTICES[$template]);

        return DB::transaction(function () use ($c, $in, $template, $vars, $message) {
            $r = $this->mine($c, (string) ($in['booking_id'] ?? ''), true);
            if ($r->purged_at) {
                throw new IntegrationException('booking_closed', 'This booking record has been erased.', 409);
            }
            $hash = hash('sha256', $template.'|'.$message);
            $exists = DB::table('provider_booking_notices')->where('request_id', $r->id)->where('content_hash', $hash)->exists();
            if (! $exists) {
                DB::table('provider_booking_notices')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'request_id' => $r->id, 'connection_id' => $c->id, 'template' => $template,
                    'variables' => json_encode(array_filter($vars, fn ($v) => $v !== null)), 'message' => $message, 'delivery' => 'shown', 'content_hash' => $hash, 'created_at' => now()]);
            }

            return ['booking_id' => $r->id, 'template' => $template, 'delivery' => 'shown', 'duplicate' => $exists];
        });
    }

    /** @return array{status: string, amount_minor: int, currency: string, reported_at: string}|null */
    private function latestPayment(string $requestId): ?array
    {
        $p = DB::table('provider_booking_payments')->where('request_id', $requestId)->orderByDesc('reported_at')->orderByDesc('id')->first();

        return $p ? ['status' => $p->status, 'amount_minor' => (int) $p->amount_minor, 'currency' => $p->currency, 'reported_at' => Carbon::parse($p->reported_at)->utc()->toIso8601String()] : null;
    }

    // ---------------------------------------------------------------- scheduled upkeep

    /** Requests nobody decided within their window lapse visibly, and the hospital is told so it can drop any provisional hold. */
    public function expireStale(): int
    {
        $n = 0;
        foreach (ProviderBookingRequest::query()->whereIn('status', self::OPEN)->where('expires_at', '<', now())->get() as $r) {
            DB::transaction(function () use ($r, &$n) {
                $row = ProviderBookingRequest::query()->whereKey($r->id)->lockForUpdate()->first();
                if (! $row || ! in_array($row->status, self::OPEN, true)) {
                    return;
                }
                $row->forceFill(['status' => 'expired', 'public_message' => 'This request was not answered in time. Please call the facility or try another.'])->save();
                $c = IntegrationConnection::query()->find($row->connection_id);
                $event = $c && $c->status !== 'revoked' ? $this->outbox->publish($c, 'booking.expired', ['booking_id' => $row->id, 'reference' => $row->reference], 'provider_booking_request', $row->id, 'booking-'.$row->id.'-expired') : null;
                $this->history($row, 'expired', 'system', 'not_answered_in_time', $row->public_message, $event?->event_id);
                $n++;
            });
        }

        return $n;
    }

    /** Personal details of closed requests are erased after the retention period (same rule as local requests). */
    public function purgeOld(): int
    {
        $placeholder = Crypt::encryptString('[removed]');
        $cutoff = now()->subDays((int) config('salora.marketplace.purge_after_days', 90));

        return DB::table('provider_booking_requests')->whereNull('purged_at')->whereIn('status', ['confirmed', 'declined', 'cancelled', 'expired', 'completed', 'no_show'])->where('updated_at', '<', $cutoff)
            ->where(fn ($q) => $q->whereNull('confirmed_for')->orWhere('confirmed_for', '<', $cutoff))
            ->update(['requester_name' => $placeholder, 'phone' => $placeholder, 'note' => null, 'public_message' => null, 'phone_hash' => str_repeat('0', 64), 'purged_at' => now()]);
    }

    // ---------------------------------------------------------------- helpers

    private function mine(IntegrationConnection $c, string $bookingId, bool $lock = false): ProviderBookingRequest
    {
        $q = ProviderBookingRequest::query()->where('connection_id', $c->id)->whereKey($bookingId);
        $lock && $q->lockForUpdate();
        $r = $q->first();
        if (! $r) {
            throw new IntegrationException('unknown_booking', 'No such booking on this connection.', 404);
        }

        return $r;
    }

    /** The hospital gets only what it needs: no phone, no name. (They arrived in the event; they are not repeated.) */
    private function record(ProviderBookingRequest $r): array
    {
        return ['booking_id' => $r->id, 'reference' => $r->reference, 'status' => $r->status, 'preferred_date' => $r->preferred_date->format('Y-m-d'), 'preferred_window' => $r->preferred_window,
            'confirmed_for' => $r->confirmed_for?->utc()->toIso8601String(), 'proposed_for' => $r->proposed_for?->utc()->toIso8601String(), 'hospital_reference' => $r->hospital_reference,
            'reason_code' => $r->reason_code, 'decided_at' => $r->decided_at?->utc()->toIso8601String(), 'expires_at' => $r->expires_at->utc()->toIso8601String()];
    }

    private function history(ProviderBookingRequest $r, string $status, string $source, ?string $reason, ?string $message, ?string $eventId = null): void
    {
        BookingRequestHistory::query()->create(['request_kind' => 'provider', 'request_id' => $r->id, 'status' => $status, 'source' => $source, 'reason_code' => $reason, 'public_message' => $message, 'event_id' => $eventId, 'occurred_at' => now()]);
    }

    private function futureTime(mixed $value, string $field): Carbon
    {
        try {
            $t = Carbon::parse((string) $value)->utc();
        } catch (\Throwable) {
            throw new IntegrationException('validation_failed', "$field must be a date and time.", 422);
        }
        if (! $value || $t->lt(now()->subMinutes(5)) || $t->gt(now()->addDays(180))) {
            throw new IntegrationException('validation_failed', "$field must be a time between now and 180 days ahead.", 422);
        }

        return $t;
    }

    private function cleanText(mixed $v, int $max, string $field): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || mb_strlen($v) > $max) {
            throw new IntegrationException('validation_failed', "$field must be text of at most $max characters.", 422);
        }

        return trim($v);
    }

    private function cleanRef(mixed $v): string
    {
        if (! is_string($v) || ! preg_match('/^[A-Za-z0-9._\/-]{1,64}$/', $v)) {
            throw new IntegrationException('validation_failed', 'hospital_reference must be 1 to 64 letters, digits or . _ / -', 422);
        }

        return $v;
    }

    private function assertKeys(array $in, array $allowed): void
    {
        $extra = array_values(array_diff(array_keys($in), $allowed));
        if ($extra) {
            throw new IntegrationException('validation_failed', 'Unknown field(s) in the request.', 422, ['unknown' => $extra]);
        }
    }
}
