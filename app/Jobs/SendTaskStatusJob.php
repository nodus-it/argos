<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\TaskCallbackStatus;
use App\Integrations\TicketWebhook\Requests\PostTaskStatus;
use App\Integrations\TicketWebhook\TicketWebhookConnector;
use App\Models\Task;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the system that handed a task over what its status is now. Sent a few
 * seconds late and with the status of that moment, so a short change back and
 * forth stays quiet.
 */
class SendTaskStatusJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const SETTLE_SECONDS = 5;

    public int $tries = 4;

    public int $uniqueFor = 900;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public readonly string $taskId) {}

    public function uniqueId(): string
    {
        return $this->taskId;
    }

    /** Queue a message when the task's status is not the one last sent. */
    public static function dispatchIfChanged(Task $task): void
    {
        if ($task->callback_url !== null && TaskCallbackStatus::of($task)->value !== $task->callback_status) {
            self::dispatch($task->id)->delay(self::SETTLE_SECONDS)->afterCommit();
        }
    }

    public function handle(): void
    {
        $task = Task::query()->with('workspace')->find($this->taskId);
        if ($task === null || $task->callback_url === null) {
            return;
        }
        $status = TaskCallbackStatus::of($task);
        if ($status->value === $task->callback_status) {
            return;
        }

        try {
            (new TicketWebhookConnector($task->callback_url))->send(new PostTaskStatus($this->payload($task, $status)));
        } catch (Throwable $e) {
            // The URL may carry a secret and shows up in transport errors.
            Log::channel('argos')->info('Task status webhook failed', ['task' => $task->id, 'error' => $e::class]);

            throw $e;
        }

        Task::query()->whereKey($task->id)->toBase()->update(['callback_status' => $status->value]);
    }

    /** @return array<string, mixed> */
    private function payload(Task $task, TaskCallbackStatus $status): array
    {
        return [
            'event' => 'task.status',
            'status' => $status->value,
            'message' => $task->auto_message ?? $task->prepare_error,
            'task' => [
                'id' => $task->id,
                'title' => $task->title,
                'url' => $task->url(),
                'branch' => $task->branch,
                'base_branch' => $task->base_branch,
                'pull_request' => $task->pr_url === null ? null : ['url' => $task->pr_url, 'number' => $task->pr_number, 'state' => $task->pr_state],
            ],
            'sent_at' => now()->toIso8601String(),
        ];
    }
}
