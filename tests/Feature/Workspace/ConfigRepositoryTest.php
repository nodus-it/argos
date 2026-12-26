<?php

declare(strict_types=1);

namespace Tests\Feature\Workspace;

use App\Broadcasting\TaskStream;
use App\Enums\WorkspaceRole;
use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages\CreateConfigRepository;
use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages\EditConfigRepository;
use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages\ListConfigRepositories;
use App\Filament\App\Resources\WorkspaceResource\Pages\EditWorkspaceSettings;
use App\Jobs\Workspace\PrepareTaskJob;
use App\Livewire\Workspace\TaskChat;
use App\Models\AgentCredential;
use App\Models\ConfigRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Worker\WorkerSidecars;
use App\Services\Workspace\ConfigRepositoryService;
use App\Services\Workspace\TaskService;
use App\Services\Workspace\WorkspaceContainerManager;
use App\Services\Workspace\WorkspaceDaemonClient;
use App\Services\Workspace\WorkspaceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConfigFetchingContainerManager extends WorkspaceContainerManager
{
    /** @var list<Process> */
    public array $processes = [];

    /** @var list<list<string>> */
    public array $commands = [];

    /** @var list<string> */
    public array $answer = ['echo', '0123456789012345678901234567890123456789'];

    protected function newProcess(array $cmd): Process
    {
        $this->commands[] = $cmd;

        return $this->processes[] = new Process($this->answer);
    }
}

class ConfigRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([PrepareTaskJob::class]);
        Event::fake([TaskStream::class]);
        $this->user = User::factory()->admin()->create();
        $this->workspace = Workspace::factory()->create();
        WorkspaceMember::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->user->id, 'role' => WorkspaceRole::Admin]);
        $this->actingAs($this->user);
    }

    private function taskWith(?string $choice): Task
    {
        $agent = AgentCredential::query()->first() ?? AgentCredential::factory()->ownedBy($this->user)->create();

        return app(TaskService::class)->create($this->workspace->fresh(), $this->user, $agent, 'T', options: ['config_repository' => $choice]);
    }

    private function containers(): ConfigFetchingContainerManager
    {
        return new ConfigFetchingContainerManager(app(WorkspaceDaemonClient::class));
    }

    public function test_the_lower_level_wins(): void
    {
        $this->assertNull($this->taskWith(null)->config_repository_id);

        $default = ConfigRepository::factory()->default()->create();
        $other = ConfigRepository::factory()->create(['name' => 'strict']);
        $this->assertSame($default->id, $this->taskWith(null)->config_repository_id);

        $this->workspace->update(['config_repository' => $other->id]);
        $this->assertSame($other->id, $this->taskWith(null)->config_repository_id);
        $this->assertSame($default->id, $this->taskWith($default->id)->config_repository_id);
        $this->assertNull($this->taskWith(ConfigRepository::OFF)->config_repository_id);

        $this->workspace->update(['config_repository' => ConfigRepository::OFF]);
        $this->assertNull($this->taskWith(null)->config_repository_id);
        $this->assertSame($other->id, $this->taskWith('strict')->config_repository_id);

        $this->expectException(WorkspaceException::class);
        $this->taskWith('unknown');
    }

    public function test_there_is_one_default_and_a_deleted_choice_falls_back_to_it(): void
    {
        $service = app(ConfigRepositoryService::class);
        $first = ConfigRepository::factory()->default()->create();
        $second = $service->create(['name' => 'second', 'repo_url' => 'https://github.com/acme/config', 'branch' => 'main', 'is_default' => true]);
        $this->assertFalse($first->fresh()->is_default);

        $this->workspace->update(['config_repository' => $first->id]);
        $service->delete($first);
        $this->assertNull($this->workspace->fresh()->config_repository);
        $this->assertSame($second->getKey(), $service->ofWorkspace($this->workspace->fresh())?->id);
    }

    public function test_the_commit_of_the_first_start_is_kept_and_mounted_read_only(): void
    {
        $repository = ConfigRepository::factory()->default()->create(['token' => 'config-secret']);
        $task = $this->taskWith(null);
        $containers = $this->containers();
        $mount = 'target=/workspace/.argos/config,volume-subpath=.argos/config/'.$task->slug.',readonly';
        $this->assertStringNotContainsString($mount, implode(' ', $containers->taskRunCommand($task, 'img', new WorkerSidecars)));

        app(ConfigRepositoryService::class)->provide($task, $containers, 'img');
        $commit = '0123456789012345678901234567890123456789';
        $this->assertSame($commit, $task->fresh()->config_commit);
        $this->assertSame([$task->slug, $repository->repo_url, 'main', ''], array_slice($containers->commands[0], -4));
        $this->assertStringNotContainsString('config-secret', implode(' ', $containers->commands[0]));
        $this->assertSame('config-secret', $containers->processes[0]->getEnv()['CONFIG_TOKEN']);
        $this->assertStringContainsString($mount, implode(' ', $containers->taskRunCommand($task, 'img', new WorkerSidecars)));

        app(ConfigRepositoryService::class)->provide($task->fresh(), $containers, 'img');
        $this->assertSame($commit, last($containers->commands[1]));
    }

    public function test_a_task_without_a_configuration_fetches_nothing_and_a_failed_fetch_is_an_error(): void
    {
        $containers = $this->containers();
        app(ConfigRepositoryService::class)->provide($this->taskWith(null), $containers, 'img');
        $this->assertSame([], $containers->commands);

        ConfigRepository::factory()->default()->create(['name' => 'broken']);
        $containers->answer = ['false'];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('broken');
        app(ConfigRepositoryService::class)->provide($this->taskWith(null), $containers, 'img');
    }

    public function test_admins_manage_the_repositories(): void
    {
        Livewire::test(CreateConfigRepository::class)
            ->fillForm(['name' => 'house', 'repo_url' => 'https://token@github.com/acme/config', 'branch' => 'main', 'is_default' => true])
            ->call('create')->assertHasFormErrors(['repo_url'])
            ->fillForm(['repo_url' => 'https://github.com/acme/config', 'token' => 'config-secret'])
            ->call('create')->assertHasNoFormErrors();
        $repository = ConfigRepository::query()->sole();
        $this->assertSame('config-secret', $repository->token);

        Livewire::test(EditConfigRepository::class, ['record' => $repository->id])
            ->assertDontSee('config-secret')
            ->fillForm(['branch' => 'develop'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['develop', 'config-secret'], [$repository->fresh()->branch, $repository->fresh()->token]);

        Livewire::test(ListConfigRepositories::class)->assertCanSeeTableRecords([$repository]);

        $this->actingAs(User::factory()->create());
        $this->get('/admin/config-repositories')->assertDontSee('house');
        Livewire::test(ListConfigRepositories::class)->assertForbidden();
    }

    public function test_the_workspace_decides_whether_claude_commits(): void
    {
        $prompt = fn (): string => app(TaskService::class)->systemPrompt($this->taskWith(null));
        $this->assertStringContainsString('Commit on your own', $prompt());

        Livewire::test(EditWorkspaceSettings::class, ['record' => $this->workspace->getKey()])
            ->fillForm(['commit_mode' => 'on_request'], 'automationForm')
            ->call('saveAutomation')->assertHasNoFormErrors(form: 'automationForm');
        $this->assertStringContainsString('Do not commit on your own', $prompt());
    }

    public function test_the_workspace_settings_and_the_new_task_form_offer_them(): void
    {
        $repository = ConfigRepository::factory()->create(['name' => 'house']);

        Livewire::test(EditWorkspaceSettings::class, ['record' => $this->workspace->getKey()])
            ->fillForm(['config_repository' => $repository->id], 'automationForm')
            ->call('saveAutomation')->assertHasNoFormErrors(form: 'automationForm');
        $this->assertSame($repository->id, $this->workspace->fresh()->config_repository);

        AgentCredential::factory()->ownedBy($this->user)->create();
        Livewire::test(TaskChat::class, ['workspaceId' => $this->workspace->id])
            ->call('startCreating')
            ->assertSeeHtml('data-testid="new-config"')
            ->set('newTitle', 'Plain')
            ->set('newConfig', ConfigRepository::OFF)
            ->call('createTask')
            ->assertHasNoErrors();
        $this->assertNull(Task::query()->sole()->config_repository_id);
    }
}
