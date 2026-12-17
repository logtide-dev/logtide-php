<?php

declare(strict_types=1);

namespace LogTide\Symfony\Tests\Unit\Routing;

use LogTide\Symfony\Routing\RouteTemplateResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

final class RouteTemplateResolverTest extends TestCase
{
    private function router(): Router
    {
        $routes = new RouteCollection();
        $routes->add('user_show', new Route('/users/{id}', requirements: ['id' => '\d+']));
        $routes->add('post_show', new Route('/blog/{year}/{slug}'));
        $routes->add('home', new Route('/'));
        $routes->add('files', new Route('/files/{path}.{_format}', ['_format' => 'html']));

        $loader = new class ($routes) implements \Symfony\Component\Config\Loader\LoaderInterface {
            public function __construct(private readonly RouteCollection $routes)
            {
            }

            public function load(mixed $resource, ?string $type = null): mixed
            {
                return $this->routes;
            }

            public function supports(mixed $resource, ?string $type = null): bool
            {
                return true;
            }

            public function getResolver(): \Symfony\Component\Config\Loader\LoaderResolverInterface
            {
                return new \Symfony\Component\Config\Loader\LoaderResolver();
            }

            public function setResolver(\Symfony\Component\Config\Loader\LoaderResolverInterface $resolver): void
            {
            }
        };

        $router = new Router($loader, 'routes', ['generator_class' => CompiledUrlGenerator::class, 'generator_dumper_class' => CompiledUrlGeneratorDumper::class, 'cache_dir' => null]);
        $router->setContext(new RequestContext());

        return $router;
    }

    public function testResolvesPathTemplateNotTheRouteName(): void
    {
        $resolver = new RouteTemplateResolver($this->router());

        $this->assertSame('/users/{id}', $resolver->resolve('user_show'));
        $this->assertSame('/blog/{year}/{slug}', $resolver->resolve('post_show'));
        $this->assertSame('/', $resolver->resolve('home'));
    }

    public function testUnknownOrMissingRouteIsNull(): void
    {
        $resolver = new RouteTemplateResolver($this->router());

        $this->assertNull($resolver->resolve('nope'));
        $this->assertNull($resolver->resolve(null));
        $this->assertNull((new RouteTemplateResolver(null))->resolve('user_show'));
    }

    public function testInternalRoutesAreIgnored(): void
    {
        $resolver = new RouteTemplateResolver($this->router());

        $this->assertNull($resolver->resolve('_wdt'));
    }
}
