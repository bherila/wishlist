<?php

namespace App\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends through mailerr (https://github.com/bherila/mailerr), a self-hosted mail service.
 *
 * The message goes over as finished MIME, so what the application built is what is sent.
 * mailerr answers once the message is in its queue on disk, and retries delivery itself.
 */
final class MailerrTransport extends AbstractTransport
{
    /** A lost answer is asked for again; the idempotency key keeps it to one message. */
    private const int ATTEMPTS = 2;

    public function __construct(
        private readonly string $url,
        #[\SensitiveParameter] private readonly string $key,
        private readonly HttpClientInterface $client,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'mailerr+api://'.parse_url($this->url, PHP_URL_HOST);
    }

    protected function doSend(SentMessage $message): void
    {
        $recipients = array_map(static fn (Address $to): string => $to->getAddress(), $message->getEnvelope()->getRecipients());
        $options = [
            'auth_bearer' => $this->key,
            'headers' => ['Idempotency-Key' => self::idempotencyKey($message->getMessageId(), $recipients)],
            'json' => [
                'from' => self::author($message),
                'to' => $recipients,
                'raw' => base64_encode($message->toString()),
            ],
        ];

        for ($attempt = 1; ; $attempt++) {
            $previous = null;
            try {
                $response = $this->client->request('POST', rtrim($this->url, '/').'/v1/messages', $options);
                $status = $response->getStatusCode();
                if ($status === 202) {
                    return;
                }
                $problem = "{$status} ".self::reason($response);
                $temporary = $status >= 500;
            } catch (ExceptionInterface $previous) {
                $problem = $previous->getMessage();
                $temporary = true;
            }

            if (! $temporary || $attempt >= self::ATTEMPTS) {
                throw new TransportException("mailerr did not accept the message: {$problem}", previous: $previous);
            }
        }
    }

    /** mailerr compares this with the From header. The envelope's sender can be another address. */
    private static function author(SentMessage $message): string
    {
        $original = $message->getOriginalMessage();
        $from = $original instanceof Email ? $original->getFrom() : [];

        return ($from[0] ?? $message->getEnvelope()->getSender())->getAddress();
    }

    /**
     * Includes the recipients: a thread message has the same Message-ID for every follower.
     *
     * @param  array<int, string>  $recipients
     */
    private static function idempotencyKey(string $messageId, array $recipients): string
    {
        sort($recipients);

        return hash('sha256', implode("\n", [$messageId, ...$recipients]));
    }

    private static function reason(ResponseInterface $response): string
    {
        $body = json_decode($response->getContent(false), true);
        $code = is_array($body) && is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null;

        return is_string($code) ? $code : 'without a reason';
    }
}
