<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CustomerTicketNotification extends Notification
{
    public function __construct(
        private readonly string $ticketCode,
        private readonly string $ticketToken,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('تذكرتك جاهزة - :code', ['code' => $this->ticketCode]))
            ->greeting(__('تذكرتك جاهزة'))
            ->line(__('تم إصدار تذكرتك رقم :code.', ['code' => $this->ticketCode]))
            ->action(__('عرض التذكرة'), route('operation.ticket', $this->ticketToken))
            ->line(__('رابط التذكرة خاص بك، يُرجى عدم مشاركته.'));
    }
}
