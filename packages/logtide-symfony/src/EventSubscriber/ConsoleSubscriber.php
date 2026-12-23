<?php

declare(strict_types=1);

namespace LogTide\Symfony\EventSubscriber;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\SpanKind;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\Enum\SpanStatus;
use LogTide\State\Hub;
use LogTide\State\HubInterface;
use LogTide\Tracing\PropagationContext;
use LogTide\Tracing\Span;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class ConsoleSubscriber implements EventSubscriberInterface
{
    private ?Span $currentSpan = null;

    private ?Span $messageSpan = null;

    private bool $messageScopeOpen = false;

    public function __construct(
        private HubInterface $hub,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onConsoleCommand', 128],
            ConsoleEvents::TERMINATE => ['onConsoleTerminate', -128],
            ConsoleEvents::ERROR => ['onConsoleError', 0],
            // by name: symfony/messenger is optional. Fired on every iteration of `messenger:consume`, idle ones too.
            'Symfony\Component\Messenger\Event\WorkerRunningEvent' => ['onWorkerRunning', 0],
            'Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent' => ['onMessageReceived', 128],
            'Symfony\Component\Messenger\Event\WorkerMessageHandledEvent' => ['onMessageHandled', -128],
            'Symfony\Component\Messenger\Event\WorkerMessageFailedEvent' => ['onMessageFailed', -128],
        ];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $commandName = $command?->getName() ?? 'unknown';

        $this->hub->pushScope();

        $scope = $this->hub->getScope();
        $scope->setTag('console.command', $commandName);
        // a worker runs many commands in one process: every command is its own trace
        $scope->setPropagationContext(PropagationContext::create());

        $this->currentSpan = $this->hub->startSpan("console.command {$commandName}", [
            'attributes' => ['console.command' => $commandName],
        ]);

        $this->hub->addBreadcrumb(new Breadcrumb(
            type: BreadcrumbType::CONSOLE,
            message: sprintf('Running command: %s', $commandName),
            category: 'console.command',
            level: LogLevel::INFO,
            data: [
                'command' => $commandName,
            ],
        ));
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        $exitCode = $event->getExitCode();

        if ($this->currentSpan !== null) {
            $this->currentSpan->setAttribute('console.exit_code', $exitCode);

            // an error reported earlier already set the status and its message
            if ($this->currentSpan->getStatus() !== SpanStatus::ERROR) {
                $this->currentSpan->setStatus($exitCode === 0 ? SpanStatus::OK : SpanStatus::ERROR);
            }
            $this->hub->finishSpan($this->currentSpan);
            $this->currentSpan = null;
        }

        $this->hub->popScope();
    }

    /** A worker handles message after message: each gets a scope and a trace of its own. */
    public function onMessageReceived(object $event): void
    {
        $this->finishMessage(null);
        $scope = $this->hub->pushScope();
        $this->messageScopeOpen = true;
        $scope->setSpan(null);
        $scope->setPropagationContext(PropagationContext::create());

        try {
            if (!method_exists($event, 'getEnvelope')) {
                return;
            }
            $name = $event->getEnvelope()->getMessage()::class;
            $this->messageSpan = $this->hub->startSpan("messenger.consume {$name}", [
                'kind' => SpanKind::CONSUMER,
                'attributes' => ['messaging.operation.type' => 'process'],
            ]);
        } catch (\Throwable) {
            // telemetry must never break a worker
        }
    }

    public function onMessageHandled(object $event): void
    {
        $this->finishMessage(null);
    }

    public function onMessageFailed(object $event): void
    {
        $this->finishMessage(method_exists($event, 'getThrowable') ? $event->getThrowable() : new \RuntimeException('failed'));
    }

    private function finishMessage(?\Throwable $error): void
    {
        if ($this->messageSpan !== null) {
            if ($error !== null) {
                $this->messageSpan->recordException($error);
            }
            $this->messageSpan->setStatus($error === null ? SpanStatus::OK : SpanStatus::ERROR, $error?->getMessage());
            $this->hub->finishSpan($this->messageSpan);
            $this->messageSpan = null;
        }
        if ($this->messageScopeOpen) {
            $this->messageScopeOpen = false;
            $this->hub->popScope();
        }
    }

    /** Sends what is due by `flush_interval` between messages of a Messenger worker. */
    public function onWorkerRunning(object $event): void
    {
        if ($this->hub instanceof Hub) {
            $this->hub->flushIfDue();
        }
    }

    public function onConsoleError(ConsoleErrorEvent $event): void
    {
        $error = $event->getError();

        $this->hub->captureException($error);

        if ($this->currentSpan !== null) {
            $this->currentSpan->setAttribute('error', true);
            $this->currentSpan->setAttribute('error.type', get_class($error));
            $this->currentSpan->setAttribute('error.message', $error->getMessage());
            $this->currentSpan->recordException($error);
            $this->currentSpan->setStatus(SpanStatus::ERROR, $error->getMessage());
        }
    }
}
