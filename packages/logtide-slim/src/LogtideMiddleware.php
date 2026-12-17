<?php

declare(strict_types=1);

namespace LogTide\Slim;

use LogTide\Middleware\Psr15Middleware;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Interfaces\RouteResolverInterface;
use Slim\Routing\RoutingResults;

/**
 * Traces every request as a server span named `{METHOD} {route pattern}`, mount prefixes included.
 *
 * The route is read from the request when the routing middleware ran before this one. When this
 * middleware is outermost (the usual `$app->add()` order) pass `$app->getRouteResolver()` and the
 * route is resolved here.
 */
class LogtideMiddleware extends Psr15Middleware
{
    /**
     * @param string[] $skipPaths
     */
    private readonly ?RouteResolverInterface $resolver;

    public function __construct(
        array $skipPaths = ['/health', '/healthz'],
        ?RouteResolverInterface $routeResolver = null,
    ) {
        parent::__construct($skipPaths);
        $this->resolver = $routeResolver;
    }

    protected function resolveRoute(ServerRequestInterface $request): ?string
    {
        try {
            $route = $request->getAttribute('route');
            if (!$route instanceof RouteInterface && $this->resolver !== null) {
                $results = $request->getAttribute('routingResults');
                if (!$results instanceof RoutingResults) {
                    $results = $this->resolver->computeRoutingResults(
                        $request->getUri()->getPath(),
                        $request->getMethod(),
                    );
                }
                $identifier = $results->getRouteIdentifier();
                if ($results->getRouteStatus() === RoutingResults::FOUND && $identifier !== null) {
                    $route = $this->resolver->resolveRoute($identifier);
                }
            }

            if (!$route instanceof RouteInterface) {
                return null;
            }

            return self::stripConstraints($route->getPattern());
        } catch (\Throwable) {
            return null;
        }
    }

    /** `/users/{id:[0-9]+}` becomes `/users/{id}`: the regex is not part of the name. */
    private static function stripConstraints(string $pattern): string
    {
        return (string) preg_replace('/\{([A-Za-z_][A-Za-z0-9_]*):(?:[^{}]|\{[^{}]*\})*\}/', '{$1}', $pattern);
    }
}
