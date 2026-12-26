<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Integrations\WorkspaceDaemon\DaemonTransportException;
use App\Integrations\WorkspaceDaemon\WorkspaceDaemonTransport;
use App\Models\Task;
use App\Models\Workspace;
use App\Services\Worker\WorkerSidecarManager;
use App\Services\Worker\WorkerSidecars;
use App\Services\Workspace\Environment\EnvironmentResolver;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Docker side of a workspace: its volumes, its own container (main clone,
 * nothing of any task) and one container per task in use. Both run the
 * workspace daemon and an editor. Everything is labelled
 * `argos.workspace=<slug>` for the orphan sweep, task containers also
 * `argos.task=<id>`.
 */
class WorkspaceContainerManager
{
    /** Label naming the task a container belongs to. */
    public const TASK_LABEL = 'argos.task';

    /** Same uid/gid as the worker images' `agent` user (see Dockerfile.compose). */
    private const AGENT_UID = '1000:1000';

    public function __construct(private readonly WorkspaceDaemonClient $daemon) {}

    /** Create both volumes and hand them to the agent user. Idempotent. */
    public function prepareVolumes(Workspace $workspace): void
    {
        foreach ([$workspace->volumeName(), $workspace->agentsVolumeName(), $workspace->cacheVolumeName()] as $volume) {
            $this->mustRun(['docker', 'volume', 'create', '--label', $this->label($workspace), $volume], 30);
        }

        $this->mustRun([
            'docker', 'run', '--rm',
            '-v', $workspace->volumeName().':/workspace',
            '-v', $workspace->agentsVolumeName().':/agents',
            '-v', $workspace->cacheVolumeName().':/cache',
            'alpine:3.20', 'sh', '-c', 'set -- /workspace /workspace/repo /workspace/tasks /workspace/.cache /workspace/.argos /workspace/.argos/baselines /workspace/.argos/outbox /agents /cache /cache/composer /cache/npm && mkdir -p "$@" && chown '.self::AGENT_UID.' "$@"',
        ], 120);
    }

