<?php

declare(strict_types=1);

namespace App\Payment;

final readonly class RefundPaymentBooking
{
    public function __construct(public string $bookingId)
    {
    }
}
