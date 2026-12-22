<?php

declare(strict_types=1);

namespace LogTide\Laravel\Integration;

use Illuminate\Support\Facades\Event;
use LogTide\State\Hub;
use LogTide\State\HubInterface;
use LogTide\Tracing\PropagationContext;

/**
 * Under Octane one process serves request after request. Each request, task and tick gets a scope
 * of its own, opened before anything of it runs, so that what is recorded outside the HTTP
 * middleware does not stay for the next one.
 */
class OctaneIntegration
{
    public function __construct(
        private readonly HubInterface $hub,
    ) {
    }

    public function register(): void
    {
        foreach (['Request', 'Task', 'Tick'] as $unit) {
            Event::listen("Laravel\\Octane\\Events\\{$unit}Received", function (): void {
                $scope = $this->hub->pushScope();
                $scope->setSpan(null);
                $scope->setPropagationContext(PropagationContext::create());
            });
            Event::listen("Laravel\\Octane\\Events\\{$unit}Terminated", function (): void {
                $this->hub->popScope();
                if ($this->hub instanceof Hub) {
                    $this->hub->flushIfDue();
                }
            });
        }
    }
}
