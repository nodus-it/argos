<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Integrations\WorkspaceDaemon\DaemonTransportException;
use App\Integrations\WorkspaceDaemon\WorkspaceDaemonApi;
use App\Integrations\WorkspaceDaemon\WorkspaceDaemonTransport;
use App\Models\Task;
use App\Models\Workspace;

/**
 * Resolves the daemon endpoint of a workspace or of one of its tasks
 * (container name on the workspace network + bearer token) and hands out the
 * transport for it. Every task has a container of its own; the workspace's
 * container keeps the main clone and everything that belongs to no task.
 */
class WorkspaceDaemonClient
{
    public function baseUrl(Workspace $workspace): string
    {
        return 'http://'.$workspace->containerName().':'.(int) config('argos.workspaces.daemon_port', 7777);
    }

    public function for(Workspace $workspace, int $timeoutSeconds = 15): WorkspaceDaemonTransport
    {
        return new WorkspaceDaemonApi($this->baseUrl($workspace), $workspace->daemon_token, $timeoutSeconds);
    }

    public function taskBaseUrl(Task $task): string
    {
        return 'http://'.$task->containerName().':'.(int) config('argos.workspaces.daemon_port', 7777);
    }

    /**
     * The daemon in the task's own container.
     *
     * @param  bool  $start  start the container when it rests; without it a
     *                       call to a resting task fails as unreachable
     *
     * @throws DaemonTransportException when the container does not start
     */
    public function forTask(Task $task, int $timeoutSeconds = 15, bool $start = true): WorkspaceDaemonTransport
    {
        if ($start) {
            app(TaskContainers::class)->ensure($task);
        }

        return new WorkspaceDaemonApi($this->taskBaseUrl($task), $task->daemonToken(), $timeoutSeconds);
    }
}
