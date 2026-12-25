<?php

namespace App\Modules\Finance\Contracts;

/** A gateway that can send a person to a payment page for an online booking, and be asked afterwards whether they paid. */
interface BookingCheckout
{
    /** Is everything this deployment needs (keys) in place? */
    public function ready(): bool;

    /** @return string the address of the payment page. $settlementAccount is the hospital's own account at the provider. */
    public function checkout(string $reference, int $amountMinor, string $currency, string $email, string $settlementAccount, ?string $returnUrl): string;

    /** The provider's own answer about a payment, or null while it is not finished. This, never the browser and never a callback body, decides that a booking is paid. */
    public function verify(string $reference): ?GatewayEvent;
}
