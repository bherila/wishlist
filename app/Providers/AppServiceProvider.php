<?php

namespace App\Providers;

use App\Api\V1\Auth\AgentAuthCodeRepository;
use App\Api\V1\Auth\ApiPrincipalResolver;
use App\Api\V1\Auth\InternalApiDispatch;
use App\Api\V1\Operations;
use App\Csp\OAuthConsentRedirect;
use App\Domain\Lists\DuplicateCheck\DuplicateCheckDelivery;
use App\Domain\Lists\DuplicateCheck\DuplicateCheckMailboxAccess;
use App\Listeners\UpdateLastLoginDate;
use App\Mail\MailTransports;
use App\Push\MinishlinkTransport;
use App\Push\WebPushTransport;
use App\Support\AdminNavigation;
use App\Support\RateLimits;
use Bherila\GenAiLaravel\Contracts\CompletionDelivery;
use Bherila\GenAiLaravel\Contracts\MailboxAccessResolver;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\ConfigDeploymentFlags;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\PrincipalResolver;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use Bherila\McpLaravelBridge\Http\OperationRoutes;
use BWH\Auth\OAuth\ProviderApplications;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Spatie\Csp\AddCspHeaders;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WebPushTransport::class, MinishlinkTransport::class);

        // The duplicate check's mailbox fallback (config/duplicate_check.php): a guest's own AI
        // client drains it through Wishlist's MCP server, so the package's own REST routes and
        // standalone server stay off; its requests carry no attachments to download.
        $this->app->bind(MailboxAccessResolver::class, DuplicateCheckMailboxAccess::class);
        $this->app->bind(CompletionDelivery::class, DuplicateCheckDelivery::class);
        config(['genai.mcp.rest.enabled' => false, 'genai.mcp.server.enabled' => false]);

        // The agent API: one operation registry, from which the /api/v1 routes, the
        // OpenAPI document, the MCP tools and the TypeScript client are derived.
        $this->app->singleton(OperationRegistry::class, static fn (): OperationRegistry => Operations::registry());
        $this->app->bind(Availability::class, static fn ($app): Availability => new Availability(
            $app->make(OperationRegistry::class),
            new ConfigDeploymentFlags((array) config('agent_api.flags', [])),
        ));
        $this->app->bind(AuthCodeRepository::class, AgentAuthCodeRepository::class);
        $this->app->bind(PrincipalResolver::class, ApiPrincipalResolver::class);
        $this->app->scoped(InternalApiDispatch::class);
        $this->app->singleton(McpHttpPolicy::class, static fn (): McpHttpPolicy => new McpHttpPolicy(
            allowedOrigins: static fn (): array => array_values(array_filter((array) config('agent_api.mcp_allowed_origins', []), is_string(...))),
            allowedHosts: static fn (): array => array_values(array_unique(array_filter([
                McpHttpPolicy::hostFromUrl((string) config('app.url')),
                McpHttpPolicy::hostFromUrl((string) config('bherila-auth.oauth_server.resource', config('app.url'))),
            ]))),
            maxRequestBodyBytes: (int) config('agent_api.mcp_max_body_bytes', 262_144),
            maxResponseBodyBytes: (int) config('agent_api.mcp_max_response_bytes', 1_048_576),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimits::register();
        View::composer('bherila-auth::oauth.authorize', OAuthConsentRedirect::class);
        OperationRoutes::macro();

        // The app switcher: the applications the provider listed at sign-in, kept in the
        // session (auth-laravel ProviderApplications).
        View::composer('layouts.app', static function ($view): void {
            $request = request();
            $self = rtrim((string) config('app.url'), '/');
            $view->with('switcherApps', $request->hasSession() ? array_map(static fn (array $app): array => [
                'name' => $app['name'],
                'url' => $app['url'],
                'current' => rtrim($app['url'], '/') === $self,
            ], ProviderApplications::forRequest($request)) : []);
            $view->with('adminSettingsUrl', app(AdminNavigation::class)->visible($request) ? route('admin.settings') : null);
        });
        MailTransports::register();

        // Register login event listener
        Event::listen(Login::class, UpdateLastLoginDate::class);

        // Register the Spatie CSP middleware globally if the HTTP kernel is available.
        if ($this->app->bound(Kernel::class)) {
            $this->app->make(Kernel::class)
                ->pushMiddleware(AddCspHeaders::class);
        }

        // Vite's <script> and <link> tags carry the same per-request nonce as the
        // policy, so they keep working if a preset ever drops 'self' for scripts.
        if (config('csp.enabled') && config('csp.nonce_enabled', true)) {
            Vite::useCspNonce(app('csp-nonce'));
        }
    }
}
