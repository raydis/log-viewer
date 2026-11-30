<?php

namespace Raydis\LogViewer;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Blade;
use Illuminate\Routing\Router;
use Raydis\LogViewer\Console\BuildCommand;
use Raydis\LogViewer\Console\ClearCommand;
use Raydis\LogViewer\Console\HashCommand;
use Raydis\LogViewer\Console\InstallCommand;
use Raydis\LogViewer\Console\UpdateCommand;
use Raydis\LogViewer\Console\UninstallCommand;
use Raydis\LogViewer\Services\LogFileManager;
use Raydis\LogViewer\Services\LogParser;
use Raydis\LogViewer\Http\Middleware\InjectLogViewerShortcutMiddleware;

class RaydisLogViewerServiceProvider extends ServiceProvider
{
    /**
     * Register any package services.
     *
     * @return void
     */
    public function register(): void
    {
        // Recursively merge package configuration so newly added config keys
        // are always available even if the host application has an older published config file.
        $this->mergeConfigRecursively(
            __DIR__ . '/../config/raydis-log-viewer.php',
            'raydis-log-viewer'
        );

        // Bind singleton services
        $this->app->singleton('raydis-log-viewer', function () {
            return new RaydisLogViewer();
        });

        // Backward compatibility alias for singleton
        $this->app->alias('raydis-log-viewer', 'raytech-log-viewer');
        $this->app->alias('raydis-log-viewer', RaydisLogViewer::class);

        $this->app->singleton(LogFileManager::class, function () {
            return new LogFileManager();
        });

        $this->app->singleton(LogParser::class, function () {
            return new LogParser();
        });
    }

    /**
     * Recursively merge configuration with default package values.
     * Preserves user-defined config keys while automatically supplying newly added package defaults.
     *
     * @param string $path
     * @param string $key
     * @return void
     */
    protected function mergeConfigRecursively(string $path, string $key): void
    {
        $config = $this->app['config']->get($key, []);
        $default = require $path;
        $this->app['config']->set($key, array_replace_recursive($default, $config));

        // Sync with legacy config key for backward compatibility
        if ($key === 'raydis-log-viewer') {
            $legacy = $this->app['config']->get('raytech-log-viewer', []);
            if (!empty($legacy)) {
                $this->app['config']->set($key, array_replace_recursive($this->app['config']->get($key, []), $legacy));
            }
            $this->app['config']->set('raytech-log-viewer', $this->app['config']->get($key));
        }
    }

    /**
     * Bootstrap any package services.
     *
     * @return void
     */
    public function boot(): void
    {
        // Register console commands & publishable resources
        if ($this->app->runningInConsole()) {
            // Config publishing
            $this->publishes([
                __DIR__ . '/../config/raydis-log-viewer.php' => config_path('raydis-log-viewer.php'),
            ], 'raydis-log-viewer-config');
            $this->publishes([
                __DIR__ . '/../config/raydis-log-viewer.php' => config_path('raydis-log-viewer.php'),
            ], 'raytech-log-viewer-config');

            // Views publishing (optional for user overrides)
            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/raydis-log-viewer'),
            ], 'raydis-log-viewer-views');
            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/raydis-log-viewer'),
            ], 'raytech-log-viewer-views');

            // Assets publishing: Publishes js, css, img into public/raydis/ (NO public/vendor folder)
            $this->publishes([
                __DIR__ . '/../public/css' => public_path('raydis/css'),
                __DIR__ . '/../public/js'  => public_path('raydis/js'),
                __DIR__ . '/../public/img' => public_path('raydis/img'),
            ], 'raydis-log-viewer-assets');
            $this->publishes([
                __DIR__ . '/../public/css' => public_path('raydis/css'),
                __DIR__ . '/../public/js'  => public_path('raydis/js'),
                __DIR__ . '/../public/img' => public_path('raydis/img'),
            ], 'raytech-log-viewer-assets');

            $this->commands([
                BuildCommand::class,
                InstallCommand::class,
                UpdateCommand::class,
                UninstallCommand::class,
                ClearCommand::class,
                HashCommand::class,
            ]);
        }

        // Load package views
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'raydis-log-viewer');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'raytech-log-viewer');

        // Load package routes
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        // Register Blade directives for manual hotkey placement if preferred
        Blade::directive('logViewerShortcut', function () {
            return "<?php echo \\Raydis\\LogViewer\\RaydisLogViewer::renderShortcutScript(); ?>";
        });
        Blade::directive('raydisLogViewerShortcut', function () {
            return "<?php echo \\Raydis\\LogViewer\\RaydisLogViewer::renderShortcutScript(); ?>";
        });
        Blade::directive('raytechLogViewerShortcut', function () {
            return "<?php echo \\Raydis\\LogViewer\\RaydisLogViewer::renderShortcutScript(); ?>";
        });

        // Register global shortcut auto-injection middleware into the 'web' group
        if (!$this->app->runningInConsole()) {
            /** @var Router $router */
            $router = $this->app->make(Router::class);
            $router->pushMiddlewareToGroup('web', InjectLogViewerShortcutMiddleware::class);
            $router->aliasMiddleware('raydis.shortcut', InjectLogViewerShortcutMiddleware::class);
            $router->aliasMiddleware('raytech.shortcut', InjectLogViewerShortcutMiddleware::class);
        }
    }
}
