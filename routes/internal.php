<?php

declare(strict_types=1);

use App\Http\Controllers\Internal\DaemonEventController;
use App\Http\Controllers\Internal\RepoCredentialController;
use App\Http\Middleware\AuthenticateWorkspaceDaemon;
use Illuminate\Support\Facades\Route;

/*
| Internal endpoints for workspace daemons (workspace network). Stateless: no
| session, no CSRF. Every route authenticates with the workspace's daemon
| token (or the task's) and is rate-limited per container.
*/

Route::middleware([AuthenticateWorkspaceDaemon::class, 'throttle:workspace-daemon'])
    ->prefix('internal/workspaces/{workspace}')
    ->group(function (): void {
        Route::get('repo-credential', RepoCredentialController::class)->name('internal.workspaces.repo-credential');
        Route::post('events', DaemonEventController::class)->name('internal.workspaces.events');
        // The same for the daemon in a task's own container (token of that task).
        Route::get('tasks/{task}/repo-credential', RepoCredentialController::class)->name('internal.tasks.repo-credential');
        Route::post('tasks/{task}/events', DaemonEventController::class)->name('internal.tasks.events');
    });
