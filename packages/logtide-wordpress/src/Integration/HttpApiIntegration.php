<?php

declare(strict_types=1);

namespace LogTide\WordPress\Integration;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\Integration\IntegrationInterface;
use LogTide\LogtideSdk;
use LogTide\Tracing\Span;

use function LogTide\getTraceHeaders;

/**
 * Outgoing requests made with the WordPress HTTP API become CLIENT spans, and carry the
 * `traceparent` of that span so the service on the other side continues the trace.
 */
class HttpApiIntegration implements IntegrationInterface
{
    private const REQUEST_ID = '_logtide_request_id';

    /** @var array<string, array{span: ?Span, start: float, url: string, method: string}> pending requests by request id */
    private array $pendingRequests = [];

    public function getName(): string
    {
        return 'wordpress.http';
    }

    public function setupOnce(): void
    {
        // the span has to exist before the headers are final, so it starts in http_request_args
        add_filter('http_request_args', [$this, 'onRequestArgs'], 9999, 2);
        add_filter('pre_http_request', [$this, 'onPreRequest'], 9999, 3);
        add_filter('http_response', [$this, 'onResponse'], 10, 3);
        // fires for every answer, failures included, which http_response does not
        add_action('http_api_debug', [$this, 'onApiDebug'], 10, 5);
        add_action('http_request_failed', [$this, 'onRequestFailed'], 10, 2);
    }

    public function teardown(): void
    {
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function onRequestArgs(array $args, string $url): array
    {
        try {
            $hub = LogtideSdk::getCurrentHub();
            $method = strtoupper((string) ($args['method'] ?? 'GET'));

            $span = $hub->startSpan("HTTP {$method}", [
                'kind' => SpanKind::CLIENT,
                'attributes' => [
                    'http.method' => $method,
                    'http.url' => $url,
                    'server.address' => (string) parse_url($url, PHP_URL_HOST),
                ],
            ]);

            if ($span === null) {
                return $args;
            }

            $headers = $args['headers'] ?? [];
            if (is_array($headers)) {
                foreach (getTraceHeaders() as $name => $value) {
                    $headers[$name] = $value;
                }
                $args['headers'] = $headers;
            }

            // identifies this request in http_response, even when equal requests run side by side
            $args[self::REQUEST_ID] = $span->getSpanId();
            $this->pendingRequests[$span->getSpanId()] = [
                'span' => $span,
                'start' => microtime(true),
                'url' => $url,
                'method' => $method,
            ];
        } catch (\Throwable) {
            // tracing must never break an outgoing request
        }

        return $args;
    }

    /**
     * @param false|array<string, mixed>|\WP_Error $response
     * @param array<string, mixed> $parsedArgs
     * @return false|array<string, mixed>|\WP_Error
     */
    public function onPreRequest(mixed $response, array $parsedArgs, string $url): mixed
    {
        $hub = LogtideSdk::getCurrentHub();
        $method = strtoupper((string) ($parsedArgs['method'] ?? 'GET'));

        $hub->addBreadcrumb(new Breadcrumb(
            BreadcrumbType::HTTP,
            "{$method} {$url}",
            category: 'http.outbound',
            data: [
                'method' => $method,
                'url' => $url,
            ],
        ));

        // another filter answered the request itself: http_response will not run for it
        if ($response !== false) {
            $pending = $this->takePending($parsedArgs, $method, $url);
            if ($pending !== null) {
                $this->finish($pending, $response instanceof \WP_Error ? $response : null, null);
            }
        }

        return $response;
    }

    /**
     * @param array<string, mixed>|\WP_Error $response
     * @param array<string, mixed> $parsedArgs
     * @return array<string, mixed>|\WP_Error
     */
    public function onResponse(mixed $response, array $parsedArgs, string $url): mixed
    {
        $hub = LogtideSdk::getCurrentHub();
        $method = strtoupper((string) ($parsedArgs['method'] ?? 'GET'));

        $pending = $this->takePending($parsedArgs, $method, $url);

        $duration = $pending !== null
            ? (microtime(true) - $pending['start']) * 1000
            : 0.0;

        if ($response instanceof \WP_Error) {
            $errorMessage = $response->get_error_message();

            if ($pending !== null) {
                $this->finish($pending, $response, null);
            }

            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::HTTP,
                "HTTP error: {$errorMessage}",
                category: 'http.outbound',
                level: LogLevel::ERROR,
                data: [
                    'method' => $method,
                    'url' => $url,
                    'error' => $errorMessage,
                    'duration_ms' => round($duration, 2),
                ],
            ));

            return $response;
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        if ($pending !== null) {
            $this->finish($pending, null, $statusCode);
        }

        $hub->addBreadcrumb(new Breadcrumb(
            BreadcrumbType::HTTP,
            "Response {$statusCode} from {$url}",
            category: 'http.outbound',
            level: $statusCode >= 400 ? LogLevel::WARN : LogLevel::INFO,
            data: [
                'method' => $method,
                'url' => $url,
                'status_code' => $statusCode,
                'duration_ms' => round($duration, 2),
            ],
        ));

        return $response;
    }

    /**
     * WordPress returns a failed request without going through http_response, so this is where
     * connection errors end their span, and where non blocking requests end theirs.
     *
     * @param array<string, mixed>|\WP_Error $response
     * @param array<string, mixed> $parsedArgs
     */
    public function onApiDebug(mixed $response, string $context, string $class, array $parsedArgs, string $url): void
    {
        if ($context !== 'response') {
            return;
        }

        $pending = $this->takePending($parsedArgs, strtoupper((string) ($parsedArgs['method'] ?? 'GET')), $url);
        if ($pending === null) {
            return;
        }

        if ($response instanceof \WP_Error) {
            $this->finish($pending, $response, null);

            return;
        }

        $code = is_array($response) ? ($response['response']['code'] ?? false) : false;
        $this->finish($pending, null, is_int($code) ? $code : null);
    }

    /**
     * Kept for transports that report a failure only through the action of this name.
     */
    public function onRequestFailed(\WP_Error $error, string $url): void
    {
        foreach ($this->pendingRequests as $id => $pending) {
            if ($pending['url'] === $url) {
                unset($this->pendingRequests[$id]);
                $this->finish($pending, $error, null);

                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $parsedArgs
     * @return array{span: ?Span, start: float, url: string, method: string}|null
     */
    private function takePending(array $parsedArgs, string $method, string $url): ?array
    {
        $id = $parsedArgs[self::REQUEST_ID] ?? null;
        if (is_string($id) && isset($this->pendingRequests[$id])) {
            $pending = $this->pendingRequests[$id];
            unset($this->pendingRequests[$id]);

            return $pending;
        }

        return null;
    }

    /** @param array{span: ?Span, start: float, url: string, method: string} $pending */
    private function finish(array $pending, ?\WP_Error $error, ?int $statusCode): void
    {
        $span = $pending['span'];
        if ($span === null) {
            return;
        }

        try {
            if ($error !== null) {
                $span->setStatus(SpanStatus::ERROR, $error->get_error_message());
            } else {
                if ($statusCode !== null) {
                    $span->setAttribute('http.status_code', $statusCode);
                }
                $span->setStatus(($statusCode ?? 0) >= 400 ? SpanStatus::ERROR : SpanStatus::OK);
            }
            LogtideSdk::getCurrentHub()->finishSpan($span);
        } catch (\Throwable) {
            // tracing must never break an outgoing request
        }
    }
}
