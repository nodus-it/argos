@php
    use App\Enums\ApprovalKind;
    use App\Enums\ApprovalStatus;
    use App\Enums\AutoTaskState;
    use App\Enums\PermissionMode;
    use App\Enums\TaskEventType;
    use App\Support\TaskEventFormatter as Fmt;

    /** @var \App\Models\Workspace $workspace */
    /** @var \App\Models\Task|null $task */
    $streamConfig = [
        'workspaceId' => $workspace->id,
        'taskId' => $task?->id,
        'userId' => $user->id,
        'userName' => $user->name,
        'status' => $task?->session_status->value,
        'labels' => [
            'typing' => __('workspaces.task.typing', ['name' => '__NAME__']),
        ],
    ];
@endphp

<div class="ws-chat ag-chat" x-data="window.argosTaskStream ? window.argosTaskStream(@js($streamConfig)) : {}" x-init="$nextTick(() => scrollDown?.())"
     x-on:scroll-to-approval.window="setTimeout(() => $root.querySelector('.ws-approval.is-pending')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 700)">
    @if ($refreshModels)
        {{-- No (or an old) model list for the agents in view: ask Claude Code once, off the first render. --}}
        <span hidden x-init="$wire.refreshModels()" wire:key="models-refresh"></span>
    @endif
    <div class="ag-chat-main">
        {{-- Auto-task state and who else is here (the task itself is picked in the header). --}}
        @if ($task?->auto_state)
            @php
                $autoRounds = $task->auto_state === AutoTaskState::Fixing || $task->auto_state === AutoTaskState::Gating
                    ? ' · '.__('workspaces.auto.round', ['n' => (int) ($task->auto_counters['fix_rounds'] ?? 0), 'max' => (int) ($task->auto_config['max_fix_rounds'] ?? 0)])
                    : '';
            @endphp
            <div class="ag-task-bar">
                <span class="ws-chip ws-auto-chip is-{{ $task->auto_state->color() }}" data-testid="auto-chip" title="{{ $task->auto_message }}">
                    @svg('heroicon-s-bolt') {{ $task->auto_state->label() }}{{ $autoRounds }}
                </span>
                @if ($canWrite)
                    @if ($task->auto_state->isRunning())
                        <button type="button" class="ag-icon-btn ag-icon-btn-sm" wire:click="pauseAuto" title="{{ __('workspaces.auto.pause') }}" aria-label="{{ __('workspaces.auto.pause') }}"><x-ag.icon name="pause" :size="15" :stroke="2" /></button>
                    @elseif ($task->auto_state !== AutoTaskState::Done)
                        <button type="button" class="ag-icon-btn ag-icon-btn-sm" wire:click="resumeAuto" title="{{ __('workspaces.auto.resume') }}" aria-label="{{ __('workspaces.auto.resume') }}"><x-ag.icon name="play" :size="15" :stroke="2" /></button>
                    @endif
                @endif
            </div>
        @endif
        <div class="ag-presence" data-testid="presence" x-show="members && members.length > 1" x-cloak>
            <span class="ag-muted">{{ __('workspaces.task.present') }}</span>
            <template x-for="m in members" :key="m.id">
                <span class="ws-avatar ws-avatar-sm" data-testid="presence-avatar" :title="m.name" x-text="initials(m.name)"></span>
            </template>
        </div>

    @if ($task?->auto_state && $task->auto_message && ! $task->auto_state->isRunning())
        <div @class(['ws-alert', 'ws-auto-note', 'ws-alert-error' => in_array($task->auto_state, [AutoTaskState::Failed, AutoTaskState::BudgetExceeded], true), 'ws-alert-warn' => $task->auto_state === AutoTaskState::Paused]) role="status">
            @svg('heroicon-o-bolt') <span>{{ $task->auto_message }}</span>
        </div>
    @endif

    @if ($task !== null && $task->kind === \App\Enums\TaskKind::Setup && ! $task->status->isFinished())
        <div class="ws-alert ws-setup-note" role="status" data-testid="setup-banner">
            @svg('heroicon-o-wrench-screwdriver')
            @php
                $setupStatus = $task->workspace->setup_status;
                $bannerKey = match ($setupStatus) {
                    \App\Enums\WorkspaceSetupStatus::Testing => 'testing',
                    \App\Enums\WorkspaceSetupStatus::Ready => 'ready',
                    \App\Enums\WorkspaceSetupStatus::Failed => 'failed',
                    \App\Enums\WorkspaceSetupStatus::Untested => 'paused',
                    default => null,
                };
            @endphp
            <span>{{ $bannerKey !== null ? __('workspaces.setup.banner_states.'.$bannerKey) : __('workspaces.setup.banner') }}@if ($bannerKey === 'ready' && $task->pr_url) <a href="{{ $task->pr_url }}" target="_blank" rel="noopener">{{ __('workspaces.setup.open_pr') }}</a>@endif @if ($setupStatus) · <strong>{{ $setupStatus->label() }}</strong>@endif</span>
            @if ($canWrite)
                <button type="button" class="ag-btn ag-btn-sm ag-btn-soft" wire:click="testSetup" wire:loading.attr="disabled" title="{{ __('workspaces.setup.test_help') }}"
                        @disabled($task->workspace->setup_status === \App\Enums\WorkspaceSetupStatus::Testing)>{{ __('workspaces.setup.test') }}</button>
            @endif
        </div>
    @endif

    {{-- New task form --}}
    @if ($creating && $canWrite)
        <div class="card card-pad ws-new-task" data-testid="new-task-form">
            @if ($agents->isEmpty())
                <p class="muted">{{ __('workspaces.task.no_agent') }}</p>
                <a class="btn btn-secondary btn-sm" href="{{ \App\Filament\App\Clusters\Account\Resources\AgentCredentialResource::getUrl('create', panel: 'app') }}">{{ __('workspaces.task.add_agent') }}</a>
            @else
                <form wire:submit="createTask" class="ws-form">
                    <label class="ws-inline ws-auto-toggle">
                        <input type="checkbox" wire:model.live="newAuto">
                        <span><strong>{{ __('workspaces.auto.toggle') }}</strong> — {{ __('workspaces.auto.toggle_help') }}</span>
                    </label>
                    @if ($newAuto)
                        <label class="ws-field">
                            <span>{{ __('workspaces.auto.prompt') }}</span>
                            <textarea id="ag-new-prompt" class="respond-ta ws-ta" rows="4" wire:model="newPrompt" maxlength="20000" placeholder="{{ __('workspaces.auto.prompt_placeholder') }}" required></textarea>
                            @error('newPrompt') <small class="t-err">{{ $message }}</small> @enderror
                        </label>
                        {{-- Outside the label: its text would become part of the field's accessible name. --}}
                        <span x-data="argosDictation('ag-new-prompt', @js(app()->getLocale() === 'de' ? 'de-DE' : 'en-US'))" x-show="supported" x-cloak class="ag-dictation ag-dictation-field">
                            <button type="button" class="ag-icon-btn ag-icon-btn-sm" x-on:click="toggle()" :class="{ 'is-listening': listening }" :aria-pressed="listening"
                                    :aria-label="listening ? @js(__('workspaces.chat.dictation_stop')) : @js(__('workspaces.chat.dictation'))"><x-ag.icon name="mic" :size="15" /></button>
                        </span>
                        <div class="ws-auto-grid">
                            <label class="ws-field">
                                <span>{{ __('workspace_form.fields.auto_plan') }}</span>
                                <select class="ws-select" wire:model="newPlan">
                                    <option value="">{{ __('workspaces.auto.project_default', ['value' => \App\Enums\AutoPlanMode::from($autoDefaults['plan'])->label()]) }}</option>
                                    @foreach (\App\Enums\AutoPlanMode::cases() as $m)
                                        <option value="{{ $m->value }}">{{ $m->label() }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="ws-field">
                                <span>{{ __('workspace_form.fields.auto_ship') }}</span>
                                <select class="ws-select" wire:model="newShip">
                                    <option value="">{{ __('workspaces.auto.project_default', ['value' => \App\Enums\AutoShipMode::from($autoDefaults['ship'])->label()]) }}</option>
                                    @foreach (\App\Enums\AutoShipMode::cases() as $m)
                                        <option value="{{ $m->value }}">{{ $m->label() }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="ws-field">
                                <span>{{ __('workspace_form.fields.auto_max_fix_rounds') }}</span>
                                <input type="number" class="ws-input" wire:model="newMaxFixRounds" min="0" max="20" placeholder="{{ $autoDefaults['max_fix_rounds'] }}">
                            </label>
                        </div>
                    @endif
                    @if ($newParentId !== null)
                        <p class="ag-new-follow"><x-ag.icon name="arrow-right" :size="13" :stroke="2" /> {{ __('workspaces.task.follow_up_hint') }}</p>
                    @endif
                    @if ($issuesEnabled)
                        <div class="ws-field">
                            <span>{{ __('workspaces.task.ticket') }}</span>
                            @if ($chosenIssue !== null)
                                <span class="ag-ref-chip ag-new-ticket">
                                    <x-ag.icon name="link" :size="11" :stroke="2" /> {{ $chosenIssue }}
                                    <button type="button" class="ag-text-btn" wire:click="chooseIssue(null)" aria-label="{{ __('workspaces.task.ticket_clear') }}"><x-ag.icon name="x" :size="12" :stroke="2" /></button>
                                </span>
                            @else
                                <input type="search" class="ws-input" wire:model.live.debounce.300ms="newIssueQuery" placeholder="{{ __('workspaces.task.ticket_search') }}" autocomplete="off">
                                @if ($issueResults !== [])
                                    <ul class="ag-new-issues" role="listbox">
                                        @foreach ($issueResults as $number => $label)
                                            <li><button type="button" role="option" wire:click="chooseIssue(@js((string) $number))">{{ $label }}</button></li>
                                        @endforeach
                                    </ul>
                                @elseif ($issueError !== null)
                                    <small class="t-err">{{ __('workspaces.task.ticket_search_failed', ['message' => $issueError]) }}</small>
                                @elseif ($newIssueQuery !== '')
                                    <small class="muted">{{ __('workspaces.task.ticket_none') }}</small>
                                @endif
                            @endif
                            @error('newIssue') <small class="t-err">{{ $message }}</small> @enderror
                            <small class="muted">{{ __('workspaces.task.ticket_help') }}</small>
                        </div>
                    @endif
                    <label class="ws-field">
                        <span>{{ __('workspaces.task.title') }}</span>
                        <input type="text" class="ws-input" wire:model="newTitle" maxlength="120" placeholder="{{ __('workspaces.task.title_default') }}">
                    </label>
                    <label class="ws-field">
                        <span>{{ __('workspaces.task.base_branch') }}</span>
                        <input type="text" class="ws-input mono" wire:model="newBaseBranch" maxlength="255" placeholder="{{ $workspace->default_branch }}">
                        @error('newBaseBranch') <small class="t-err">{{ $message }}</small> @enderror
                        <small class="muted">{{ __('workspaces.task.base_branch_help') }}</small>
                    </label>
                    @if (count($configOptions) > 1)
                    <label class="ws-field">
                        <span>{{ __('config_repositories.label') }}</span>
                        <select class="ws-select" wire:model="newConfig" data-testid="new-config">
                            <option value="">{{ __('config_repositories.inherit_workspace', ['name' => $workspaceConfig ?? __('config_repositories.off')]) }}</option>
                            @foreach ($configOptions as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <small class="muted">{{ __('config_repositories.task_help') }}</small>
                    </label>
                    @endif
                    @if ($canAutoMerge)
                    <label class="ws-inline">
                        <input type="checkbox" wire:model="newAutoMerge" data-testid="new-auto-merge">
                        <span>{{ __('workspaces.pr.auto_merge') }} — <span class="muted">{{ __('workspaces.pr.auto_merge_help') }}</span></span>
                    </label>
                    @endif
                    <label class="ws-field">
                        <span>{{ __('workspaces.task.agent') }}</span>
                        <select class="ws-select" wire:model.live="newAgentId">
                            @foreach ($agents as $agent)
                                <option value="{{ $agent->id }}">{{ $agent->name }}{{ $agent->user ? ' · '.$agent->user->name : ' · '.__('worker.credentials.fields.owner_shared') }}</option>
                            @endforeach
                        </select>
                        <small class="muted">{{ __('workspaces.task.agent_help') }}</small>
                    </label>
                    <label class="ws-field">
                        <span>{{ __('workspaces.task.model') }}</span>
                        <select class="ws-select" wire:key="new-model-{{ $newModel }}"
                                x-on:change="const id = $event.target.value === '__custom' ? (prompt(@js(__('workspaces.models.custom_prompt')), '') ?? '').trim() : $event.target.value; $event.target.value === '__custom' && id === '' ? $wire.$refresh() : $wire.set('newModel', id === '' ? null : id)">
                            <option value="" @selected($newModel === null)>{{ __('workspaces.task.model_default') }}</option>
                            @include('livewire.workspace.partials.model-options', ['models' => $newModels, 'selected' => $newModel])
                        </select>
                    </label>
                    <label class="ws-field" @if ($newAuto) hidden @endif>
                        <span>{{ __('workspaces.task.mode') }}</span>
                        <select class="ws-select" wire:model="newMode">
                            @foreach ($modes as $mode)
                                <option value="{{ $mode->value }}">{{ $mode->label() }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('newAgentId') <p class="t-err">{{ $message }}</p> @enderror
                    <p class="muted ws-hint">{{ __('workspaces.task.own_copy_hint') }}</p>
                    <div class="ws-form-actions">
                        <button type="submit" class="btn btn-primary btn-sm">{{ $newAuto ? __('workspaces.auto.start') : __('workspaces.task.create') }}</button>
                        @if ($taskId !== null)
                            <button type="button" class="btn btn-secondary btn-sm" wire:click="cancelCreating">{{ __('workspaces.review.cancel') }}</button>
                        @endif
                    </div>
                </form>
            @endif
        </div>
    @endif

    @if ($task === null)
        @unless ($creating)
            <div class="ws-empty muted">{{ __('workspaces.task.none') }}</div>
        @endunless
    @else
        {{-- History: a person's messages; per Claude turn a head (duration,
             cost), compact step rows and the text/approvals in between. --}}
        <div class="ws-feed ag-feed" x-ref="feed">
            @if ($hasOlder)
                <button type="button" class="ag-btn ag-btn-sm ws-older" wire:click="loadOlder">{{ __('workspaces.task.load_older') }}</button>
            @endif

            @php
                // The newest message a person wrote stands out (where the conversation stands).
                $latestHumanId = collect($timeline)->filter(fn ($b) => $b['kind'] === 'user' && empty($b['event']->payload['auto']))->last()['event']->id ?? null;
            @endphp
            @foreach ($timeline as $block)
                @if ($block['kind'] === 'notice')
                    @php $event = $block['event']; $p = $event->payload; @endphp
                    @include('livewire.workspace.partials.notice', ['event' => $event, 'p' => $p])
                @elseif ($block['kind'] === 'user')
                    @php $event = $block['event']; $p = $event->payload; $mine = $event->author_user_id === $user->id; @endphp
                    <div @class(['ag-msg', 'ws-msg', 'is-other' => ! $mine && empty($p['auto']), 'is-author-'.((int) $event->author_user_id % 4) => ! $mine, 'is-latest' => $event->id === $latestHumanId]) wire:key="ev-{{ $event->id }}">
                        <div class="ag-msg-meta">
                            @if ($mine)
                                <span class="ag-msg-author"><x-ag.avatar :user="$user" aria-hidden="true" />{{ __('workspaces.events.you') }}</span>
                                <span title="{{ $event->created_at?->isoFormat('LLL') }}">· {{ $event->created_at?->format('H:i') }} · {{ $event->created_at?->diffForHumans() }}</span>
                            @else
                                <span class="ag-msg-author"><x-ag.avatar :user="$authors[$event->author_user_id] ?? null" :name="$p['author_name'] ?? '?'" aria-hidden="true" />{{ $p['author_name'] ?? '' }}</span>
                                <span title="{{ $event->created_at?->isoFormat('LLL') }}">· {{ $event->created_at?->format('H:i') }} · {{ $event->created_at?->diffForHumans() }}</span>
                            @endif
                            @if (! empty($p['auto']))
                                <span class="ag-pill-tag"><x-ag.icon name="zap" :size="11" :stroke="2" /> {{ __('workspaces.auto.automated') }}</span>
                            @endif
                            @if (! empty($p['undelivered']))
                                <span class="ag-pill-tag is-warn" title="{{ __('workspaces.events.undelivered_hint') }}">{{ __('workspaces.events.undelivered') }}</span>
                                @if ($canWrite)
                                    <button type="button" class="ag-btn ag-btn-sm" wire:click="resend({{ $event->id }})" wire:loading.attr="disabled">{{ __('workspaces.events.resend') }}</button>
                                @endif
                            @elseif (! empty($p['pending']))
                                <span class="ag-pill-tag is-warn">{{ __('workspaces.events.queued', ['position' => $queuePosition ?? 1]) }}</span>
                            @elseif (! isset($p['accepted_at']) && $busy)
                                <span class="ag-pill-tag">{{ __('workspaces.task.queued') }}</span>
                            @endif
                            @if ($canWrite && isset($checkpoints[$event->id]))
                                <button type="button" class="ws-reset-btn" wire:click="previewRestore('{{ $checkpoints[$event->id] }}')" title="{{ __('workspaces.checkpoints.reset_here_hint') }}">
                                    <x-ag.icon name="undo" :size="13" :stroke="2" /> <span>{{ __('workspaces.checkpoints.reset_here') }}</span>
                                </button>
                            @endif
                        </div>
                        @if (! empty($p['review']['comments']) || ! empty($p['review']['text']))
                            @include('livewire.workspace.partials.review-message', ['review' => $p['review']])
                        @elseif (! empty($p['brief']))
                            <p class="ag-brief">{{ $p['brief'] }}</p>
                            <details class="ag-brief-full"><summary>{{ __('workspaces.setup.brief_show') }}</summary><div class="ag-msg-md ag-md ws-md prose">{{ Fmt::markdown((string) ($p['text'] ?? ''), breaks: true) }}</div></details>
                        @else
                            <div class="ag-msg-md ag-md ws-md prose">{{ Fmt::markdown((string) ($p['text'] ?? ''), breaks: true) }}</div>
                        @endif
                        @if (! empty($p['images']))
                            <div class="ws-images">
                                @foreach ($p['images'] as $image)
                                    @if (! empty($image['path']))
                                        @php $imageUrl = route('tasks.attachments', ['task' => $task, 'file' => basename($image['path'])]); @endphp
                                        <a href="{{ $imageUrl }}" target="_blank" rel="noopener"><img src="{{ $imageUrl }}" alt="{{ __('workspaces.task.image') }}" loading="lazy"></a>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                        @if (! empty($p['files']))
                            <div class="ws-files">
                                @foreach ($p['files'] as $file)
                                    <a class="ws-file mono" href="{{ route('tasks.attachments', ['task' => $task, 'file' => basename((string) $file['path'])]) }}" title="{{ __('workspaces.task.file_hint') }}" data-testid="message-file"><x-ag.icon name="file" :size="14" />{{ $file['name'] }}</a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @else
                    @php $firstId = $block['items'][0]['event']->id ?? ($block['items'][0]['rows'][0]['id'] ?? $loop->index); @endphp
                    <div class="ag-turn" wire:key="turn-{{ $firstId }}">
                        <div class="ag-msg-meta">
                            <span class="ag-claude-badge" aria-hidden="true">C</span>
                            <span>{{ __('workspaces.events.claude') }}
                                @if ($block['started_at'] !== null)<time title="{{ $block['started_at']->isoFormat('LLL') }}">· {{ $block['started_at']->format('H:i') }}</time>@endif
                                @if ($block['running'])
                                    · <span x-data="argosElapsed({{ $block['started_at']?->getTimestampMs() ?? 'null' }})" x-text="@js(__('workspaces.chat.working_for', ['seconds' => '__S__'])).replace('__S__', seconds)">{{ __('workspaces.chat.working_for', ['seconds' => \App\Support\TaskTimeline::elapsed($block['started_at'])]) }}</span>
                                @elseif ($block['duration_ms'] !== null)
                                    · {{ $block['cost'] ? __('workspaces.chat.meta', ['duration' => number_format($block['duration_ms'] / 1000, 0, ',', '.'), 'cost' => \App\Support\CostFormatter::usd((float) $block['cost'])]) : __('workspaces.chat.meta_duration', ['duration' => number_format($block['duration_ms'] / 1000, 0, ',', '.')]) }}
                                @endif
                            </span>
                        </div>
                        @php
                            $turnSteps = collect($block['items'])->where('kind', 'steps')->flatMap(fn ($i) => $i['rows']);
                            $turnFiles = $turnSteps->filter(fn ($r) => $r['add'] !== null)->pluck('target')->unique()->count();
                        @endphp
                        @if ($turnSteps->isNotEmpty())
                            {{-- Review mode shows the chat compact: steps fold into one line. --}}
                            <div class="ag-turn-summary">{{ __('workspaces.review.turn_summary', ['steps' => trans_choice('workspaces.review.steps_count', $turnSteps->count(), ['count' => $turnSteps->count()]), 'files' => trans_choice('workspaces.tray.files', $turnFiles, ['count' => $turnFiles])]) }}</div>
                        @endif
                        @foreach ($block['items'] as $item)
                            @if ($item['kind'] === 'steps')
                                @include('livewire.workspace.partials.steps', ['rows' => $item['rows'], 'running' => $block['running'] && $loop->last])
                            @else
                                @php $event = $item['event']; $p = $event->payload; @endphp
                                @switch ($event->type)
                                    @case (TaskEventType::AssistantMessage)
                                        <div class="ag-md ws-md prose" wire:key="ev-{{ $event->id }}">{{ Fmt::markdown((string) ($p['text'] ?? '')) }}</div>
                                        @break

                                    @case (TaskEventType::Thinking)
                                        <div class="ag-think" wire:key="ev-{{ $event->id }}" x-data="{ open: false }">
                                            <button type="button" class="ag-think-toggle" x-on:click="open = !open" :aria-expanded="open">
                                                <x-ag.icon name="chevron-right" :size="13" :stroke="2" x-bind:class="{ 'is-open': open }" /> {{ __('workspaces.chat.thinking') }}
                                            </button>
                                            <div class="ag-think-text" x-show="open" x-cloak>{{ $p['text'] ?? '' }}</div>
                                        </div>
                                        @break

                                    @case (TaskEventType::ApprovalRequested)
                                        @php
                                            $approval = $approvals->get((string) ($p['approval_id'] ?? ''));
                                            $kind = ApprovalKind::tryFrom((string) ($p['kind'] ?? 'tool')) ?? ApprovalKind::Tool;
                                            $input = is_array($p['input'] ?? null) ? $p['input'] : [];
                                        @endphp
                                        @if ($approval)
                                            @include('livewire.workspace.partials.approval-card', ['approval' => $approval, 'kind' => $kind, 'input' => $input, 'p' => $p, 'canWrite' => $canWrite, 'event' => $event])
                                        @endif
                                        @break

                                    @case (TaskEventType::Error)
                                        <div class="ag-note-row is-error" wire:key="ev-{{ $event->id }}">
                                            <x-ag.icon name="alert" :size="15" :stroke="2" />
                                            @if (($p['code'] ?? '') === 'auth_failed')
                                                {{-- Claude refused the subscription token: say what to do, not the raw API error. --}}
                                                <span>{{ __('workspaces.errors.agent_auth_failed', ['agent' => $task->agentCredential?->name ?? '']) }}
                                                    <a href="{{ \App\Filament\App\Clusters\Account\Resources\AgentCredentialResource::getUrl('index', panel: 'app') }}">{{ __('workspaces.notifications.agent_renew') }}</a></span>
                                            @else
                                                <span>{{ $p['message'] ?? __('workspaces.events.error') }}</span>
                                            @endif
                                        </div>
                                        @break

                                    @case (TaskEventType::UsageLimit)
                                        <div class="ag-note-row is-warn" wire:key="ev-{{ $event->id }}">
                                            @svg('heroicon-o-clock')
                                            <span>{{ __('workspaces.task.usage_limit', ['agent' => $task->agentCredential?->name ?? '', 'time' => isset($p['resets_at']) ? \Illuminate\Support\Carbon::parse($p['resets_at'])->diffForHumans() : __('workspaces.task.usage_limit_unknown')]) }}</span>
                                        </div>
                                        @break

                                    @case (TaskEventType::Notice)
                                        @include('livewire.workspace.partials.notice', ['event' => $event, 'p' => $p])
                                        @break

                                    @case (TaskEventType::ApprovalResolved)
                                        <div class="ws-notice ag-notice" wire:key="ev-{{ $event->id }}">{{ __('workspaces.approval.cancelled') }}</div>
                                        @break
                                @endswitch
                            @endif
                        @endforeach
                    </div>
                @endif
            @endforeach

            {{-- Live (not yet persisted) output, fed by the websocket. Before the
                 first event of a new turn arrives, it carries the turn head. --}}
            <div class="ag-turn ag-turn-live" x-show="live || thinking || (status === 'running' && @js(($timeline[array_key_last($timeline) ?? 0]['kind'] ?? 'user') !== 'claude'))" x-cloak>
                @if (($timeline[array_key_last($timeline) ?? 0]['kind'] ?? 'user') !== 'claude')
                    <div class="ag-msg-meta"><span class="ag-claude-badge" aria-hidden="true">C</span> <span>{{ __('workspaces.events.claude') }} · {{ __('workspaces.task.working') }}</span></div>
                @endif
                <div class="ag-think-text" x-show="thinking && !live" x-text="thinking.slice(-400)"></div>
                <div class="ag-msg-text" x-text="live"></div>
            </div>

            <div class="ag-working is-wait" x-show="status === 'waiting_input'" x-cloak>
                <span class="ag-dot is-waiting" aria-hidden="true"></span> {{ __('workspaces.task.waiting') }}
            </div>
        </div>

        @if ($task->isResumable() && $canWrite)
            {{-- Sending reopens the session on its own; this only says so. --}}
            <p class="ag-session-rest ag-muted" data-testid="session-rest">{{ __('workspaces.task.session_resting') }}</p>
        @endif

        {{-- Reset to a checkpoint --}}
        @if ($restoreId !== null)
            <div class="ws-restore" role="dialog" aria-modal="true" aria-labelledby="ws-restore-title" wire:key="restore-{{ $restoreId }}">
                <div class="ws-restore-card">
                    <h3 id="ws-restore-title">{{ __('workspaces.checkpoints.confirm_title') }}</h3>
                    <p class="muted">{{ __('workspaces.checkpoints.confirm_body') }}</p>
                    @if ($restoreCommitsSince)
                        <p class="t-warn">{{ __('workspaces.checkpoints.commits_since') }}</p>
                    @endif
                    @if (trim($restoreDiff) === '')
                        <p class="muted">{{ __('workspaces.checkpoints.no_changes') }}</p>
                    @else
                        <pre class="ws-restore-diff">{{ $restoreDiff }}</pre>
                        @if ($restoreTruncated)
                            <p class="muted">{{ __('workspaces.checkpoints.truncated') }}</p>
                        @endif
                    @endif
                    <div class="ws-row">
                        <span class="ws-spacer"></span>
                        <button type="button" class="btn btn-ghost btn-sm" wire:click="cancelRestore">{{ __('workspaces.checkpoints.cancel') }}</button>
                        <button type="button" class="btn btn-danger btn-sm" wire:click="confirmRestore" wire:loading.attr="disabled" @disabled($busy)>
                            @svg('heroicon-o-arrow-uturn-left') {{ __('workspaces.checkpoints.confirm') }}
                        </button>
                    </div>
                    @if ($busy)
                        <p class="muted">{{ __('workspaces.checkpoints.busy') }}</p>
                    @endif
                </div>
            </div>
        @endif

        {{-- Change tray + composer --}}
        @if ($canWrite)
            <div class="ag-bottom">
                @php
                    // What Claude does right now, always in sight above the composer.
                    $runningBlock = collect($timeline)->last(fn ($b) => $b['kind'] === 'claude' && $b['running']);
                    $lastStep = $runningBlock !== null ? collect($runningBlock['items'])->where('kind', 'steps')->flatMap(fn ($i) => $i['rows'])->last() : null;
                @endphp
                <div class="ag-working-bar" role="status" x-show="status === 'running'" x-cloak
                     x-data="argosElapsed({{ $runningBlock !== null ? ($runningBlock['started_at']?->getTimestampMs() ?? 'null') : 'null' }})">
                    <span class="ag-working-pulse" aria-hidden="true"></span>
                    <span class="ag-working-text">{{ __('workspaces.chat.claude_working') }}@if ($lastStep !== null) · <span class="ag-working-step">{{ $lastStep['verb'] }} <span class="mono">{{ \Illuminate\Support\Str::limit($lastStep['target'], 80) }}</span></span>@endif</span>
                    <span class="ag-working-time mono" x-text="seconds >= 60 ? Math.floor(seconds / 60) + ' min ' + (seconds % 60) + ' s' : seconds + ' s'"></span>
                </div>
                @if ($task !== null)
                    @livewire('workspace.change-tray', ['workspaceId' => $workspace->id, 'taskId' => $task->id], key('tray-'.$task->id))
                @endif
                <div @class(['ws-composer', 'ag-composer', 'has-review' => $reviewComments->isNotEmpty()])
                     x-on:dragover.prevent="dragging = true"
                     x-on:dragleave.prevent="dragging = false"
                     x-on:drop.prevent="dragging = false; attach($event.dataTransfer.files)"
                     :class="{ 'is-dragging': dragging }"
                     x-init="commands = @js($commands)">
                    <div class="ws-typing ag-muted" x-show="typingText()" x-text="typingText()" x-cloak></div>

                    @if ($uploads !== [])
                        <div class="ws-upload-previews">
                            @foreach ($uploads as $i => $upload)
                                <span class="ws-upload" wire:key="upload-{{ $i }}">
                                    @if ($upload->isPreviewable())
                                        <img src="{{ $upload->temporaryUrl() }}" alt="">
                                    @else
                                        <span class="ws-upload-name mono">{{ $upload->getClientOriginalName() }}</span>
                                    @endif
                                    <button type="button" wire:click="removeUpload({{ $i }})" aria-label="{{ __('workspaces.task.remove_image') }}" title="{{ __('workspaces.task.remove_image') }}"><x-ag.icon name="x" :size="12" :stroke="2" /></button>
                                </span>
                            @endforeach
                        </div>
                    @endif
                    @error('uploads.*') <p class="ag-note is-error">{{ $message }}</p> @enderror
                    @error('uploads') <p class="ag-note is-error">{{ $message }}</p> @enderror

                    @php
                        $activeComments = $reviewComments->filter(fn ($c) => $c->status === \App\Enums\ReviewCommentStatus::Draft);
                        $staleComments = $reviewComments->filter(fn ($c) => $c->status === \App\Enums\ReviewCommentStatus::Stale);
                    @endphp
                    @if ($reviewComments->isNotEmpty())
                        <div class="ag-chips">
                            @foreach ($reviewComments as $comment)
                                @php $isStale = $staleComments->contains('id', $comment->id); @endphp
                                <span @class(['ag-chip-ref', 'mono', 'is-stale' => $isStale]) wire:key="chip-{{ $comment->id }}" title="{{ $comment->body }}">
                                    {{ basename($comment->path) }}:{{ $comment->line_start }}{{ $comment->line_end > $comment->line_start ? '-'.$comment->line_end : '' }}
                                    <button type="button" wire:click="removeComment(@js($comment->id))" aria-label="{{ __('workspaces.review.remove_ref') }}">×</button>
                                </span>
                                @if ($isStale)<span class="ag-tag is-warn">{{ __('workspaces.review.outdated') }}</span>@endif
                            @endforeach
                        </div>
                    @endif

                    <div class="ws-suggest-wrap">
                        <ul class="ws-suggest" data-testid="composer-suggestions" x-show="suggestions.length > 0" x-cloak role="listbox">
                            <template x-for="(item, i) in suggestions" :key="item.value">
                                <li :class="{ 'on': i === suggestIndex }" x-on:mousedown.prevent="choose(i)" role="option">
                                    <span class="mono" x-text="item.label"></span>
                                    <span class="muted" x-text="item.hint"></span>
                                </li>
                            </template>
                        </ul>
                        <label class="sr-only" for="ag-composer-{{ $task->id }}">{{ __('workspaces.chat.placeholder') }}</label>
                        <textarea
                            id="ag-composer-{{ $task->id }}"
                            class="ag-ta"
                            rows="2"
                            x-ref="composer"
                            wire:model="draft"
                            placeholder="{{ __('workspaces.chat.placeholder') }}"
                            :placeholder="status === 'running' ? @js(__('workspaces.chat.queued_placeholder')) : @js(__('workspaces.chat.placeholder'))"
                            x-on:keydown="onComposerKeydown($event)"
                            x-on:input="typed(); suggest()"
                            x-on:paste="pasted($event)"
                            x-on:blur="setTimeout(() => suggestions = [], 150)"
                        ></textarea>
                    </div>
                    <div class="ag-composer-bar">
                        <button type="button" class="ag-icon-btn ag-icon-btn-sm" x-on:click="$refs.file.click()" title="{{ __('workspaces.task.attach') }}" aria-label="{{ __('workspaces.task.attach') }}"><x-ag.icon name="paperclip" :size="17" /></button>
                        <input type="file" class="sr-only" tabindex="-1" aria-hidden="true" x-ref="file" multiple x-on:change="attach($event.target.files); $event.target.value = ''">
                        <span x-data="argosDictation(@js('ag-composer-'.$task->id), @js(app()->getLocale() === 'de' ? 'de-DE' : 'en-US'))" x-show="supported" x-cloak class="ag-dictation">
                            <button type="button" class="ag-icon-btn ag-icon-btn-sm" x-on:click="toggle()" :class="{ 'is-listening': listening }" :aria-pressed="listening"
                                    :title="failed !== '' ? @js(__('workspaces.chat.dictation_failed')) + ' (' + failed + ')' : (listening ? @js(__('workspaces.chat.dictation_stop')) : @js(__('workspaces.chat.dictation')))"
                                    :aria-label="listening ? @js(__('workspaces.chat.dictation_stop')) : @js(__('workspaces.chat.dictation'))"><x-ag.icon name="mic" :size="17" /></button>
                        </span>
                        <select class="ag-pill" wire:change="setMode($event.target.value)" wire:key="mode-{{ $task->permission_mode->value }}-{{ $controlsVersion }}" aria-label="{{ __('workspaces.chat.mode') }}">
                            @foreach ($modes as $mode)
                                <option value="{{ $mode->value }}" @selected($task->permission_mode === $mode)>{{ $mode->label() }}</option>
                            @endforeach
                        </select>
                        <select class="ag-pill mono" wire:key="model-{{ $task->model }}-{{ $controlsVersion }}" aria-label="{{ __('workspaces.chat.model') }}"
                                x-on:change="const id = $event.target.value === '__custom' ? (prompt(@js(__('workspaces.models.custom_prompt')), '') ?? '').trim() : $event.target.value; id !== '' ? $wire.setModel(id) : $wire.$refresh()">
                            @include('livewire.workspace.partials.model-options', ['models' => $models, 'selected' => $task->model])
                        </select>
                        @if ($efforts !== [])
                            {{-- Claude Code's /effort, as far as the model offers it. --}}
                            <select class="ag-pill" wire:change="setEffort($event.target.value)" wire:key="effort-{{ $task->effort }}-{{ $task->model }}-{{ $controlsVersion }}" aria-label="{{ __('workspaces.models.effort') }}" title="{{ __('workspaces.models.effort') }}">
                                <option value="" @selected($task->effort === null)>{{ __('workspaces.models.effort_default') }}</option>
                                @foreach ($efforts as $level)
                                    <option value="{{ $level }}" @selected($task->effort === $level)>{{ __('workspaces.models.efforts.'.$level) }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if ($task->permission_mode === PermissionMode::BypassPermissions)
                            <span class="ag-pill-tag is-danger" title="{{ __('workspaces.task.bypass_warning') }}"><x-ag.icon name="alert" :size="12" :stroke="2" /> {{ PermissionMode::BypassPermissions->label() }}</span>
                        @endif
                        @if ($reviewComments->isNotEmpty())
                            <span class="ag-composer-note">
                                {{ $staleComments->isNotEmpty()
                                    ? __('workspaces.review.collected_stale', ['active' => $activeComments->count(), 'stale' => $staleComments->count()])
                                    : trans_choice('workspaces.review.collected_drafts', $activeComments->count(), ['count' => $activeComments->count()]) }}<span x-show="status === 'running' || status === 'waiting_input'"> · {{ __('workspaces.review.queued_hint') }}</span>
                            </span>
                        @endif
                        <span class="ag-spacer"></span>
                        @if ((float) $task->cost_usd > 0)
                            <span class="ag-cost" title="{{ __('workspaces.task.cost') }}">{{ \App\Support\CostFormatter::usd((float) $task->cost_usd) }}</span>
                        @endif
                        @if ($activeComments->isNotEmpty())
                            <button type="button" class="ag-btn ag-btn-primary ag-send-review" wire:click="send" wire:loading.attr="disabled" wire:target="send">
                                {{ __('workspaces.review.send_review') }} <span class="ag-count">{{ $activeComments->count() }}</span>
                            </button>
                        @endif
                        <button type="button" class="ag-btn ag-btn-soft ag-stop" wire:click="interrupt" x-show="status === 'running' || status === 'waiting_input'" x-cloak>
                            <x-ag.icon name="stop" :size="13" :stroke="2.6" /> {{ __('workspaces.task.stop') }}
                        </button>
                        <button type="button" class="ag-send" wire:click="send" wire:loading.attr="disabled" wire:target="send" @if ($activeComments->isNotEmpty()) hidden @endif
                                :aria-label="(status === 'running' || status === 'waiting_input') ? @js(__('workspaces.chat.queue')) : @js(__('workspaces.chat.send'))"
                                :title="(status === 'running' || status === 'waiting_input') ? @js(__('workspaces.chat.queue')) : @js(__('workspaces.chat.send'))"
                                aria-label="{{ __('workspaces.chat.send') }}" title="{{ __('workspaces.chat.send') }}">
                            <x-ag.icon name="arrow-up" :size="18" :stroke="2.2" />
                        </button>
                    </div>
                </div>
            </div>
        @else
            <div class="ws-viewer ag-muted ag-viewer">{{ __('workspaces.task.viewer_hint') }}</div>
        @endif
    @endif
    </div>{{-- .ag-chat-main --}}
</div>
