<?php

namespace App\Mail;

use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Mail transports Laravel does not ship. SMTP, SES (`ses-v2`) and the log and array
 * transports are Laravel's own; config/mail.php lists them all. docs/MAIL.md covers choosing.
 */
final class MailTransports
{
    public static function register(): void
    {
        // Brevo's HTTP API.
        Mail::extend('brevo', static function (array $config): BrevoApiTransport {
            $key = $config['key'] ?? config('services.brevo.key');
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('The brevo mailer needs BREVO_API_KEY.');
            }

            return new BrevoApiTransport($key, self::client());
        });

        // A mailerr server's HTTP API. The key and the mail are readable on the way without
        // TLS, so plain HTTP is only for a server on this machine.
        Mail::extend('mailerr', static function (array $config): MailerrTransport {
            $url = $config['url'] ?? config('services.mailerr.url');
            $key = $config['key'] ?? config('services.mailerr.key');
            if (! is_string($url) || $url === '' || ! is_string($key) || $key === '') {
                throw new InvalidArgumentException('The mailerr mailer needs MAILERR_URL and MAILERR_API_KEY.');
            }
            if (preg_match('~^(https://[^/@]+|http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?)(/|$)~', $url) !== 1) {
                throw new InvalidArgumentException('MAILERR_URL must start with https://, except for a server on this machine.');
            }

            return new MailerrTransport($url, $key, self::client());
        });
    }

    /** One bound in the container (a test's MockHttpClient), or else a bounded one per mailer. */
    private static function client(): HttpClientInterface
    {
        return app()->bound(HttpClientInterface::class)
            ? app(HttpClientInterface::class)
            : HttpClient::create(['timeout' => 15, 'max_redirects' => 0]);
    }
}
