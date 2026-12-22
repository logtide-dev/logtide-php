<?php

declare(strict_types=1);

namespace LogTide\Laravel\Tests\Unit;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Facade;
use LogTide\Client;
use LogTide\Laravel\Integration\OctaneIntegration;
use LogTide\Laravel\Integration\QueueIntegration;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Transport\NullTransport;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WorkerIsolationTest extends TestCase
{
    private object $events;

    private Hub $hub;

    private function boot(): void
    {
        if (!class_exists(Facade::class)) {
            $this->markTestSkipped('needs illuminate/support');
        }
        require __DIR__ . '/Fixtures/queue.php';
        $this->events = new class {
            /** @var array<string, \Closure> */
            public array $listeners = [];

            public function listen(string $event, \Closure $listener): void
            {
                $this->listeners[$event] = $listener;
            }

            public function fire(string $name, ?object $event = null): void
            {
                ($this->listeners[$name])($event);
            }
        };
        Facade::setFacadeApplication(new \ArrayObject(['events' => $this->events]));
        $this->hub = new Hub(new Client(Options::fromArray(['default_integrations' => false]), new NullTransport()));
    }

    private static function job(): Job
    {
        $job = (new class ('t') extends TestCase {
            public function job(): Job
            {
                $job = $this->createStub(Job::class);
                $job->method('resolveName')->willReturn('SendMail');
                $job->method('payload')->willReturn([]);

                return $job;
            }
        });

        return $job->job();
    }

    /** @return array<string, array{0: bool}> */
    public static function tracing(): array
    {
        return ['with job spans' => [true], 'without' => [false]];
    }

    /** @dataProvider tracing */
    public function testNothingOfOneJobReachesTheNext(bool $tracing): void
    {
        $this->boot();
        (new QueueIntegration($this->hub, tracing: $tracing))->register();
        $outer = $this->hub->startSpan('around the worker');

        $traces = [];
        foreach ([1, 2] as $i) {
            $job = self::job();
            $this->events->fire(JobProcessing::class, new JobProcessing('redis', $job));
            $this->assertSame([], $this->hub->getScope()->getTags(), "job {$i}");
            $this->assertCount(1, $this->hub->getScope()->getBreadcrumbs()->toArray(), "job {$i}");
            $traces[] = $this->hub->getScope()->getSpan()?->getTraceId();
            $this->hub->getScope()->setTag('customer', "job {$i}");
            $this->events->fire(JobProcessed::class, new JobProcessed('redis', $job));
        }

        $this->assertSame([], $this->hub->getScope()->getTags());
        $this->assertSame([], $this->hub->getScope()->getBreadcrumbs()->toArray());
        if ($tracing) {
            $this->assertCount(3, array_unique([...$traces, $outer->getTraceId()]));
        }
    }

    public function testOctaneGivesEveryRequestAScope(): void
    {
        $this->boot();
        (new OctaneIntegration($this->hub))->register();

        foreach (['Request', 'Task', 'Tick'] as $unit) {
            $this->events->fire("Laravel\\Octane\\Events\\{$unit}Received");
            $this->assertSame([], $this->hub->getScope()->getTags(), $unit);
            $this->hub->getScope()->setTag('customer', $unit);
            $this->events->fire("Laravel\\Octane\\Events\\{$unit}Terminated");
        }

        $this->assertSame([], $this->hub->getScope()->getTags());
    }
}
