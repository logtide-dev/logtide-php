<?php

declare(strict_types=1);

namespace LogTide\Laravel\Integration;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\State\Hub;
use LogTide\State\HubInterface;
use LogTide\Tracing\PropagationContext;
use LogTide\Tracing\Span;
use WeakMap;

/**
 * Every job is a CONSUMER span with its own trace. A job dispatched while a span was active
 * continues that trace: the trace context travels in the payload under `logtide`.
 *
 * Breadcrumbs and tracing are independent: `$breadcrumbs` (config `breadcrumbs.queue`) only controls the
 * "Processing job" style breadcrumbs, `$tracing` (config `tracing.queue`) the job spans and the trace
 * context in the payload.
 */
class QueueIntegration
{
    private const PAYLOAD_KEY = 'logtide';

    private static bool $payloadHookRegistered = false;

    /** @var WeakMap<object, Span> */
    private WeakMap $jobSpans;

    /** the span of a job that threw, whose scope stays open until Laravel says whether it failed for good */
    private ?Span $failedSpan = null;

    private bool $failedScopeOpen = false;

    /** @var WeakMap<object, true> the jobs that have a scope of their own open */
    private WeakMap $jobScopes;

    public function __construct(
        private readonly HubInterface $hub,
        private readonly bool $propagateContext = true,
        private readonly bool $breadcrumbs = true,
        private readonly bool $tracing = true,
    ) {
        $this->jobSpans = new WeakMap();
        $this->jobScopes = new WeakMap();
    }

