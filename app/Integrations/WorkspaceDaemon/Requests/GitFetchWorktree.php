<?php

declare(strict_types=1);

namespace App\Integrations\WorkspaceDaemon\Requests;

/** POST /worktrees/{slug}/git/fetch — fetch origin in the task's clone. */
class GitFetchWorktree extends DaemonRequest
{
    public function __construct(private readonly string $worktree)
    {
        parent::__construct();
    }

    public function resolveEndpoint(): string
    {
        return '/worktrees/'.rawurlencode($this->worktree).'/git/fetch';
    }
}
