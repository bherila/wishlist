<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * The one way this application sends its own mail.
 *
 * A mailer whose provider queues and retries delivery itself (`queues_delivery` in
 * config/mail.php: Brevo's API) is handed the message at once: queueing it here as well
 * would only add a second queue and a minute's wait in front of the provider's own. If the
 * provider refuses or cannot be reached, the message goes to this application's queue
 * instead, so an outage delays mail rather than losing it or failing the caller.
 *
 * Any other mailer (SMTP, a failover list, log) is queued as before, which keeps a slow
 * server out of the request.
 */
final class Outbound
{
    public static function send(Mailable $mail): void
    {
        if (! self::providerQueuesDelivery()) {
            Mail::queue($mail);

            return;
        }

        try {
            Mail::sendNow($mail);
        } catch (TransportExceptionInterface $exception) {
            report($exception);
            Mail::queue($mail);
        }
    }

    public static function providerQueuesDelivery(): bool
    {
        $mailer = config('mail.default');

        return is_string($mailer) && config("mail.mailers.{$mailer}.queues_delivery") === true;
    }
}
