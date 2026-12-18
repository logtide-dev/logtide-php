<?php

declare(strict_types=1);

namespace LogTide\Symfony\Routing;

use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\RouterInterface;

/**
 * Turns the name of the matched route (`_route`) into its path template (`/users/{id}`), which
 * is what spans are named after: route names are not what other tools show as the route.
 *
 * The compiled URL generator is tried first because it is a cached array; loading the route
 * collection means reading every route definition, so that is the fallback.
 */
class RouteTemplateResolver
{
    /** @var array<string, string|null> */
    private static array $templates = [];

    /** @var array<string, mixed>|null */
    private ?array $compiled = null;

    private bool $compiledLoaded = false;

    public function __construct(
        private readonly ?RouterInterface $router = null,
    ) {
    }

    public function resolve(?string $routeName): ?string
    {
        if ($routeName === null || $routeName === '' || $routeName[0] === '_' || $this->router === null) {
            return null;
        }

        $key = spl_object_id($this->router) . '|' . $routeName;
        if (!array_key_exists($key, self::$templates)) {
            self::$templates[$key] = $this->lookup($routeName);
        }

        return self::$templates[$key];
    }

    private function lookup(string $routeName): ?string
    {
        try {
            $tokens = $this->compiledRoutes()[$routeName][3] ?? null;
            if (is_array($tokens)) {
                return $this->templateFromTokens($tokens);
            }

            if ($this->compiledRoutes() === []) {
                $route = $this->router?->getRouteCollection()->get($routeName);

                return $route?->getPath();
            }
        } catch (\Throwable) {
            // an unreadable route table only costs the route in the span name
        }

        return null;
    }

    /**
     * Tokens are stored last to first: ['text', '/users'] or ['variable', '/', '\d+', 'id'].
     *
     * @param array<int, array<int, mixed>> $tokens
     */
    private function templateFromTokens(array $tokens): string
    {
        $path = '';
        foreach (array_reverse($tokens) as $token) {
            if (($token[0] ?? null) === 'variable') {
                $path .= (string) ($token[1] ?? '') . '{' . (string) ($token[3] ?? '') . '}';
            } else {
                $path .= (string) ($token[1] ?? '');
            }
        }

        return $path === '' ? '/' : $path;
    }

    /** @return array<string, mixed> */
    private function compiledRoutes(): array
    {
        if ($this->compiledLoaded) {
            return $this->compiled ?? [];
        }
        $this->compiledLoaded = true;

        if ($this->router === null || !method_exists($this->router, 'getGenerator')) {
            return [];
        }

        $generator = $this->router->getGenerator();
        if (!$generator instanceof CompiledUrlGenerator) {
            return [];
        }

        $read = \Closure::bind(fn (): array => $this->compiledRoutes, $generator, CompiledUrlGenerator::class);
        $this->compiled = $read();

        return $this->compiled;
    }
}
