<?php

namespace App\Modules\PatientPortal\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Contracts\BookingCheckout;
use App\Modules\Finance\Contracts\GatewayEvent;
use App\Modules\Finance\Contracts\PaymentGateway;
use App\Modules\Finance\Services\DepositService;
use App\Modules\Finance\Services\LedgerService;
use App\Modules\Marketplace\Exceptions\MarketplaceException;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\PatientPortal\Models\BookingPayment;
use App\Modules\PatientPortal\Models\PatientAccount;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money paid online with a booking.
 *  - It goes to the hospital's own account at the provider (marketplace_profiles.settlement_account, set by the platform), not to the platform.
 *  - Paid is decided by asking the provider (verify), never by the browser coming back or by what a callback says.
 *  - In the hospital's books it is money held for a patient (2200) from the moment it arrives; when the booking is matched to a patient record it becomes that
 *    patient's deposit, ready to be used on their bill.
 *  - If the booking does not go ahead the payment becomes `refund_due`. Salora does not send money back: a person does, at the provider, and records it here.
 */
class BookingPaymentService
{
    public function __construct(private readonly TenantContext $tenant, private readonly LedgerService $ledger, private readonly DepositService $deposits, private readonly AuditLogger $audit) {}

    private function gateway(?string $name = null): ?BookingCheckout
    {
        $name ??= config('salora.finance.gateway');
        $class = $name ? config("salora.finance.gateways.{$name}") : null;
        $gateway = $class ? app($class) : null;

        return $gateway instanceof BookingCheckout && $gateway->ready() ? $gateway : null;
    }

    /** Can this hospital be paid online today? */
    public function available(MarketplaceProfile $profile): bool
    {
        return filled($profile->settlement_account) && $this->gateway() !== null;
    }

    /** The payment page for a booking that is waiting to be paid. Asking twice gives the same page. */
    public function start(BookingRequest $booking, PatientAccount $account): string
    {
        return $this->tenant->runAs($booking->organization_id, function () use ($booking, $account) {
            $booking = $this->check($booking);                                       // they may have paid already in another window
            if ($booking->status !== 'unpaid' || $booking->pay_before?->isPast()) {
                throw new MarketplaceException('nothing_to_pay', 'This booking is not waiting for a payment.', 409);
            }
            $gateway = $this->gateway();
            $profile = MarketplaceProfile::query()->listed()->find($booking->profile_id)          // no money for a hospital that has been taken off the marketplace
                ?? throw new MarketplaceException('payment_unavailable', 'This hospital is not taking online payments right now. Please call them.', 503);
            if (! $gateway || blank($profile->settlement_account)) {
                throw new MarketplaceException('payment_unavailable', 'Online payment is not available for this hospital right now.', 503);
            }
            $open = BookingPayment::query()->where('booking_request_id', $booking->id)->where('status', 'pending')->where('gateway', $gateway->name())->whereNotNull('checkout_url')->latest('id')->first();
            if ($open) {
                return $open->checkout_url;
            }
            $payment = new BookingPayment(['booking_request_id' => $booking->id, 'gateway' => $gateway->name(), 'reference' => 'SALB-'.Str::upper(Str::random(20)), 'amount_minor' => $booking->price_minor, 'currency' => 'NGN']);
            $payment->status = 'pending';
            $payment->save();                                                        // saved first: a payment can never exist at the provider without a row here
            $site = rtrim((string) config('salora.patient_portal.site_url'), '/');
            $url = $gateway->checkout($payment->reference, $payment->amount_minor, $payment->currency, $account->email, $profile->settlement_account, $site === '' ? null : "{$site}/account/bookings/{$booking->reference}");
            $payment->forceFill(['checkout_url' => $url])->save();

            return $url;
        });
    }

    /** Ask the provider about every unfinished payment of this booking, and return the booking as it now is. */
    public function check(BookingRequest $booking): BookingRequest
    {
        return $this->tenant->runAs($booking->organization_id, function () use ($booking) {
            foreach (BookingPayment::query()->where('booking_request_id', $booking->id)->whereIn('status', ['pending', 'failed'])->get() as $p) {
                if ($event = $this->gateway($p->gateway)?->verify($p->reference)) {
                    $this->settle($p->id, $event);
                }
            }

            return BookingRequest::query()->findOrFail($booking->id);
        });
    }

    /**
     * Scheduled: payment pages can stay open after a booking has ended. For a week, ask the provider about those payments, so money that arrives late is found and
     * listed to be returned even if no callback reached us. @return int payments that turned out to be paid
     */
    public function findLatePayments(): int
    {
        $found = 0;
        $open = BookingPayment::withoutGlobalScopes()->whereIn('status', ['pending', 'failed'])->where('created_at', '>', now()->subDays(7))
            ->whereIn('booking_request_id', BookingRequest::withoutGlobalScopes()->whereNotNull('slot_id')->where('status', '!=', 'unpaid')->select('id'))->orderBy('id')->limit(500)->get();
        foreach ($open as $p) {
            try {
                $event = $this->gateway($p->gateway)?->verify($p->reference);
                $event && $this->tenant->runAs($p->organization_id, fn () => $this->settle($p->id, $event)) === 'needs_review' && $found++;
            } catch (\Throwable $e) {
                report($e);                                                          // the provider cannot be reached: try again next time
            }
        }

        return $found;
    }

    /** A callback for a booking payment. The signature is checked first; then the provider is asked, and only its answer counts. */
    public function handleWebhook(string $gatewayName, string $rawBody, array $headers): string
    {
        $gateway = config('salora.finance.gateway') === $gatewayName ? $this->gateway($gatewayName) : null;
        if (! $gateway instanceof PaymentGateway) {
            return 'ignored';
        }
        $reference = $gateway->parseWebhook($rawBody, $headers)->reference;
        $payment = $reference === '' ? null : BookingPayment::withoutGlobalScopes()->where('reference', $reference)->where('gateway', $gatewayName)->first();
        if (! $payment || ! ($event = $gateway->verify($reference))) {
            return 'ignored';
        }

        return $this->tenant->runAs($payment->organization_id, fn () => $this->settle($payment->id, $event));
    }

