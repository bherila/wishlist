<?php

namespace App\Mail;

use App\Mail\Data\NewItemsData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** A digest of items added to a list, to a guest who turned the email on (AnnounceNewItems). */
class NewItemsMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly NewItemsData $data) {}

    public function envelope(): Envelope
    {
        $count = count($this->data->itemNames) + $this->data->moreCount;

        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name', 'Wishlist')),
            to: [new Address($this->data->recipientEmail, $this->data->recipientName)],
            subject: ($count === 1 ? 'New on ' : $count.' new items on ').$this->data->listTitle,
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
            view: 'mail.new-items',
            text: 'mail.new-items-text',
            with: ['data' => $this->data, 'appName' => (string) config('app.name', 'Wishlist')],
        );
    }
}
