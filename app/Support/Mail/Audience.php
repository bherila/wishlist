<?php

namespace App\Support\Mail;

/**
 * Who may read a message in an item conversation (wishlist spec, "Visibility").
 *
 * `guests` ("Family only") is never shown, mailed or pushed to an owner-side member;
 * `everyone` ("Ask the owner") is. The string values match `item_messages.audience`,
 * so the domain's own enum maps with `Audience::from($message->audience->value)`.
 */
enum Audience: string
{
    case Guests = 'guests';
    case Everyone = 'everyone';
}