    /**
     * Create what a task's container mounts (its folder, its outbox and its
     * agent home). Conversations from before tasks had their own container
     * are copied over, so they can be resumed.
     */
    public function prepareTaskFolders(Task $task): void
    {
        $this->mustRun([
            'docker', 'run', '--rm', '--network', 'none',
            '-v', $task->workspace->volumeName().':/workspace',
            '-v', $task->workspace->agentsVolumeName().':/agents',
            'alpine:3.20', 'sh', '-c', <<<'SH'
                set -e
                home="/agents/tasks/$2"
                new=0; [ -d "$home" ] || new=1
                set -- "$1" "$2" "$3" "/workspace/tasks/$1" "/workspace/.argos/outbox/$1" /agents/tasks "$home"
                mkdir -p "$4" "$5" "$7"
                if [ "$new" = 1 ]; then
                    for old in /agents/*/projects/-workspace-tasks-"$1"; do
                        [ -d "$old" ] || continue
                        agent="$(basename "$(dirname "$(dirname "$old")")")"
                        mkdir -p "$home/$agent/projects"
                        cp -a "$old" "$home/$agent/projects/"
                    done
                    chown -hR "$3" "$home"
                fi
                chown "$3" "$4" "$5" "$6"
                SH,
            'sh', $task->slug, strtolower($task->id), self::AGENT_UID,
        ], 300);
    }

    /** Delete a removed task's folder and outbox; its conversation stays. */
    public function removeTaskFolders(Task $task): void
    {
        $this->mustRun([
            'docker', 'run', '--rm', '--network', 'none',
            '-v', $task->workspace->volumeName().':/workspace',
            'alpine:3.20', 'rm', '-rf', '/workspace/tasks/'.$task->slug, '/workspace/.argos/outbox/'.$task->slug,
        ], 300);
    }

    /**
     * The `docker run` command for the workspace's own container. The task
     * folders are left out: it runs git and project code of the base branch,
     * and nothing a task wrote may reach that.
     *
     * @return list<string>
     */
    public function runCommand(Workspace $workspace, string $image, WorkerSidecars $sidecars): array
    {
        $volume = $workspace->volumeName();

        return [
            ...$this->baseCommand($workspace, $workspace->containerName(), $sidecars),
            ...$this->mount($volume, '/workspace/repo', 'repo'),
            ...$this->mount($volume, '/workspace/.argos', '.argos'),
            ...$this->mount($volume, '/workspace/.cache', '.cache'),
            '-v', $workspace->agentsVolumeName().':/home/agent/.claude-agents',
            ...$this->daemonEnv($workspace->daemon_token, '/internal/workspaces/'.$workspace->id),
            $image,
        ];
    }

    /**
     * The `docker run` command for a task's container: its own folder, its
     * own conversation and a daemon token that only speaks for this task. Of
     * the rest of the workspace it sees the main clone and the baselines,
     * read-only, and the package caches.
     *
     * @return list<string>
     */
    public function taskRunCommand(Task $task, string $image, WorkerSidecars $sidecars): array
    {
        $workspace = $task->workspace;
        $volume = $workspace->volumeName();

        return [
            ...$this->baseCommand($workspace, $task->containerName(), $sidecars),
            '--label', self::TASK_LABEL.'='.$task->id,
            ...$this->mount($volume, '/workspace/repo', 'repo', readonly: true),
            ...$this->mount($volume, '/workspace/.argos/baselines', '.argos/baselines', readonly: true),
            ...$this->mount($volume, '/workspace/.argos/outbox/'.$task->slug, '.argos/outbox/'.$task->slug),
            ...$this->mount($volume, '/workspace/.cache', '.cache'),
            ...$this->mount($volume, '/workspace/tasks/'.$task->slug, 'tasks/'.$task->slug),
            ...$this->mount($workspace->agentsVolumeName(), '/home/agent/.claude-agents', 'tasks/'.strtolower($task->id)),
            ...$this->daemonEnv($task->daemonToken(), '/internal/workspaces/'.$workspace->id.'/tasks/'.$task->id),
            '-e', 'ARGOS_TASK_ID='.$task->id,
            '-e', 'ARGOS_TASK_SLUG='.$task->slug,
            '-e', 'ARGOS_TASK_SEQ='.$task->last_seq,
            $image,
        ];
    }

    /**
     * Name, limits, hardening, caches and project environment every
     * container of a workspace shares.
     *
     * @return list<string>
     */
    private function baseCommand(Workspace $workspace, string $name, WorkerSidecars $sidecars): array
    {
        $cmd = [
            'docker', 'run', '-d',
            '--name', $name,
            '--hostname', $name,
            '--network', (string) config('argos.workspaces.network', 'argos_ws'),
            '--restart', 'unless-stopped',
            '--label', $this->label($workspace),
            // The workspace's own limits (settings → Resources) win over the installation default.
            '--cpus', $workspace->cpu_limit !== null ? (string) (float) $workspace->cpu_limit : (string) config('argos.workspaces.cpus', '2'),
            '--memory', $workspace->memory_limit_mb !== null ? $workspace->memory_limit_mb.'m' : (string) config('argos.workspaces.memory', '4g'),
            // Agent code runs here: no capabilities, no privilege gain through
            // setuid binaries, and a process limit against fork bombs.
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--pids-limit', (string) (int) config('argos.workspaces.pids_limit', 4096),
            // The workspace's own package caches (see Workspace::cacheVolumeName()).
            ...$this->mount($workspace->cacheVolumeName(), '/home/agent/.composer/cache', 'composer'),
            ...$this->mount($workspace->cacheVolumeName(), '/home/agent/.npm', 'npm'),
            // Dummy key so the project's Laravel boots for artisan/tests; the
            // workspace volume holds nothing this key protects.
            '-e', 'APP_KEY=base64:QXJnb3NXb3JrZXJEdW1teUtleU5vU2VjcmV0c0hlcmU=',
        ];
        foreach ([...$sidecars->env, ...app(EnvironmentResolver::class)->resolve($workspace)] as $key => $value) {
            $cmd[] = '-e';
            $cmd[] = "{$key}={$value}";
        }

        return $cmd;
    }

    /** @return list<string> */
    private function daemonEnv(string $token, string $path): array
    {
        $base = (string) config('argos.workspaces.internal_url').$path;

        return [
            '-e', 'ARGOS_DAEMON_TOKEN='.$token,
            '-e', 'ARGOS_EVENTS_URL='.$base.'/events',
            '-e', 'ARGOS_REPO_CREDENTIAL_URL='.$base.'/repo-credential',
            '-e', 'ARGOS_DAEMON_PORT='.(int) config('argos.workspaces.daemon_port', 7777),
            '-e', 'ARGOS_EDITOR_PORT='.(int) config('argos.workspaces.editor_port', 3000),
        ];
    }

    /** @return list<string> */
    private function mount(string $volume, string $target, string $subpath, bool $readonly = false): array
    {
        return ['--mount', 'type=volume,source='.$volume.',target='.$target.',volume-subpath='.$subpath.($readonly ? ',readonly' : '')];
    }

    /** Start the container (recreated from the image on every start). */
    public function run(Workspace $workspace, string $image, WorkerSidecars $sidecars): void
    {
        $this->remove($workspace);
        $this->mustRun($this->runCommand($workspace, $image, $sidecars), 60);

        if ($sidecars->network !== null) {
            $this->mustRun(['docker', 'network', 'connect', $sidecars->network, $workspace->containerName()], 30);
        }
    }

    public function runTask(Task $task, string $image, WorkerSidecars $sidecars): void
    {
        $this->runQuietly(['docker', 'rm', '-f', $task->containerName()], 30);
        $this->mustRun($this->taskRunCommand($task, $image, $sidecars), 60);

        if ($sidecars->network !== null) {
            $this->mustRun(['docker', 'network', 'connect', $sidecars->network, $task->containerName()], 30);
        }
    }

    /** Stop a task's container (its daemon delivers its last events) and remove it. */
    public function removeTask(Task $task, int $graceSeconds = 10): void
    {
        $this->runQuietly(['docker', 'stop', '-t', (string) $graceSeconds, $task->containerName()], $graceSeconds + 15);
        $this->runQuietly(['docker', 'rm', '-f', $task->containerName()], 30);
    }

    /**
     * Remove every task container of a workspace.
     *
     * @return list<string> ids of the tasks they belonged to
     */
    public function removeTasksBySlug(string $slug): array
    {
        $process = $this->newProcess([
            'docker', 'ps', '-a',
            '--filter', 'label='.WorkerSidecarManager::WORKSPACE_LABEL.'='.$slug,
            '--filter', 'label='.self::TASK_LABEL,
            '--format', '{{.Names}} {{.Label "'.self::TASK_LABEL.'"}}',
        ]);
        $process->setTimeout(30);
        $process->run();

        $ids = [];
        foreach (array_filter(array_map('trim', explode("\n", $process->isSuccessful() ? $process->getOutput() : ''))) as $line) {
            [$name, $id] = explode(' ', $line, 2) + [1 => ''];
            $this->runQuietly(['docker', 'rm', '-f', $name], 30);
            $ids[] = $id;
        }

        return $ids;
    }

    /** The image the workspace's container was started from. */
    public function imageOf(Workspace $workspace): string
    {
        $process = $this->newProcess(['docker', 'inspect', '-f', '{{.Config.Image}}', $workspace->containerName()]);
        $process->setTimeout(15);
        $process->run();
        $image = trim($process->getOutput());
        if (! $process->isSuccessful() || $image === '') {
            throw new RuntimeException('The workspace container is gone');
        }

        return $image;
    }

    public function stop(Workspace $workspace, int $graceSeconds = 20): void
    {
        $this->runQuietly(['docker', 'stop', '-t', (string) $graceSeconds, $workspace->containerName()], $graceSeconds + 15);
    }

    public function remove(Workspace $workspace): void
    {
        $this->removeBySlug($workspace->slug);
    }

    public function removeBySlug(string $slug): void
    {
        $this->runQuietly(['docker', 'rm', '-f', 'argos-ws-'.$slug], 30);
    }

    public function removeVolumesBySlug(string $slug): void
    {
        $this->runQuietly(['docker', 'volume', 'rm', '-f', 'ws_'.$slug, 'ws_'.$slug.'_agents', 'ws_'.$slug.'_cache'], 60);
    }

    public function isRunning(Workspace $workspace): bool
    {
        return $this->containerRuns($workspace->containerName());
    }

    public function isTaskRunning(Task $task): bool
    {
        return $this->containerRuns($task->containerName());
    }

    private function containerRuns(string $name): bool
    {
        $process = $this->newProcess(['docker', 'inspect', '-f', '{{.State.Running}}', $name]);
        $process->setTimeout(15);
        $process->run();

        return $process->isSuccessful() && trim($process->getOutput()) === 'true';
    }

    /**
     * Slugs of all workspace containers Docker knows about.
     *
     * @return list<string>
     */
    public function containerSlugs(): array
    {
        $process = $this->newProcess([
            'docker', 'ps', '-a',
            '--filter', 'label='.WorkerSidecarManager::WORKSPACE_LABEL,
            '--format', '{{.Label "'.WorkerSidecarManager::WORKSPACE_LABEL.'"}}',
        ]);
        $process->setTimeout(30);
        $process->run();
        if (! $process->isSuccessful()) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('trim', explode("\n", $process->getOutput())))));
    }

