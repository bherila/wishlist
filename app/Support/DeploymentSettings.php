<?php

declare(strict_types=1);

namespace App\Support;

use App\Api\V1\Mcp\CodeMode;
use App\Domain\Lists\DuplicateCheck\AiSpendLedger;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What an administrator sees on /admin/settings (admin.settings.get): the deployment's environment
 * settings and what they add up to, without its secrets.
 *
 * A value is shown only when both its name and the value itself look harmless; everything else is
 * reported as set or not set. Default deny: a name not recognised as a setting (an _ENABLED, _URL,
 * _MODEL ...) is hidden, and a recognised one is still hidden when its name mentions a key,
 * secret, password, token and the like, or its value looks like a credential (a URL carrying a
 * user or a query, a long mixed-case alphanumeric run, base64:, a PEM block).
 */
final class DeploymentSettings
{
    /** Names that hold or carry secrets, whatever their suffix. */
    private const string SECRET_NAME = '/KEY|SECRET|PASSWORD|PASSWD|(^|_)PASS($|_)|TOKEN(?!S$)|PRIVATE|CREDENTIAL|DSN|SALT|SIGNATURE|COOKIE|CERT|WEBHOOK|SESSION_ID/';

    /** Names whose values are settings rather than credentials. */
    private const string SETTING_NAME = '/(^|_)(ENABLED|ENV|DEBUG|DRIVER|CONNECTION|MAILER|PROVIDER|MODEL|REGION|LEVEL|CHANNEL|STORE|LISTING|MINUTES|SECONDS|DAYS|USD|TTL|LIFETIME|ENCRYPT|ENCRYPTION|SCHEME|PORT|HOST|NAME|URL|DOMAIN|PREFIX|QUEUE|LOCALE|TIMEZONE|ADDRESS|DATABASE|PATH|DIR|STACK|ORIGINS|TIMEOUT|TOKENS|SIZE|LIMIT|MODE|VERSION|DISK|BUCKET|ENDPOINT|BINARY|INPUT|OUTPUT|FROM|PROXIES|LISTEN|DELAY|MAILBOX|LOG|SECURE|SAME_SITE)$/';

    /** Settings the features below depend on, listed even when the file leaves them out. */
    private const array EXPECTED = [
        'APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_KEY',
        'MAIL_MAILER', 'MAIL_FROM_ADDRESS',
        'QUEUE_CONNECTION', 'CACHE_STORE',
        'DUPLICATE_CHECK_ENABLED', 'DUPLICATE_CHECK_PROVIDER', 'DUPLICATE_CHECK_MONTHLY_BUDGET_USD', 'DUPLICATE_CHECK_MAILBOX',
        'ANTHROPIC_API_KEY', 'ANTHROPIC_MODEL',
        'GENAI_MCP_ENABLED', 'MCP_ENABLED', 'MCP_TOOL_LISTING', 'MCP_CODE_EXECUTION_ENABLED', 'MCP_CODE_NODE_BINARY',
        'WISHLIST_PROVIDER_ADMINISTRATION_ENABLED',
    ];

    private const int MAX_VALUE = 300;

    public function __construct(private readonly AiSpendLedger $ledger) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $file = app()->environmentFilePath();
        $values = [];
        $readable = is_file($file) && is_readable($file);
        if ($readable) {
            try {
                $values = Dotenv::parse((string) file_get_contents($file));
            } catch (Throwable) {
                $readable = false;
            }
        }

        $keys = array_values(array_unique([...array_keys($values), ...self::EXPECTED]));
        sort($keys);
        $settings = [];
        foreach ($keys as $key) {
            $raw = array_key_exists($key, $values) ? $values[$key] : null;
            $value = is_string($raw) ? $raw : null;
            $set = $value !== null && $value !== '';
            $shown = $set && self::showable($key, $value);
            $settings[] = [
                'key' => $key,
                'set' => $set,
                'value' => $shown ? mb_substr($value, 0, self::MAX_VALUE) : null,
                'hidden' => $set && ! $shown,
                'in_file' => array_key_exists($key, $values),
            ];
        }

