<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AutoTaskState;
use App\Jobs\CheckPlanApprovalJob;
use App\Models\ExternalIssueLink;
use Illuminate\Console\Command;

/** Queues a 👍 check for every plan comment of an issue-started automatic run. */
class CheckPlanApprovalsCommand extends Command
{
    protected $signature = 'argos:check-plan-approvals';

    protected $description = 'Approve waiting plans of issue-started automatic runs that got a 👍 on the issue';

    public function handle(): int
    {
        $queued = 0;
        ExternalIssueLink::query()
            ->whereNotNull('plan_comment_id')
            ->whereNotNull('task_id')
            ->whereHas('task', fn ($q) => $q->where('auto_state', AutoTaskState::AwaitingPlanApproval->value))
            ->pluck('id')
            ->each(function (string $id) use (&$queued): void {
                CheckPlanApprovalJob::dispatch($id);
                $queued++;
            });

        $this->info("Queued {$queued} plan check(s).");

        return self::SUCCESS;
    }
}