    /**
     * Poll the daemon's /health until it answers.
     *
     * @return array<string, mixed> the health payload
     */
    public function waitForHealth(Workspace $workspace, int $timeoutSeconds = 90): array
    {
        return $this->pollHealth(fn (): WorkspaceDaemonTransport => $this->daemon->for($workspace, 5), $timeoutSeconds, 2);
    }

    /** @return array<string, mixed> the health payload */
    public function waitForTask(Task $task, int $timeoutSeconds = 90): array
    {
        return $this->pollHealth(fn (): WorkspaceDaemonTransport => $this->daemon->forTask($task, 5, start: false), $timeoutSeconds, 1);
    }

    /**
     * @param  callable(): WorkspaceDaemonTransport  $daemon
     * @return array<string, mixed>
     */
    private function pollHealth(callable $daemon, int $timeoutSeconds, int $interval): array
    {
        $deadline = $this->now() + $timeoutSeconds;
        $last = 'no answer';

        while ($this->now() < $deadline) {
            try {
                return $daemon()->health();
            } catch (DaemonTransportException $e) {
                $last = $e->getMessage();
            }
            $this->sleep($interval);
        }

        throw new RuntimeException("Workspace daemon not healthy after {$timeoutSeconds}s: {$last}");
    }

    private function label(Workspace $workspace): string
    {
        return WorkerSidecarManager::WORKSPACE_LABEL.'='.$workspace->slug;
    }

    /**
     * @param  list<string>  $cmd
     */
    private function mustRun(array $cmd, int $timeout): void
    {
        $process = $this->newProcess($cmd);
        $process->setTimeout($timeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            // Its message is the whole command line — with the secrets passed as -e.
            throw new RuntimeException('docker '.($cmd[1] ?? '').' timed out after '.$timeout.' s');
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException('docker '.($cmd[1] ?? '').' failed (exit '.$process->getExitCode()."):\n".$process->getErrorOutput());
        }
    }

    /**
     * @param  list<string>  $cmd
     */
    private function runQuietly(array $cmd, int $timeout): void
    {
        try {
            $process = $this->newProcess($cmd);
            $process->setTimeout($timeout);
            $process->run();
        } catch (\Throwable) {
            // best-effort — already gone or docker unavailable
        }
    }

    /**
     * @param  list<string>  $cmd
     */
    protected function newProcess(array $cmd): Process
    {
        return new Process($cmd);
    }

    protected function now(): float
    {
        return microtime(true);
    }

    protected function sleep(int $seconds): void
    {
        sleep($seconds);
    }
}
