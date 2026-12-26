<?php

declare(strict_types=1);

namespace Tests\Feature\Workspace;

use App\Filament\App\Resources\WorkspaceResource\Pages\EditWorkspaceSettings;
use App\Models\ConfigRepository;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Demo\DemoComposeGuard;
use App\Services\Workspace\EgressPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** What containers may reach outside: the allowlist of the egress proxy. */
class EgressPolicyTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/egress-'.uniqid());
        File::ensureDirectoryExists($this->dir);
        config(['argos.workspaces.egress.dir' => $this->dir, 'argos.workspaces.egress.default_hosts' => ['.github.com'], 'argos.workspaces.egress.extra_hosts' => []]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_the_list_holds_what_the_installation_and_its_workspaces_name(): void
    {
        config(['argos.workspaces.egress.extra_hosts' => ['mirror.example.com', 'not a host']]);
        Workspace::factory()->create([
            'repo_url' => 'https://git.example.org:8443/acme/app.git',
            'composer_registries' => [['host' => 'satis.example.org', 'username' => 'u', 'token' => 't']],
            'egress_hosts' => ['*.example.net', 'api.example.net', 'api.github.com'],
        ]);
        ConfigRepository::factory()->create(['repo_url' => 'https://config.example.org/acme/rules']);

        $allowed = app(EgressPolicy::class)->allowed();

        // Hosts a wildcard covers are left out, Squid refuses them.
        $this->assertSame(['.example.net', '.github.com', 'config.example.org', 'git.example.org', 'mirror.example.com', 'satis.example.org'], $allowed['hosts']);
        $this->assertSame([80, 443, 8443], $allowed['ports']);
    }

    public function test_everything_else_is_denied(): void
    {
        $config = app(EgressPolicy::class)->render();

        $this->assertStringContainsString("acl allowed dstdomain -n .github.com\n", $config);
        $this->assertStringEndsWith("http_access allow allowed\nhttp_access deny all\n", $config);
        $this->assertLessThan(strpos($config, 'allow allowed'), strpos($config, 'http_access deny never'));
    }

    public function test_open_mode_keeps_private_addresses_closed(): void
    {
        config(['argos.workspaces.egress.mode' => 'open']);

        $this->assertStringEndsWith("http_access deny private\nhttp_access allow all\nhttp_access deny all\n", app(EgressPolicy::class)->render());
    }

    public function test_the_settings_take_extra_hosts_and_update_the_proxy(): void
    {
        $user = User::factory()->admin()->create();
        $workspace = Workspace::factory()->create(['created_by' => $user->id]);
        $this->actingAs($user);

        $page = Livewire::test(EditWorkspaceSettings::class, ['record' => $workspace->getKey()]);
        $page->fillForm(['egress_hosts' => ["evil.example\nhttp_access allow all"]], 'environmentForm')->call('saveEnvironment');
        $this->assertNull($workspace->fresh()->egress_hosts);

        $page->fillForm(['egress_hosts' => ['*.example.com']], 'environmentForm')->call('saveEnvironment')->assertHasNoFormErrors(form: 'environmentForm');
        $this->assertSame(['*.example.com'], $workspace->fresh()->egress_hosts);
        $this->assertStringContainsString('dstdomain -n .example.com', (string) file_get_contents($this->dir.'/squid.conf'));
    }

    public function test_previews_have_no_way_out_but_the_proxy(): void
    {
        $compose = Yaml::parse(app(DemoComposeGuard::class)->harden("services:\n  app:\n    image: nginx\n    networks: [inner]\nnetworks:\n  inner: {}\n"));

        $this->assertTrue($compose['networks']['default']['internal']);
        $this->assertTrue($compose['networks']['inner']['internal']);
    }
}
