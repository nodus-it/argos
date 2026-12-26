<?php

declare(strict_types=1);

/*
 * Single source of truth for the running app version. The release workflow
 * (.github/workflows/release.yml) rewrites the literal below with `sed` and
 * commits it together with the CHANGELOG entry, so the value here always
 * matches the git tag that ships the same commit. Local/develop builds keep
 * '0.0.0-dev' and use floating worker tags (no version pinning).
 */
$argosVersion = '0.3.0-beta.1';

// APP_URL is the single source of truth for host + scheme; the live-demo
// base domain and scheme derive from it (override only for an exotic setup
// where demos live on a different domain than the app).
$appUrl = (string) env('APP_URL', 'http://localhost');
$appHost = parse_url($appUrl, PHP_URL_HOST) ?: 'localhost';
$appScheme = parse_url($appUrl, PHP_URL_SCHEME) ?: 'http';
// Bare localhost / IPs have no usable wildcard DNS; nip.io gives zero-config
// wildcard subdomains locally (*.127.0.0.1.nip.io → 127.0.0.1).
$bareHost = $appHost === 'localhost'
    || filter_var($appHost, FILTER_VALIDATE_IP) !== false
    || ! str_contains($appHost, '.');

// Treat an empty-string env var as "unset". The canonical docker-compose.yml
// forwards the whole preview block as empty `${VAR:-}` on purpose ("everything
// else is forwarded empty so the defaults in config/argos.php apply"), but
// Laravel's env('X', $default) returns '' — not $default — when the var is
// set-but-empty. Without this, an empty default_image yields a `:hash` tag and
// `docker build` fails; ttl_hours/port/network/etc. silently collapse to 0/''.
$envOr = fn (string $key, mixed $default): mixed => (($v = env($key)) === null || $v === '') ? $default : $v;

