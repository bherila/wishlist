<?php

namespace App\Mail;

use App\Mail\Data\InvitationData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * "{Inviter} invited you to {list}", to someone who already has an account. (People
 * without one are invited by the identity provider, docs/IDENTITY.md.)
 */
class InvitationMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly InvitationData $data,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('app.name', 'Wishlist')),
            to: [new Address($this->data->inviteeEmail)],
            subject: $this->data->inviterName.' invited you to '.$this->data->listTitle,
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
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return new Content(
            view: 'mail.invitation',
            text: 'mail.invitation-text',
            with: [
                'data' => $this->data,
                'appName' => (string) config('app.name', 'Wishlist'),
                'appHost' => is_string($host) ? $host : '',
                'meta' => implode(' · ', array_filter([
                    $this->data->occasionLabel,
                    $this->data->eventDateLabel,
                    $this->data->itemCount === null ? null : trans_choice(':count item|:count items', $this->data->itemCount),
                ])),
            ],
        );
    }
}
