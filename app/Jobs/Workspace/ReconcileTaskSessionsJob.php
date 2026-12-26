<?php

declare(strict_types=1);

namespace App\Jobs\Workspace;

use App\Enums\SessionStatus;
use App\Enums\TaskStatus;
use App\Enums\WorkspaceStatus;
use App\Integrations\WorkspaceDaemon\DaemonTransportException;
use App\Models\Task;
use App\Services\Workspace\TaskContainers;
use App\Services\Workspace\TaskSessionReconciler;
use App\Services\Workspace\WorkspaceDaemonClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ask the container of every working or preparing task whether it still
 * holds the session, and close the ones it lost (see TaskSessionReconciler).
 * Runs on the queue: the scheduler reaches neither Docker nor the
 * containers.
 */
class ReconcileTaskSessionsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

    public function handle(WorkspaceDaemonClient $daemon, TaskSessionReconciler $reconciler, TaskContainers $containers): void
    {
        Task::query()
            ->with('workspace')
            ->whereHas('workspace', fn ($q) => $q->where('status', WorkspaceStatus::Running->value))
            ->where(fn ($q) => $q->where('session_open', true)
                ->orWhereNotIn('session_status', [SessionStatus::Closed->value, SessionStatus::Error->value])
                ->orWhere(fn ($q) => $q->where('status', TaskStatus::Preparing->value)->whereNull('prepare_error')))
            ->get()
            ->each(function (Task $task) use ($daemon, $reconciler, $containers): void {
                $health = null;
                if ($containers->isRunning($task)) {
                    try {
                        $health = $daemon->forTask($task, 5, start: false)->health();
                    } catch (DaemonTransportException) {
                        // Unreachable for now (restarting): the next sweep sees the new daemon.
                        return;
                    }
                }
                $reconciler->reconcile($task, $health);
            });
    }
}
