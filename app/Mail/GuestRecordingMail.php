<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class GuestRecordingMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $recipientEmail, public readonly string $path) {}

    public function envelope(): Envelope
    {
        return new Envelope(to: [new Address($this->recipientEmail)], subject: 'Please review a gift recorded for you');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-recording-text', with: ['reviewUrl' => url($this->path)]);
    }
}
