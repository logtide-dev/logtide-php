<?php

declare(strict_types=1);

namespace LogTide\WordPress\Tests\Unit\Integration;

use LogTide\Client;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\LogtideSdk;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use LogTide\WordPress\Integration\HttpApiIntegration;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Support/wp-shims.php';

final class HttpApiIntegrationTest extends TestCase
{
    private object $transport;
    private Hub $hub;
    private HttpApiIntegration $integration;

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

        $GLOBALS['__wp_hooks'] = [];
        $this->integration = new HttpApiIntegration();
        $this->integration->setupOnce();
    }

    protected function tearDown(): void
    {
        LogtideSdk::reset();
    }

    /** Runs a request through the same filters WP_Http::request() applies. */
    private function request(string $url, string $method = 'GET', ?array $response = null): array
    {
        $args = apply_filters('http_request_args', ['method' => $method, 'headers' => []], $url);
        $pre = apply_filters('pre_http_request', false, $args, $url);

        if ($pre === false) {
            apply_filters('http_response', $response ?? ['response' => ['code' => 200]], $args, $url);
        }

        return $args;
    }

    public function testOutgoingRequestCarriesTheSpansTraceparent(): void
    {
        $server = $this->hub->startSpan('GET', ['kind' => SpanKind::SERVER]);

        $args = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://api.example.com/x');

        $header = $args['headers']['traceparent'];
        $client = $this->hub->getScope()->getSpan();
        $this->assertNotSame($server, $client);
        $this->assertSame("00-{$server->getTraceId()}-{$client->getSpanId()}-01", $header);
        $this->assertSame($server->getSpanId(), $client->getParentSpanId());
        $this->assertSame(SpanKind::CLIENT, $client->getKind());
    }

    public function testUnsampledTraceSendsFlagZero(): void
    {
        $hub = new Hub(new Client(Options::fromArray(['default_integrations' => false, 'traces_sample_rate' => 0.0]), $this->transport));
        LogtideSdk::setCurrentHub($hub);

        $args = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://api.example.com/x');

        $this->assertStringEndsWith('-00', $args['headers']['traceparent']);
    }

    public function testTraceStateTravelsToo(): void
    {
        $this->hub->getScope()->setPropagationContext(
            \LogTide\Tracing\PropagationContext::fromTraceparent('00-' . str_repeat('a', 32) . '-' . str_repeat('b', 16) . '-01', 'vendor=x'),
        );
        $this->hub->startSpan('GET', ['kind' => SpanKind::SERVER]);

        $args = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://api.example.com/x');

        $this->assertSame('vendor=x', $args['headers']['tracestate']);
    }

    public function testSpanEndsWithStatusOnResponse(): void
    {
        $this->request('https://api.example.com/x', 'POST', ['response' => ['code' => 502]]);

        $span = $this->transport->spans[0];
        $this->assertSame(502, $span->getAttributes()['http.status_code']);
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertNull($this->hub->getScope()->getSpan());
    }

    public function testEqualParallelRequestsDoNotCollide(): void
    {
        $argsA = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://api.example.com/same');
        $argsB = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://api.example.com/same');
        $this->assertNotSame($argsA['headers']['traceparent'], $argsB['headers']['traceparent']);

        // B answers first
        apply_filters('http_response', ['response' => ['code' => 201]], $argsB, 'https://api.example.com/same');
        apply_filters('http_response', ['response' => ['code' => 200]], $argsA, 'https://api.example.com/same');

        $byId = [];
        foreach ($this->transport->spans as $span) {
            $byId[$span->getSpanId()] = $span->getAttributes()['http.status_code'];
        }
        $this->assertCount(2, $byId);
        $this->assertContains(201, $byId);
        $this->assertContains(200, $byId);
        $this->assertNull($this->hub->getScope()->getSpan());
    }

    public function testFailedRequestEndsItsSpan(): void
    {
        apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://down.example.com/');
        do_action('http_request_failed', new \WP_Error('http_request_failed', 'cURL error 6'), 'https://down.example.com/');

        $span = $this->transport->spans[0];
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertSame('cURL error 6', $span->getStatusMessage());
    }

    public function testTransportFailureEndsTheSpanThroughApiDebug(): void
    {
        $args = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://down.example.com/');
        // WP_Http::request() returns a transport error right after this action, never reaching http_response
        do_action('http_api_debug', new \WP_Error('http_request_failed', 'cURL error 28'), 'response', 'WpOrg\Requests\Requests', $args, 'https://down.example.com/');

        $span = $this->transport->spans[0];
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertSame('cURL error 28', $span->getStatusMessage());
        $this->assertNull($this->hub->getScope()->getSpan());
    }

    public function testNonBlockingRequestEndsWithoutAStatusCode(): void
    {
        $args = apply_filters('http_request_args', ['method' => 'POST', 'headers' => [], 'blocking' => false], 'https://hooks.example.com/');
        do_action('http_api_debug', ['response' => ['code' => false]], 'response', 'WpOrg\Requests\Requests', $args, 'https://hooks.example.com/');

        $this->assertCount(1, $this->transport->spans);
        $this->assertArrayNotHasKey('http.status_code', $this->transport->spans[0]->getAttributes());
        $this->assertSame(SpanStatus::OK, $this->transport->spans[0]->getStatus());
    }

    public function testShortCircuitedRequestEndsItsSpan(): void
    {
        $args = apply_filters('http_request_args', ['method' => 'GET', 'headers' => []], 'https://cached.example.com/');
        apply_filters('pre_http_request', ['response' => ['code' => 200]], $args, 'https://cached.example.com/');

        $this->assertCount(1, $this->transport->spans);
    }
}
