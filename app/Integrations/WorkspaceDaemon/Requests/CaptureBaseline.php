<?php

declare(strict_types=1);

namespace App\Integrations\WorkspaceDaemon\Requests;

/** POST /baselines — record which checks already fail on a base commit. */
class CaptureBaseline extends DaemonRequest
{
    public function resolveEndpoint(): string
    {
        return '/baselines';
    }
}