    public function register(): void
    {
        $this->registerPayloadHook();

        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->closeFailedScope();
            $jobName = $event->job->resolveName();
            $this->openJobScope($event->job);

            if ($this->breadcrumbs) {
                $this->hub->addBreadcrumb(new Breadcrumb(
                    type: BreadcrumbType::CUSTOM,
                    message: "Processing job: {$jobName}",
                    category: 'queue.process',
                    data: [
                        'job' => $jobName,
                        'queue' => $event->job->getQueue(),
                        'connection' => $event->connectionName,
                    ],
                ));
            }

            if ($this->tracing) {
                $this->startJobSpan($event->job, $event->connectionName, $jobName);
            }
        });

        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            if ($this->breadcrumbs) {
                $jobName = $event->job->resolveName();

                $this->hub->addBreadcrumb(new Breadcrumb(
                    type: BreadcrumbType::CUSTOM,
                    message: "Processed job: {$jobName}",
                    category: 'queue.processed',
                    data: [
                        'job' => $jobName,
                        'queue' => $event->job->getQueue(),
                        'connection' => $event->connectionName,
                    ],
                ));
            }

            $this->finishJobSpan($event->job, null);
            $this->closeJobScope($event->job);
        });

        // fires for every failed attempt, also the ones that will be retried
        Event::listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            $this->finishJobSpan($event->job, $event->exception);
            $this->keepScopeOfFailed($event->job);
        });

        // the worker is about to look for the next job: a retried failure is over
        Event::listen(Looping::class, function (): void {
            $this->closeFailedScope();
            // the last job before an idle period goes out once flush_interval has passed
            $this->flushDue();
        });

        Event::listen(WorkerStopping::class, function (): void {
            $this->closeFailedScope();
            $this->flushDue();
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            if ($this->breadcrumbs) {
                $jobName = $event->job->resolveName();

                $this->hub->addBreadcrumb(new Breadcrumb(
                    type: BreadcrumbType::CUSTOM,
                    message: "Failed job: {$jobName}",
                    category: 'queue.failed',
                    level: LogLevel::ERROR,
                    data: [
                        'job' => $jobName,
                        'queue' => $event->job->getQueue(),
                        'connection' => $event->connectionName,
                        'exception' => $event->exception->getMessage(),
                    ],
                ));
            }

            $this->finishJobSpan($event->job, $event->exception);
            $this->keepScopeOfFailed($event->job);

            // report it inside the job's trace
            if ($this->failedSpan !== null) {
                $this->hub->getScope()->setSpan($this->failedSpan);
            }
            $this->hub->captureException($event->exception);
            $this->closeFailedScope();
        });
    }

    /**
     * A worker handles many jobs in one process: each gets a scope of its own, with or without
     * spans, so that no tag, user, breadcrumb or trace of one reaches the next.
     */
    private function openJobScope(Job $job): void
    {
        try {
            $scope = $this->hub->pushScope();
            $scope->setPropagationContext($this->contextFromPayload($job) ?? PropagationContext::create());
            $scope->setSpan(null);
            $this->jobScopes[$job] = true;
        } catch (\Throwable) {
            // telemetry must never break a job
        }
    }

    private function closeJobScope(Job $job): void
    {
        if (isset($this->jobScopes[$job])) {
            unset($this->jobScopes[$job]);
            $this->hub->popScope();
        }
    }

    /** The scope of a job that threw stays until Laravel has said whether it failed for good. */
    private function keepScopeOfFailed(Job $job): void
    {
        if (isset($this->jobScopes[$job])) {
            unset($this->jobScopes[$job]);
            $this->failedScopeOpen = true;
        }
    }

    private function startJobSpan(Job $job, string $connectionName, string $jobName): void
    {
        try {
            $queue = $job->getQueue();
            $attributes = [
                'messaging.system' => (string) config("queue.connections.{$connectionName}.driver", $connectionName),
                'messaging.operation.type' => 'process',
                'messaging.message.id' => (string) ($job->getJobId() ?? ''),
                'queue.job' => $jobName,
                'queue.connection' => $connectionName,
                'queue.attempts' => $job->attempts(),
            ];
            if ($queue !== null && $queue !== '') {
                $attributes['messaging.destination.name'] = $queue;
                $attributes['queue.name'] = $queue;
            }

            $span = $this->hub->startSpan("queue.process {$jobName}", [
                'kind' => SpanKind::CONSUMER,
                'attributes' => $attributes,
            ]);

            if ($span !== null) {
                $this->jobSpans[$job] = $span;
            }
        } catch (\Throwable) {
            // tracing must never break a job
        }
    }

    private function finishJobSpan(Job $job, ?\Throwable $exception): void
    {
        if (!isset($this->jobSpans[$job])) {
            return;
        }

        try {
            $span = $this->jobSpans[$job];
            unset($this->jobSpans[$job]);

            if ($exception !== null) {
                $span->recordException($exception);
                $span->setStatus(SpanStatus::ERROR, $exception->getMessage());
            } else {
                $span->setStatus(SpanStatus::OK);
            }
            $this->hub->finishSpan($span);
            $this->failedSpan = $exception !== null ? $span : null;
        } catch (\Throwable) {
            // tracing must never break a job
        }
    }

    private function flushDue(): void
    {
        if ($this->hub instanceof Hub) {
            $this->hub->flushIfDue();
        }
    }

    private function closeFailedScope(): void
    {
        $this->failedSpan = null;
        if ($this->failedScopeOpen) {
            $this->failedScopeOpen = false;
            $this->hub->popScope();
        }
    }

    private function contextFromPayload(Job $job): ?PropagationContext
    {
        if (!$this->propagateContext) {
            return null;
        }

        $carried = $job->payload()[self::PAYLOAD_KEY] ?? null;
        if (!is_array($carried) || !is_string($carried['traceparent'] ?? null)) {
            return null;
        }

        $traceState = is_string($carried['tracestate'] ?? null) ? $carried['tracestate'] : null;

        return PropagationContext::fromTraceparent($carried['traceparent'], $traceState);
    }

    /** Puts the active span's trace context into the payload of every job that gets dispatched. */
    private function registerPayloadHook(): void
    {
        if (!$this->tracing || !$this->propagateContext || self::$payloadHookRegistered || !class_exists(Queue::class)) {
            return;
        }
        self::$payloadHookRegistered = true;

        $hub = $this->hub;
        Queue::createPayloadUsing(static function () use ($hub): array {
            try {
                $span = $hub->getScope()->getSpan();
                if ($span === null || $span->isFinished()) {
                    return [];
                }

                $flags = $span->isSampled() ? '01' : '00';
                $carried = ['traceparent' => "00-{$span->getTraceId()}-{$span->getSpanId()}-{$flags}"];
                if ($span->getTraceState() !== null) {
                    $carried['tracestate'] = $span->getTraceState();
                }

                return [self::PAYLOAD_KEY => $carried];
            } catch (\Throwable) {
                return [];
            }
        });
    }
}
