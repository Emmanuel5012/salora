<?php

namespace App\Modules\PatientPortal\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Communication\Services\Notifier;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use App\Modules\PatientPortal\Models\PatientAccount;
use App\Modules\PatientPortal\Models\PatientAccountLink;
use App\Modules\Patients\Models\Patient;
use App\Modules\Platform\Models\Organization;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Modules\Scheduling\Services\AppointmentService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A signed-in patient books one of a hospital's real open times.
 *
 *   unpaid (only when the hospital asks for online payment) -> new -> confirmed | declined;  cancelled | expired
 *
 * Picking a time holds it (schedule_slots.status 'held') so nobody else can take it. The hospital confirms or declines. Matching the booking to a patient record is a
 * separate step by staff, and that is what creates the appointment. Nothing here opens a medical record: see PatientLinkService.
 */
class SlotBookingService
{
    public const OPEN = ['unpaid', 'new', 'confirmed'];

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit, private readonly BookingPaymentService $payments, private readonly AppointmentService $appointments) {}

    /** @return Collection<int, array<string, mixed>> times that can be picked, soonest first. A doctor is named only if they agreed to be listed. */
    public function openSlots(MarketplaceProfile $profile, ?string $providerId = null): Collection
    {
        $this->assertBookable($profile);

        return $this->tenant->runAs($profile->organization_id, function () use ($profile, $providerId) {
            $this->giveBackUnpaid(10);
            $named = $this->namedProviders($profile);
            $slots = $this->pickable($profile);
            if ($providerId !== null) {
                $slots->where('provider_membership_id', $named->search(fn ($p) => $p->id === $providerId) ?: '-');
            }

            return $slots->orderBy('starts_at')->limit(400)->get()->map(fn (ScheduleSlot $s) => ['id' => $s->id, 'starts_at' => $s->starts_at->toIso8601String(), 'ends_at' => $s->ends_at->toIso8601String(),
                'doctor' => $this->doctorName($named[$s->provider_membership_id] ?? null), 'specialty' => ($named[$s->provider_membership_id] ?? null)?->specialty]);
        });
    }

    /** @return array{0: BookingRequest, 1: bool} the booking, and whether it already existed (a repeated tap or a retried request) */
    public function book(PatientAccount $account, MarketplaceProfile $profile, string $slotId, string $serviceId, ?string $note): array
    {
        $this->assertBookable($profile);

        return $this->tenant->runAs($profile->organization_id, fn () => DB::transaction(function () use ($account, $profile, $slotId, $serviceId, $note) {
            PatientAccount::query()->whereKey($account->id)->lockForUpdate()->first();                                     // one booking at a time per account
            if ($same = BookingRequest::query()->where('patient_account_id', $account->id)->where('slot_id', $slotId)->whereIn('status', self::OPEN)->first()) {
                return [$same, true];
            }
            $this->giveBackUnpaid(10);
            $service = ServiceListing::query()->where('profile_id', $profile->id)->where('is_active', true)->find($serviceId)
                ?? throw new MarketplaceException('service_not_found', 'That service is not offered at this facility.', 422);
            $slot = $this->pickable($profile)->find($slotId) ?? throw $this->gone();
            // Across every hospital: this account's own bookings.
            $mine = BookingRequest::withoutGlobalScopes()->where('patient_account_id', $account->id)->whereIn('status', self::OPEN)->where('slot_ends_at', '>', now()->utc())->get();
            if ($mine->count() >= (int) config('salora.patient_portal.max_open_bookings')) {
                throw new MarketplaceException('too_many_bookings', 'You already have '.$mine->count().' bookings open. Cancel one before making another.', 422);
            }
            if ($mine->contains(fn ($b) => $b->slot_starts_at < $slot->ends_at && $b->slot_ends_at > $slot->starts_at)) {
                throw new MarketplaceException('same_time', 'You already have a booking at that time.', 409);
            }
            $held = DB::table('schedule_slots')->where('id', $slot->id)->where('organization_id', $this->tenant->requireId())->where('status', 'open')->update(['status' => 'held', 'updated_at' => now()]);
            if ($held !== 1) {
                throw $this->gone();
            }
            $local = $this->local($profile, $slot->starts_at);
            $price = $service->online_price_minor && $this->payments->available($profile) ? (int) $service->online_price_minor : null;
            $b = new BookingRequest(['profile_id' => $profile->id, 'service_id' => $service->id, 'provider_id' => ($this->namedProviders($profile)[$slot->provider_membership_id] ?? null)?->id,
                'requester_name' => $account->fullName(), 'phone' => $account->phone, 'phone_hash' => $account->phone_hash, 'note' => $note, 'preferred_date' => $local->format('Y-m-d'),
                'preferred_window' => $local->hour < 12 ? 'morning' : ($local->hour < 17 ? 'afternoon' : 'evening'), 'notice_version' => config('salora.marketplace.notice_version')]);
            do {
                $b->reference = 'BK-'.Str::upper(Str::random(8));
            } while (BookingRequest::withoutGlobalScopes()->where('reference', $b->reference)->exists());
            $b->forceFill(['status' => $price ? 'unpaid' : 'new', 'consent_at' => now(), 'patient_account_id' => $account->id, 'slot_id' => $slot->id, 'slot_starts_at' => $slot->starts_at, 'slot_ends_at' => $slot->ends_at,
                'price_minor' => $price, 'pay_before' => $price ? now()->addMinutes((int) config('salora.patient_portal.payment_window_minutes')) : null])->save();
            $this->audit->record('booking_request.created_online', ['entity_type' => 'booking_request', 'entity_id' => $b->id, 'facility_id' => $profile->facility_id]);
            $price || $this->tellStaff($b, 'booking_new', 'A new online booking', 'Open the booking inbox to confirm the time.');

            return [$b->refresh(), false];
        }));
    }

    /** The patient cancels their own booking, up to its start time. */
    public function cancel(PatientAccount $account, string $reference): BookingRequest
    {
        $found = $this->mine($account, $reference);

        return $this->tenant->runAs($found->organization_id, fn () => DB::transaction(function () use ($found) {
            // Appointment first, then booking: the same order as when staff cancel or move the appointment.
            $appointment = $found->appointment_id ? Appointment::query()->whereKey($found->appointment_id)->lockForUpdate()->firstOrFail() : null;
            $b = BookingRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            if (! in_array($b->status, self::OPEN, true) || $b->slot_starts_at->isPast()) {
                throw new MarketplaceException('not_cancellable', 'This booking can no longer be cancelled here. Please call the hospital.', 409);
            }
            if ($b->appointment_id) {
                $appointment ??= Appointment::query()->whereKey($b->appointment_id)->lockForUpdate()->firstOrFail();
                if ($appointment->status !== 'confirmed') {
                    throw new MarketplaceException('not_cancellable', 'This booking can no longer be cancelled here. Please call the hospital.', 409);
                }
            }
            $this->close($b, 'cancelled', 'cancelled_by_patient');
            $appointment && $this->appointments->cancel($appointment, null, 'Cancelled by the patient');
            $this->tellStaff($b, 'booking_cancelled', 'An online booking was cancelled', 'The patient cancelled. The time is open again.');

            return $b->refresh();
        }));
    }

    /**
     * Keeps a booking in step with its appointment, whoever changes it: cancelled ends the booking (money unused goes on the list to be returned), moved carries the
     * new time over. Called for every saved change of an appointment, inside that change's transaction.
     */
    public function followAppointment(Appointment $appointment): void
    {
        $cancelled = $appointment->wasChanged('status') && $appointment->status === 'cancelled';
        $moved = $appointment->wasChanged(['slot_id', 'starts_at']);
        if (! $cancelled && ! $moved) {
            return;
        }
        $b = BookingRequest::query()->where('appointment_id', $appointment->id)->where('status', 'confirmed')->lockForUpdate()->first();
        if (! $b) {
            return;
        }
        if ($cancelled) {
            $this->close($b, 'cancelled', 'appointment_cancelled');

            return;
        }
        $b->forceFill(['slot_id' => $appointment->slot_id, 'slot_starts_at' => $appointment->starts_at, 'slot_ends_at' => $appointment->ends_at, 'confirmed_for' => $appointment->starts_at])->save();
    }

    /** Ends a booking: the time is given back and anything paid is marked to be returned. Runs inside the caller's transaction and tenant. */
    public function close(BookingRequest $b, string $status, string $why): void
    {
        $b->status = $status;
        $b->pay_before = null;
        $b->save();
        // Once there is an appointment, the time belongs to it and is given back when IT is cancelled. By then this booking's first slot may be held for someone else.
        $b->slot_id && ! $b->appointment_id && DB::table('schedule_slots')->where('id', $b->slot_id)->where('organization_id', $b->organization_id)->where('status', 'held')->update(['status' => 'open', 'updated_at' => now()]);
        $this->payments->releaseMoney($b, $why);
    }

    /** Staff say which patient record this confirmed booking belongs to. Creates the appointment. Allowed after the start time: people are matched at the desk. */
    public function attach(string $bookingId, string $patientId, User $actor): BookingRequest
    {
        return DB::transaction(function () use ($bookingId, $patientId, $actor) {
            $b = BookingRequest::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            if (! $b->slot_id || $b->status !== 'confirmed') {
                throw new MarketplaceException('not_confirmed', 'Confirm the booking first.', 409);
            }
            if ($b->appointment_id) {
                throw new MarketplaceException('already_attached', 'This booking already has an appointment.', 409);
            }
            $patient = Patient::query()->where('status', 'active')->find($patientId) ?? throw new MarketplaceException('patient_not_found', 'Patient not found or not active.', 404);
            $linked = PatientAccountLink::query()->where('patient_account_id', $b->patient_account_id)->value('patient_id');
            if ($linked && $linked !== $patient->id) {
                throw new MarketplaceException('linked_to_other', 'This person\'s app is already connected to a different patient record here. Use that record, or disconnect it first.', 409);
            }
            $appointment = $this->appointments->bookHeldSlot($b->slot_id, $patient->id, $actor, ServiceListing::query()->whereKey($b->service_id)->value('name'));
            $b->appointment_id = $appointment->id;
            $b->save();
            $this->payments->adopt($b, $patient->id, $appointment->facility_id, $actor);
            $this->audit->record('booking_request.attached', ['entity_type' => 'booking_request', 'entity_id' => $b->id, 'facility_id' => $appointment->facility_id, 'changes' => ['appointment_id' => $appointment->id, 'patient_id' => $patient->id]]);

            return $b->refresh();
        });
    }

    /** Scheduled: unpaid bookings past their time, and bookings nobody answered before the time came. @return int bookings closed */
    public function expire(): int
    {
        $n = 0;
        $due = BookingRequest::withoutGlobalScopes()->whereNotNull('slot_id')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('status', 'unpaid')->where('pay_before', '<', now()))
            ->orWhere(fn ($w) => $w->where('status', 'new')->where('slot_starts_at', '<', now()->utc())))->limit(500)->get();
        foreach ($due as $row) {
            try {
                $row->status === 'unpaid' && $this->payments->check($row);                 // a payment may have gone through without anyone coming back to say so
                $n += $this->expireOne($row) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);                                                                 // the provider cannot be reached: try again next time
            }
        }

        return $n;
    }

    private function expireOne(BookingRequest $row): bool
    {
        return $this->tenant->runAs($row->organization_id, fn () => DB::transaction(function () use ($row) {
            $b = BookingRequest::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $over = ($b->status === 'unpaid' && $b->pay_before?->isPast()) || ($b->status === 'new' && $b->slot_starts_at->isPast());
            $over && $this->close($b, 'expired', $b->status === 'unpaid' ? 'not_paid_in_time' : 'not_answered');

            return $over;
        }));
    }

    /** Backstop for when the scheduler is not running: unpaid bookings of this hospital that are well past their time give the slot back. */
    private function giveBackUnpaid(int $graceMinutes): void
    {
        BookingRequest::query()->whereNotNull('slot_id')->where('status', 'unpaid')->where('pay_before', '<', now()->subMinutes($graceMinutes))->limit(20)->get()->each(fn ($b) => $this->expireOne($b));
    }

    /**
     * For staff: the set times that are booked but have no appointment yet, soonest first. One from yesterday is still there, because people are also matched at the desk.
     *
     * @param  array<int, string>|null  $facilityIds  null for someone who works everywhere
     * @return Collection<int, array<string, mixed>>
     */
    public function waiting(?array $facilityIds, bool $names, bool $contact): Collection
    {
        $rows = BookingRequest::query()->whereNotNull('slot_id')->whereNull('appointment_id')->whereIn('status', self::OPEN)->where('slot_starts_at', '>', now()->utc()->subDay())
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('profile_id', MarketplaceProfile::query()->whereIn('facility_id', $facilityIds)->select('id')))
            ->orderBy('slot_starts_at')->limit(200)->get();
        $services = ServiceListing::query()->whereIn('id', $rows->pluck('service_id'))->pluck('name', 'id');
        $people = $contact ? PatientAccount::query()->whereIn('id', $rows->pluck('patient_account_id'))->get()->keyBy('id') : collect();

        return $rows->map(fn (BookingRequest $b) => ['id' => $b->id, 'reference' => $b->reference, 'status' => $b->status, 'starts_at' => $b->slot_starts_at->toIso8601String(), 'ends_at' => $b->slot_ends_at?->toIso8601String(),
            'name' => $names ? $b->requester_name : null, 'service' => $services[$b->service_id] ?? null, 'note' => $names ? $b->note : null, 'created_at' => $b->created_at->toIso8601String()]
            + ($contact ? ['phone' => $b->phone, 'date_of_birth' => $people[$b->patient_account_id]?->date_of_birth ?? null, 'sex' => $people[$b->patient_account_id]?->sex ?? null, 'price_minor' => $b->price_minor,
                'paid' => $b->price_minor !== null && $this->payments->current($b->id)?->status === 'succeeded'] : []))->values();
    }

    public function mine(PatientAccount $account, string $reference): BookingRequest
    {
        return BookingRequest::withoutGlobalScopes()->where('patient_account_id', $account->id)->where('reference', $reference)->firstOrFail();
    }

    /** Tells the people who handle the booking inbox. There is no signed-in staff member here, so the role scope is set by hand. */
    public function tellStaff(BookingRequest $b, string $kind, string $title, string $body): void
    {
        $facilityId = MarketplaceProfile::query()->whereKey($b->profile_id)->value('facility_id');
        $registrar = app(\Spatie\Permission\PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($b->organization_id);
        try {
            Notifier::safely(fn () => app(Notifier::class)->toPermission('appointments.manage', $facilityId, $kind, $title, $body, 'booking_request', $b->id));
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    /**
     * What the patient sees. Once there is an appointment, that is the truth: staff may have moved or cancelled it.
     *
     * @return array<string, mixed>
     */
    public function present(BookingRequest $row): array
    {
        return $this->tenant->runAs($row->organization_id, function () use ($row) {
            $b = $row;
            $profile = MarketplaceProfile::query()->find($b->profile_id);
            $appointment = $b->appointment_id ? Appointment::query()->find($b->appointment_id) : null;
            $status = $appointment && $b->status === 'confirmed' ? $appointment->status : $b->status;
            $starts = $appointment?->starts_at ?? $b->slot_starts_at;
            $ends = $appointment?->ends_at ?? $b->slot_ends_at;
            $membership = $appointment?->provider_membership_id ?? ScheduleSlot::query()->whereKey($b->slot_id)->value('provider_membership_id');
            $doctor = $profile ? ($this->namedProviders($profile)[$membership] ?? null) : null;
            $payment = $this->payments->current($b->id);

            return ['kind' => 'booking', 'reference' => $b->reference, 'status' => $status, 'starts_at' => $starts?->toIso8601String(), 'ends_at' => $ends?->toIso8601String(),
                'hospital' => ['name' => $profile?->display_name, 'slug' => $profile?->slug, 'phone' => $profile?->phone, 'address' => implode(', ', array_filter([$profile?->address_line, $profile?->city, $profile?->state]))],
                'service' => ServiceListing::query()->whereKey($b->service_id)->value('name'), 'doctor' => $this->doctorName($doctor), 'message' => $b->decision_note,
                'can_cancel' => in_array($b->status, self::OPEN, true) && in_array($status, self::OPEN, true) && $starts !== null && $starts->isFuture(),
                'payment' => ['amount_minor' => $b->price_minor, 'currency' => 'NGN', 'pay_before' => $b->status === 'unpaid' ? $b->pay_before?->toIso8601String() : null,
                    'status' => $b->price_minor === null ? 'at_hospital' : match ($payment?->status) { 'succeeded' => 'paid', 'refund_due' => 'refund_due', 'refunded' => 'refunded', 'needs_review' => 'checking', default => 'unpaid' }],
                'created_at' => $b->created_at->toIso8601String()];
        });
    }

    // ---------------------------------------------------------------- internals

    private function assertBookable(MarketplaceProfile $profile): void
    {
        if (! $profile->online_booking) {
            throw new MarketplaceException('not_bookable', 'This hospital does not take online bookings for set times. Please call them.', 422);
        }
    }

    /** Open times of the hospital that are far enough ahead, not too far, and belong to someone who still works there. */
    private function pickable(MarketplaceProfile $profile)
    {
        $c = config('salora.patient_portal');

        return ScheduleSlot::query()->where('facility_id', $profile->facility_id)->where('status', 'open')
            ->where('starts_at', '>', now()->utc()->addMinutes((int) $c['min_lead_minutes']))->where('starts_at', '<', now()->utc()->addDays((int) $c['max_days_ahead']))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('organization_memberships')->whereColumn('organization_memberships.id', 'schedule_slots.provider_membership_id')->where('organization_memberships.status', 'active'));
    }

    /** @return Collection<string, MarketplaceProvider> listed doctors who agreed to be shown, by staff membership */
    private function namedProviders(MarketplaceProfile $profile): Collection
    {
        return MarketplaceProvider::query()->where('profile_id', $profile->id)->where('is_active', true)->where('consent_recorded', true)->whereNotNull('membership_id')->get()->keyBy('membership_id');
    }

    private function doctorName(?MarketplaceProvider $p): ?string
    {
        return $p ? trim($p->title.' '.$p->full_name) : null;
    }

    private function local(MarketplaceProfile $profile, $moment): CarbonImmutable
    {
        $tz = Facility::query()->whereKey($profile->facility_id)->value('timezone') ?: Organization::query()->whereKey($profile->organization_id)->value('timezone') ?: 'Africa/Lagos';

        return CarbonImmutable::parse($moment)->setTimezone($tz);
    }

    private function gone(): MarketplaceException
    {
        return new MarketplaceException('slot_unavailable', 'That time has just been taken. Please pick another.', 409);
    }
}
