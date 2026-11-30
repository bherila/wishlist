<?php

namespace App\Support\InboundMail\Sources;

use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\InboundMessage;
use Carbon\CarbonImmutable;
use LogicException;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Message;

/**
 * Polls one IMAP mailbox (pure PHP, `webklex/php-imap`; `ext-imap` is gone in PHP 8.5).
 *
 * Reads unseen messages from the configured folder without marking them seen, and
 * moves each one the pipeline has recorded into the processed folder (created on first
 * use). A message the poller crashes on stays unseen in the inbox and is picked up
 * again; the pipeline's dedupe makes that safe.
 *
 * The source id is the folder, the UID and a digest of the raw message, so a mailbox
 * whose UIDVALIDITY resets cannot make a new message look like an old one.
 */
final class ImapSource implements InboundMailSource
{
    private ?Client $client = null;

    /** @var array<string, Message> */
    private array $pending = [];

    /**
     * @param  array{host?: ?string, port?: int, encryption?: ?string, validate_cert?: bool, username?: ?string, password?: ?string, folder?: ?string, processed_folder?: ?string, timeout?: int}  $config
     */
    public function __construct(
        private readonly array $config,
    ) {}

    public function name(): string
    {
        return 'imap';
    }

    public function configured(): bool
    {
        return ($this->config['host'] ?? '') !== ''
            && ($this->config['username'] ?? '') !== ''
            && ($this->config['password'] ?? '') !== '';
    }

    public function fetch(int $limit): iterable
    {
        if (! $this->configured()) {
            throw new LogicException('The IMAP inbound source needs MAIL_INBOUND_IMAP_HOST, _USERNAME and _PASSWORD.');
        }

        $folderName = (string) ($this->config['folder'] ?? 'INBOX');
        $folder = $this->client()->getFolderByPath($folderName);
        if (! $folder instanceof Folder) {
            throw new LogicException('The IMAP inbound folder does not exist.');
        }

        $messages = $folder->query()->whereUnseen()->leaveUnread()->setFetchOrderAsc()->limit(max(1, $limit))->get();

        foreach ($messages as $message) {
            $header = $message->getHeader();
            $raw = ($header === null ? '' : rtrim($header->raw, "\r\n"))."\r\n\r\n".$message->getRawBody();
            $sourceId = $folderName.':'.$message->get('uid').':'.substr(hash('sha256', $raw), 0, 16);
            $this->pending[$sourceId] = $message;

            yield new InboundMessage($this->name(), $sourceId, $raw, CarbonImmutable::now());
        }
    }

    public function markProcessed(InboundMessage $message): void
    {
        $imapMessage = $this->pending[$message->sourceId] ?? null;
        if ($imapMessage === null) {
            return;
        }

        $processed = (string) ($this->config['processed_folder'] ?? 'Processed');
        $client = $this->client();
        if ($client->getFolderByPath($processed, false, true) === null) {
            $client->createFolder($processed, false);
        }

        $imapMessage->setFlag('Seen');
        $imapMessage->move($processed, true);
        unset($this->pending[$message->sourceId]);
    }

    public function close(): void
    {
        $this->client?->disconnect();
        $this->client = null;
        $this->pending = [];
    }

    private function client(): Client
    {
        if ($this->client === null) {
            $manager = new ClientManager([
                'options' => [
                    'fetch_order' => 'asc',
                    'soft_fail' => false,
                ],
            ]);
            $this->client = $manager->make([
                'host' => $this->config['host'] ?? '',
                'port' => (int) ($this->config['port'] ?? 993),
                'encryption' => $this->config['encryption'] ?? 'ssl',
                'validate_cert' => (bool) ($this->config['validate_cert'] ?? true),
                'username' => $this->config['username'] ?? '',
                'password' => $this->config['password'] ?? '',
                'protocol' => 'imap',
                'timeout' => (int) ($this->config['timeout'] ?? 30),
            ]);
            $this->client->connect();
        }

        return $this->client;
    }
}
