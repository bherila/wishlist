<?php

namespace App\Mail;

use App\Mail\Data\HeldReplyData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * "A reply was sent with your reply address from another address": to the bound recipient only.
 * It never quotes the held text (anyone can write it); the linked page shows it before posting.
 */
class HeldReplyMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly HeldReplyData $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name', 'Wishlist')),
            to: [new Address($this->data->recipientEmail, $this->data->recipientName)],
            subject: 'Confirm your reply about '.$this->data->itemName,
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
            view: 'mail.held-reply',
            text: 'mail.held-reply-text',
            with: ['data' => $this->data, 'appName' => (string) config('app.name', 'Wishlist')],
        );
    }
}