return [
    // env() wins so CI can bake a `stage-<date>-<sha>` version into the
    // :stage image at build time; `?:` (not the 2nd arg) so an *empty*
    // ARGOS_VERSION — what release images carry — falls back to the literal.
    'version' => env('ARGOS_VERSION') ?: $argosVersion,
    /*
     * AGPL-3.0 §13 source-offer URL. Every running instance must point users
     * to the corresponding source. For unmodified deployments this is the
     * upstream repo; forks must override this with their own source URL via
     * ARGOS_SOURCE_URL.
     */
    'source_url' => env('ARGOS_SOURCE_URL', 'https://github.com/nodus-it/argos'),
    /*
     * Where "Send feedback" leads (a beta's own tracker or chat channel).
     * Empty: the upstream issue chooser. A GitHub/GitLab ".../issues/new"
     * link is prefilled with version and page.
     */
    'feedback_url' => env('ARGOS_FEEDBACK_URL', ''),
    'config_dir' => env('ARGOS_CONFIG_DIR', (getenv('HOME') ?: ($_SERVER['HOME'] ?? posix_getpwuid(posix_getuid())['dir'])).'/.config/argos'),
    // Password of the first administrator on a fresh installation. Only dev
    // and tests fall back to a known one; production must set ADMIN_PASSWORD
    // (the installer generates it).
    'admin_password' => env('ADMIN_PASSWORD') ?: (in_array(env('APP_ENV', 'production'), ['local', 'testing'], true) ? '12345' : null),
    /*
     * Local one-click developer login (filament-developer-logins). Only ever
     * active in the `local` environment — the panel (ConfiguresArgosPanel) gates the
     * plugin on app()->environment('local'), so this email is meaningless in
     * staging/production. Matches the demo seeders' admin so the button works
     * out of the box after a dev reset.
     */
    'dev_login_email' => env('SEED_USER_EMAIL', 'admin@argos.local'),
    /*
     * How often (minutes) the scheduler polls issue providers and checks
     * plan-comment reactions. Default 5 keeps API usage low at scale; set
     * ARGOS_POLL_INTERVAL_MINUTES=1 locally for fast feedback. Clamped to 1–59.
     */
    'poll_interval_minutes' => max(1, min(59, (int) env('ARGOS_POLL_INTERVAL_MINUTES', 5))),
    /*
     * Demo task-provider bindings seeded by ProviderMatrixBuilder (FullDemoSeeder) for local
     * end-to-end testing of the issue integration. These env vars only
     * OVERRIDE the committed defaults in tests/External/providers.defaults.php
     * (GitHub/GitLab/Bitbucket repos + the Linear team), read dev-only by the
     * seeder. Set SEED_GITLAB_ISSUE_REF (+ optionally SEED_GITLAB_INSTANCE) to
     * point GitLab at a self-hosted instance instead of the gitlab.com default.
     * Never read outside seeding.
     */
    'provider_demo' => [
        'label' => env('SEED_PROVIDER_DEMO_LABEL', 'argos-demo'),
        'github_ref' => env('SEED_GITHUB_ISSUE_REF') ?: null,
        'gitlab_ref' => env('SEED_GITLAB_ISSUE_REF') ?: null,
        'gitlab_instance' => env('SEED_GITLAB_INSTANCE') ?: null,
        'bitbucket_ref' => env('SEED_BITBUCKET_REF') ?: null,
        'linear_team' => env('SEED_LINEAR_TEAM') ?: null,
    ],
    /*
     * Backing services Argos boots alongside a workspace as sidecars (one
     * private network per workspace) so a project's tests can talk to a real
     * MySQL/Redis. A repo profile opts in per service. See
     * App\Enums\BackingService and App\Services\Worker\WorkerSidecarManager.
     */
    'worker' => [
        'services' => [
            'startup_timeout' => (int) env('ARGOS_WORKER_SERVICE_TIMEOUT', 60),
            'mysql' => [
                'image' => env('ARGOS_WORKER_MYSQL_IMAGE', 'mariadb:11'),
            ],
            'redis' => [
                'image' => env('ARGOS_WORKER_REDIS_IMAGE', 'redis:7-alpine'),
            ],
        ],
    ],
    /*
     * Compose-pipeline settings. The WorkerImageResolver consults
     * `compose.default_stack` when the repo profile pins no stack; this is the slug of a row in `worker_stacks`, populated
     * from the built-in manifest by BuiltinSync on every `migrate`.
     */
    'compose' => [
        'default_stack' => env('ARGOS_DEFAULT_STACK', 'php-8.5'),
    ],

    // Live previews of workspaces, routed by Traefik under their own
    // subdomain and guarded by the workspace gate. See docs/LIVE-DEMOS.md.
    'preview' => [
        // On by default — a project's own `live_demo_enabled` toggle is the real
        // per-project gate, so this only governs whether the platform *can*
        // deploy demos at all. Operators without preview infra (Traefik +
        // its network + a base domain) can opt out with ARGOS_PREVIEW_ENABLED=false.
        'enabled' => (bool) env('ARGOS_PREVIEW_ENABLED', true),
        // Demos live at demo-ws-{slug}.{base_domain}. Defaults to the APP_URL host
        // (demos as subdomains of the app); locally that host has no wildcard
        // DNS, so fall back to nip.io (*.127.0.0.1.nip.io → 127.0.0.1).
        'base_domain' => env('ARGOS_PREVIEW_BASE_DOMAIN') ?: ($bareHost ? '127.0.0.1.nip.io' : $appHost),
        // Scheme + external port the demo URL is reachable on — the PUBLIC
        // endpoint, independent of the port Traefik binds on the host
        // (ARGOS_PORT). Locally they coincide (Traefik publishes 8080, demos
        // are reached on :8080). Behind an upstream TLS proxy that terminates
        // on 443 and forwards to ARGOS_PORT, set scheme=https and
        // ARGOS_PREVIEW_PORT=443 so the URL drops the port. Falls back to
        // ARGOS_PORT when ARGOS_PREVIEW_PORT is unset.
        'scheme' => env('ARGOS_PREVIEW_SCHEME') ?: $appScheme,
        'port' => (int) $envOr('ARGOS_PREVIEW_PORT', $envOr('ARGOS_PORT', 8080)),
        'ttl_hours' => (int) $envOr('ARGOS_PREVIEW_TTL_HOURS', 24),
        // External Docker network shared with Traefik (defined in
        // docker-compose.yml); like the workspaces' without a way out.
        'network' => $envOr('ARGOS_PREVIEW_NETWORK', 'argos_previews'),
        // Shared volume where the manager writes one Traefik file-provider route
        // per demo (Traefik mounts it read-only). Matches ARGOS_TRAEFIK_DIR in
        // docker-compose.yml.
        'traefik_dir' => env('ARGOS_TRAEFIK_DIR', '/data/traefik'),
        // Cap on concurrently running demos. When a new deploy would exceed it,
        // the oldest running demos of other workspaces are evicted (logged) to make
        // room. 0 disables the cap.
        'max_concurrent' => (int) $envOr('ARGOS_PREVIEW_MAX_CONCURRENT', 10),
        // Per-demo resource limits (separate from the worker limits — demos run
        // alongside Argos and should stay modest).
        'cpu_limit' => $envOr('ARGOS_PREVIEW_CPU_LIMIT', '1.0'),
        'memory_limit' => $envOr('ARGOS_PREVIEW_MEM_LIMIT', '1g'),
        // Built-in default demo runtime (php-fpm + nginx + node), used when a
        // repo ships no .argos/demo.* contract. DemoImageBuilder appends a
        // content hash to this repository name (argos-demo:<hash>) and builds
        // it on demand; the app entrypoint warms it at boot.
        'default_image' => $envOr('ARGOS_PREVIEW_DEFAULT_IMAGE', 'argos-demo'),
    ],

    /*
     * Interactive workspaces: a long-lived container per workspace running the
     * workspace daemon (daemon/) and OpenVSCode Server. See docs/WORKSPACES.md.
     */
    'workspaces' => [
        // Value behind the `workspace-collaboration` gate (pair programming:
        // members besides the owner). Redefine the gate for finer control.
        'collaboration' => filter_var($envOr('ARGOS_WORKSPACE_COLLABORATION', true), FILTER_VALIDATE_BOOLEAN),
        // Cap on concurrently running workspace containers. Starting beyond it
        // is refused — running workspaces are never evicted.
        'max_active' => (int) $envOr('ARGOS_WORKSPACE_MAX_ACTIVE', 5),
        // Stop idle workspaces (container only; volumes stay) after this many
        // minutes without activity and without a busy task.
        'idle_minutes' => (int) $envOr('ARGOS_WORKSPACE_IDLE_MINUTES', 240),
        // The same for the container of a single task; it starts again when the
        // task is used. 0 = only with its workspace.
        'task_idle_minutes' => (int) $envOr('ARGOS_TASK_IDLE_MINUTES', 30),
        // Limits of each container (the workspace's own and one per task in use).
        'cpus' => (string) $envOr('ARGOS_WORKSPACE_CPUS', '2'),
        'memory' => (string) $envOr('ARGOS_WORKSPACE_MEMORY', '4g'),
        // Process limit per workspace container (fork bombs stay inside).
        'pids_limit' => (int) $envOr('ARGOS_WORKSPACE_PIDS_LIMIT', 4096),
        // Memory of each backing-service container (MySQL, Redis) of a workspace.
        'sidecar_memory' => (string) $envOr('ARGOS_WORKSPACE_SIDECAR_MEMORY', '1g'),
        // Base URL the daemon uses to reach the manager on the workspace network.
        'internal_url' => rtrim((string) $envOr('ARGOS_INTERNAL_URL', 'http://nginx'), '/'),
        // Docker network shared by the manager and workspace containers. It has
        // no way out: the internet is reached through the egress proxy only.
        'network' => $envOr('ARGOS_WORKSPACE_NETWORK', 'argos_workspaces'),
        'egress' => [
            // allowlist: only the hosts below, the workspaces' repository and
            // registry hosts and the extra hosts from their settings.
            // open: every public address (private ones stay closed).
            'mode' => $envOr('ARGOS_EGRESS', 'allowlist') === 'open' ? 'open' : 'allowlist',
            // Empty: containers get no proxy (own network set-ups).
            'proxy_url' => (string) env('ARGOS_EGRESS_PROXY_URL', 'http://egress:3128'),
            // Volume shared with the proxy.
            'dir' => (string) $envOr('ARGOS_EGRESS_DIR', '/data/egress'),
            'extra_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) $envOr('ARGOS_EGRESS_ALLOW', ''))))),
            'default_hosts' => [
                // Claude
                '.anthropic.com', '.claude.ai', '.claude.com',
                // Git platforms
                '.github.com', '.githubusercontent.com', '.githubassets.com', '.github.io', '.gitlab.com', '.bitbucket.org',
                // Packages
                '.packagist.org', 'getcomposer.org', '.npmjs.org', '.yarnpkg.com', 'nodejs.org', '.pypi.org', '.pythonhosted.org',
                // Editor extensions
                'open-vsx.org', '.openvsx.org', 'openvsx.eclipsecontent.org',
                // Fonts that frontend builds download
                'fonts.googleapis.com', '.gstatic.com', 'fonts.bunny.net',
            ],
        ],
        // forwardAuth target guarding code-<slug> (editor) and workspace demos.
        'gate_url' => $envOr('ARGOS_WORKSPACE_GATE_URL', 'http://nginx:80/_argos/workspace-gate'),
        // Lifetime of the editor access cookie set on code-<slug> hosts.
        'editor_cookie_hours' => (int) $envOr('ARGOS_WORKSPACE_EDITOR_COOKIE_HOURS', 12),
        // How often open pull requests of workspaces are re-read (minutes).
        'pr_sync_minutes' => (int) $envOr('ARGOS_WORKSPACE_PR_SYNC_MINUTES', 3),
        // Upload limit per image attached to a task message (MB).
        'upload_max_mb' => (int) $envOr('ARGOS_WORKSPACE_UPLOAD_MAX_MB', 5),
        // Defaults for auto-tasks; a project overrides them in its settings,
        // a single run (UI/API/MCP) overrides the project.
        'auto' => [
            'plan' => (string) $envOr('ARGOS_AUTO_PLAN', 'auto'),
            'ship' => (string) $envOr('ARGOS_AUTO_SHIP', 'pr'),
            'max_fix_rounds' => (int) $envOr('ARGOS_AUTO_MAX_FIX_ROUNDS', 3),
            'max_turns' => (int) $envOr('ARGOS_AUTO_MAX_TURNS', 60),
            // 0 = no cost limit (subscriptions are flat; the agent's usage limit applies).
            'max_cost_usd' => (float) $envOr('ARGOS_AUTO_MAX_COST_USD', 0),
            'max_minutes' => (int) $envOr('ARGOS_AUTO_MAX_MINUTES', 120),
        ],
        'daemon_port' => 7777,
        'editor_port' => 3000,
        'openvscode_version' => $envOr('ARGOS_OPENVSCODE_VERSION', '1.109.5'),
    ],

    /*
     * Set inside an Argos live-demo container (DemoDeployer injects ARGOS_DEMO=1
     * into the entry service). DatabaseSeeder reads this to seed the full demo
     * profile instead of the production-safe admin-only seed, so Argos' own live
     * demo is fully populated without a repo-side .argos/demo.* contract.
     */
    'demo' => [
        'enabled' => filter_var($envOr('ARGOS_DEMO', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'factories' => [
        'github_token' => env('GITHUB_TOKEN', 'test-token'),
    ],

    /*
     * External pages the in-app help hints link to (token pages of the
     * providers, Claude's setup). Argos' own docs are linked in-app through
     * App\Support\DocLink.
     */
    'docs' => [
        'github_pat' => 'https://github.com/settings/tokens',
        'gitlab_pat' => 'https://gitlab.com/-/user_settings/personal_access_tokens',
        'bitbucket_pat' => 'https://support.atlassian.com/bitbucket-cloud/docs/repository-access-tokens/',
        'claude_setup_token' => 'https://docs.claude.com/en/docs/claude-code/quickstart',
    ],

    /*
     * Top-level paths the app uses itself. A workspace lives at `/{slug}`,
     * so these can never be a workspace slug (a clashing name gets `-2`).
     */
    'reserved_slugs' => [
        'account', 'admin', 'api', 'auth', 'broadcasting', 'docs', 'email-verification', 'filament',
        'filament-developer-logins', 'horizon', 'internal', 'login', 'logout', 'mcp', 'my-work', 'new',
        'oauth', 'password-reset', 'profile', 'register', 'sanctum', 'setup', 'storage', 'system', 'tasks',
        'up', 'users', 'w', 'webhooks', 'workspaces',
    ],
];
