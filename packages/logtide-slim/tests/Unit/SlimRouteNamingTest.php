<?php

declare(strict_types=1);

namespace LogTide\Slim\Tests\Unit;

use LogTide\Client;
use LogTide\LogtideSdk;
use LogTide\Options;
use LogTide\Slim\LogtideMiddleware;
use LogTide\State\Hub;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Routing\RouteCollectorProxy;

final class SlimRouteNamingTest extends TestCase
{
    private object $transport;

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
        LogtideSdk::setCurrentHub(new Hub(new Client(
            Options::fromArray(['default_integrations' => false]),
            $this->transport,
        )));
    }

    protected function tearDown(): void
    {
        LogtideSdk::reset();
    }

    private function app(bool $withResolver): \Slim\App
    {
        $app = AppFactory::create();
        $app->group('/api/v1', function (RouteCollectorProxy $group): void {
            $group->get('/users/{id:[0-9]+}', function (ServerRequestInterface $request, ResponseInterface $response) {
                $response->getBody()->write('ok');
                return $response;
            });
        });
        $app->addRoutingMiddleware();
        $app->add(new LogtideMiddleware([], $withResolver ? $app->getRouteResolver() : null));

        return $app;
    }

    public function testRouteWithMountPrefixAndNoRegexWhenResolverIsGiven(): void
    {
        $this->app(true)->handle((new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/v1/users/42'));

        $span = $this->transport->spans[0];
        $this->assertSame('GET /api/v1/users/{id}', $span->getOperation());
        $this->assertSame('/api/v1/users/{id}', $span->getAttributes()['http.route']);
        $this->assertSame('/api/v1/users/42', $span->getAttributes()['http.target']);
    }

    public function testOutermostMiddlewareWithoutResolverFallsBackToMethodOnly(): void
    {
        $this->app(false)->handle((new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/v1/users/42'));

        $this->assertSame('GET', $this->transport->spans[0]->getOperation());
    }
}
