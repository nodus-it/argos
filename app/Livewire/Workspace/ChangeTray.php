<?php

declare(strict_types=1);

namespace App\Livewire\Workspace;

use App\Enums\GateRunStatus;
use App\Enums\WorkspaceStatus;
use App\Integrations\WorkspaceDaemon\DaemonTransportException;
use App\Livewire\Concerns\InteractsWithWorkspace;
use App\Models\Task;
use App\Models\WorkspaceGateRun;
use App\Services\Git\WorkspaceDiffService;
use App\Services\GitProvider\PullRequestDetails;
use App\Services\Workspace\PullRequestFeedbackService;
use App\Services\Workspace\PullRequestService;
use App\Services\Workspace\WorkspaceGateService;
use App\Services\Workspace\WorkspaceSetupService;
use App\Support\GateAnnotations;
use App\Support\GateRows;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The action bar above the composer of a task: what changed ("N files
 * changed +X −Y · gate state", unpushed commits), the to-dos that need
 * someone now (red gates or pipeline, conflicts, review comments, a draft
 * pull request) and the actions for them — Check gates, Review, Commit,
 * Push (& PR). Shown while there is something to do; re-renders after a turn, a
 * gate run or a pull request change.
 */
#[Lazy]
class ChangeTray extends Component
{
    use InteractsWithWorkspace;

    #[Locked]
    public string $workspaceId;

    #[Locked]
    public string $taskId;

    public function mount(string $workspaceId, string $taskId): void
    {
        $this->workspaceId = $workspaceId;
        $this->taskId = $taskId;
        abort_unless($this->user()->can('view', $this->task()), 403);
    }

    public function placeholder(): string
    {
        return '<div></div>';
    }

    public function render(): View
    {
        $task = $this->task();
        $diff = null;
        if ($task->workspace->status === WorkspaceStatus::Running) {
            try {
                $diff = app(WorkspaceDiffService::class)->summary($task);
            } catch (DaemonTransportException) {
                $diff = null;
            }
        }
        $files = $diff['files'] ?? [];
        $run = app(WorkspaceGateService::class)->latest($task);
        $canOperate = $this->user()->can('prompt', $task);
        $canShip = $this->user()->can('ship', $task) && $task->workspace->status === WorkspaceStatus::Running;
        $todos = $this->todos($task, $run, $canOperate, $canShip);
        $uncommitted = (int) ($diff['uncommitted'] ?? 0);
        $ahead = (int) ($diff['ahead'] ?? 0);
        // Pushed, but the pull request is still missing (e.g. its step failed).
        $push = $ahead > 0 || ($task->pr_number === null && $files !== [] && $uncommitted === 0);

        return view('livewire.workspace.change-tray', [
            'show' => $diff !== null && ($uncommitted > 0 || $push || $todos !== []),
            'hasChanges' => $files !== [],
            'ahead' => $ahead,
            'todos' => $todos,
            'canShip' => $canShip,
            'canPush' => $canShip && $push,
            'uncommitted' => $uncommitted,
            'hasPr' => $task->hasOpenPullRequest(),
            'count' => count($files),
            'additions' => array_sum(array_column($files, 'additions')),
            'deletions' => array_sum(array_column($files, 'deletions')),
            'gates' => self::gateSummary($run, $diff !== null ? WorkspaceDiffService::fingerprint($files) : null, app(WorkspaceSetupService::class)->availableGates($task->workspace)),
            'canOperate' => $canOperate,
            'gatesLocked' => app(WorkspaceSetupService::class)->lockReason($task->workspace, $task) !== null,
        ]);
    }

    /**
     * What needs someone now, each with the one action that handles it.
     *
     * @return list<array{kind: string, label: string, action: string, event?: string, gate?: string}>
     */
    private function todos(Task $task, ?WorkspaceGateRun $run, bool $canOperate, bool $canShip): array
    {
        $todos = [];
        $failed = GateRows::failed($run);
        if ($failed !== [] && $run?->status !== GateRunStatus::Running) {
            $todos[] = ['kind' => 'fail', 'label' => __('workspaces.tray.todo.gates', ['gates' => implode(', ', array_column($failed, 'label'))]), 'action' => __('workspaces.tray.todo.gates_action'), 'gate' => $failed[0]['key']];
        }

        $pr = $task->pr_number !== null ? app(PullRequestService::class)->details($task) : null;
        $open = PullRequestDetails::isOpenState($pr?->state ?? $task->pr_state);
        if ($pr !== null && $open) {
            if ($pr->checksFailed() && $canOperate) {
                $todos[] = ['kind' => 'fail', 'label' => __('workspaces.tray.todo.pipeline'), 'action' => __('workspaces.pr.fix_checks'), 'event' => 'pr-fix-checks'];
            }
            if ($pr->needsRebase() && $canOperate) {
                $todos[] = ['kind' => 'warn', 'label' => $pr->conflicts ? __('workspaces.tray.todo.conflicts', ['branch' => $task->base_branch]) : __('workspaces.tray.todo.behind', ['branch' => $task->base_branch]), 'action' => __('workspaces.pr.rebase'), 'event' => 'pr-rebase'];
            }
            $new = count(app(PullRequestFeedbackService::class)->uncollectedComments($task, $this->user()));
            if ($new > 0 && $canOperate) {
                $todos[] = ['kind' => 'info', 'label' => trans_choice('workspaces.tray.todo.comments', $new, ['count' => $new]), 'action' => __('workspaces.review.collect_all'), 'event' => 'pr-collect'];
            }
            if ($pr->isDraft() && $canShip) {
                $todos[] = ['kind' => 'info', 'label' => __('workspaces.tray.todo.draft'), 'action' => __('workspaces.pr.ready'), 'event' => 'pr-mark-ready'];
            }
        }

        return $todos;
    }

    /**
     * One phrase for the gate state: not run, running, out of date, which
     * failed, or green with the gates that did not check anything.
     *
     * @param  list<string>|null  $available  the repository's gates (GateRows::of)
     */
    public static function gateSummary(?WorkspaceGateRun $run, ?string $fingerprint = null, ?array $available = null): string
    {
        if ($run === null || $run->status === GateRunStatus::Error) {
            return __('workspaces.tray.gates_none');
        }
        if ($run->status === GateRunStatus::Running) {
            return __('workspaces.tray.gates_running');
        }
        if ($run->isStale($fingerprint)) {
            return __('workspaces.tray.gates_stale');
        }
        $failed = GateRows::failed($run);
        if ($failed === []) {
            $skipped = GateRows::skipped($run, $available);

            return match (true) {
                $run->passedCount() === 0 => __('workspaces.tray.gates_nothing_checked'),
                $skipped === [] => __('workspaces.tray.gates_green'),
                default => __('workspaces.tray.gates_green_skipped', ['summary' => $run->passedCount().'/'.count($run->ranGates()), 'gates' => implode(', ', $skipped)]),
            };
        }

        $phpstan = array_sum(array_map('count', GateAnnotations::fromRun($run)['phpstan']));
        $labels = array_map(fn (array $row): string => $row['key'] === 'phpstan' && $phpstan > 0
            ? trans_choice('workspaces.tray.gate_errors', $phpstan, ['gate' => $row['label'], 'count' => $phpstan])
            : $row['label'], $failed);

        return __('workspaces.tray.gates_failed', ['gates' => implode(', ', $labels)]);
    }

    private function task(): Task
    {
        return $this->findTaskOrFail($this->taskId);
    }
}
