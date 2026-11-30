<?php

namespace App\Push;

/**
 * A push notification, generic on purpose: the domain event builds it, SendsPush delivers it.
 *
 * Everything here is shown on a lock screen and stored by a third-party push service, so
 * it must contain only what every recipient is allowed to see. The AUDIENCE RULE is enforced
 * by the caller, never here: the caller builds the recipient list from ListViewer (owners
 * never receive anything about claims or `guests`-audience messages) and passes a
 * PushRecipientPolicy that SendsPush asks once more per recipient. docs/PUSH.md.
 */
final readonly class PushMessage
{
    public function __construct(
        public NotificationType $type,
        public string $title,
        public string $body,
        /** Same-origin path the notification opens, e.g. /lists/01H.../items/01H... */
        public string $url = '/',
        /** Notifications with the same tag replace each other (e.g. one per item). */
        public ?string $tag = null,
    ) {}

    /** @return array{title: string, body: string, url: string, tag: string|null} */
    public function toPayload(): array
    {
        return [
            'title' => mb_substr($this->title, 0, 120),
            'body' => mb_substr($this->body, 0, 240),
            // The service worker opens this relative to its own origin; never an absolute URL.
            'url' => str_starts_with($this->url, '/') && ! str_starts_with($this->url, '//') ? $this->url : '/',
            'tag' => $this->tag,
        ];
    }
}
