<?php

namespace App\Providers;

use App\Listeners\UpdateLastLoginDate;
use App\Mail\MailTransports;
use App\Push\MinishlinkTransport;
use App\Push\WebPushTransport;
use App\Support\RateLimits;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Spatie\Csp\AddCspHeaders;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WebPushTransport::class, MinishlinkTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimits::register();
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
