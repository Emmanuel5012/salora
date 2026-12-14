<?php

namespace App\Modules\Communication\Services;

use App\Models\User;
use App\Modules\Communication\Models\OutboundMessage;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientConsent;
use App\Modules\Patients\Models\PatientContact;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Queues email and SMS to patients and staff. Nothing is sent here: a message is written to the outbox and a worker delivers it (MessageDispatcher).
 *
 *  - purpose `transactional` (an appointment changed, a result is ready): goes to the patient's own contact.
 *  - purpose `marketing`: only with a granted, not revoked `marketing` consent.
 *  - `next_of_kin` contacts are used only when the caller asks for them explicitly, and the text must be written by the caller: this class adds nothing.
 * A message that cannot go (no contact, no consent) is still recorded, as `skipped` with the reason, so the gap is visible. Message text should not
 * carry clinical detail: SMS and email are not private.
 */
class MessagingService
{
    /** @return array<int, OutboundMessage> one per channel tried */
    public function toPatient(Patient $patient, string $kind, string $subject, string $body, string $purpose = 'transactional', string $contactKind = 'self', ?string $entityType = null, ?string $entityId = null,
        ?User $by = null, ?string $dedupeKey = null): array
    {
        $contacts = PatientContact::query()->where('patient_id', $patient->id)->where('kind', $contactKind)->orderByDesc('is_primary')->get();
        $phone = $contacts->first(fn ($c) => ! empty($c->phone))?->phone;
        $email = $contacts->first(fn ($c) => ! empty($c->email))?->email;
        $skip = $this->consentProblem($patient, $purpose);

        $out = [];
        foreach (['sms' => $phone, 'email' => $email] as $channel => $address) {
            $reason = $skip ?? ($address ? null : "no {$channel} contact on record");
            $out[] = $this->enqueue($channel, (string) ($address ?? ''), $subject, $body, $purpose, $kind, $patient->id, $entityType, $entityId, $by, $dedupeKey ? "{$dedupeKey}:{$channel}" : null, $reason);
        }

        return array_values(array_filter($out));
    }

    public function toAddress(string $channel, string $address, string $kind, string $subject, string $body, string $purpose = 'staff', ?User $by = null, ?string $dedupeKey = null): ?OutboundMessage
    {
        return $this->enqueue($channel, $address, $subject, $body, $purpose, $kind, null, null, null, $by, $dedupeKey, null);
    }

    private function consentProblem(Patient $patient, string $purpose): ?string
    {
        if ($purpose !== 'marketing') {
            return null;
        }
        $consent = PatientConsent::query()->where('patient_id', $patient->id)->where('type', 'marketing')->orderByDesc('id')->first();

        return ($consent && $consent->granted && $consent->revoked_at === null) ? null : 'no marketing consent';
    }

    private function enqueue(string $channel, string $recipient, string $subject, string $body, string $purpose, string $kind, ?string $patientId, ?string $entityType, ?string $entityId,
        ?User $by, ?string $dedupeKey, ?string $skipReason): ?OutboundMessage
    {
        try {
            return OutboundMessage::query()->create(['channel' => $channel, 'recipient' => $recipient, 'subject' => mb_substr($subject, 0, 200), 'body' => $body, 'purpose' => $purpose, 'kind' => $kind,
                'patient_id' => $patientId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'dedupe_key' => $dedupeKey, 'status' => $skipReason ? 'skipped' : 'queued',
                'skip_reason' => $skipReason, 'send_after' => now(), 'created_by' => $by?->id]);
        } catch (UniqueConstraintViolationException) {
            return null;   // the same message was already queued (a retried request must not text a patient twice)
        }
    }
}
