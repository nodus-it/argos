<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Enums\AutoTaskState;
use App\Enums\SessionStatus;
use App\Enums\TaskCallbackStatus;
use App\Enums\TaskStatus;
use App\Enums\WorkspaceRole;
use App\Integrations\TicketWebhook\Requests\PostTaskStatus;
use App\Jobs\SendTaskStatusJob;
use App\Jobs\Workspace\AdvanceAutoTaskJob;
use App\Jobs\Workspace\ProvisionWorkspaceJob;
use App\Models\AgentCredential;
use App\Models\ApiClient;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Workspace\WorkspaceDaemonClient;
use App\Testing\FakeWorkspaceDaemon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Tests\TestCase;

/** Another system hands a task over by repository and hears back through a webhook. */
class TaskHandoverTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = 'https://tracker.example/hooks/4711';

    private User $bot;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([ProvisionWorkspaceJob::class, AdvanceAutoTaskJob::class, SendTaskStatusJob::class]);
        $this->app->singleton(WorkspaceDaemonClient::class, FakeWorkspaceDaemon::class);
        $this->bot = User::factory()->create();
        AgentCredential::factory()->ownedBy($this->bot)->create();
        $this->workspace = $this->workspaceFor('https://github.com/acme/shop');
    }

    private function workspaceFor(string $repo, bool $member = true): Workspace
    {
        $workspace = Workspace::factory()->create(['repo_url' => $repo]);
        if ($member) {
            WorkspaceMember::query()->create(['workspace_id' => $workspace->id, 'user_id' => $this->bot->id, 'role' => WorkspaceRole::Member]);
        }

        return $workspace;
    }

    private function token(): string
    {
        return ApiClient::factory()->create(['run_as_user_id' => $this->bot->id])->createToken('t', ['tasks:write'])->plainTextToken;
    }

    public function test_a_task_is_handed_over_by_repository(): void
    {
        $response = $this->withToken($this->token())->postJson('/api/v1/tasks', [
            'repo_url' => 'git@github.com:Acme/shop.git', 'title' => 'Priorities', 'prompt' => 'Add priorities', 'base_branch' => 'develop', 'callback_url' => self::HOOK,
        ]);

        $response->assertStatus(202)->assertJsonPath('data.workspace_id', $this->workspace->id)->assertJsonPath('data.base_branch', 'develop');
        $this->assertStringNotContainsString('tracker.example', (string) $response->getContent());
        $this->assertSame(self::HOOK, Task::query()->sole()->callback_url);
        Bus::assertDispatched(SendTaskStatusJob::class);
    }

    public function test_unknown_hidden_and_ambiguous_repositories_are_refused(): void
    {
        $token = $this->token();
        $this->workspaceFor('https://github.com/acme/secret', member: false);
        $this->workspaceFor('https://github.com/acme/twice');
        $this->workspaceFor('https://github.com/acme/twice.git');

        foreach (['unknown' => 'no_workspace_for_repo', 'secret' => 'no_workspace_for_repo', 'twice' => 'several_workspaces_for_repo'] as $repo => $code) {
            $this->withToken($token)->postJson('/api/v1/tasks', ['repo_url' => "https://github.com/acme/{$repo}", 'prompt' => 'x'])
                ->assertStatus(422)->assertJsonPath('code', $code);
        }
        $this->withToken($token)->postJson('/api/v1/tasks', ['prompt' => 'x'])->assertJsonValidationErrors('repo_url');
    }

    public function test_a_workspace_token_only_reaches_its_own_repository(): void
    {
        $this->workspaceFor('https://github.com/acme/other');
        $this->workspace->update(['automation_user_id' => $this->bot->id]);
        $token = $this->workspace->createToken('ci', ['tasks:write'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/tasks', ['repo_url' => 'https://github.com/acme/other', 'prompt' => 'x'])
            ->assertStatus(422)->assertJsonPath('code', 'no_workspace_for_repo');
    }

    public function test_the_callback_must_not_point_into_the_stack(): void
    {
        foreach (['http://redis:6379', 'http://127.0.0.1/x', 'ftp://tracker.example'] as $url) {
            $this->withToken($this->token())->postJson('/api/v1/tasks', ['repo_url' => 'https://github.com/acme/shop', 'prompt' => 'x', 'callback_url' => $url])
                ->assertJsonValidationErrors('callback_url');
        }
    }

    public function test_only_status_changes_of_tasks_with_a_callback_are_queued(): void
    {
        $quiet = Task::factory()->create(['workspace_id' => $this->workspace->id]);
        $quiet->update(['status' => TaskStatus::Done]);
        Bus::assertNotDispatched(SendTaskStatusJob::class);

        $task = Task::factory()->create(['workspace_id' => $this->workspace->id, 'status' => TaskStatus::Done, 'callback_url' => self::HOOK, 'callback_status' => 'closed']);
        $task->update(['title' => 'Renamed']);
        Bus::assertNotDispatched(SendTaskStatusJob::class);

        $task->update(['status' => TaskStatus::Cancelled]);
        Bus::assertDispatchedTimes(SendTaskStatusJob::class, 1);
    }

    public function test_the_webhook_carries_status_and_links_once(): void
    {
        $task = Task::factory()->create(['workspace_id' => $this->workspace->id, 'status' => TaskStatus::PrOpen, 'pr_url' => 'https://github.com/acme/shop/pull/7', 'pr_number' => 7, 'pr_state' => 'open', 'callback_url' => self::HOOK]);
        Saloon::fake([PostTaskStatus::class => MockResponse::make([], 204)]);

        (new SendTaskStatusJob($task->id))->handle();
        (new SendTaskStatusJob($task->id))->handle();

        Saloon::assertSentCount(1);
        Saloon::assertSent(function (PostTaskStatus $request) use ($task): bool {
            $body = $request->body()->all();

            return $body['event'] === 'task.status' && $body['status'] === 'finished'
                && $body['task']['url'] === $task->url() && $body['task']['pull_request']['url'] === 'https://github.com/acme/shop/pull/7';
        });
        $this->assertSame('finished', $task->fresh()->callback_status);
    }

    public function test_a_failed_delivery_is_tried_again(): void
    {
        $task = Task::factory()->create(['workspace_id' => $this->workspace->id, 'status' => TaskStatus::Done, 'callback_url' => self::HOOK]);
        Saloon::fake([PostTaskStatus::class => MockResponse::make([], 500)]);

        try {
            (new SendTaskStatusJob($task->id))->handle();
            $this->fail('The job must fail so the queue retries it.');
        } catch (RequestException) {
            $this->assertNull($task->fresh()->callback_status);
        }
    }

    /** @param  array<string, mixed>  $state */
    #[DataProvider('states')]
    public function test_status_of_a_task(array $state, TaskCallbackStatus $expected): void
    {
        $this->assertSame($expected, TaskCallbackStatus::of((new Task)->forceFill($state)));
    }

    /** @return array<string, array{array<string, mixed>, TaskCallbackStatus}> */
    public static function states(): array
    {
        return [
            'preparing' => [['status' => TaskStatus::Preparing], TaskCallbackStatus::Working],
            'preparation failed' => [['status' => TaskStatus::Preparing, 'prepare_error' => 'x'], TaskCallbackStatus::Failed],
            'between two turns of a run' => [['status' => TaskStatus::Active, 'session_status' => SessionStatus::Idle, 'auto_state' => AutoTaskState::Gating], TaskCallbackStatus::Working],
            'question' => [['status' => TaskStatus::Active, 'session_status' => SessionStatus::WaitingInput], TaskCallbackStatus::Waiting],
            'plan' => [['status' => TaskStatus::Active, 'auto_state' => AutoTaskState::AwaitingPlanApproval], TaskCallbackStatus::Waiting],
            'budget used up' => [['status' => TaskStatus::Active, 'auto_state' => AutoTaskState::BudgetExceeded], TaskCallbackStatus::Waiting],
            'run failed' => [['status' => TaskStatus::PrOpen, 'auto_state' => AutoTaskState::Failed], TaskCallbackStatus::Failed],
            'finished without a pull request' => [['status' => TaskStatus::Active, 'auto_state' => AutoTaskState::Done], TaskCallbackStatus::Finished],
            'pull request' => [['status' => TaskStatus::PrOpen], TaskCallbackStatus::Finished],
            'merged' => [['status' => TaskStatus::Done], TaskCallbackStatus::Closed],
            'archived after cancelling' => [['status' => TaskStatus::Cancelled, 'archived_at' => now()], TaskCallbackStatus::Cancelled],
        ];
    }
}