        return [
            'release' => self::release(),
            'runtime' => [
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'environment' => (string) app()->environment(),
                'debug' => (bool) config('app.debug'),
                'config_cached' => app()->configurationIsCached(),
                'env_file' => $readable,
            ],
            'features' => $this->features(),
            'settings' => $settings,
        ];
    }

    public static function showable(string $key, string $value): bool
    {
        if (preg_match(self::SECRET_NAME, $key) === 1 || preg_match(self::SETTING_NAME, $key) !== 1) {
            return false;
        }

        return ! (str_starts_with($value, 'base64:')
            || str_contains($value, '-----BEGIN')
            || preg_match('#://[^/\s]*@#', $value) === 1
            || (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1 && str_contains($value, '?'))
            || (strlen($value) >= 20 && preg_match('/\s/', $value) !== 1
                && preg_match('/[A-Z]/', $value) === 1 && preg_match('/[a-z]/', $value) === 1 && preg_match('/[0-9]/', $value) === 1));
    }

    /** @return list<array{name: string, status: string, detail: string}> */
    private function features(): array
    {
        $provider = config('duplicate_check.provider');
        $provider = is_string($provider) && $provider !== '' ? $provider : null;
        $deploymentKey = $provider !== null && self::filled(config('genai.providers.'.$provider.'.api_key'));
        $model = $provider !== null ? config('genai.providers.'.$provider.'.model') : null;
        $budget = (float) config('duplicate_check.monthly_budget_usd', 0);
        $mailbox = (bool) config('duplicate_check.mailbox') && (bool) config('genai.mcp.enabled');
        $node = CodeMode::node();
        $runner = CodeMode::runner() !== null;

        return [
            [
                'name' => 'Duplicate check',
                'status' => ! (bool) config('duplicate_check.enabled') ? 'off' : ($deploymentKey ? 'on' : 'partial'),
                'detail' => ! (bool) config('duplicate_check.enabled') ? 'Turned off (DUPLICATE_CHECK_ENABLED).' : implode(' ', [
                    $provider === null ? 'No deployment provider (DUPLICATE_CHECK_PROVIDER), so only guests\' own keys and mailboxes answer.'
                        : sprintf('Provider %s, model %s; the deployment key is %s.', $provider, is_string($model) ? $model : 'default', $deploymentKey ? 'set' : 'not set'),
                    sprintf('Spent $%.2f of $%.2f this month.', $this->ledger->spentMicros() / 1_000_000, $budget),
                    $mailbox ? 'Questions without a key wait in the guest\'s MCP mailbox.' : 'The MCP mailbox is off (GENAI_MCP_ENABLED, DUPLICATE_CHECK_MAILBOX).',
                ]),
            ],
            [
                'name' => 'Agent code mode (execute_code)',
                'status' => $runner ? 'on' : 'off',
                'detail' => ! CodeMode::executionEnabled() ? 'Turned off (MCP_CODE_EXECUTION_ENABLED).' : match (true) {
                    $node === null => 'node was not found (MCP_CODE_NODE_BINARY).',
                    ! $runner => 'node at '.$node.'. The sandbox cannot start: check that proc_open is allowed.',
                    default => 'node at '.$node.'.',
                },
            ],
            [
                'name' => 'MCP server',
                'status' => (bool) config('agent_api.mcp_enabled') ? 'on' : 'off',
                'detail' => sprintf('Tool listing: %s.', (string) config('agent_api.tool_listing')),
            ],
            [
                'name' => 'Mail',
                'status' => self::filled(config('mail.default')) ? 'on' : 'off',
                'detail' => sprintf('Mailer %s, from %s.', (string) config('mail.default'), (string) config('mail.from.address')),
            ],
            [
                'name' => 'Queue',
                'status' => 'on',
                'detail' => $this->queue(),
            ],
        ];
    }

    private function queue(): string
    {
        $connection = (string) config('queue.default');
        $failed = null;
        $waiting = null;
        try {
            $failed = DB::table((string) config('queue.failed.table', 'failed_jobs'))->count();
            if ((string) config('queue.connections.'.$connection.'.driver') === 'database') {
                $waiting = DB::table((string) config('queue.connections.'.$connection.'.table', 'jobs'))->count();
            }
        } catch (Throwable) {
            // A missing table is not this page's problem.
        }

        return sprintf('Connection %s%s%s.', $connection,
            $waiting === null ? '' : sprintf(', %d waiting', $waiting),
            $failed === null ? '' : sprintf(', %d failed', $failed));
    }

    /** @return array{id: ?string, commit: ?string, created_at: ?string}|null */
    private static function release(): ?array
    {
        $marker = base_path('.deploy-release');
        if (! is_file($marker)) {
            return null;
        }
        $fields = [];
        foreach (preg_split('/\R/', (string) file_get_contents($marker)) ?: [] as $line) {
            if (preg_match('/^(release|commit|created_at)=([A-Za-z0-9:._-]{1,100})$/', trim($line), $match) === 1) {
                $fields[$match[1]] = $match[2];
            }
        }

        return ['id' => $fields['release'] ?? null, 'commit' => $fields['commit'] ?? null, 'created_at' => $fields['created_at'] ?? null];
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }
}
