<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ExternalIssueLink;
use App\Services\IssueTracker\PlanApprovalService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks one plan comment for a 👍. Runs on a queue worker: approving talks to
 * the workspace daemon, which the scheduler container cannot reach.
 */
final class CheckPlanApprovalJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $linkId)
    {
        $this->onQueue('default');
    }

    public function handle(PlanApprovalService $service): void
    {
        $link = ExternalIssueLink::query()->with('binding')->find($this->linkId);
        if ($link !== null) {
            $service->check($link);
        }
    }
}
