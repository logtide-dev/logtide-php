<?php

declare(strict_types=1);

namespace LogTide\WordPress\Tests\Unit;

use LogTide\Client;
use LogTide\LogtideSdk;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Transport\TransportInterface;
use LogTide\WordPress\LogtideWordPress;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/wp-shims.php';

final class WpDieLoggingTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_hooks'] = [];
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        $GLOBALS['__wp_hooks'] = [];
        LogtideSdk::reset();
    }

    public function testWpDieIsLoggedOnce(): void
    {
        $transport = new class implements TransportInterface {
            /** @var list<object> */
            public array $logs = [];

            public function sendLogs(array $events): void
            {
                $this->logs = array_merge($this->logs, $events);
            }

            public function sendSpans(array $spans): void
            {
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };
        $hub = new Hub(new Client(Options::fromArray(['default_integrations' => false]), $transport));
        LogtideSdk::setCurrentHub($hub);

        // what init() does after creating the hub
        foreach (['registerHooks' => [$hub], 'registerIntegrations' => [[]]] as $method => $args) {
            $reflection = new \ReflectionMethod(LogtideWordPress::class, $method);
            $reflection->invoke(null, ...$args);
        }

        $handled = [];
        $handler = apply_filters('wp_die_handler', static function ($message) use (&$handled): void {
            $handled[] = $message;
        });
        $handler('Something broke', 'Error');
        $hub->flush();

        $this->assertSame(['Something broke'], $handled);
        $this->assertCount(1, $transport->logs);
    }
}
