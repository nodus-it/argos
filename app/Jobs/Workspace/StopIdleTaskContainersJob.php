<?php

declare(strict_types=1);

namespace App\Jobs\Workspace;

use App\Enums\AutoTaskState;
use App\Enums\GateRunStatus;
use App\Enums\SessionStatus;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\WorkspaceGateRun;
use App\Services\Workspace\TaskContainers;
use App\Services\Workspace\TaskService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Stops the containers of tasks nobody used for
 * ARGOS_TASK_IDLE_MINUTES. A task that works, waits for an answer or runs
 * its checks keeps its container.
 */
class StopIdleTaskContainersJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $timeout = 600;

    public int $tries = 1;

    public function handle(TaskContainers $containers, TaskService $tasks): void
    {
        $minutes = (int) config('argos.workspaces.task_idle_minutes', 30);
        if ($minutes <= 0) {
            return;
        }

        Task::query()
            ->with('workspace')
            ->whereHas('workspace')
            ->where('container_used_at', '<', now()->subMinutes($minutes))
            ->where('status', '!=', TaskStatus::Preparing->value)
            ->whereNull('queued_at')
            ->whereNotIn('session_status', [SessionStatus::Starting->value, SessionStatus::Running->value, SessionStatus::WaitingInput->value])
            ->where(fn ($q) => $q->whereNull('auto_state')->orWhereIn('auto_state', AutoTaskState::idleValues()))
            ->whereNotIn('id', WorkspaceGateRun::query()->select('task_id')->where('status', GateRunStatus::Running->value))
            ->get()
            ->each(function (Task $task) use ($containers, $tasks): void {
                if ($task->session_open) {
                    $tasks->close($task);
                }
                $containers->stop($task);
            });
    }
}
