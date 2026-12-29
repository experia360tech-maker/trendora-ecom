<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StockAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $productId,
        public readonly string $name,
        public readonly ?string $sku,
        public readonly int $remaining,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = $this->remaining === 0 ? 'Out of stock' : 'Low stock';

        return (new MailMessage)
            ->subject("$status for product #$this->productId")
            ->line($this->name)
            ->line('SKU: '.($this->sku ?: 'Unassigned'))
            ->line("Units remaining: $this->remaining")
            ->line('Review this listing in your vendor dashboard and update the quantity when you restock.');
    }
}
