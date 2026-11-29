<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Incidents;

use Illuminate\Contracts\Events\Dispatcher;
use Psr\EventDispatcher\EventDispatcherInterface;
use Sealcomms\Incident\IncidentEvent;
use Sealcomms\Laravel\Events\IncidentOccurred;

/**
 * PSR-14 dispatcher handing core incidents to Laravel's event dispatcher.
 */
final class LaravelEventDispatcher implements EventDispatcherInterface
{
    public function __construct(private readonly Dispatcher $events)
    {
    }

    public function dispatch(object $event): object
    {
        if ($event instanceof IncidentEvent) {
            $this->events->dispatch(new IncidentOccurred($event));
        }

        return $event;
    }
}
