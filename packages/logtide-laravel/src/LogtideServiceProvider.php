<?php

declare(strict_types=1);

namespace LogTide\Laravel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;
use LogTide\Laravel\Integration\CacheBreadcrumbIntegration;
use LogTide\Laravel\Integration\QueryBreadcrumbIntegration;
use LogTide\Laravel\Integration\QuerySpanIntegration;
use LogTide\Laravel\Integration\OctaneIntegration;
use LogTide\Laravel\Integration\QueueIntegration;
use LogTide\LogtideSdk;
use LogTide\State\HubInterface;

class LogtideServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/logtide.php', 'logtide');

        $this->app->bind(QueueIntegration::class, function ($app): QueueIntegration {
            return new QueueIntegration(
                $app->make(HubInterface::class),
                (bool) $app['config']->get('logtide.tracing.queue_context', true),
                (bool) $app['config']->get('logtide.breadcrumbs.queue', true),
                (bool) $app['config']->get('logtide.tracing.queue', true),
            );
        });

        $this->app->singleton(HubInterface::class, function (): HubInterface {
            $config = $this->app['config']->get('logtide', []);

            return LogtideSdk::init(array_filter([
                'dsn' => $config['dsn'] ?? null,
                'service' => $config['service'] ?? 'laravel',
                'environment' => $config['environment'] ?? 'production',
                'release' => $config['release'] ?? null,
                'hostname' => $config['hostname'] ?? null,
                'batch_size' => $config['batch_size'] ?? 100,
                'flush_interval' => $config['flush_interval'] ?? 5000,
                'max_buffer_size' => $config['max_buffer_size'] ?? 20000,
                'max_retries' => $config['max_retries'] ?? 30,
                'max_buffer_bytes' => $config['max_buffer_bytes'] ?? 16777216,
                'max_batch_bytes' => $config['max_batch_bytes'] ?? 5242880,
                'flush_timeout' => $config['flush_timeout'] ?? 10000,
                'traces_sample_rate' => $config['traces_sample_rate'] ?? 1.0,
                'debug' => $config['debug'] ?? false,
                'send_default_pii' => $config['send_default_pii'] ?? false,
            ], static fn (mixed $value): bool => $value !== null));
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/logtide.php' => $this->app->configPath('logtide.php'),
        ], 'logtide-config');

        $this->registerMiddleware();
        $this->registerLogChannel();

        $config = $this->app['config']->get('logtide.breadcrumbs', []);

        if ($config['db_queries'] ?? true) {
            $this->app->make(QueryBreadcrumbIntegration::class)->register();
        }

        if ($config['cache'] ?? true) {
            $this->app->make(CacheBreadcrumbIntegration::class)->register();
        }

        if (class_exists(\Laravel\Octane\Events\RequestReceived::class)) {
            (new OctaneIntegration($this->app->make(HubInterface::class)))->register();
        }

        $tracing = $this->app['config']->get('logtide.tracing', []);

        // job spans and job breadcrumbs are separate switches: the integration is needed if either is on
        if (($config['queue'] ?? true) || ($tracing['queue'] ?? true)) {
            $this->app->make(QueueIntegration::class)->register();
        }

        if ($tracing['db_queries'] ?? true) {
            $this->app->make(QuerySpanIntegration::class)->register();
        }
    }

    private function registerMiddleware(): void
    {
        /** @var Kernel $kernel */
        $kernel = $this->app->make(Kernel::class);
        $kernel->pushMiddleware(LogtideMiddleware::class);
    }

    private function registerLogChannel(): void
    {
        $this->app['config']->set('logging.channels.logtide', [
            'driver' => 'custom',
            'via' => LogChannel::class,
            'level' => 'debug',
        ]);
    }
}
