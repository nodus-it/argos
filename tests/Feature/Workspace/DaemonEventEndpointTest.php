<?php

declare(strict_types=1);

namespace Tests\Feature\Workspace;

use App\Broadcasting\TaskStream;
use App\Models\Task;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class DaemonEventEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepts_a_batch_and_answers_with_acks(): void
    {
        Event::fake([TaskStream::class]);
        $workspace = Workspace::factory()->create(['daemon_token' => 'tok']);
        $task = Task::factory()->create(['workspace_id' => $workspace->id]);

        $this->postJson("/internal/workspaces/{$workspace->id}/events", [
            'batch_id' => 'b1',
            'events' => [
                ['task_id' => $task->id, 'seq' => 1, 'type' => 'assistant.message', 'ts' => now()->toIso8601String(), 'data' => ['text' => 'hi']],
                ['task_id' => null, 'seq' => 4, 'type' => 'gates.started', 'data' => []],
            ],
        ], ['Authorization' => 'Bearer tok'])
            ->assertOk()
            ->assertExactJson(['acks' => [$task->id => 1, '_workspace' => 4]]);
    }

    public function test_a_task_container_speaks_only_for_its_own_task(): void
    {
        $workspace = Workspace::factory()->create(['daemon_token' => 'tok']);
        [$task, $other] = Task::factory()->count(2)->create(['workspace_id' => $workspace->id]);
        $url = fn (Task $t): string => "/internal/workspaces/{$workspace->id}/tasks/{$t->id}/events";
        $batch = ['batch_id' => 'b', 'events' => [
            ['task_id' => $task->id, 'seq' => 1, 'type' => 'assistant.message', 'data' => ['text' => 'hi']],
            ['task_id' => $other->id, 'seq' => 1, 'type' => 'assistant.message', 'data' => ['text' => 'forged']],
        ]];

        $this->postJson($url($task), $batch, ['Authorization' => 'Bearer '.$task->daemonToken()])
            ->assertOk()
            ->assertExactJson(['acks' => [$task->id => 1]]);
        $this->assertSame(0, $other->fresh()->last_seq);

        // Neither another task's address nor the workspace's accepts its token.
        $this->postJson($url($other), $batch, ['Authorization' => 'Bearer '.$task->daemonToken()])->assertUnauthorized();
        $this->postJson("/internal/workspaces/{$workspace->id}/events", $batch, ['Authorization' => 'Bearer '.$task->daemonToken()])->assertUnauthorized();
        $this->postJson($url(Task::factory()->create()), $batch, ['Authorization' => 'Bearer tok'])->assertUnauthorized();
    }

    public function test_empty_batches_answer_an_empty_ack_object(): void
    {
        $workspace = Workspace::factory()->create(['daemon_token' => 'tok']);

        $response = $this->postJson("/internal/workspaces/{$workspace->id}/events", ['batch_id' => 'b', 'events' => []], ['Authorization' => 'Bearer tok']);

        $response->assertOk();
        $this->assertSame('{"acks":{}}', $response->getContent());
    }

    public function test_rejects_bad_tokens_and_invalid_batches(): void
    {
        $workspace = Workspace::factory()->create(['daemon_token' => 'tok']);
        $url = "/internal/workspaces/{$workspace->id}/events";

        $this->postJson($url, ['batch_id' => 'b', 'events' => []], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->postJson($url, ['events' => [['seq' => 0, 'type' => '']]], ['Authorization' => 'Bearer tok'])->assertUnprocessable();
    }
}
