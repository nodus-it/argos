<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Models\ConfigRepository;
use App\Models\Task;
use App\Models\Workspace;
use App\Services\EntityService;
use Illuminate\Database\Eloquent\Model;

/**
 * Repositories with shared instructions for Claude. One is the
 * installation's default; a workspace may pick another or none, and so may
 * each task when it is created. A task keeps its repository and, from its
 * container's first start on, the commit that was fetched then.
 */
class ConfigRepositoryService extends EntityService
{
    protected function model(): string
    {
        return ConfigRepository::class;
    }

    public function create(array $data): Model
    {
        return $this->onlyDefault(parent::create($data));
    }

    public function update(Model $record, array $data): Model
    {
        return $this->onlyDefault(parent::update($record, $data));
    }

    /** Workspaces that used it fall back to the default. */
    public function delete(Model $record): void
    {
        Workspace::withTrashed()->where('config_repository', $record->getKey())->update(['config_repository' => null]);
        parent::delete($record);
    }

    /**
     * The repository a new task uses.
     *
     * @param  string|null  $choice  null: as the workspace says; `off`; an id or a name
     */
    public function resolve(Workspace $workspace, ?string $choice = null): ?ConfigRepository
    {
        if ($choice !== null && $choice !== '' && $choice !== ConfigRepository::OFF) {
            return ConfigRepository::query()->whereKey($choice)->orWhere('name', $choice)->first()
                ?? throw WorkspaceException::translated('workspaces.errors.config_repository_unknown', ['name' => $choice]);
        }

        return $choice === ConfigRepository::OFF ? null : $this->ofWorkspace($workspace);
    }

    public function ofWorkspace(Workspace $workspace): ?ConfigRepository
    {
        return match ($workspace->config_repository) {
            null => $this->default(),
            ConfigRepository::OFF => null,
            default => ConfigRepository::query()->find($workspace->config_repository) ?? $this->default(),
        };
    }

    public function default(): ?ConfigRepository
    {
        return ConfigRepository::query()->where('is_default', true)->first();
    }

    /**
     * Choices for a select: `off` and every repository.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return [ConfigRepository::OFF => __('config_repositories.off'), ...ConfigRepository::query()->orderBy('name')->pluck('name', 'id')->all()];
    }

    /** Fetch the task's shared configuration once; later starts keep that commit. */
    public function provide(Task $task, WorkspaceContainerManager $containers, string $image): void
    {
        $repository = $task->config_repository_id !== null ? ConfigRepository::query()->find($task->config_repository_id) : null;
        if ($repository === null) {
            return;
        }

        $commit = $containers->fetchTaskConfig($task, $image, $repository, $task->config_commit);
        Task::query()->whereKey($task->id)->toBase()->update(['config_commit' => $commit]);
        $task->config_commit = $commit;
        $task->syncOriginalAttribute('config_commit');
    }

    private function onlyDefault(Model $record): Model
    {
        if ($record->getAttribute('is_default') === true) {
            ConfigRepository::query()->whereKeyNot($record->getKey())->where('is_default', true)->update(['is_default' => false]);
        }

        return $record;
    }
}
