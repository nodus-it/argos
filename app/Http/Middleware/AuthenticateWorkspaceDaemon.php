<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Task;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates calls from a daemon: the bearer token must be the one of
 * exactly the workspace — or, on a task's URL, the task — it names. A daemon
 * can therefore only ever act for its own workspace, a task's daemon only for
 * its task. Requests through the public proxy are refused outright.
 */
class AuthenticateWorkspaceDaemon
{
    public const ATTRIBUTE = 'argos.workspace';

    /** The task whose daemon calls; missing for the workspace's own daemon. */
    public const TASK_ATTRIBUTE = 'argos.task';

    public function handle(Request $request, Closure $next): Response
    {
        // Daemons talk to nginx directly on the workspace network. Anything that came in
        // through the public Traefik entry carries X-Forwarded-Host — those
        // requests never get to see these endpoints.
        if ($request->headers->has('X-Forwarded-Host')) {
            abort(404);
        }

        $id = (string) $request->route('workspace');
        $workspace = $id === '' ? null : Workspace::query()->find($id);
        $token = (string) $request->bearerToken();

        $taskId = $request->route('task');
        $task = $workspace !== null && is_string($taskId) ? Task::query()->where('workspace_id', $workspace->id)->find($taskId) : null;
        $expected = is_string($taskId) ? $task?->daemonToken() : $workspace?->daemon_token;

        if ($workspace === null || $token === '' || $expected === null || ! hash_equals($expected, $token)) {
            return response()->json(['error' => ['code' => 'unauthorized', 'message' => 'Invalid daemon token']], 401);
        }

        $request->attributes->set(self::ATTRIBUTE, $workspace);
        $request->attributes->set(self::TASK_ATTRIBUTE, $task);

        return $next($request);
    }
}
