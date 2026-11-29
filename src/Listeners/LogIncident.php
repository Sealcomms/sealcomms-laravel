<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Listeners;

use Illuminate\Log\LogManager;
use Psr\Log\LogLevel;
use Sealcomms\Incident\IncidentState;
use Sealcomms\Incident\Severity;
use Sealcomms\Laravel\Events\IncidentOccurred;

/**
 * Default listener: writes each incident to the configured log channel. No storage, no notification.
 */
final class LogIncident
{
    public function __construct(private readonly LogManager $log, private readonly ?string $channel = null)
    {
    }

    public function handle(IncidentOccurred $event): void
    {
        $level = $event->state === IncidentState::Clear ? LogLevel::NOTICE : match ($event->severity) {
            Severity::Critical => LogLevel::CRITICAL,
            Severity::High => LogLevel::ERROR,
            Severity::Medium => LogLevel::WARNING,
            Severity::Low => LogLevel::INFO,
        };
        $suffix = $event->state === null ? '' : ' (' . $event->state->value . ')';
        $logger = $this->channel !== null && $this->channel !== '' ? $this->log->channel($this->channel) : $this->log;
        $logger->log($level, 'sealcomms incident: ' . $event->type->value . $suffix, $event->toArray());
    }
}
