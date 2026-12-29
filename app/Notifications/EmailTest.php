<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A sample email the panel sends to the signed-in user's own address (step 14.877); sent at once, not queued. */
class EmailTest extends Notification
{
    public function __construct(private MailMessage $message) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message;
    }
}
