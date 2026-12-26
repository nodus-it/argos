<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\WorkspaceStatus;
use App\Jobs\Workspace\CleanupTaskJob;
use App\Models\Task;
use Illuminate\Console\Command;

/**
 * Cleans up finished tasks (done or cancelled) once their workspace's
 * `cleanup_after_days` have passed: preview, worktree and database go, the
 * task moves to the archive with its conversation readable. Remote branches
 * and pull requests are kept.
 * Tasks of a stopped workspace wait for a pass while it runs.
 */
class CleanupFinishedTasksCommand extends Command
{
    protected $signature = 'argos:tasks:cleanup {--dry-run : List what would be cleaned up}';

    protected $description = 'Remove preview, worktree and database of tasks that finished long enough ago.';

    public function handle(): int
    {
        $cleaned = 0;

        Task::query()
            ->with('workspace')
            // A stopped workspace is cleaned up on a later pass.
            ->whereHas('workspace', fn ($q) => $q->where('status', WorkspaceStatus::Running->value))
            ->whereNotNull('done_at')
            ->whereNull('cleaned_at')
            ->where('session_open', false)
            ->each(function (Task $task) use (&$cleaned): void {
                if ($task->done_at === null || $task->done_at->gt(now()->subDays($task->workspace->cleanup_after_days))) {
                    return;
                }
                if ($this->option('dry-run')) {
                    $this->line('[dry-run] Cleaning up '.$task->workspace->slug.'/'.$task->slug);
                    $cleaned++;

                    return;
                }
                CleanupTaskJob::dispatch($task->id);
                $this->line('Cleaning up '.$task->workspace->slug.'/'.$task->slug);
                $cleaned++;
            });

        $this->info("{$cleaned} finished task(s) handed to the queue for clean-up.");

        return self::SUCCESS;
    }
}
