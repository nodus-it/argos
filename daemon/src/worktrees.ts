import { spawn } from 'node:child_process';
import { existsSync, lstatSync, mkdirSync, readdirSync, readFileSync, renameSync, rmdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { strippedEnv } from './claudeEnv.js';
import { CodedError } from './errors.js';
import { git, gitUnchecked, GitError, classifyGitError } from './git.js';
import { cacheEnv, worktreeDir, type Layout } from './layout.js';
import { ensureExcluded } from './workspaceInit.js';

export interface PrepareParams {
    slug: string;
    branch: string;
    baseBranch: string;
    /** Values written into the worktree's .env (task database, Redis prefix, …). */
    env: Record<string, string>;
}

export interface PreparedWorktree {
    path: string;
    /** The base branch commit the task started from. */
    baseCommit: string;
    created: boolean;
}

export class WorktreeError extends CodedError {
    constructor(code: string, message: string) {
        super(422, code, message);
    }
}

/**
 * Give a task its own working copy: a clone of the main clone on the task's
 * branch. The branch continues from the remote when it exists there (a task
 * picked up again), otherwise it starts at the freshly fetched base branch.
 * Idempotent: an existing clone is kept as it is.
 */
export async function prepareWorktree(layout: Layout, params: PrepareParams): Promise<PreparedWorktree> {
    const dir = worktreeDir(layout, params.slug);
    if (!existsSync(join(layout.mainDir, '.git'))) {
        throw new WorktreeError('not_initialized', 'The workspace has no main clone yet');
    }

    const created = !existsSync(join(dir, '.git'));
    let ready = !created;
    try {
        if (created) {
            await cloneFromMain(layout.mainDir, dir);
        }
        await git(['fetch', '--prune', 'origin'], dir);
        const base = await gitUnchecked(['rev-parse', '--verify', '--quiet', `refs/remotes/origin/${params.baseBranch}^{commit}`], dir);
        if (base.exitCode !== 0) {
            throw new WorktreeError('branch_not_found', `Base branch ${params.baseBranch} does not exist on the remote`);
        }
        const baseCommit = base.stdout.trim();
        if (created) {
            const remote = await gitUnchecked(['rev-parse', '--verify', '--quiet', `refs/remotes/origin/${params.branch}`], dir);
            if (remote.exitCode === 0) {
                await git(['checkout', '--quiet', '-B', params.branch, '--track', `origin/${params.branch}`], dir);
            } else {
                await git(['checkout', '--quiet', '--no-track', '-B', params.branch, baseCommit], dir);
            }
            ready = true;
        }

        return { path: dir, baseCommit: await mergeBase(dir, baseCommit), created };
    } catch (error) {
        if (error instanceof GitError) {
            throw new WorktreeError(classifyGitError(error.stderr), error.stderr.trim().slice(0, 2000));
        }
        throw error;
    } finally {
        if (!ready) {
            // Half a clone would count as a prepared working copy next time.
            rmSync(join(dir, '.git'), { recursive: true, force: true });
        }
    }
}

/**
 * A repository in `dir` with the main clone's objects, remote branches and
 * git settings, but nothing checked out. It shares no file with the main
 * clone, so nothing done in it reaches another task.
 */
async function cloneFromMain(mainDir: string, dir: string): Promise<void> {
    mkdirSync(dir, { recursive: true });
    await git(['init', '--quiet'], dir);
    const setting = async (key: string): Promise<string> => (await gitUnchecked(['config', '--local', '--get', key], mainDir)).stdout.trim();
    await git(['remote', 'add', 'origin', await setting('remote.origin.url')], dir);
    for (const key of ['credential.helper', 'user.name', 'user.email']) {
        const value = await setting(key);
        if (value !== '') {
            await git(['config', key, value], dir);
        }
    }
    ensureExcluded(dir, '.agent/');
    await git(['fetch', '--quiet', mainDir, '+refs/remotes/origin/*:refs/remotes/origin/*', '^refs/remotes/origin/HEAD'], dir);
}

/** Folder the new repository of an adopted worktree is built in. */
const ADOPT_DIR = '.argos-adopt';

/**
 * Tasks created before every task had its own container are git worktrees of
 * the main clone, which is read-only for them now: turn one into a clone of
 * its own. Branch, commits, checkpoints and files stay; what was staged is
 * unstaged. Does nothing for a clone or an unprepared task.
 */
export async function adoptWorktree(layout: Layout, slug: string, taskId: string): Promise<boolean> {
    const dir = worktreeDir(layout, slug);
    const link = join(dir, '.git');
    const staging = join(dir, ADOPT_DIR);
    if (!existsSync(link) && existsSync(join(staging, 'ready'))) {
        renameSync(join(staging, '.git'), link);
    }
    if (!existsSync(link) || lstatSync(link).isDirectory()) {
        rmSync(staging, { recursive: true, force: true });

        return false;
    }

    rmSync(staging, { recursive: true, force: true });
    const branch = (await gitUnchecked(['symbolic-ref', '--quiet', '--short', 'HEAD'], dir)).stdout.trim();
    const head = (await git(['rev-parse', 'HEAD'], dir)).stdout.trim();
    await cloneFromMain(layout.mainDir, staging);
    await git(['fetch', '--quiet', layout.mainDir, head, `+refs/argos/checkpoints/${taskId}/*:refs/argos/checkpoints/${taskId}/*`], staging);
    if (branch === '') {
        await git(['update-ref', '--no-deref', 'HEAD', head], staging);
    } else {
        await git(['update-ref', `refs/heads/${branch}`, head], staging);
        await git(['symbolic-ref', 'HEAD', `refs/heads/${branch}`], staging);
        await gitUnchecked(['branch', '--set-upstream-to', `origin/${branch}`, branch], staging);
    }
    writeFileSync(join(staging, 'ready'), '');
    rmSync(link);
    renameSync(join(staging, '.git'), link);
    rmSync(staging, { recursive: true, force: true });
    await git(['reset', '--quiet', '--mixed'], dir);

    return true;
}

async function mergeBase(dir: string, baseCommit: string): Promise<string> {
    const result = await gitUnchecked(['merge-base', 'HEAD', baseCommit], dir);

    return result.exitCode === 0 && result.stdout.trim() !== '' ? result.stdout.trim() : baseCommit;
}

const BACKUP_AUTHOR_ENV = {
    ...process.env,
    GIT_AUTHOR_NAME: 'Argos',
    GIT_AUTHOR_EMAIL: 'backup@argos.invalid',
    GIT_COMMITTER_NAME: 'Argos',
    GIT_COMMITTER_EMAIL: 'backup@argos.invalid',
};

/** Where the main clone keeps the work of a removed task that no remote holds. */
export function backupRef(slug: string): string {
    return `refs/argos/backup/${slug}`;
}

/**
 * Keep what only this worktree holds before it goes: uncommitted changes
 * (tracked and untracked, .gitignore respected) become a commit on top of
 * HEAD, and when that commit — or HEAD itself — is on no remote branch it
 * goes to the task's outbox as a bundle, for importBackup(). Returns the ref
 * it will have, or null when everything was already pushed.
 */
export async function backupUnsavedWork(layout: Layout, slug: string): Promise<string | null> {
    const dir = worktreeDir(layout, slug);
    if (!existsSync(join(dir, '.git'))) {
        return null;
    }
    const headResult = await gitUnchecked(['rev-parse', '--verify', '--quiet', 'HEAD'], dir);
    let sha = headResult.exitCode === 0 ? headResult.stdout.trim() : '';

    const dirty = (await git(['status', '--porcelain', '--untracked-files=all'], dir)).stdout.trim() !== '';
    if (dirty) {
        const index = join(tmpdir(), `argos-backup-${slug}-${process.pid}-${Date.now()}`);
        const env = { ...BACKUP_AUTHOR_ENV, GIT_INDEX_FILE: index };
        try {
            if (sha !== '') {
                await git(['read-tree', sha], dir, env);
            }
            await git(['add', '-A'], dir, env);
            const tree = (await git(['write-tree'], dir, env)).stdout.trim();
            sha = (await git(['commit-tree', tree, ...(sha !== '' ? ['-p', sha] : []), '-m', `argos backup: uncommitted work of ${slug}`], dir, env)).stdout.trim();
        } finally {
            rmSync(index, { force: true });
        }
    }
    if (sha === '') {
        return null;
    }

    const onRemote = (await git(['for-each-ref', '--contains', sha, '--format=%(refname)', 'refs/remotes/'], dir)).stdout.trim() !== '';
    if (onRemote) {
        return null;
    }
    await git(['update-ref', backupRef(slug), sha], dir);
    mkdirSync(join(layout.outboxDir, slug), { recursive: true });
    await git(['bundle', 'create', '--quiet', backupBundle(layout, slug), backupRef(slug)], dir);

    return backupRef(slug);
}

function backupBundle(layout: Layout, slug: string): string {
    return join(layout.outboxDir, slug, 'backup.bundle');
}

/** Take the unpushed work a removed task left in its outbox into the main clone. */
export async function importBackup(layout: Layout, slug: string): Promise<void> {
    worktreeDir(layout, slug); // validates the slug
    const bundle = backupBundle(layout, slug);
    if (!existsSync(bundle) || !lstatSync(bundle).isFile()) {
        throw new CodedError(404, 'no_backup', 'This task left no unpushed work');
    }
    await git(['fetch', '--quiet', '--no-tags', bundle, `+${backupRef(slug)}:${backupRef(slug)}`], layout.mainDir);
    rmSync(bundle, { force: true });
}

/**
 * Remove a task's working copy. The remote branch (and any pull request)
 * stays; work no remote holds is kept first (see backupUnsavedWork). Returns
 * the backup ref when there was such work.
 */
export async function removeWorktree(layout: Layout, slug: string, options: { backup?: boolean } = {}): Promise<string | null> {
    const dir = worktreeDir(layout, slug);
    const backup = options.backup === false ? null : await backupUnsavedWork(layout, slug);
    if (existsSync(dir)) {
        // In the task's container the folder itself is a mount point and stays.
        for (const entry of readdirSync(dir)) {
            rmSync(join(dir, entry), { recursive: true, force: true });
        }
        try {
            rmdirSync(dir);
        } catch {
            // mount point
        }
    }

    return backup;
}

/**
 * Write the task's values into its `.env`: start from `.env.example` when
 * there is no `.env` yet, then replace or append each key. Values are quoted
 * when they need it.
 */
export function writeEnv(dir: string, values: Record<string, string>): void {
    const target = join(dir, '.env');
    const example = join(dir, '.env.example');
    if (!existsSync(target) && !existsSync(example) && Object.keys(values).length === 0) {
        return;
    }

    let lines = existsSync(target) ? readFileSync(target, 'utf8').split('\n') : existsSync(example) ? readFileSync(example, 'utf8').split('\n') : [];
    for (const [key, value] of Object.entries(values)) {
        if (!/^[A-Z][A-Z0-9_]*$/.test(key)) {
            continue;
        }
        const line = `${key}=${quoteEnv(value)}`;
        const index = lines.findIndex((l) => new RegExp(`^\\s*#?\\s*${key}=`).test(l));
        if (index === -1) {
            lines = [...lines.filter((l, i) => !(i === lines.length - 1 && l === '')), line, ''];
        } else {
            lines[index] = line;
        }
    }
    writeFileSync(target, lines.join('\n'));
}

function quoteEnv(value: string): string {
    return /^[A-Za-z0-9_./:@-]*$/.test(value) ? value : `"${value.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"`;
}

/** Runs the setup script in a worktree; resolves with its exit code and output. */
export type SetupScript = (dir: string, env: Record<string, string>, timeoutMs: number) => Promise<{ code: number; output: string }>;

export const SETUP_TIMEOUT_MS = 30 * 60_000;

/**
 * `task-setup.sh` in the worktree: the project's `.argos/setup.sh`, else the
 * Laravel defaults. Never with the daemon's or anyone's tokens; package
 * caches are shared across tasks.
 */
export function setupRunner(script: string, layout: Layout): SetupScript {
    return async (dir, env, timeoutMs) => {
        const started = Date.now();
        const first = await runSetup(script, layout, dir, env, timeoutMs);
        if (!first.crashed) {
            return { code: first.code, output: first.output };
        }
        const second = await runSetup(script, layout, dir, env, Math.max(1, timeoutMs - (Date.now() - started)));

        return { code: second.code, output: `${first.output}\n[setup] a process crashed (segmentation fault) — running the setup once more\n${second.output}` };
    };
}

/** Exit code of a shell whose command died of SIGSEGV. */
const SEGFAULT_EXIT = 139;

function runSetup(script: string, layout: Layout, dir: string, env: Record<string, string>, timeoutMs: number): Promise<{ code: number; output: string; crashed: boolean }> {
    return new Promise((resolve) => {
        const childEnv = { ...strippedEnv(), ...cacheEnv(layout), ...env };
        // stdout and stderr in the order they arrive: the log's tail must hold the failing step.
        const chunks: string[] = [];
        const child = spawn(script, [], { cwd: dir, env: childEnv });
        child.stdout.setEncoding('utf8').on('data', (chunk: string) => chunks.push(chunk));
        child.stderr.setEncoding('utf8').on('data', (chunk: string) => chunks.push(chunk));
        const timer = setTimeout(() => child.kill('SIGKILL'), timeoutMs);
        child.on('error', (error) => {
            clearTimeout(timer);
            resolve({ code: 1, output: `${chunks.join('')}${error.message}\n`, crashed: false });
        });
        child.on('close', (code, signal) => {
            clearTimeout(timer);
            resolve({ code: code ?? 1, output: chunks.join(''), crashed: code === SEGFAULT_EXIT || signal === 'SIGSEGV' });
        });
    });
}
