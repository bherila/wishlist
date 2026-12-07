<?php

namespace App\Mail;

use App\Mail\Data\EarlierMessage;
use App\Mail\Data\ThreadMailRecipient;
use App\Mail\Data\ThreadMessageData;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use InvalidArgumentException;

/**
 * A new message in an item conversation, to one follower.
 *
 * Threads per (item, audience): every message in a lane carries In-Reply-To and
 * References to the same stable root id, so clients group the lane and keep the two
 * lanes apart. Marked auto-generated with auto-responses suppressed, and carries a
 * one-click List-Unsubscribe that mutes the item.
 *
 * Refuses outright to address a `guests` message to an owner-side recipient, and
 * never renders claim details or `guests` history to one: RecipientPolicy already
 * keeps them off the list, and this is the second lock on the same door.
 */
class ThreadMessageMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /** What this recipient may see: for an owner-side recipient, stripped of guest-only detail. */
    public readonly ThreadMessageData $data;

    public function __construct(
        ThreadMessageData $data,
        public readonly ThreadMailRecipient $recipient,
    ) {
        if ($data->audience === Audience::Guests && $recipient->ownerSide) {
            throw new InvalidArgumentException('A guests-audience message is never mailed to an owner.');
        }

        // Stripped here rather than in the template, so the view data never holds it either.
        $this->data = $recipient->ownerSide ? $data->forOwnerSide() : $data;
    }

    public function envelope(): Envelope
    {
        $from = (string) config('mail.from.address');
        $app = (string) config('app.name', 'Wishlist');

        return new Envelope(
            from: new Address($from, $this->data->authorName.' via '.$app),
            to: [new Address($this->recipient->email, $this->recipient->name)],
            replyTo: $this->recipient->replyAddress === null ? [] : [new Address($this->recipient->replyAddress)],
            subject: 'Re: '.$this->data->itemName.' · '.$this->data->listTitle,
        );
    }

    public function headers(): Headers
    {
        $root = self::rootId($this->data);

        return new Headers(
            messageId: self::messageId($this->data),
            references: [$root],
            text: [
                'In-Reply-To' => '<'.$root.'>',
                'Auto-Submitted' => 'auto-generated',
                'X-Auto-Response-Suppress' => 'All',
                'List-Unsubscribe' => '<'.$this->recipient->unsubscribeUrl.'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.thread-message',
            text: 'mail.thread-message-text',
            with: [
                'data' => $this->data,
                'recipient' => $this->recipient,
                'guestOnlyDetail' => $this->data->guestOnlyDetail,
                'earlier' => $this->visibleEarlier(),
                'initials' => self::initials($this->data->authorName),
                'replyHint' => $this->replyHint(),
            ],
        );
    }

    /** The Message-ID of this message (without angle brackets). */
    public static function messageId(ThreadMessageData $data): string
    {
        return 'm.'.strtolower($data->messageId).'@'.self::idDomain();
    }

    /** The stable thread root for (subject, audience), without angle brackets. */
    public static function rootId(ThreadMessageData $data): string
    {
        return 't.'.substr(hash('sha256', $data->subject->key().'|'.$data->audience->value), 0, 32).'@'.self::idDomain();
    }

    /**
     * @return list<EarlierMessage>
     */
    private function visibleEarlier(): array
    {
        return array_values(array_filter(
            $this->data->earlier,
            fn (EarlierMessage $m): bool => $m->audience === $this->data->audience,
        ));
    }

    private function replyHint(): ?string
    {
        if ($this->recipient->replyAddress === null) {
            return null;
        }

        return $this->data->audience === Audience::Guests
            ? 'Everyone in this conversation sees it. '.$this->data->ownerName.' never does.'
            : 'Everyone in this conversation sees it, '.$this->data->ownerName.' included.';
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials === '' ? '?' : $initials;
    }

    /**
     * The right-hand side of every thread Message-ID. MAIL_MESSAGE_ID_DOMAIN pins it, so moving
     * the reply domain does not change the thread root and split conversations people already
     * have in their mail clients; otherwise it follows the reply domain.
     */
    private static function idDomain(): string
    {
        $pinned = config('inbound-mail.message_id_domain');
        if (is_string($pinned) && trim($pinned) !== '') {
            return strtolower(trim($pinned));
        }

        $domain = ReplyAddress::domain();
        if ($domain !== null) {
            return $domain;
        }

        $from = (string) config('mail.from.address');
        if (str_contains($from, '@')) {
            return strtolower(substr($from, strrpos($from, '@') + 1));
        }

        return parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
    }
}
