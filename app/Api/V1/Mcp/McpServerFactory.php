<?php

declare(strict_types=1);

namespace App\Api\V1\Mcp;

use App\Api\V1\Auth\ApiPrincipal;
use App\Api\V1\Scopes;
use App\Domain\Lists\DuplicateCheck\DuplicateCheckMailboxAccess;
use App\Models\User;
use Bherila\GenAiLaravel\Contracts\MailboxAccessResolver;
use Bherila\GenAiLaravel\Mcp\ExecutionContext;
use Bherila\GenAiLaravel\Mcp\GenAiMcpToolCatalog;
use Bherila\GenAiLaravel\Mcp\Tools\GenAiMcpTools;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\AvailabilityReport;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\OperationToolFactory;
use Bherila\McpLaravelBridge\Mcp\CredentialSessionNamespace;
use Bherila\McpLaravelBridge\Mcp\ReflectedInputSchemaFactory;
use Bherila\McpLaravelBridge\Mcp\ToolWithSecuritySchemes;
use Bherila\McpLaravelBridge\Mcp\ValidatedCallToolHandler;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Session\Psr16SessionStore;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * Builds the MCP server for one authenticated request. Only operations available to
 * this caller are registered, and each tool runs its REST operation in process
 * ({@see OperationInvoker}), so a tool and its route can never disagree.
 */
final class McpServerFactory
{
    public const string SERVER_NAME = 'Wishlist';

    public const string SERVER_VERSION = '0.2.0';

    private const string INSTRUCTIONS = <<<'MARKDOWN'
Family wish lists. Call context_get first: it names you, your scopes, and which
operations are withheld and why.

To find an operation, use search_operations; it returns each match's input and
output as TypeScript. call_operation runs any read by name, with `fields` to
return only what you need. Every write is its own tool, so your client can
confirm it first.

The people who own a list never learn what was claimed or what guests said in
"guests" (Family only) messages. Never repeat claim details or guest-only
messages to a list's owner.
MARKDOWN;

    private const string EXECUTE_INSTRUCTIONS = 'To answer from several reads (every list, then each list\'s items), prefer execute_code: write JavaScript that calls them as `await api.<tool>(input)` and returns only the answer. It costs one call, and the rows you do not need never reach you.';

    private const string MAILBOX_INSTRUCTIONS = 'In Wishlist the GenAI mailbox holds duplicate checks: whether an item a list\'s owner added is one of the other gifts this person already got. Each answer becomes a gift match they confirm or dismiss on the list.';

    public function __construct(
        private readonly OperationRegistry $operations,
        private readonly Availability $availability,
        private readonly OperationInvoker $invoker,
        private readonly CacheRepository $cache,
        private readonly GenAiMcpToolCatalog $mailboxCatalog,
        private readonly GenAiMcpTools $mailboxTools,
        private readonly MailboxAccessResolver $mailboxAccess,
        private readonly CodeSandbox $sandbox,
    ) {}

    public static function principal(Request $request): ApiPrincipal
    {
        $user = $request->user('api');
        if (! $user instanceof User) {
            return ApiPrincipal::anonymous();
        }

        return new ApiPrincipal($user, ApiPrincipal::VIA_MCP, array_values(array_filter(Scopes::rest(), $user->tokenCan(...))));
    }

