<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Enums\WorkspaceStatus;
use App\Integrations\WorkspaceDaemon\DaemonTransportException;
use App\Models\Task;
use App\Models\Workspace;
use App\Services\Demo\TraefikRouter;
use App\Services\Worker\WorkerSidecarManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The container each task has to itself. It starts when something needs the
 * task (see WorkspaceDaemonClient::forTask()), runs the workspace's image
 * and is thrown away when the task rests; files and conversation live on the
 * workspace's volumes.
 */
class TaskContainers
{
    /** A container seen running is trusted this long (seconds). */
    private const SEEN_FOR = 20;

    /** `container_used_at` is written at most this often (seconds). */
    private const TOUCH_THROTTLE = 60;

    public function __construct(
        private readonly WorkspaceContainerManager $containers,
        private readonly WorkerSidecarManager $sidecars,
        private readonly TraefikRouter $router,
        private readonly ConfigRepositoryService $configs,
    ) {}

    /**
     * Make sure the task's container runs and answers.
     *
     * @throws DaemonTransportException when it can't
     */
    public function ensure(Task $task): void
    {
        $workspace = $task->workspace;
        if ($workspace->status !== WorkspaceStatus::Running) {
            throw new DaemonTransportException((string) __('workspaces.errors.not_running'), null, 'not_running');
        }

        $this->touch($task);
        if (Cache::has($this->seenKey($task))) {
            return;
        }

        try {
            Cache::lock('argos:task-container:'.$task->id, 180)->block(120, function () use ($task, $workspace): void {
                if (! $this->containers->isTaskRunning($task)) {
                    $this->start($task, $workspace);
                }
                Cache::put($this->seenKey($task), true, self::SEEN_FOR);
            });
        } catch (Throwable $e) {
            Log::channel('argos')->warning('Task container did not start', ['task' => $task->id, 'error' => $e->getMessage()]);

            throw new DaemonTransportException((string) __('workspaces.errors.task_container', ['message' => $e->getMessage()]), null, 'task_container', $e);
        }
    }

    public function isRunning(Task $task): bool
    {
        return $this->containers->isTaskRunning($task);
    }

    /** Stop and remove the task's container; its files stay. */
    public function stop(Task $task): void
    {
        $this->router->removeRoute(TraefikRouter::taskCodeKey($task->id));
        $this->containers->removeTask($task);
        Cache::forget($this->seenKey($task));
        Task::query()->whereKey($task->id)->toBase()->update(['container_used_at' => null]);
        $task->container_used_at = null;
    }

    /** The task is over: its container and its files go, the conversation stays. */
    public function discard(Task $task): void
    {
        $this->stop($task);
        $this->containers->removeTaskFolders($task);
    }

    /** Stop every task container of a workspace (it stops, or starts with a new image). */
    public function stopAll(Workspace $workspace): void
    {
        $this->purge($workspace->slug);
        Task::query()->where('workspace_id', $workspace->id)->whereNotNull('container_used_at')->toBase()->update(['container_used_at' => null]);
    }

    /** Remove task containers and editor routes by workspace slug alone (orphans included). */
    public function purge(string $workspaceSlug): void
    {
        foreach ($this->containers->removeTasksBySlug($workspaceSlug) as $taskId) {
            $this->router->removeRoute(TraefikRouter::taskCodeKey($taskId));
            Cache::forget('argos:task-container-seen:'.$taskId);
        }
    }

    /** Record that the task is in use, so the idle stop leaves its container alone. */
    public function touch(Task $task): void
    {
        if ($task->container_used_at !== null && $task->container_used_at->diffInSeconds(now()) < self::TOUCH_THROTTLE) {
            return;
        }
        // Not through the model: `updated_at` means activity in the conversation.
        Task::query()->whereKey($task->id)->toBase()->update(['container_used_at' => now()]);
        $task->container_used_at = now();
        $task->syncOriginalAttribute('container_used_at');
    }

    private function start(Task $task, Workspace $workspace): void
    {
        $this->containers->prepareTaskFolders($task);
        // The same image the workspace runs: a changed environment applies to
        // both with the workspace's next start.
        $image = $this->containers->imageOf($workspace);
        $this->configs->provide($task, $this->containers, $image);
        $this->containers->runTask($task, $image, $this->sidecars->connection($workspace));
        $this->containers->waitForTask($task);
        $this->router->writeTaskCodeRoute($task, (int) config('argos.workspaces.editor_port', 3000));
    }

    private function seenKey(Task $task): string
    {
        return 'argos:task-container-seen:'.$task->id;
    }
}
