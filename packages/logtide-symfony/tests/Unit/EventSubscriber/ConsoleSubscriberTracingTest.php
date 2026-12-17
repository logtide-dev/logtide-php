<?php

declare(strict_types=1);

namespace LogTide\Symfony\Tests\Unit\EventSubscriber;

use LogTide\Client;
use LogTide\Enum\SpanStatus;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Symfony\EventSubscriber\ConsoleSubscriber;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class ConsoleSubscriberTracingTest extends TestCase
{
    private object $transport;
    private Hub $hub;
    private ConsoleSubscriber $subscriber;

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
        $this->subscriber = new ConsoleSubscriber($this->hub);
    }

    private function runCommand(string $name, int $exit = 0, ?\Throwable $error = null): void
    {
        $command = new Command($name);
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onConsoleCommand(new ConsoleCommandEvent($command, $input, $output));
        if ($error !== null) {
            $this->subscriber->onConsoleError(new ConsoleErrorEvent($input, $output, $error, $command));
        }
        $this->subscriber->onConsoleTerminate(new ConsoleTerminateEvent($command, $input, $output, $exit));
    }

    public function testEachCommandInAWorkerHasItsOwnTrace(): void
    {
        $this->runCommand('app:first');
        $this->runCommand('app:second');

        $this->assertCount(2, $this->transport->spans);
        $this->assertNotSame($this->transport->spans[0]->getTraceId(), $this->transport->spans[1]->getTraceId());
        $this->assertNull($this->transport->spans[1]->getParentSpanId());
        $this->assertNull($this->hub->getScope()->getSpan());
    }

    public function testNameCarriesTheCommand(): void
    {
        $this->runCommand('app:import');

        $this->assertSame('console.command app:import', $this->transport->spans[0]->getOperation());
        $this->assertSame(SpanStatus::OK, $this->transport->spans[0]->getStatus());
    }

    public function testNonZeroExitIsAnError(): void
    {
        $this->runCommand('app:fail', 2);

        $this->assertSame(SpanStatus::ERROR, $this->transport->spans[0]->getStatus());
        $this->assertSame(2, $this->transport->spans[0]->getAttributes()['console.exit_code']);
    }

    public function testExceptionIsRecordedOnTheSpan(): void
    {
        $this->runCommand('app:boom', 1, new \RuntimeException('exploded'));

        $span = $this->transport->spans[0];
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertSame('exploded', $span->getStatusMessage());
        $this->assertSame('exception', $span->getEvents()[0]['name']);
        $this->assertSame('exploded', $span->getEvents()[0]['attributes']['exception.message']);
    }

    public function testMessengerWorkerLoopFlushesWhatIsDue(): void
    {
        $events = ConsoleSubscriber::getSubscribedEvents();
        $this->assertArrayHasKey('Symfony\\Component\\Messenger\\Event\\WorkerRunningEvent', $events);

        $transport = new class implements TransportInterface {
            public int $flushes = 0;

            public function sendLogs(array $events): void
            {
                $this->flushes++;
            }

            public function sendSpans(array $spans): void
            {
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };
        // a batch transport over the spy, so the interval logic is the real one
        $options = Options::fromArray(['default_integrations' => false, 'flush_interval' => 20, 'batch_size' => 100]);
        $batch = new \LogTide\Transport\BatchTransport($transport, $transport, $options);
        $hub = new Hub(new Client($options, $batch));
        $hub->captureLog(\LogTide\Enum\LogLevel::INFO, 'job done');

        $subscriber = new ConsoleSubscriber($hub);
        $subscriber->onWorkerRunning(new \stdClass());
        $this->assertSame(0, $transport->flushes);

        usleep(40_000);
        $subscriber->onWorkerRunning(new \stdClass());
        $this->assertSame(1, $transport->flushes);
    }
}
