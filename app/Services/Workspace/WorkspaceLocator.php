<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Models\User;
use App\Models\Workspace;
use App\Support\RepoUrlBuilder;

/** Finds the workspace of a repository, for callers that only know its URL. */
class WorkspaceLocator
{
    /**
     * @param  string|null  $onlyId  the one workspace a token is confined to
     *
     * @throws WorkspaceException when none or several of the user's workspaces match
     */
    public function byRepository(User $user, string $repoUrl, ?string $onlyId = null): Workspace
    {
        $wanted = self::key($repoUrl);
        $found = Workspace::query()
            ->when($onlyId !== null, fn ($q) => $q->whereKey($onlyId))
            ->get()
            ->filter(fn (Workspace $workspace): bool => $wanted !== null && self::key((string) $workspace->repo_url) === $wanted && $user->can('view', $workspace));

        return match ($found->count()) {
            1 => $found->first(),
            0 => throw WorkspaceException::translated('workspaces.api.no_workspace_for_repo'),
            default => throw WorkspaceException::translated('workspaces.api.several_workspaces_for_repo', ['names' => $found->pluck('slug')->implode(', ')]),
        };
    }

    /** Host and path, the same for the HTTPS, `ssh://` and `git@host:path` form. */
    private static function key(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('#^[^/@:]+@([^/:]+):(.+)$#', $url, $m) === 1) {
            $url = 'ssh://'.$m[1].'/'.$m[2];
        }
        $host = parse_url($url, PHP_URL_HOST);
        $path = RepoUrlBuilder::pathOf($url);

        return is_string($host) && $path !== null ? strtolower($host.'/'.$path) : null;
    }
}
