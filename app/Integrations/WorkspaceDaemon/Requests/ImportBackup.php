<?php

declare(strict_types=1);

namespace App\Integrations\WorkspaceDaemon\Requests;

/** POST /backups/{slug} — take a removed task's unpushed work into the main clone. */
class ImportBackup extends DaemonRequest
{
    public function __construct(private readonly string $worktree)
    {
        parent::__construct();
    }

    public function resolveEndpoint(): string
    {
        return '/backups/'.rawurlencode($this->worktree);
    }
}
