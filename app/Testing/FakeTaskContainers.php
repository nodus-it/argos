<?php

declare(strict_types=1);

namespace App\Testing;

use App\Models\Task;
use App\Models\Workspace;
use App\Services\Workspace\TaskContainers;

/** Task containers that are always up — no Docker in tests and E2E fake mode. */
class FakeTaskContainers extends TaskContainers
{
    /** @var list<string> Tasks whose container was stopped. */
    public array $stopped = [];

    public bool $running = true;

    public function __construct() {}

    public function ensure(Task $task): void {}

    public function isRunning(Task $task): bool
    {
        return $this->running;
    }

    public function stop(Task $task): void
    {
        $this->stopped[] = $task->id;
        Task::query()->whereKey($task->id)->toBase()->update(['container_used_at' => null]);
    }

    public function discard(Task $task): void
    {
        $this->stop($task);
    }

    public function stopAll(Workspace $workspace): void {}

    public function purge(string $workspaceSlug): void {}
}