    private function settle(string $paymentId, GatewayEvent $event): string
    {
        return DB::transaction(function () use ($paymentId, $event) {
            $bookingId = BookingPayment::query()->whereKey($paymentId)->value('booking_request_id');
            $booking = BookingRequest::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();          // lock order: booking, then payment
            $p = BookingPayment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['pending', 'failed'], true)) {
                return 'duplicate';
            }
            $p->gateway_event_id = mb_substr($event->eventId, 0, 100);
            $p->completed_at = now();
            if ($event->status !== 'success') {
                $p->status = 'failed';
                $p->save();

                return 'failed';
            }
            if ($event->amountMinor !== $p->amount_minor || $event->currency !== $p->currency) {
                $p->status = 'needs_review';
                $p->note = 'amount_or_currency_mismatch';
                $p->save();
                $this->audit->record('booking_payment.needs_review', ['entity_type' => 'booking_payment', 'entity_id' => $p->id]);

                return 'needs_review';
            }
            $facilityId = MarketplaceProfile::query()->whereKey($booking->profile_id)->value('facility_id');
            $this->ledger->post('booking_payment', $p->id, "booking_payment:{$p->id}", "Online payment for booking {$booking->reference}", [[LedgerService::cashAccountFor('gateway'), 'debit', $p->amount_minor], [LedgerService::DEPOSITS, 'credit', $p->amount_minor]], $facilityId, null);
            $p->in_ledger = true;
            if ($booking->status === 'unpaid') {
                $p->status = 'succeeded';
                $booking->status = 'new';
                $booking->pay_before = null;
                $booking->save();
                app(SlotBookingService::class)->tellStaff($booking, 'booking_paid', 'A new online booking is paid', 'Open the booking inbox to confirm the time.');
            } else {
                $p->status = 'refund_due';                                                                     // paid too late, or paid twice
                $p->note = 'booking_was_'.$booking->status;
            }
            $p->save();
            $this->audit->record('booking_payment.received', ['entity_type' => 'booking_payment', 'entity_id' => $p->id, 'facility_id' => $facilityId, 'changes' => ['amount_minor' => $p->amount_minor, 'status' => $p->status]]);

            return $p->status === 'succeeded' ? 'paid' : 'needs_review';
        });
    }

    /**
     * The booking will not happen: whatever was paid has to go back. Runs inside the caller's transaction and tenant.
     * Money that already became the patient's deposit is taken back out of it, so it cannot be both spent and returned. If part of the deposit was already used on a
     * bill it stays a deposit, and staff return the rest from there.
     */
    public function releaseMoney(BookingRequest $booking, string $why): void
    {
        foreach (BookingPayment::query()->where('booking_request_id', $booking->id)->where('status', 'succeeded')->lockForUpdate()->get() as $p) {
            if ($p->deposit_id && ! $this->deposits->takeBackOnlinePayment($p->deposit_id)) {
                continue;
            }
            $p->forceFill(['deposit_id' => null, 'status' => 'refund_due', 'note' => $why])->save();
        }
    }

    /** The booking now belongs to a patient record: money already in the books becomes that patient's deposit, without posting it a second time. */
    public function adopt(BookingRequest $booking, string $patientId, string $facilityId, User $actor): void
    {
        foreach (BookingPayment::query()->where('booking_request_id', $booking->id)->where('status', 'succeeded')->whereNull('deposit_id')->lockForUpdate()->get() as $p) {
            $p->deposit_id = $this->deposits->adoptOnlinePayment($patientId, $facilityId, $p->amount_minor, $p->reference, $p->id, $actor);
            $p->save();
        }
    }

    /** Staff sent the money back at the provider and write that down. */
    public function recordRefund(string $paymentId, string $reference, User $actor): BookingPayment
    {
        return DB::transaction(function () use ($paymentId, $reference, $actor) {
            $p = BookingPayment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['refund_due', 'needs_review'], true)) {
                throw new MarketplaceException('no_refund_due', 'This payment is not waiting to be returned.', 409);
            }
            $facilityId = MarketplaceProfile::query()->whereKey(BookingRequest::query()->whereKey($p->booking_request_id)->value('profile_id'))->value('facility_id');
            if ($p->in_ledger) {
                $this->ledger->post('booking_payment_refund', $p->id, "booking_payment.refund:{$p->id}", 'Online booking payment returned', [[LedgerService::DEPOSITS, 'debit', $p->amount_minor], [LedgerService::cashAccountFor('gateway'), 'credit', $p->amount_minor]], $facilityId, $actor);
            }
            $p->forceFill(['status' => 'refunded', 'refund_reference' => $reference, 'refunded_by' => $actor->id, 'refunded_at' => now()])->save();
            $this->audit->record('booking_payment.refunded', ['entity_type' => 'booking_payment', 'entity_id' => $p->id, 'facility_id' => $facilityId, 'changes' => ['amount_minor' => $p->amount_minor, 'reference' => $reference]]);

            return $p->refresh();
        });
    }

    /** The payment that matters most to show for a booking. */
    public function current(string $bookingId): ?BookingPayment
    {
        return BookingPayment::query()->where('booking_request_id', $bookingId)
            ->orderByRaw("case status when 'succeeded' then 0 when 'refund_due' then 1 when 'needs_review' then 2 when 'refunded' then 3 when 'pending' then 4 else 5 end")->orderByDesc('id')->first();
    }
}
