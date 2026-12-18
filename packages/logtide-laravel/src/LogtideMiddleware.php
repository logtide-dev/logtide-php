<?php

declare(strict_types=1);

namespace LogTide\Laravel;

use Closure;
use Illuminate\Http\Request;
use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\State\HubInterface;
use LogTide\Tracing\HttpServerSpan;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class LogtideMiddleware
{
    public function __construct(
        private readonly HubInterface $hub,
    ) {
    }

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $path = $request->getPathInfo();
        $skipPaths = config('logtide.skip_paths', ['/health', '/healthz']);

        foreach ($skipPaths as $skip) {
            if (str_starts_with($path, $skip)) {
                return $next($request);
            }
        }

        return $this->hub->withScope(function () use ($request, $next, $path) {
            $method = $request->getMethod();
            $startTime = microtime(true);

            $span = HttpServerSpan::start(
                $this->hub,
                $method,
                $this->header($request, 'traceparent'),
                $this->header($request, 'tracestate'),
                [
                    'http.url' => $request->fullUrl(),
                    'http.target' => $path,
                    'http.user_agent' => $request->userAgent() ?? '',
                ],
            );

            $this->hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::HTTP,
                "{$method} {$path}",
                category: 'http.request',
            ));

            try {
                /** @var SymfonyResponse $response */
                $response = $next($request);
            } catch (\Throwable $e) {
                HttpServerSpan::setRoute($span, $method, $this->routeTemplate($request));
                // captured while the span is still active, so the log carries its ids
                $this->hub->captureException($e);
                HttpServerSpan::fail($this->hub, $span, $e);
                throw $e;
            }

            $statusCode = $response->getStatusCode();

            // the router has matched by now, which is the first time the template is known
            HttpServerSpan::setRoute($span, $method, $this->routeTemplate($request));

            if ($statusCode >= 500) {
                $this->hub->captureLog(LogLevel::ERROR, "HTTP {$statusCode} {$method} {$path}", [
                    'http.status_code' => $statusCode,
                    'http.duration_ms' => round((microtime(true) - $startTime) * 1000, 2),
                ]);
            }

            HttpServerSpan::finish($this->hub, $span, $statusCode, $this->renderedException($response, $statusCode));

            $response->headers->set('traceparent', HttpServerSpan::responseTraceparent($this->hub, $span));

            return $response;
        });
    }

    private function header(Request $request, string $name): ?string
    {
        $value = $request->header($name);

        return is_string($value) ? $value : null;
    }

    /** `/api/users/{id}`: the matched route's uri with every group prefix, not the path that was requested. */
    private function routeTemplate(Request $request): ?string
    {
        try {
            $route = $request->route();
            if (!is_object($route) || !method_exists($route, 'uri')) {
                return null;
            }

            $uri = (string) $route->uri();

            return '/' . ltrim($uri, '/');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Laravel renders an escaped exception into the response and keeps it on `$response->exception`. */
    private function renderedException(SymfonyResponse $response, int $statusCode): ?\Throwable
    {
        if ($statusCode < 500 || !property_exists($response, 'exception')) {
            return null;
        }

        return $response->exception instanceof \Throwable ? $response->exception : null;
    }
}
