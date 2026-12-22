<?php

declare(strict_types=1);

namespace LogTide\Laravel\Tests\Unit;

use LogTide\Laravel\LogtideServiceProvider;
use LogTide\LogtideSdk;
use LogTide\State\HubInterface;
use PHPUnit\Framework\TestCase;

final class DeliveryConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        LogtideSdk::reset();
    }

    public function testTheDeliveryLimitsOfTheConfigReachTheSdk(): void
    {
        if (!class_exists(\Illuminate\Support\ServiceProvider::class)) {
            $this->markTestSkipped('needs illuminate/support');
        }
        // only as much of the application as register() uses
        $app = new class ([
            'logtide' => ['max_buffer_bytes' => 1000, 'max_batch_bytes' => 2000, 'flush_timeout' => 3000],
        ]) implements \ArrayAccess, \Illuminate\Contracts\Foundation\CachesConfiguration {
            private object $config;

            /** @var array<string, \Closure> */
            private array $bindings = [];

            /** @param array<string, mixed> $values */
            public function __construct(array $values)
            {
                $this->config = new class ($values) {
                    /** @param array<string, mixed> $values */
                    public function __construct(private array $values)
                    {
                    }

                    public function get(string $key, mixed $default = null): mixed
                    {
                        return $this->values[$key] ?? $default;
                    }

                    public function set(string $key, mixed $value): void
                    {
                        $this->values[$key] = $value;
                    }
                };
            }

            // the config is in place: the package file, which reads the environment, is not merged
            public function configurationIsCached(): bool
            {
                return true;
            }

            public function getCachedConfigPath(): string
            {
                return '';
            }

            public function getCachedServicesPath(): string
            {
                return '';
            }

            public function bind(string $id, \Closure $make): void
            {
                $this->bindings[$id] = $make;
            }

            public function singleton(string $id, \Closure $make): void
            {
                $this->bindings[$id] = $make;
            }

            public function make(string $id): mixed
            {
                return $id === 'config' ? $this->config : $this->bindings[$id]($this);
            }

            public function offsetExists(mixed $offset): bool
            {
                return $offset === 'config';
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->make((string) $offset);
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };

        (new LogtideServiceProvider($app))->register();
        $options = $app->make(HubInterface::class)->getClient()->getOptions();

        $file = (string) file_get_contents(__DIR__ . '/../../config/logtide.php');
        foreach (['MAX_BUFFER_BYTES', 'MAX_BATCH_BYTES', 'FLUSH_TIMEOUT'] as $name) {
            $this->assertStringContainsString("LOGTIDE_{$name}", $file);
        }
        $this->assertSame([1000, 2000, 3000], [
            $options->getMaxBufferBytes(), $options->getMaxBatchBytes(), $options->getFlushTimeout(),
        ]);
    }
}
