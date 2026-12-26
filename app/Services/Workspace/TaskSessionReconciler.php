<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Enums\ApprovalStatus;
use App\Enums\SessionStatus;
use App\Enums\TaskStatus;
use App\Jobs\Workspace\DrainSessionQueueJob;
use App\Jobs\Workspace\PrepareTaskJob;
use App\Models\Task;
use App\Models\TaskApproval;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the manager's view of sessions in line with the daemon's. Sessions,
 * approvals and running preparations live in the daemon's memory: when it
 * (or its container) restarts, the tasks it knew are gone without a single
 * event. This closes what the daemon no longer knows — the turn ended, the
 * approvals lapsed, the agent slot is free again — and restarts the
 * preparations a restart cut off.
 */
class TaskSessionReconciler
{
    /**
     * A session the daemon does not list yet may just be starting: leave
     * tasks alone that changed this recently.
     */
    public const GRACE_SECONDS = 90;

    public function __construct(
        private readonly TaskNoticeService $notices,
        private readonly WorkspaceNotifier $notifier,
    ) {}

    /**
     * Compare a task with its container's `/health` answer (null: the
     * container is gone). Returns whether its session was closed.
     *
     * @param  array<string, mixed>|null  $health
     */
    public function reconcile(Task $task, ?array $health): bool
    {
        if ($task->updated_at->gte(now()->subSeconds(self::GRACE_SECONDS))) {
            return false;
        }

        if ($task->status === TaskStatus::Preparing && $task->prepare_error === null) {
            // A new daemon instance forgot the preparation: start it again
            // (idempotent, an existing clone is kept).
            if (($health['boot_id'] ?? null) !== Cache::get(TaskPreparer::bootKey($task->id))) {
                PrepareTaskJob::dispatch($task->id);
            }

            return false;
        }

        $known = collect(is_array($health['tasks'] ?? null) ? $health['tasks'] : [])
            ->contains(fn (mixed $t): bool => is_array($t) && ($t['id'] ?? null) === $task->id && ($t['state'] ?? 'closed') !== 'closed');

        return ! $known && $this->closeAll($task->workspace_id, [$task->id]) > 0;
    }

    /** The workspace (re)started: no session survived it. */
    public function afterBoot(Workspace $workspace): void
    {
        $open = Task::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn ($q) => $q->where('session_open', true)
                ->orWhereNotIn('session_status', [SessionStatus::Closed->value, SessionStatus::Error->value]))
            ->pluck('id');
        $this->closeAll($workspace->id, $open->all());
    }

    /**
     * The daemon answered `unknown_task` for a task the manager holds open:
     * close it right away.
     */
    public function forgetSession(Task $task): void
    {
        if ($this->closeLost($task->id)) {
            DrainSessionQueueJob::dispatch($task->workspace_id);
        }
    }

    /**
     * @param  list<mixed>  $taskIds
     */
    private function closeAll(string $workspaceId, array $taskIds): int
    {
        $closed = 0;
        foreach ($taskIds as $id) {
            $closed += $this->closeLost((string) $id) ? 1 : 0;
        }
        if ($closed > 0) {
            DrainSessionQueueJob::dispatch($workspaceId);
        }

        return $closed;
    }

    private function closeLost(string $taskId): bool
    {
        $wasWorking = false;
        $task = DB::transaction(function () use ($taskId, &$wasWorking): ?Task {
            /** @var Task|null $task */
            $task = Task::query()->whereKey($taskId)->lockForUpdate()->first();
            if ($task === null || (! $task->session_open && in_array($task->session_status, [SessionStatus::Closed, SessionStatus::Error], true))) {
                return null;
            }
            $wasWorking = in_array($task->session_status, [SessionStatus::Starting, SessionStatus::Running, SessionStatus::WaitingInput], true);
            $task->forceFill(['session_open' => false, 'session_status' => SessionStatus::Closed])->save();
            TaskApproval::query()->where('task_id', $task->id)->where('status', ApprovalStatus::Pending->value)
                ->update(['status' => ApprovalStatus::Cancelled->value, 'resolved_at' => now()]);

            return $task;
        });
        if ($task === null) {
            return false;
        }

        // What was handed over but never taken died with the session.
        app(TaskService::class)->markUndelivered($task, null);
        if ($wasWorking) {
            $this->notices->systemNotice($task, 'session_lost');
            if ($task->auto_state !== null) {
                app(AutoTaskDriver::class)->onTaskEvents($task, [['type' => 'error', 'data' => ['message' => __('workspaces.events.session_lost')]]]);
            }
        }
        $this->notifier->summaryChanged($task->workspace, $task);

        return true;
    }
}
