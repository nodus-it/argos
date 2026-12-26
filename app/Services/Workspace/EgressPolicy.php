<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Models\ConfigRepository;
use App\Models\Workspace;
use App\Services\Workspace\Environment\BackingServiceResolver;
use Illuminate\Support\Facades\Log;

/**
 * What workspace, task and preview containers may reach outside. Their
 * networks have no way out; the `egress` proxy (Squid) is the only door, and
 * this writes its configuration: the installation's allowlist plus the hosts
 * the workspaces name (repository, Composer registries, extra hosts) and the
 * shared configurations' repositories. One
 * list for the installation — the proxy does not tell workspaces apart.
 */
class EgressPolicy
{
    private const CONFIG_FILE = 'squid.conf';

    /** `example.com`, `.example.com` or `*.example.com` (both with subdomains), each with an optional port. */
    public const HOST_PATTERN = '/^(?:\*?\.)?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?::\d{1,5})?$/i';

    private const NEVER_RANGES = ['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '::1/128', 'fe80::/10'];

    /** Address ranges `open` mode keeps closed: the host's, the network's, link-local. */
    private const PRIVATE_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.168.0.0/16',
        '224.0.0.0/3', '::1/128', 'fc00::/7', 'fe80::/10',
    ];

    /** Write the proxy's configuration when it changed; the proxy picks it up by itself. */
    public function sync(): void
    {
        $dir = (string) config('argos.workspaces.egress.dir');
        if (! is_dir($dir)) {
            return;
        }

        $path = $dir.'/'.self::CONFIG_FILE;
        $config = $this->render();
        if (is_file($path) && file_get_contents($path) === $config) {
            return;
        }
        $tmp = $path.'.tmp';
        if (@file_put_contents($tmp, $config) === false || ! @rename($tmp, $path)) {
            Log::channel('argos')->error('Could not write the egress proxy configuration', ['path' => $path]);
        }
    }

    /**
     * Proxy variables for a container.
     *
     * @param  list<string>  $direct  hosts on its own networks
     * @return array<string, string>
     */
    public function proxyEnv(array $direct = []): array
    {
        $proxy = (string) config('argos.workspaces.egress.proxy_url');
        if ($proxy === '') {
            return [];
        }
        $noProxy = implode(',', array_unique(['localhost', '127.0.0.1', '::1', ...$direct]));

        return [
            'HTTP_PROXY' => $proxy, 'HTTPS_PROXY' => $proxy, 'NO_PROXY' => $noProxy,
            'http_proxy' => $proxy, 'https_proxy' => $proxy, 'no_proxy' => $noProxy,
            // Node's own fetch ignores the variables without it.
            'NODE_USE_ENV_PROXY' => '1',
        ];
    }

    /** @return array<string, string> */
    public function workspaceEnv(Workspace $workspace): array
    {
        $manager = parse_url((string) config('argos.workspaces.internal_url'), PHP_URL_HOST);

        return $this->proxyEnv([
            ...(is_string($manager) ? [$manager] : []),
            ...array_column(app(BackingServiceResolver::class)->coordinates($workspace), 'host'),
        ]);
    }

    /**
     * Allowed hosts (leading dot: with subdomains) and the ports they use.
     *
     * @return array{hosts: list<string>, ports: list<int>}
     */
    public function allowed(): array
    {
        $entries = [...(array) config('argos.workspaces.egress.default_hosts'), ...(array) config('argos.workspaces.egress.extra_hosts')];
        foreach (Workspace::query()->get(['id', 'repo_url', 'composer_registries', 'egress_hosts']) as $workspace) {
            $entries = [
                ...$entries,
                self::hostOf($workspace->repo_url),
                ...array_map(fn (array $r): string => self::hostOf((string) ($r['host'] ?? '')), $workspace->composer_registries ?? []),
                ...$workspace->egress_hosts ?? [],
            ];
        }

        foreach (ConfigRepository::query()->pluck('repo_url') as $url) {
            $entries[] = self::hostOf((string) $url);
        }

        $hosts = [];
        $ports = [443, 80];
        foreach ($entries as $entry) {
            $entry = strtolower(trim((string) $entry));
            if (preg_match(self::HOST_PATTERN, $entry) !== 1) {
                continue;
            }
            [$host, $port] = explode(':', $entry) + [1 => null];
            $hosts[] = str_starts_with($host, '*.') ? substr($host, 1) : $host;
            if ($port !== null) {
                $ports[] = (int) $port;
            }
        }
        $hosts = array_values(array_unique($hosts));
        // Squid refuses a list that names a host its own wildcard covers.
        $hosts = array_values(array_filter($hosts, fn (string $host): bool => ! collect($hosts)->contains(
            fn (string $other): bool => $other !== $host && str_starts_with($other, '.') && str_ends_with('.'.ltrim($host, '.'), $other),
        )));
        sort($hosts);
        $ports = array_values(array_unique($ports));
        sort($ports);

        return ['hosts' => $hosts, 'ports' => $ports];
    }

    public function render(): string
    {
        ['hosts' => $hosts, 'ports' => $ports] = $this->allowed();
        $open = config('argos.workspaces.egress.mode') === 'open';

        return implode("\n", [
            '# Written by Argos (EgressPolicy) — changes are overwritten.',
            'http_port 3128',
            'visible_hostname argos-egress',
            'pid_filename /tmp/squid.pid',
            'shutdown_lifetime 1 seconds',
            'cache deny all',
            'access_log stdio:/dev/stdout',
            'cache_log /dev/null',
            'forwarded_for delete',
            'via off',
            'acl CONNECT method CONNECT',
            'acl used_ports port '.implode(' ', $ports),
            // -n: never by the reverse name of an address, which its owner can choose freely.
            ...array_map(fn (string $host): string => 'acl allowed dstdomain -n '.$host, $hosts),
            'http_access deny !used_ports',
            // The proxy itself and cloud metadata: closed even for an allowed name.
            'acl never dst '.implode(' ', self::NEVER_RANGES),
            'http_access deny never',
            ...($hosts !== [] ? ['http_access allow allowed'] : []),
            ...($open ? ['acl private dst '.implode(' ', self::PRIVATE_RANGES), 'http_access deny private', 'http_access allow all'] : []),
            'http_access deny all',
            '',
        ]);
    }

    /** Host (with a non-standard port) of a URL or a bare host name. */
    private static function hostOf(string $url): string
    {
        $parts = parse_url(str_contains($url, '://') ? $url : 'https://'.$url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';

        return $host !== '' && isset($parts['port']) ? $host.':'.$parts['port'] : $host;
    }
}
