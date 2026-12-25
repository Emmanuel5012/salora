<?php

namespace App\Modules\Scheduling\Services;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Platform\Models\Organization;
use App\Modules\Scheduling\Exceptions\SchedulingException;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\AppointmentHistory;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Models\QueueEntry;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Modules\Scheduling\Models\WaitlistEntry;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AppointmentService
{
    /** Allowed status changes. Anything else is rejected, so history always tells a coherent story. */
    private const TRANSITIONS = [
        'requested' => ['confirmed', 'cancelled'],
        'confirmed' => ['checked_in', 'cancelled', 'no_show'],
        'checked_in' => ['in_progress', 'cancelled'],
        'in_progress' => ['completed'],
        'completed' => [], 'cancelled' => [], 'no_show' => [],
    ];

    public const NO_SHOW_GRACE_MINUTES = 15;

    public function __construct(private readonly TenantContext $tenant) {}

    /** Book a concrete slot. The slot's facility, provider and times are authoritative (never the client's). */
    public function bookSlot(string $slotId, string $patientId, User $actor, ?string $reason = null, string $type = 'scheduled'): Appointment
    {
        return DB::transaction(function () use ($slotId, $patientId, $actor, $reason, $type) {
            $slot = ScheduleSlot::query()->findOrFail($slotId);
            $this->assertPatientFree($patientId, $slot->starts_at, $slot->ends_at);

            $appointment = new Appointment([
                'facility_id' => $slot->facility_id, 'patient_id' => $patientId, 'provider_membership_id' => $slot->provider_membership_id,
                'slot_id' => $slot->id, 'type' => $type, 'status' => 'confirmed', 'starts_at' => $slot->starts_at,
                'ends_at' => $slot->ends_at, 'reason' => $reason, 'created_by' => $actor->id,
            ]);
            $appointment->save();
            $this->claimSlot($slot->id, $appointment->id);
            $this->log($appointment, null, 'confirmed', $actor, 'Booked');

            return $appointment;
        });
    }

    /** Turns a time held for an online booking into an appointment, once staff know which patient it is for. Allowed after the start time: people are matched at the desk. */
    public function bookHeldSlot(string $slotId, string $patientId, User $actor, ?string $reason = null): Appointment
    {
        return DB::transaction(function () use ($slotId, $patientId, $actor, $reason) {
            $slot = ScheduleSlot::query()->findOrFail($slotId);
            $this->assertPatientFree($patientId, $slot->starts_at, $slot->ends_at);
            $appointment = new Appointment(['facility_id' => $slot->facility_id, 'patient_id' => $patientId, 'provider_membership_id' => $slot->provider_membership_id, 'slot_id' => $slot->id,
                'type' => 'scheduled', 'status' => 'confirmed', 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'reason' => $reason, 'created_by' => $actor->id]);
            $appointment->save();
            $taken = DB::table('schedule_slots')->where('id', $slot->id)->where('organization_id', $this->tenant->requireId())->where('status', 'held')
                ->update(['status' => 'booked', 'appointment_id' => $appointment->id, 'updated_at' => now()]);
            if ($taken !== 1) {
                throw SchedulingException::slotUnavailable();
            }
            $this->log($appointment, null, 'confirmed', $actor, 'Booked online');

            return $appointment;
        });
    }

    /** A patient asks for a time; staff confirm or decline later (request-based flow). */
    public function request(string $facilityId, string $patientId, CarbonImmutable $preferredAt, User $actor, ?string $reason): Appointment
    {
        return DB::transaction(function () use ($facilityId, $patientId, $preferredAt, $actor, $reason) {
            $appointment = new Appointment(['facility_id' => $facilityId, 'patient_id' => $patientId, 'type' => 'scheduled',
                'status' => 'requested', 'starts_at' => $preferredAt, 'reason' => $reason, 'created_by' => $actor->id]);
            $appointment->save();
            $this->log($appointment, null, 'requested', $actor, 'Requested');

            return $appointment;
        });
    }

    public function confirm(Appointment $appointment, User $actor, ?string $slotId = null): Appointment
    {
        return DB::transaction(function () use ($appointment, $actor, $slotId) {
            $this->assertTransition($appointment, 'confirmed');
            if ($slotId) {
                $slot = ScheduleSlot::query()->findOrFail($slotId);
                abort_unless($slot->facility_id === $appointment->facility_id, 422, 'The slot belongs to another facility.');
                $this->assertPatientFree($appointment->patient_id, $slot->starts_at, $slot->ends_at, $appointment->id);
                $this->claimSlot($slot->id, $appointment->id);
                $appointment->fill(['slot_id' => $slot->id, 'provider_membership_id' => $slot->provider_membership_id,
                    'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at]);
            }
            $this->move($appointment, 'confirmed', $actor, 'Confirmed');

            return $appointment;
        });
    }

    /**
     * Moves a booking to another open slot, atomically: if the new slot is gone the original booking is untouched.
     * A reason is required and written, with the old and new times, to the appointment's history. The freed slot is offered to the waiting list, as on cancellation.
     */
    public function reschedule(Appointment $appointment, string $newSlotId, User $actor, string $reason): Appointment
    {
        return DB::transaction(function () use ($appointment, $newSlotId, $actor, $reason) {
            $appointment = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($appointment->status, ['requested', 'confirmed'], true)) {
                throw SchedulingException::invalidTransition($appointment->status, 'rescheduled');
            }
            if ($appointment->slot_id === $newSlotId) {
                throw new SchedulingException('same_slot', 'The appointment is already in that slot. Choose a different one.', 422);
            }
            if ($appointment->slot_id && $appointment->starts_at->addMinutes(self::NO_SHOW_GRACE_MINUTES)->isPast()) {
                throw new SchedulingException('already_started', 'This appointment time has passed. Mark it as a no-show and book a new appointment instead.', 422);
            }
            $max = config('salora.scheduling.max_reschedules');
            if ($max !== null && $appointment->reschedule_count >= (int) $max) {
                throw new SchedulingException('reschedule_limit', "This appointment has already been moved {$appointment->reschedule_count} times. Cancel it and book again.", 422);
            }
            $slot = ScheduleSlot::query()->findOrFail($newSlotId);
            abort_unless($slot->facility_id === $appointment->facility_id, 422, 'The slot belongs to another facility.');
            $this->assertPatientFree($appointment->patient_id, $slot->starts_at, $slot->ends_at, $appointment->id);

            // Release the old slot, then claim the new one. Both happen in ONE transaction: if the new slot is
            // gone, claimSlot throws and the release is rolled back, so the original booking is untouched.
            $oldSlotId = $appointment->slot_id;
            $oldStart = $appointment->starts_at;
            if ($oldSlotId) {
                $this->releaseSlot($oldSlotId, $appointment->id);
            }
            $this->claimSlot($slot->id, $appointment->id);
            $previousStatus = $appointment->status;
            $appointment->fill(['slot_id' => $slot->id, 'provider_membership_id' => $slot->provider_membership_id,
                'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'status' => 'confirmed']);
            $appointment->reschedule_count = (int) $appointment->reschedule_count + 1;
            $appointment->save();
            $when = fn ($t) => $t?->utc()->format('Y-m-d H:i').' UTC';
            $this->log($appointment, $previousStatus, 'confirmed', $actor, mb_substr('Rescheduled '.($oldSlotId ? 'from '.$when($oldStart).' ' : '').'to '.$when($slot->starts_at).': '.$reason, 0, 500));
            $oldSlotId && $this->offerToWaitlist(ScheduleSlot::query()->find($oldSlotId));
            // The patient is told the new time (no reason, no clinic detail: SMS and email are not private). A failure to queue never undoes the move.
            \App\Modules\Communication\Services\Notifier::safely(function () use ($appointment, $slot, $actor) {
                $patient = \App\Modules\Patients\Models\Patient::query()->find($appointment->patient_id);
                $patient && app(\App\Modules\Communication\Services\MessagingService::class)->toPatient($patient, 'appointment_rescheduled', 'Your appointment has moved',
                    'Your appointment has been moved to '.$slot->starts_at->utc()->format('D j M Y, H:i').' UTC. Please call the facility if this time does not suit you.', 'transactional', 'self', 'appointment', $appointment->id, $actor,
                    "appt-resched:{$appointment->id}:{$appointment->reschedule_count}");
            });

            return $appointment;
        });
    }

    /** $actor is null when the patient cancels from their own account. */
    public function cancel(Appointment $appointment, ?User $actor, string $reason): Appointment
    {
        return DB::transaction(function () use ($appointment, $actor, $reason) {
            $this->assertTransition($appointment, 'cancelled');
            $freed = $appointment->slot_id;
            $appointment->cancel_reason = $reason;
            $this->move($appointment, 'cancelled', $actor, $reason);
            if ($freed) {
                $this->releaseSlot($freed, $appointment->id);
                $this->offerToWaitlist(ScheduleSlot::query()->find($freed));
            }

            return $appointment;
        });
    }

    public function markNoShow(Appointment $appointment, User $actor): Appointment
    {
        return DB::transaction(function () use ($appointment, $actor) {
            $this->assertTransition($appointment, 'no_show');
            if ($appointment->starts_at->addMinutes(self::NO_SHOW_GRACE_MINUTES)->isFuture()) {
                throw new SchedulingException('too_early', 'An appointment can only be marked no-show after its start time plus the grace period.', 422);
            }
            $this->move($appointment, 'no_show', $actor, 'Did not attend');

            return $appointment;
        });
    }

    public function checkIn(Appointment $appointment, Queue $queue, User $actor, string $priority = 'normal'): QueueEntry
    {
        return DB::transaction(function () use ($appointment, $queue, $actor, $priority) {
            $appointment = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();   // two devices checking in the same appointment must not both succeed
            abort_unless($queue->facility_id === $appointment->facility_id && $queue->status === 'open', 422, 'Choose an open queue at the appointment facility.');
            $this->assertTransition($appointment, 'checked_in');
            if ($this->localDate($appointment->facility_id, $appointment->starts_at) !== $this->localDate($appointment->facility_id, now())) {
                throw new SchedulingException('not_today', 'Check-in is only possible on the day of the appointment.', 422);
            }
            $appointment->checked_in_at = now();
            $this->move($appointment, 'checked_in', $actor, 'Checked in');

            return $this->enqueue($queue, $appointment->patient_id, $appointment->id, $priority);
        });
    }

    /** Walk-in: no prior booking. Creates the visit record and the queue ticket together. */
    public function walkIn(Queue $queue, string $patientId, User $actor, ?string $reason, string $priority = 'normal'): QueueEntry
    {
        return DB::transaction(function () use ($queue, $patientId, $actor, $reason, $priority) {
            abort_unless($queue->status === 'open', 422, 'The queue is closed.');
            $appointment = new Appointment(['facility_id' => $queue->facility_id, 'department_id' => $queue->department_id, 'patient_id' => $patientId,
                'type' => 'walk_in', 'status' => 'checked_in', 'starts_at' => now(), 'checked_in_at' => now(), 'reason' => $reason, 'created_by' => $actor->id]);
            $appointment->save();
            $this->log($appointment, null, 'checked_in', $actor, 'Walk-in');

            return $this->enqueue($queue, $patientId, $appointment->id, $priority);
        });
    }

    public function advanceEntry(QueueEntry $entry, string $action, User $actor): QueueEntry
    {
        return DB::transaction(function () use ($entry, $action, $actor) {
            $appointment = $entry->appointment_id ? Appointment::query()->find($entry->appointment_id) : null;
            $rules = ['call' => ['waiting', 'called'], 'start' => ['called', 'in_service'], 'complete' => ['in_service', 'completed'],
                'leave' => ['waiting', 'left']];
            [$from, $to] = $rules[$action];
            if ($action === 'start' && $entry->status === 'waiting') {
                $from = 'waiting';   // staff may start a patient without a separate call step
            }
            if ($entry->status !== $from) {
                throw new SchedulingException('invalid_transition', "A queue entry in '{$entry->status}' cannot '{$action}'.", 422);
            }
            $entry->status = $to;
            match ($action) {
                'call' => $entry->called_at = now(),
                'start' => $entry->started_at = now(),
                'complete' => $entry->completed_at = now(),
                default => null,
            };
            $entry->save();

            if ($appointment) {
                match ($action) {
                    'start' => $this->move($appointment, 'in_progress', $actor, 'Consultation started'),
                    'complete' => $this->move($appointment, 'completed', $actor, 'Consultation completed'),
                    'leave' => $this->move($appointment, 'cancelled', $actor, 'Left before being seen'),
                    default => null,
                };
            }

            return $entry;
        });
    }

    // ---------------------------------------------------------------- internals

    /** Atomic "take the slot if (and only if) it is still open". Zero rows updated = someone else got it. */
    private function claimSlot(string $slotId, string $appointmentId): void
    {
        $claimed = DB::table('schedule_slots')
            ->where('id', $slotId)->where('organization_id', $this->tenant->requireId())
            ->where('status', 'open')->where('starts_at', '>', now()->utc())
            ->update(['status' => 'booked', 'appointment_id' => $appointmentId, 'updated_at' => now()]);

        if ($claimed !== 1) {
            throw SchedulingException::slotUnavailable();
        }
    }

    private function releaseSlot(string $slotId, string $appointmentId): void
    {
        DB::table('schedule_slots')->where('id', $slotId)->where('appointment_id', $appointmentId)
            ->update(['status' => 'open', 'appointment_id' => null, 'updated_at' => now()]);
    }

    private function assertPatientFree(string $patientId, $startsAt, $endsAt, ?string $exceptAppointmentId = null): void
    {
        $clash = Appointment::query()
            ->where('patient_id', $patientId)->whereIn('status', ['requested', 'confirmed', 'checked_in', 'in_progress'])
            ->whereNotNull('ends_at')->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)
            ->when($exceptAppointmentId, fn ($q) => $q->where('id', '!=', $exceptAppointmentId))->exists();

        if ($clash) {
            throw new SchedulingException('patient_double_booked', 'The patient already has an appointment at that time.', 409);
        }
    }

    private function assertTransition(Appointment $appointment, string $to): void
    {
        if (! in_array($to, self::TRANSITIONS[$appointment->status] ?? [], true)) {
            throw SchedulingException::invalidTransition($appointment->status, $to);
        }
    }

    private function move(Appointment $appointment, string $to, ?User $actor, ?string $note): void
    {
        $this->assertTransition($appointment, $to);
        $from = $appointment->status;
        $appointment->status = $to;
        $appointment->save();
        $this->log($appointment, $from, $to, $actor, $note);
    }

    private function log(Appointment $appointment, ?string $from, string $to, ?User $actor, ?string $note): void
    {
        AppointmentHistory::query()->create(['appointment_id' => $appointment->id, 'from_status' => $from, 'to_status' => $to,
            'actor_user_id' => $actor?->id, 'note' => $note]);
    }

    private function enqueue(Queue $queue, string $patientId, string $appointmentId, string $priority): QueueEntry
    {
        // Serialise ticket numbering per queue.
        Queue::query()->whereKey($queue->id)->lockForUpdate()->first();
        $date = $this->localDate($queue->facility_id, now());
        $ticket = (int) QueueEntry::query()->where('queue_id', $queue->id)->where('queue_date', $date)->max('ticket_number') + 1;

        return QueueEntry::query()->create(['queue_id' => $queue->id, 'patient_id' => $patientId, 'appointment_id' => $appointmentId,
            'queue_date' => $date, 'ticket_number' => $ticket, 'priority' => $priority, 'status' => 'waiting', 'joined_at' => now()]);
    }

    public function localDate(string $facilityId, $moment): string
    {
        $facility = Facility::query()->find($facilityId);
        $tz = $facility?->timezone ?: Organization::query()->find($this->tenant->requireId())->timezone;

        return CarbonImmutable::parse($moment)->setTimezone($tz)->format('Y-m-d');
    }

    /** A cancelled slot is OFFERED to the first matching waiting patient; nobody is booked automatically. */
    private function offerToWaitlist(?ScheduleSlot $slot): void
    {
        if (! $slot || $slot->starts_at->isPast()) {
            return;
        }
        $entry = WaitlistEntry::query()->where('facility_id', $slot->facility_id)->where('status', 'waiting')
            ->where(fn ($q) => $q->whereNull('provider_membership_id')->orWhere('provider_membership_id', $slot->provider_membership_id))
            ->where(fn ($q) => $q->whereNull('earliest_at')->orWhere('earliest_at', '<=', $slot->starts_at))
            ->where(fn ($q) => $q->whereNull('latest_at')->orWhere('latest_at', '>=', $slot->starts_at))
            ->orderBy('created_at')->first();
        $entry?->forceFill(['status' => 'offered', 'offered_slot_id' => $slot->id, 'offered_at' => now()])->save();
    }
}
