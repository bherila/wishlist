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
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationToolFactory;
use Bherila\McpLaravelBridge\CodeMode\HybridTools;
use Bherila\McpLaravelBridge\CodeMode\ReadCatalog;
use Bherila\McpLaravelBridge\CodeMode\ReadFailure;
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
use stdClass;
use Throwable;

/**
 * Builds the MCP server for one authenticated request. Only operations available to
 * this caller are registered, and each tool runs its REST operation in process
 * ({@see OperationInvoker}), so a tool and its route can never disagree.
 */
final class McpServerFactory
{
    public const string SERVER_NAME = 'Wishlist';

    public const string SERVER_VERSION = '0.3.0';

    private const string INSTRUCTIONS = <<<'MARKDOWN'
Family wish lists. Call context_get first: it names you, your scopes, and which
operations are withheld and why.

To find a read, use search_operations, then pass its exact name to get its input
and output schemas. call_operation runs any read by that name, with its arguments
in `input`. Every write is its own tool, so your client can confirm it first.

The people who own a list never learn what was claimed or what guests said in
"guests" (Family only) messages. Never repeat claim details or guest-only
messages to a list's owner.
MARKDOWN;

    private const string EXECUTE_INSTRUCTIONS = 'To answer from several reads (every list, then each list\'s items), prefer execute_code: write a JavaScript function that calls them as `api.call(name, input)` and returns only the answer. It costs one call, and the rows you do not need never reach you.';

    private const string MAILBOX_INSTRUCTIONS = 'In Wishlist the GenAI mailbox holds duplicate checks: whether an item a list\'s owner added is one of the other gifts this person already got. Each answer becomes a gift match they confirm or dismiss on the list.';

    public function __construct(
        private readonly Availability $availability,
        private readonly OperationInvoker $invoker,
        private readonly CacheRepository $cache,
        private readonly GenAiMcpToolCatalog $mailboxCatalog,
        private readonly GenAiMcpTools $mailboxTools,
        private readonly MailboxAccessResolver $mailboxAccess,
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

        $reads = [];
        foreach ($report->available as $operation) {
            if ($operation->effect === Effect::Read) {
                $reads[] = $operation->id;
            }
        }
        $catalog = new ReadCatalog(
            // Asked again on every read, so access that ends mid-session ends here too.
            availability: fn () => $this->availability->evaluate($principal),
            dispatch: fn (Operation $operation, stdClass $input): array => $this->read($request, $principal, $operation, $input),
            reads: $reads,
            keepDirect: CodeMode::coreListing() ? CodeMode::CORE_READS : $reads,
            factory: $factory,
        );

        $listed = [];
        foreach ($catalog->direct as $operation) {
            $tool = $factory->tool($operation);
            $listed[$tool->name] = self::SERVER_VERSION;
            $registry->registerTool($tool, fn (RequestContext $context): CallToolResult => $this->run($request, $principal, $operation, self::arguments($context)));
        }

        $runner = CodeMode::runner();
        (new HybridTools($catalog, [['type' => 'oauth2', 'scopes' => [Scopes::MCP_USE]]], $runner))->register($registry);
        foreach ([CodeMode::SEARCH, CodeMode::CALL, CodeMode::EXECUTE] as $name) {
            $listed[$name] = self::SERVER_VERSION;
        }
        $mailbox = $this->registerMailbox($request, $registry);
        foreach ($mailbox as $name) {
            $listed[$name] = self::SERVER_VERSION;
        }

        return Server::builder()
            ->setServerInfo(name: self::SERVER_NAME, version: self::SERVER_VERSION, title: self::SERVER_NAME)
            ->setInstructions(self::INSTRUCTIONS.($runner !== null ? "\n".self::EXECUTE_INSTRUCTIONS."\n" : '').(array_any($report->available, static fn (Operation $operation): bool => str_starts_with($operation->id, 'admin.'))
                ? "\n\nAdministrative owner setup is available. Find the intended owner with admin_users_search, confirm the returned owner and list with the person, then use the admin tools to create or edit their wishlist and items, and admin_members_list (through call_operation) / admin_members_invite / admin_members_update to see who is on it, invite people (as guests, or role owner for co-owners) and change a member's role, all as its owner. These tools act for the named owner, return only the owner view, and audit the actual administrator. They do not expose claims or family-only messages.\n"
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

    /**
     * One read for call_operation and execute_code, through its own route. Its refusals are the
     * ones its own tool gives, so they are safe to pass on.
     *
     * @return array<string, mixed>
     */
    private function read(Request $request, ApiPrincipal $principal, Operation $operation, stdClass $input): array
    {
        $result = $this->run($request, $principal, $operation, self::plain($input));
        if ($result->isError || ! is_array($result->structuredContent)) {
            $content = $result->content[0] ?? null;

            throw new ReadFailure('read_failed', $content instanceof TextContent ? $content->text : null);
        }

        return $result->structuredContent;
    }

    /** @return array<string, mixed> */
    private static function arguments(RequestContext $context): array
    {
        $request = $context->getRequest();
        if (! $request instanceof CallToolRequest) {
            return [];
        }

        return self::plain($request->arguments);
    }

    /**
     * SDK 0.10 keeps the wire's JSON shape (objects as stdClass); the REST call takes plain arrays.
     *
     * @return array<string, mixed>
     */
    private static function plain(mixed $value): array
    {
        $arguments = json_decode((string) json_encode($value, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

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
