<?php

declare(strict_types=1);

namespace App\Jobs\Workspace;

use App\Models\Task;
use App\Services\Workspace\TaskCleanup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Frees what a finished task holds (see TaskCleanup) and archives it. On the
 * queue: the scheduler reaches neither Docker nor the task containers.
 */
class CleanupTaskJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $taskId)
    {
        $this->onQueue('tasks');
    }

    public function handle(TaskCleanup $cleanup): void
    {
        $task = Task::query()->with('workspace')->find($this->taskId);
        if ($task === null || $task->cleaned_at !== null || $task->session_open) {
            return;
        }
        if ($cleanup->cleanup($task)) {
            $task->forceFill(['archived_at' => $task->archived_at ?? now()])->save();
        }
    }
}