    public function make(Request $request): Server
    {
        $principal = self::principal($request);
        $logger = new NullLogger;
        $registry = new Registry(logger: $logger);
        $report = $this->availability->evaluate($principal);
        $factory = new OperationToolFactory(connectionScopes: [Scopes::MCP_USE]);
        $referenceHandler = new ReferenceHandler(app());
        $validator = new SchemaValidator(logger: $logger);

        $listed = [];
        foreach ($report->available as $operation) {
            if (CodeMode::lists($operation)) {
                $tool = $factory->tool($operation);
                $listed[$tool->name] = self::SERVER_VERSION;
                $registry->registerTool($tool, fn (RequestContext $context): CallToolResult => $this->run($request, $principal, $operation, self::arguments($context)));
            }
        }

        $registry->registerTool(
            $this->meta(CodeMode::SEARCH, 'Search operations', 'Find the operations you need by keyword, or look up exact names. Each match says whether it reads or writes, how to call it, and gives its input and output as a TypeScript declaration.', CodeMode::searchInput(), CodeMode::searchOutput()),
            fn (RequestContext $context): CallToolResult => $this->search($report, self::arguments($context)),
        );
        $registry->registerTool(
            $this->meta(CodeMode::CALL, 'Call a read operation', 'Run a read operation by name with its arguments, exactly as its own route would run it, and return only the `fields` you ask for. Writes are refused here: call each write\'s own tool.', CodeMode::callInput(), CodeMode::callOutput()),
            fn (RequestContext $context): CallToolResult => $this->dispatch($request, $principal, self::arguments($context)),
        );
        $listed[CodeMode::SEARCH] = self::SERVER_VERSION;
        $listed[CodeMode::CALL] = self::SERVER_VERSION;
        $execute = CodeSandbox::available();
        if ($execute) {
            $registry->registerTool(
                $this->meta(CodeMode::EXECUTE, 'Run code over the reads', 'Run JavaScript that chains read operations and returns only what you compute: one call instead of many, and the intermediate results never pass through you. Find the reads and their TypeScript types with search_operations first. Limits: '.(int) config('agent_api.code_execution.max_calls').' operation calls, '.(int) config('agent_api.code_execution.timeout_seconds').' seconds and '.(int) config('agent_api.code_execution.memory_mb').' MB per run. Writes are refused: call each write\'s own tool.', CodeMode::executeInput(), CodeMode::executeOutput()),
                fn (RequestContext $context): CallToolResult => $this->execute($request, $principal, $report, self::arguments($context)),
            );
            $listed[CodeMode::EXECUTE] = self::SERVER_VERSION;
        }
        $mailbox = $this->registerMailbox($request, $registry);
        foreach ($mailbox as $name) {
            $listed[$name] = self::SERVER_VERSION;
        }

        return Server::builder()
            ->setServerInfo(name: self::SERVER_NAME, version: self::SERVER_VERSION, title: self::SERVER_NAME)
            ->setInstructions(self::INSTRUCTIONS.($execute ? "\n".self::EXECUTE_INSTRUCTIONS."\n" : '').(array_any($report->available, static fn (Operation $operation): bool => str_starts_with($operation->id, 'admin.'))
                ? "\n\nAdministrative owner setup is available. Find the intended owner with admin_users_search, confirm the returned owner and list with the person, then use the admin tools to create or edit their wishlist and items, and admin.members.list (through call_operation) / admin_members_invite / admin_members_update to see who is on it, invite people (as guests, or role owner for co-owners) and change a member's role, all as its owner. These tools act for the named owner, return only the owner view, and audit the actual administrator. They do not expose claims or family-only messages.\n"
                : '').($mailbox !== [] ? "\n\n".self::MAILBOX_INSTRUCTIONS.' '.$this->mailboxCatalog->instructions()."\n" : ''))
            ->setCapabilities(new ServerCapabilities(
                tools: true,
                toolsListChanged: false,
                resources: false,
                resourcesSubscribe: false,
                resourcesListChanged: false,
                prompts: false,
                promptsListChanged: false,
                logging: false,
                completions: false,
            ))
            ->setSession(new Psr16SessionStore(
                $this->cache,
                CredentialSessionNamespace::prefix($request, 'wishlist_mcp_'),
                max(60, (int) config('agent_api.mcp_session_ttl_seconds', 1_800)),
            ))
            ->setLogger($logger)
            ->setContainer(app())
            ->setRegistry($registry)
            ->setReferenceHandler($referenceHandler)
            ->addRequestHandler(new ValidatedCallToolHandler(
                new CallToolHandler($registry, $referenceHandler, $logger, $validator),
                $registry,
                $validator,
                $listed,
                $logger,
            ))
            ->setLazyLoading(false)
            ->build();
    }

