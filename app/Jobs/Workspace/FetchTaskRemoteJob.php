<?php

declare(strict_types=1);

namespace App\Jobs\Workspace;

use App\Models\Task;
use App\Services\Workspace\WorkspaceDaemonClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** `git fetch` in the task's clone, off the request path. */
class FetchTaskRemoteJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly string $taskId) {}

    public function handle(WorkspaceDaemonClient $daemon): void
    {
        $task = Task::query()->with('workspace')->find($this->taskId);
        if ($task === null) {
            return;
        }

        try {
            $daemon->forTask($task, 90, start: false)->gitFetch($task->slug);
        } catch (Throwable) {
            // Offline remote: the diff uses what the clone has.
        }
    }
}
