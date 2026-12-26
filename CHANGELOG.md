# Changelog

All notable changes to Argos are documented here, newest first. Entries are
curated highlights, not a per-commit log — see the [GitHub Releases](https://github.com/nodus-it/argos/releases)
for the full commit list of each tag. Versions follow SemVer; pre-1.0 betas
may carry breaking changes between releases.

## [Unreleased]

Interactive workspaces: work with Claude the way you use Claude Code locally —
in the browser, together. A **workspace is the project**, every conversation is
a **task**. See [Workspaces](docs/WORKSPACES.md).

- **Workspace = project, conversation = task (breaking, fresh start):** a workspace holds the repository with its stack, services, secrets, preview settings, limits and integrations; it is created by Argos admins only (in the app, via `POST /api/v1/workspaces`) and has members with the roles admin / member / viewer. Projects, the old workspaces, threads, tasks and demos are deleted by the migration.
- **Tasks:** each task has an owner whose Claude subscription it runs on, invited collaborators, its own git worktree and branch (workspace branch pattern, `<ticket>-<title>` or `argos/<title>`), its own database and setup steps (`.argos/setup.sh`, else the Laravel defaults), gates, checkpoints, review and preview. Status groups waiting / running / ready / pull request open / done; a session queue when the workspace or subscription limit is reached; hand over, invite, follow-up task, cancel, archive, delete; finished tasks are cleaned up after the workspace's `cleanup_after_days` (the conversation stays).
- **One container per task:** every task runs in a container of its own with its own clone, the TypeScript workspace daemon and OpenVSCode Server; it cannot reach another task's files, repository or conversation. It starts on demand and is removed after `ARGOS_TASK_IDLE_MINUTES` without use. The workspace's container keeps the main clone, MySQL/Redis run as sidecars. A guard asks before Claude touches files outside the task's folder.
- **Shared configuration:** instructions (`CLAUDE.md`, rules) and skills for all projects from a Git repository, chosen on three levels (installation, workspace, task), read-only and pinned per task. See [Workspace Settings](docs/WORKSPACE-SETTINGS.md#shared-configuration).
- **Browser checks:** every task has a headless Chromium that Claude opens the app with, including console and screenshots. The workspace image grows to about 4 GB.
- **Restricted network access:** workspace, task and preview containers reach the internet only through a proxy with an allowlist (Claude, Git platforms, package registries, the workspaces' own hosts and extra hosts from their settings); internal networks and the Docker host are closed. See [Network access](docs/CONFIGURATION.md#network-access).
- **Commits:** a workspace decides whether Claude commits finished parts itself or only when asked.
- **Gates of your own:** scripts in `.argos/gates/` run with the quality gates, and Docker Compose stacks are validated without starting them. See [Preparing a project](docs/PREPARE-PROJECT.md#gates-of-your-own).
- **Honest gate results:** a gate result is marked as outdated once files changed since the run, and gates that checked nothing are named instead of counting as green.
- **Handing tasks over:** `POST /api/v1/tasks` (and MCP `task_create`) finds the workspace by repository URL; with `callback_url` the task reports its status changes to another system. See [REST API](docs/REST-API.md#start-a-task-by-repository).
- **In the browser:** live streaming, approvals and questions as cards for every member, presence and typing, images and `@file` mentions, Argos `/` commands plus the session's Claude Code commands, mode and model switch, Stop, checkpoints with *Reset to here*, a review mode with line comments, quality gates with logs and *send errors to Claude*.
- **My work and the switcher:** The start page `/` is *My work* — own and invited tasks across all workspaces, waiting first. The task switcher (⌘J) groups tasks by status, filters "mine + invited / all" and shows owners and ticket references.
- **Tickets:** pick, link or create a ticket for a task; the ticket hears when work starts, the plan waits, the pull request opens and the task is done or cancelled. Merged tasks close their ticket per integration (GitHub/GitLab via `Closes #`, Linear and own systems by Argos; can be switched off). New ticket comments appear in the task; the assignee follows the task owner; people consent to automatic tasks in their profile.
- **Own ticket systems:** a *custom* integration takes tickets through the REST API (`ticket` on task creation, `POST /api/v1/tasks/{task}/ticket-comments`) and receives every event as a signed webhook.
- **Pull requests:** the task sidebar shows the pull/merge request — state with *Mark ready*, checks with *Let Claude fix it* (the failed-check log goes to Claude), reviews and comments with *Hand the review to Claude*, a conflict / behind-base warning with *Rebase by Claude*, and per-task **auto-merge** through the provider's native function (GitHub, GitLab; not Bitbucket). Changes are announced in the chat and as notifications; merged finishes the task, closed cancels it. PRs sync every 3 minutes (`ARGOS_WORKSPACE_PR_SYNC_MINUTES`).
- **Setup task:** a new workspace is inspected; Argos picks the stack and, when the preview contract, the setup steps or a fitting stack are missing, starts a setup task on the creating admin's subscription. Claude writes `.argos/` (setup steps, preview contract, optionally `worker.dockerfile`); *Test setup* ships it as a pull request, builds the image, runs the setup steps in a fresh worktree and starts the preview. A tested setup applies to new tasks from its branch until the merge. The workspace settings show setup status, last test, image state, build log and *Rebuild*.
- **Stacks (breaking):** the built-in stacks are now PHP 8.5 (default), PHP 8.4 and Node 22; PHP 8.3 is deprecated. Anything else comes from the repo's `.argos/worker.dockerfile`. The stack editor and the image-build list in the administration are gone.
- **Workspace settings:** General, Environment, Resources (CPU, memory, parallel sessions and previews), Integrations (issue trackers, own systems, API tokens), Automation (plan mode, shipping, budgets, automation user) and Members — for workspace admins and Argos admins.
- **Your own subscription:** people add their own Claude agent in their profile (`claude setup-token`); tasks run on the owner's subscription with usage-limit tracking. Automatic tasks use the automation user's subscription.
- **Automatic tasks:** plan (off / automatic / wait for approval), implement, check the gates, fix failures and ship — started from the UI, the REST API, MCP or a matching issue of a connected tracker.
- **Ship:** *Commit & PR* (or `/ship`) commits as the shipping person, pushes with the workspace's repo access and opens or updates the pull request; Claude drafts the commit message.
- **REST API and MCP (breaking):** `/api/v1/workspaces` (read; create with `workspaces:write` on an admin's API client), `/api/v1/workspaces/{ws}/tasks`, `/api/v1/tasks/{task}/…` (message, plan decision, pause / resume, ship, ticket comments); tasks report kind, pull request checks / review / conflicts and auto-merge. Abilities `workspaces:read`, `workspaces:write`, `tasks:read`, `tasks:write`; MCP tools `workspace_*` and `task_*`.
- **Realtime and operations:** Laravel Reverb joins the stack (`reverb` service, `ARGOS_REVERB_APP_SECRET`); the `argos_workspaces` network connects the manager with workspace containers; idle stop and an orphan sweep for containers.
- **Removed (breaking):** the phase worker and its task UI, the Codex agent, demo access modes (previews are members-only), the media library.

Fixed since the last pre-release:

- The production image ships the MCP server (`/mcp` answered 404), and the PHP images support WebP.
- A repository token the provider rejects ends the preparation with a readable error instead of restarting forever; expired ticket tokens are marked and reported to the administrators.
- GitLab: the merge request is retried until the pushed branch is known, the ticket search finds open issues, and draft merge requests are really drafts.
- Auto-merge is only offered when the repository access may merge into the base branch; checks the token cannot read are shown as such.
- The sidebar counts unpushed commits before the first push, and a crashed task setup runs once more.

### Upgrade notes

Tasks from an earlier pre-release get their own clone and container on their
next start. CPU and memory limits now apply to each container, so several active
tasks can together use a multiple of them.

Start from an empty database (the migration drops projects, threads and the old
workspaces). Take the new `docker-compose.yml` with the release — the installer's
update mode does — since it adds the `argos-fpm` volume (PHP-FPM now listens on a
unix socket only) and points uploads and logs at the `argos-data` volume
(`/data/files`, `/data/logs`). The app image runs **PHP 8.5**.

The compose file also adds the `egress` service, the `argos-egress` volume and
the internal networks `argos_workspaces` and `argos_previews`; they replace
`argos_ws` and `argos_edge`, which can be removed. Containers now reach only
hosts on the allowlist: name what your projects need beyond it in the workspace
settings or `ARGOS_EGRESS_ALLOW`, or set `ARGOS_EGRESS=open`. Running workspaces
are stopped by the update and start on the new network when opened; previews
have to be started again.

New environment variables:

| Variable | Required | Default | Purpose |
|---|---|---|---|
| `ARGOS_REVERB_APP_SECRET` | **yes** | — | Secret of the Reverb realtime server. Fresh installs and the installer's update mode generate it; add a random value by hand otherwise. |
| `ADMIN_PASSWORD` | **yes** (fresh install) | — | Password of the first administrator. A production install no longer falls back to `12345` and refuses to create the admin without it. |
| `ARGOS_TRUSTED_PROXIES` | recommended | private ranges | Addresses whose `X-Forwarded-*` headers Traefik accepts — set it to your TLS proxy. |
| `ARGOS_REVERB_APP_KEY` | no | `argos` | Reverb app key. |
| `ARGOS_FEEDBACK_URL` | no | *(empty: upstream issue chooser)* | Where *Send feedback* leads; a GitHub/GitLab `…/issues/new` link is prefilled. |
| `ARGOS_ACCESS_LINK_HOURS` | no | `72` | Validity of access links (set/reset a password without mail). |
| `LOG_LEVEL` | no | `info` | Log level of app, queue, scheduler and Reverb (was `debug`). |
| `ARGOS_WORKSPACE_PIDS_LIMIT`, `ARGOS_WORKSPACE_SIDECAR_MEMORY` | no | `4096`, `1g` | Process limit of a workspace container, memory of its MySQL/Redis sidecars. |
| `ARGOS_WORKSPACE_COLLABORATION`, `ARGOS_WORKSPACE_MAX_ACTIVE`, `ARGOS_WORKSPACE_IDLE_MINUTES`, `ARGOS_TASK_IDLE_MINUTES`, `ARGOS_WORKSPACE_CPUS`, `ARGOS_WORKSPACE_MEMORY`, `ARGOS_WORKSPACE_EDITOR_COOKIE_HOURS`, `ARGOS_WORKSPACE_PR_SYNC_MINUTES`, `ARGOS_WORKSPACE_UPLOAD_MAX_MB`, `ARGOS_OPENVSCODE_VERSION` | no | see [Configuration](docs/CONFIGURATION.md) | Workspace limits and timings. |
| `ARGOS_EGRESS`, `ARGOS_EGRESS_ALLOW` | no | `allowlist`, *(empty)* | What containers may reach outside. |
| `ARGOS_AUTO_PLAN`, `ARGOS_AUTO_SHIP`, `ARGOS_AUTO_MAX_FIX_ROUNDS`, `ARGOS_AUTO_MAX_TURNS`, `ARGOS_AUTO_MAX_COST_USD`, `ARGOS_AUTO_MAX_MINUTES` | no | see [Configuration](docs/CONFIGURATION.md) | Defaults for automatic tasks. |

No longer read: `ARGOS_MEM_LIMIT`, `ARGOS_CPU_LIMIT` (now `ARGOS_WORKSPACE_MEMORY` / `ARGOS_WORKSPACE_CPUS`), `ARGOS_PREVIEW_BASIC_PASSWORD`, `ARGOS_CONCEPT_MAX_TURNS_DEFAULT`, `ARGOS_MAX_TURNS_DEFAULT`, `MEDIA_DISK`, `SEED_CODEX_AUTH_JSON_B64` — remove them from `.env`.

`SESSION_DOMAIN` should now stay empty: the session cookie is host-only, previews
and editors use their own access cookie. Preview contracts (`.argos/demo.compose.yml`)
are checked before they start — see [Preparing a project](docs/PREPARE-PROJECT.md).
The shared `composer_cache` and `npm_cache` volumes are no longer used (each
workspace has its own) and can be removed.

Colleagues join through **Administration → Users** with an access link (see [Adding colleagues](docs/SETUP.md#adding-colleagues)); the bootstrap admin `admin@argos.local` is only created on an empty user table.

## [0.3.0-beta.1] - 2026-06-19

A consolidation release: a service-layer architecture pass, in-app docs, a
mobile-ready UI, and three workflow/quality improvements (localization, task
identity, external branch collaboration).

- **Architecture pass:** resource writes routed through entity services (Task / RepoProfile / credentials / ApiClient), presentation-layer write/IO purity, Task domain events unified under `DomainEvent`, the integration ingest path split into providers + an inbound DTO + an ingest event, and EE-seams prepared (gate-panel access, account-listing) — verified by new Pest architecture rules. No behavior change for self-hosters.
- **In-app documentation viewer:** the curated operator/user docs render at `/admin/docs` (with deep-links from relevant screens), including a German variant; integrity, coverage, and translation-freshness are test-enforced.
- **Mobile-ready UI:** the control-room and key task screens are responsive at 375px with ≥44px tap targets, guarded by a Playwright mobile gate.
- **Task identity:** a task's **name** is now a free, renameable, non-unique display label; a frozen **slug** carries the operational identity (workspace volume, feature-branch prefix, log paths). Existing tasks keep their exact keys (the slug backfills from the name) and the branch naming scheme is unchanged.
- **External branch collaboration:** you can check out a task's feature branch, push your own commits, and Argos pulls them before continuing (remote-wins on refine/respond). Pushing over external commits fails with a clear message instead of a cryptic git error, and a demo rebuild reflects the pushed remote state.
- **Localization:** user-facing German strings that were hardcoded (task-provider bindings, log/diff screens, issue write-back comments, OAuth token-refresh errors) moved into `lang/{de,en}` — the app honours the configured locale consistently.
- **Teardown:** task resource cleanup (containers, volumes, networks) centralized and triggered on delete / abort / orphan sweep, with an explicit aborted status.
- **Push & GitLab:** GitLab MRs are now created over the REST API instead of `git push -o` push options — Git rejects any option containing a newline, so a multi-line MR description broke nearly every GitLab push that carried a commit body; MRs now also carry the full rich description (summary + technical details) rather than the bare commit body. The push phase records its commit-message cost (`cost_usd` no longer null).
- **Quality gate:** the implement PHPStan gate is now baselined like Pest — a pre-edit snapshot is diffed by `(file, message)` (line-shift-tolerant) so only **new** type errors block the run, ending off-task remediation of pre-existing debt; a missing baseline still gates strictly. A green run also no longer flips to failed when oversized gate logs are truncated mid-multibyte: log bodies are sanitized to valid UTF-8 at the read boundary and the diagnostic artefacts persist through a guarded helper. The implement agent is steered at the provisioned backing services / exported test-DB env instead of switching tests to SQLite and churning committed DB config.
- **Fixes & tooling:** issue-tracker comments are no longer double-posted (event auto-discovery disabled; `AppServiceProvider::boot()` is the single registration point), the log bundle reads the worker volume resiliently (alpine → busybox, with a `WORKSPACE READ FAILED` note instead of silently dropping in-container logs), quality gate skipped on worker infra crashes (no wasted remediation), helper text shows the inherited defaults on task override fields, Tailwind dark utilities aligned with Filament's `.dark` toggle, adopted `nodus-it/dev-tools` for commands/QA, and added the `--next` installer channel tracking the rolling `:next` images.

## [0.2.0-beta.1] - 2026-06-09

A large release: the full live-demo system, the REST API, BYOI worker images,
the credentials/onboarding UI, a UI redesign, and project-level test
infrastructure (backing services + secrets).

- **Breaking — install layout:** the `installer/` directory is gone; a single canonical `docker-compose.yml` is the source of truth and the installer pulls it directly. Custom config belongs in a `docker-compose.override.yml` next to it (never touched by the installer). Existing self-hosters: see [docs/SETUP.md](docs/SETUP.md).
- **Live demos:** ephemeral per-task preview, deployed after a successful implement and routed by an in-stack Traefik under its own subdomain, with `none` / `session` / `basic` access protection. On by default platform-side — the per-project toggle is the real gate; disable with `ARGOS_PREVIEW_ENABLED=false`.
- **Backing services for tests:** opt-in ephemeral MySQL/Redis sidecars per worker run (and unified into the demo), with configurable credentials and `${mysql.*}` / `${redis.*}` placeholders so non-standard test env names bridge without hardcoding internals.
- **Project environment & secrets:** per-project encrypted secrets — private Composer registries (auto-built `COMPOSER_AUTH`) and arbitrary env vars — injected into **both** the worker and the live demo.
- **REST API v1:** Sanctum-authenticated `/api/v1` (projects, tasks, concept / implement / pr, feedback) with scoped token abilities, plus auto-generated OpenAPI docs (Scramble).
- **Credentials & onboarding UI:** OAuth apps (GitHub / GitLab / Bitbucket / Linear) and agent credentials are managed in the UI and stored in the database — no more `*_CLIENT_ID` / `*_CLIENT_SECRET` env vars. A guided onboarding wizard covers the agent token + first project; tokens/OAuth are verified on save.
- **BYOI (bring your own image):** repos can ship a `.argos/worker.dockerfile` to control the worker build environment.
- **Worker toolchain:** built-in stacks on Node 22 with `sockets` + the MySQL client and a lifted `memory_limit`, so large (e.g. Filament) projects install and run their quality gates cleanly. An agent guide ([docs/PREPARE-PROJECT.md](docs/PREPARE-PROJECT.md)) walks an AI through preparing a repo.
- **UI:** Warm-Paper / Terracotta redesign with a control-room dashboard, a reworked task-detail view (stage stepper, live refresh), a redesigned login, and CLI-near colored agent-stream logs. Optional media-library (file/image) support.

## [0.1.0-beta.4] - 2026-05-31

- **Worker:** Vite hot-file stub so target apps boot without built assets; `pcntl` / `exif` / `pdo_pgsql` added to the PHP stacks; task volume chowned to the worker uid on creation; leaner, budget-aware concept agent.
- **Workflow:** default concept turn budget raised 30 → 50; queue `retry_after` lifted above the phase-job timeout; the source issue is closed when the task completes (outbound status-sync).
- **Images:** `:stage` images stamped with a build-dated version.

## [0.1.0-beta.3] - 2026-05-31

- **Queue:** migrated to Laravel Horizon (Redis); the stack gains `redis`, a Horizon `queue` worker, and a `scheduler`.
- **MCP server:** built-in MCP server (OAuth 2.1 via Passport) so clients like Claude Code can create tasks and run phases. See [docs/SETUP-MCP.md](docs/SETUP-MCP.md).
- **Task providers:** import issues from GitHub / GitLab / Linear and comment back as tasks progress. See [docs/SETUP-TASK-PROVIDERS.md](docs/SETUP-TASK-PROVIDERS.md).
- **Resilience:** detect the Claude Max plan limit and recover from worker crashes; resumable concept phase on max-turns; `max_turns` split into concept + implement.
- **Observability:** quality-gate logs persisted and visualized in the UI; per-task log-bundle ZIP download; waiting-for-worker status.
- **Worker boot:** dummy `APP_KEY` and a seeded `/workspace/.env` so the target Laravel boots without warnings.

## [0.1.0-beta.2] - 2026-05-10

- **Multi-stack / multi-agent worker:** refactored into individual stacks and an `AgentRunner` contract for multiple agents; per-phase Claude model selection with overrides.
- **MCP (worker):** Laravel Boost MCP wired into the worker phases over stdio.
- **Architecture:** task actions centralized in `TaskService` with domain events; task table unified with status tabs.
- **Installer:** `--beta` flag with pre-release fallback.
- **Fixes:** show untracked files in the diff tab; persist content before the status update to avoid an empty UI on poll.

## [0.1.0-beta.1] - 2026-05-07

First public beta. Argos is a web-first dev agent: tasks are delegated through a
browser UI to a Claude-powered worker that runs per task in an isolated
container and ships its work as a PR/MR.

- **Web UI** (Filament) for creating, monitoring, and managing tasks.
- **Self-host via `install.sh`** with a Compose stack (db + app + nginx + queue + worker).
- **Per-task worker container** with clean state across the phases *concept → implement → diff → push*.
- **Providers:** GitHub, GitLab, and Bitbucket via OAuth or Personal Access Token (GitHub PRs via REST, GitLab MRs via `git push -o`).
- **Multi-PHP worker images** (PHP 8.3 / 8.4), reverse-proxy aware, with log download + a feedback shortcut from the UI.