    /**
     * The GenAI mailbox tools, for a connection that can record gifts: duplicate checks waiting
     * for the person's own AI client (config/duplicate_check.php). Their mailbox context is
     * resolved here, for the tools to find on the request.
     *
     * @return list<string> the tool names registered
     */
    private function registerMailbox(Request $request, Registry $registry): array
    {
        if (! (bool) config('genai.mcp.enabled', false) || ! (bool) config('duplicate_check.mailbox', false)) {
            return [];
        }
        $context = $this->mailboxAccess->resolve($request);
        if (! $context instanceof ExecutionContext) {
            return [];
        }
        $request->attributes->set(ExecutionContext::class, $context);

        $names = [];
        $schemas = new ReflectedInputSchemaFactory;
        foreach ($this->mailboxCatalog->definitions($this->mailboxTools) as $definition) {
            $registry->registerTool(new ToolWithSecuritySchemes(
                securitySchemes: [['type' => 'oauth2', 'scopes' => [Scopes::MCP_USE, DuplicateCheckMailboxAccess::SCOPE]]],
                name: $definition->name,
                title: $definition->title,
                inputSchema: $schemas->for($definition->handler),
                description: $definition->description,
                annotations: new ToolAnnotations(
                    title: $definition->title,
                    readOnlyHint: $definition->readOnly,
                    destructiveHint: $definition->destructive,
                    idempotentHint: $definition->idempotent,
                    openWorldHint: false,
                ),
                outputSchema: $this->mailboxCatalog->outputSchema($definition->name),
            ), $definition->handler);
            $names[] = $definition->name;
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $output
     */
    private function meta(string $name, string $title, string $description, array $input, array $output): ToolWithSecuritySchemes
    {
        return new ToolWithSecuritySchemes(
            securitySchemes: [['type' => 'oauth2', 'scopes' => [Scopes::MCP_USE]]],
            name: $name,
            title: $title,
            inputSchema: $input,
            description: $description,
            annotations: new ToolAnnotations(title: $title, readOnlyHint: true, openWorldHint: false),
            outputSchema: $output,
        );
    }

    /** @param array<string, mixed> $arguments */
    private function run(Request $request, ApiPrincipal $principal, Operation $operation, array $arguments): CallToolResult
    {
        // The availability that decided the listing, asked again at call time.
        if ($this->availability->withheld($principal, $operation->id) !== null) {
            return self::error(sprintf('The %s tool is not available to this connection.', $operation->mcpName()));
        }

        try {
            $response = $this->invoker->call($request, $principal, $operation, $arguments);
        } catch (Throwable $exception) {
            report($exception);

            return self::error('The tool could not complete this request.');
        }

        if ($response['status'] < 200 || $response['status'] >= 300 || $response['json'] === null) {
            return self::error(self::failure($response['status'], $response['json']));
        }

        return self::structured($response['json']);
    }

    /** @param array<string, mixed> $arguments */
    private function search(AvailabilityReport $report, array $arguments): CallToolResult
    {
        $names = array_values(array_filter(array_slice((array) ($arguments['names'] ?? []), 0, CodeMode::MAX_LIMIT), is_string(...)));
        $query = is_string($arguments['query'] ?? null) ? mb_substr($arguments['query'], 0, 200) : null;
        $matches = CodeMode::search($this->operations, $report, $query, $names, ($arguments['types'] ?? true) !== false);
        $limit = is_int($arguments['limit'] ?? null) ? max(1, min(CodeMode::MAX_LIMIT, $arguments['limit'])) : max(CodeMode::DEFAULT_LIMIT, count($names));
        $page = array_slice($matches, 0, min($limit, CodeMode::MAX_LIMIT));

        return self::structured([
            'operations' => $page,
            'total' => count($matches),
            'returned' => count($page),
            'truncated' => count($page) < count($matches),
            'listing' => CodeMode::coreListing() ? 'core' : 'full',
        ]);
    }

    /** @param array<string, mixed> $arguments */
    private function dispatch(Request $request, ApiPrincipal $principal, array $arguments): CallToolResult
    {
        $name = is_string($arguments['name'] ?? null) ? $arguments['name'] : '';
        $operationArguments = is_array($arguments['arguments'] ?? null) ? $arguments['arguments'] : [];
        $read = $this->read($request, $principal, $name, $operationArguments, CodeMode::CALL);
        if (! $read['ok']) {
            return self::error($read['error']);
        }

        // Every operation answers {data: ...}; `fields` narrows the data object, or each
        // row of a data list.
        $data = $read['result']['data'] ?? null;
        $fields = array_values(array_filter(array_slice((array) ($arguments['fields'] ?? []), 0, CodeMode::MAX_FIELDS), is_string(...)));
        $narrow = static fn (mixed $row): mixed => is_array($row) && ! array_is_list($row) ? (object) array_intersect_key($row, array_flip($fields)) : $row;
        $rows = is_array($data) && array_is_list($data) ? $data : [$data];
        $present = [];
        foreach ($rows as $row) {
            if (is_array($row) && ! array_is_list($row)) {
                $present = [...$present, ...array_keys($row)];
            }
        }
        $result = $fields === [] ? $data : (is_array($data) && array_is_list($data) ? array_map($narrow, $data) : $narrow($data));

        return self::structured([
            'operation' => $read['operation'],
            'result' => $result,
            'fields' => $fields === [] ? null : $fields,
            'missing_fields' => array_values(array_diff($fields, $present)),
        ]);
    }

    /** @param array<string, mixed> $arguments */
    private function execute(Request $request, ApiPrincipal $principal, AvailabilityReport $report, array $arguments): CallToolResult
    {
        $code = is_string($arguments['code'] ?? null) ? $arguments['code'] : '';
        $reads = [];
        foreach ($report->available as $operation) {
            if ($operation->effect->readOnly()) {
                $reads[] = ['name' => $operation->id, 'tool' => (string) $operation->mcpName()];
            }
        }

        $outcome = $this->sandbox->run($code, $reads, function (string $name, array $input) use ($request, $principal): array {
            $read = $this->read($request, $principal, $name, $input, CodeMode::EXECUTE);

            return $read['ok'] ? ['ok' => true, 'result' => $read['result']] : ['ok' => false, 'error' => $read['error']];
        });

        if (! $outcome['ok']) {
            $logs = $outcome['logs'] === [] ? '' : "\n\nconsole output:\n".implode("\n", $outcome['logs']);

            return self::error(($outcome['error'] ?? 'The code failed.').$logs);
        }

        return self::structured([
            'result' => $outcome['result'],
            'logs' => $outcome['logs'],
            'logs_truncated' => $outcome['logs_truncated'],
            'calls' => $outcome['calls'],
        ]);
    }

    /**
     * One read operation by name, as call_operation and execute_code run it: only an available
     * read, through its own route, and only a result that meets its output schema.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{ok: true, operation: string, result: array<string, mixed>}|array{ok: false, error: string}
     */
    private function read(Request $request, ApiPrincipal $principal, string $name, array $arguments, string $via): array
    {
        $operation = $this->operations->find($name) ?? $this->operations->findByMcpName($name);
        if ($operation === null || $this->availability->withheld($principal, $operation->id) !== null) {
            return ['ok' => false, 'error' => sprintf('There is no operation named %s available to you. Use search_operations to find one.', $name)];
        }
        if (! $operation->effect->readOnly()) {
            return ['ok' => false, 'error' => sprintf('%s changes data, so it is not run through %s. Call the %s tool itself, so your client can confirm it.', $operation->id, $via, $operation->mcpName())];
        }

        $result = $this->run($request, $principal, $operation, $arguments);
        if ($result->isError || ! is_array($result->structuredContent)) {
            $content = $result->content[0] ?? null;

            return ['ok' => false, 'error' => $content instanceof TextContent ? $content->text : 'The operation failed.'];
        }

        $structured = $result->structuredContent;
        if (is_array($operation->output) && (new SchemaValidator(logger: new NullLogger))->validateAgainstJsonSchema($structured, $operation->output) !== []) {
            report(new RuntimeException(sprintf('Operation %s returned a result that failed its output schema.', $operation->id)));

            return ['ok' => false, 'error' => 'The operation returned a response that failed its output contract.'];
        }

        return ['ok' => true, 'operation' => $operation->id, 'result' => $structured];
    }

    /** @return array<string, mixed> */
    private static function arguments(RequestContext $context): array
    {
        $request = $context->getRequest();
        if (! $request instanceof CallToolRequest) {
            return [];
        }
        // SDK 0.10 keeps the wire's JSON shape (objects as stdClass); the REST call takes
        // plain arrays.
        $arguments = json_decode((string) json_encode($request->arguments, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($arguments) ? array_combine(array_map(strval(...), array_keys($arguments)), $arguments) : [];
    }

    /** @param array<string, mixed> $structured */
    private static function structured(array $structured): CallToolResult
    {
        return new CallToolResult(
            [new TextContent(json_encode($structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))],
            false,
            $structured,
        );
    }

    private static function error(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }

    /** @param array<string, mixed>|null $json */
    private static function failure(int $status, ?array $json): string
    {
        $message = is_string($json['message'] ?? null) ? $json['message'] : 'The request failed.';

        return match (true) {
            $status === 501 => 'This operation is not available yet.',
            $status === 404 => 'Not found.',
            $status === 401, $status === 403 => $message,
            $status === 422 => $message.(is_array($json['errors'] ?? null) ? ' '.json_encode($json['errors'], JSON_UNESCAPED_SLASHES) : ''),
            $status === 429 => 'Too many requests; retry later.',
            default => $message,
        };
    }
}
