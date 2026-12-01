<?php

namespace Lavidya\Laravel;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Lavidya\Laravel\Http\ArrivalController;
use Lavidya\Laravel\Http\CaptureRef;
use Lavidya\Laravel\Http\FeedController;

class LavidyaServiceProvider extends ServiceProvider
{
    /** The package's migrations, published under database/migrations with a timestamp. */
    public const MIGRATIONS = ['create_lavidya_visits_table', 'add_lavidya_ref_to_orders_table', 'add_lavidya_heard_to_orders_table', 'add_lavidya_source_to_orders_table'];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/lavidya.php', 'lavidya');
    }

    public function boot(Router $router): void
    {
        // the ref and source cookies hold nothing secret and are checked (tag pattern, known sources) on every
        // read; left unencrypted, API routes (no EncryptCookies) and the storefront's JS can read them as well
        EncryptCookies::except([config('lavidya.cookie', 'lavidya_ref'), config('lavidya.source_cookie', 'lavidya_src'), CaptureRef::SEEN_COOKIE]);

        // <x-lavidya::heard /> (resources/views/components/heard.blade.php) and its labels (lavidya::heard.*)
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'lavidya');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'lavidya');

        $router->aliasMiddleware('lavidya.ref', CaptureRef::class);
        if (config('lavidya.capture', true)) {
            // through the HTTP kernel: it copies its own groups onto the router when it is built, which
            // would drop a router-only push (e.g. in tests, where the console kernel boots the app first)
            try {
                $this->app->make(HttpKernel::class)->appendMiddlewareToGroup('web', CaptureRef::class);
            } catch (\Throwable) {
                $router->pushMiddlewareToGroup('web', CaptureRef::class);
            }
        }

        if (! $this->app->routesAreCached()) {
            // outside the web group: no session, no CSRF, no cookies; the Bearer key guards it
            $router->get(trim((string) config('lavidya.feed_path', 'lavidya/results'), '/'), FeedController::class)
                ->middleware(ThrottleRequests::class.':60,1')
                ->name('lavidya.feed');
            // where a visitor came from, told by a page a shared cache keeps (or a single-page storefront): no session or CSRF either
            $router->post(trim((string) config('lavidya.arrival_path', 'lavidya/arrival'), '/'), ArrivalController::class)
                ->middleware(ThrottleRequests::class.':300,1')
                ->name('lavidya.arrival');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/lavidya.php' => config_path('lavidya.php')], 'lavidya-config');
            $migrations = [];
            foreach (self::MIGRATIONS as $i => $name) {
                $migrations[__DIR__."/../database/migrations/{$name}.php.stub"] = database_path('migrations/'.date('Y_m_d_His', time() + $i)."_{$name}.php");
            }
            $this->publishes($migrations, 'lavidya-migrations');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/lavidya')], 'lavidya-views');
            $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/lavidya')], 'lavidya-lang');

            $this->commands([Console\InstallCommand::class, Console\CheckCommand::class]);
        }
    }
}
