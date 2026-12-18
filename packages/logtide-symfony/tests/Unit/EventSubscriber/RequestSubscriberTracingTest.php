<?php

declare(strict_types=1);

namespace LogTide\Symfony\Tests\Unit\EventSubscriber;

use LogTide\Client;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Symfony\EventSubscriber\RequestSubscriber;
use LogTide\Symfony\Routing\RouteTemplateResolver;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class RequestSubscriberTracingTest extends TestCase
{
    private const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const PARENT = '00f067aa0ba902b7';

    private object $transport;
    private Hub $hub;
    private RequestSubscriber $subscriber;
    private HttpKernelInterface $kernel;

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
        $this->hub = new Hub(new Client(
            Options::fromArray(['default_integrations' => false]),
            $this->transport,
        ));
        $this->subscriber = new RequestSubscriber($this->hub, new RouteTemplateResolver(null));
        $this->kernel = $this->createMock(HttpKernelInterface::class);
    }

    /** @param array<string, string> $server */
    private function handle(Request $request, int $status = 200, ?\Throwable $exception = null, ?string $route = null): Response
    {
        $this->subscriber->onKernelRequest(new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        // the router listener runs after this subscriber and sets the matched route
        if ($route !== null) {
            $request->attributes->set('_route', $route);
        }

        if ($exception !== null) {
            $this->subscriber->onKernelException(
                new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception),
            );
        }

        $response = new Response('', $status);
        $this->subscriber->onKernelResponse(new ResponseEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $this->subscriber->onKernelTerminate(new TerminateEvent($this->kernel, $request, $response));

        return $response;
    }

    public function testNameIsMethodAndRouteTemplateIsSetAtTheEnd(): void
    {
        $subscriber = new RequestSubscriber($this->hub, new class (null) extends RouteTemplateResolver {
            public function resolve(?string $routeName): ?string
            {
                return $routeName === 'user_show' ? '/users/{id}' : null;
            }
        });
        $this->subscriber = $subscriber;

        $this->handle(Request::create('/users/42'), route: 'user_show');

        $span = $this->transport->spans[0];
        $this->assertSame('GET /users/{id}', $span->getOperation());
        $this->assertSame('/users/{id}', $span->getAttributes()['http.route']);
        $this->assertSame('/users/42', $span->getAttributes()['http.target']);
        $this->assertSame(SpanKind::SERVER, $span->getKind());
    }

    public function testNoRouteMeansMethodOnlyNeverTheRawPathOrTheRouteName(): void
    {
        $this->handle(Request::create('/does/not/exist'), 404);

        $this->assertSame('GET', $this->transport->spans[0]->getOperation());
        $this->assertArrayNotHasKey('http.route', $this->transport->spans[0]->getAttributes());
    }

    public function testInboundTraceparentIsTheParent(): void
    {
        $request = Request::create('/x');
        $request->headers->set('traceparent', '00-' . self::TRACE . '-' . self::PARENT . '-01');
        $request->headers->set('tracestate', 'vendor=1');

        $this->handle($request);

        $span = $this->transport->spans[0];
        $this->assertSame(self::TRACE, $span->getTraceId());
        $this->assertSame(self::PARENT, $span->getParentSpanId());
        $this->assertSame('vendor=1', $span->getTraceState());
    }

    public function testUnsampledInboundRequestIsNotExported(): void
    {
        $request = Request::create('/x');
        $request->headers->set('traceparent', '00-' . self::TRACE . '-' . self::PARENT . '-00');

        $this->handle($request);

        $this->assertCount(0, $this->transport->spans);
    }

    public function testEachRequestHasItsOwnTraceAndTheScopeIsRestored(): void
    {
        $this->handle(Request::create('/a'));
        $this->handle(Request::create('/b'));

        $this->assertNotSame($this->transport->spans[0]->getTraceId(), $this->transport->spans[1]->getTraceId());
        $this->assertNull($this->transport->spans[1]->getParentSpanId());
        $this->assertNull($this->hub->getScope()->getSpan());
    }

    public function testServerErrorFromAnExceptionRecordsTheException(): void
    {
        $this->handle(Request::create('/boom'), 500, new \RuntimeException('kaboom'));

        $span = $this->transport->spans[0];
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertSame('kaboom', $span->getStatusMessage());
        $this->assertSame('exception', $span->getEvents()[0]['name']);
        $this->assertSame('kaboom', $span->getEvents()[0]['attributes']['exception.message']);
    }

    public function testNotFoundExceptionKeepsStatusOk(): void
    {
        $this->handle(Request::create('/missing'), 404, new \RuntimeException('nope'));

        $this->assertSame(SpanStatus::OK, $this->transport->spans[0]->getStatus());
        $this->assertSame([], $this->transport->spans[0]->getEvents());
    }

    public function testTerminateFinishesASpanThatNeverGotAResponse(): void
    {
        $request = Request::create('/x');
        $this->subscriber->onKernelRequest(new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onKernelTerminate(new TerminateEvent($this->kernel, $request, new Response()));

        $this->assertCount(1, $this->transport->spans);
        $this->assertNull($this->hub->getScope()->getSpan());
    }
}
