<?php

declare(strict_types=1);

namespace LogTide\WordPress\Tests\Unit\Integration;

use LogTide\Client;
use LogTide\Enum\SpanKind;
use LogTide\LogtideSdk;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use LogTide\WordPress\Integration\DatabaseIntegration;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Support/wp-shims.php';

final class DatabaseIntegrationTest extends TestCase
{
    private object $transport;
    private Hub $hub;

    protected function setUp(): void
    {
        $this->transport = new class implements TransportInterface {
            /** @var Span[] */
            public array $spans = [];

            public function sendLogs(array $events): void
            {
            }

            public function sendSpans(array $spans): void
            {
                $this->spans = array_merge($this->spans, $spans);
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };
        $this->hub = new Hub(new Client(Options::fromArray(['default_integrations' => false]), $this->transport));
        LogtideSdk::setCurrentHub($this->hub);

        $now = microtime(true);
        $GLOBALS['wpdb'] = (object) [
            'dbname' => 'wordpress',
            'queries' => [
                ["SELECT option_value FROM wp_options WHERE option_name = 'siteurl' LIMIT 1", 0.002, 'require, get_option', $now - 0.05],
                ["UPDATE wp_users SET user_email = 'a@b.c' WHERE ID = 7", 0.010, 'wp_update_user', $now - 0.03],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        LogtideSdk::reset();
    }

    public function testQueriesBecomeClientSpansOfTheRequestWithoutValues(): void
    {
        $server = $this->hub->startSpan('GET', ['kind' => SpanKind::SERVER]);

        (new DatabaseIntegration())->processQueries();

        $this->assertCount(2, $this->transport->spans);
        [$first, $second] = $this->transport->spans;
        $this->assertSame(SpanKind::CLIENT, $first->getKind());
        $this->assertSame($server->getSpanId(), $first->getParentSpanId());
        $this->assertSame('mysql', $first->getAttributes()['db.system']);
        $this->assertSame(
            'SELECT option_value FROM wp_options WHERE option_name = ? LIMIT ?',
            $first->getAttributes()['db.query.text'],
        );
        $this->assertSame('UPDATE wp_users SET user_email = ? WHERE ID = ?', $second->getAttributes()['db.query.text']);
        $this->assertEqualsWithDelta(2.0, $first->getDurationMs(), 0.1);
        $this->assertStringNotContainsString('a@b.c', json_encode($second->getAttributes()));
    }

    public function testNoActiveSpanNoQuerySpans(): void
    {
        (new DatabaseIntegration())->processQueries();

        $this->assertCount(0, $this->transport->spans);
    }

    public function testSpansCanBeTurnedOff(): void
    {
        $this->hub->startSpan('GET', ['kind' => SpanKind::SERVER]);

        (new DatabaseIntegration(100.0, false))->processQueries();

        $this->assertCount(0, $this->transport->spans);
    }
}
