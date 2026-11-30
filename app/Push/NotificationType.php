<?php

namespace App\Push;

/** The four things a person can be notified about; the value prefixes the preference columns. */
enum NotificationType: string
{
    case Messages = 'messages';
    case Invitations = 'invitations';
    case NewItems = 'new_items';
    case Reminders = 'reminders';

    public function pushColumn(): string
    {
        return $this->value.'_push';
    }

    public function emailColumn(): string
    {
        return $this->value.'_email';
    }
}
