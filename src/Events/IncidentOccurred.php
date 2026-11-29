<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Events;

use Sealcomms\Incident\IncidentEvent;
use Sealcomms\Incident\IncidentState;
use Sealcomms\Incident\IncidentType;
use Sealcomms\Incident\Severity;

/**
 * Laravel event carrying one Sealcomms incident (SPEC 12.1). The context never holds
 * keys, tokens, nonces, payloads, decrypted content, query strings or handshake ids.
 */
final class IncidentOccurred
{
    public readonly IncidentType $type;
    public readonly Severity $severity;
    public readonly ?IncidentState $state;

    public function __construct(public readonly IncidentEvent $incident)
    {
        $this->type = $incident->type;
        $this->severity = $incident->severity;
        $this->state = $incident->state;
    }

    public function isStateIncident(): bool
    {
        return $this->type->isState();
    }

    public function isRaise(): bool
    {
        return $this->state === IncidentState::Raise;
    }

    public function isClear(): bool
    {
        return $this->state === IncidentState::Clear;
    }

    /**
     * @return array{type: string, severity: string, state: string|null, verified: bool, code: string|null, http_status: int|null, context: array<string, string|null>}
     */
    public function toArray(): array
    {
        return $this->incident->toArray();
    }
}
