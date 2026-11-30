<?php

namespace App\Mail;

use App\Mail\Data\EventReminderData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** The week-before reminder, to a guest who kept the reminder email on (SendEventReminders). */
class EventReminderMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly EventReminderData $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name', 'Wishlist')),
            to: [new Address($this->data->recipientEmail, $this->data->recipientName)],
            subject: $this->data->listTitle.' is a week away',
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
        ]);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.event-reminder',
            text: 'mail.event-reminder-text',
            with: ['data' => $this->data, 'appName' => (string) config('app.name', 'Wishlist'), 'countLine' => $this->data->guestCountLine()],
        );
    }
}
