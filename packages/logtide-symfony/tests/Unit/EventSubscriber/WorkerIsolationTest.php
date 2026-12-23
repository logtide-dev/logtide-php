<?php

declare(strict_types=1);

namespace LogTide\Symfony\Tests\Unit\EventSubscriber;

use LogTide\Client;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Symfony\EventSubscriber\ConsoleSubscriber;
use LogTide\Transport\NullTransport;
use PHPUnit\Framework\TestCase;

/** `messenger:consume` is one command that handles many messages. */
final class WorkerIsolationTest extends TestCase
{
    public function testEveryMessageHasItsOwnScopeAndTrace(): void
    {
        $hub = new Hub(new Client(Options::fromArray(['default_integrations' => false]), new NullTransport()));
        $subscriber = new ConsoleSubscriber($hub);
        $command = $hub->startSpan('console.command messenger:consume');
        $events = ConsoleSubscriber::getSubscribedEvents();

        $traces = [];
        foreach (['Handled', 'Failed'] as $outcome) {
            $message = new class {
                public function getEnvelope(): object
                {
                    return new class {
                        public function getMessage(): object
                        {
                            return new \stdClass();
                        }
                    };
                }
            };
            $subscriber->{$events['Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent'][0]}($message);
            $traces[] = $hub->getScope()->getSpan()->getTraceId();
            $this->assertSame([], $hub->getScope()->getTags());
            $hub->getScope()->setTag('customer', 'one');
            $subscriber->{$events["Symfony\\Component\\Messenger\\Event\\WorkerMessage{$outcome}Event"][0]}($message);
            $this->assertSame($command, $hub->getScope()->getSpan());
        }

        $this->assertCount(3, array_unique([...$traces, $command->getTraceId()]));
        $this->assertSame([], $hub->getScope()->getTags());
    }
}
