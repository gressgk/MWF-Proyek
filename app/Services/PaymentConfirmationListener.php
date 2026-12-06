<?php

namespace App\Services;

use App\Events\DonationPaymentVerified;

class PaymentConfirmationListener
{
    public function __construct(
        private NotificationDispatchService $notifications
    ) {}

    // Pembayaran berhasil
    public function handle(DonationPaymentVerified $event): void
    {
        $this->notifications->enqueue(
            $event->eventKey,
            'payment_confirmation',
            $event->donorId,
            $event->toPayload()
        );
    }
}
