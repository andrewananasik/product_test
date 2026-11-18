<?php

declare(strict_types=1);

namespace App\Payment;

final readonly class SendRefundNotice
{
    public function __construct(public string $bookingId)
    {
    }
}
