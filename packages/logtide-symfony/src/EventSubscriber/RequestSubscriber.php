<?php

declare(strict_types=1);

namespace LogTide\Symfony\EventSubscriber;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\State\HubInterface;
use LogTide\Symfony\Routing\RouteTemplateResolver;
use LogTide\Tracing\HttpServerSpan;
use LogTide\Tracing\Span;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class RequestSubscriber implements EventSubscriberInterface
{
    private const SPAN = '_logtide_span';
    private const SCOPE_OPEN = '_logtide_scope_open';
    private const EXCEPTION = '_logtide_exception';

    private RouteTemplateResolver $routes;

    public function __construct(
        private HubInterface $hub,
        ?RouteTemplateResolver $routes = null,
    ) {
        $this->routes = $routes ?? new RouteTemplateResolver();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 256],
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
            KernelEvents::EXCEPTION => ['onKernelException', 0],
            KernelEvents::TERMINATE => ['onKernelTerminate', -256],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        $this->hub->pushScope();
        $request->attributes->set(self::SCOPE_OPEN, true);

        $scope = $this->hub->getScope();
        $scope->setTag('http.method', $request->getMethod());
        $scope->setTag('http.url', $request->getUri());

        $request->attributes->set('_logtide_start_time', microtime(true));

        // The router listener (priority 32) has not run yet, so the route is normally unknown here and
        // the span is renamed when the response is ready.
        $span = HttpServerSpan::start(
            $this->hub,
            $request->getMethod(),
            $request->headers->get('traceparent'),
            $request->headers->get('tracestate'),
            [
                'http.url' => $request->getUri(),
                'http.target' => $request->getPathInfo(),
                'http.host' => $request->getHost(),
            ],
            $this->routeTemplate($request),
        );

        if ($span !== null) {
            $request->attributes->set(self::SPAN, $span);
        }

        $this->hub->addBreadcrumb(new Breadcrumb(
            type: BreadcrumbType::HTTP,
            message: sprintf('%s %s', $request->getMethod(), $request->getPathInfo()),
            category: 'http.request',
            level: LogLevel::INFO,
            data: [
                'method' => $request->getMethod(),
                'url' => $request->getUri(),
            ],
        ));
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $statusCode = $event->getResponse()->getStatusCode();

        $span = $request->attributes->get(self::SPAN);
        $span = $span instanceof Span ? $span : null;

        HttpServerSpan::setRoute($span, $request->getMethod(), $this->routeTemplate($request));

        if ($statusCode >= 500) {
            $this->hub->captureLog(
                LogLevel::ERROR,
                sprintf('HTTP %d on %s %s', $statusCode, $request->getMethod(), $request->getPathInfo()),
                [
                    'http.status_code' => $statusCode,
                    'http.method' => $request->getMethod(),
                    'http.url' => $request->getUri(),
                ],
            );
        }

        if ($span !== null && !$span->isFinished()) {
            $exception = $request->attributes->get(self::EXCEPTION);
            HttpServerSpan::finish($this->hub, $span, $statusCode, $exception instanceof \Throwable ? $exception : null);
        }

        $this->closeScope($request);
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $exception = $event->getThrowable();

        $this->hub->captureException($exception);

        // the span ends in onKernelResponse, which every error response goes through, once the status is known
        $request->attributes->set(self::EXCEPTION, $exception);
    }

    /** Safety net: a request that never reached the response event still ends its span and scope. */
    public function onKernelTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();

        $span = $request->attributes->get(self::SPAN);
        if ($span instanceof Span && !$span->isFinished()) {
            HttpServerSpan::setRoute($span, $request->getMethod(), $this->routeTemplate($request));
            HttpServerSpan::finish($this->hub, $span, $event->getResponse()?->getStatusCode() ?? 500);
        }

        $this->closeScope($request);
    }

    private function closeScope(Request $request): void
    {
        if ($request->attributes->get(self::SCOPE_OPEN) === true) {
            $request->attributes->set(self::SCOPE_OPEN, false);
            $this->hub->popScope();
        }
    }

    private function routeTemplate(Request $request): ?string
    {
        $route = $request->attributes->get('_route');

        return is_string($route) ? $this->routes->resolve($route) : null;
    }
}
