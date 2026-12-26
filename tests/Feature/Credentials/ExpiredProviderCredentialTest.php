<?php

declare(strict_types=1);

namespace Tests\Feature\Credentials;

use App\Enums\AuthMethod;
use App\Enums\IntegrationProvider;
use App\Enums\ProviderCredentialStatus;
use App\Enums\TaskProviderKind;
use App\Enums\TaskProviderMode;
use App\Enums\TaskProviderSyncStatus;
use App\Integrations\GitLab\Requests\ListIssues;
use App\Integrations\GitLab\Requests\ListProjects;
use App\Jobs\PollIssueProviderJob;
use App\Models\ProviderCredential;
use App\Models\TaskProviderBinding;
use App\Models\User;
use App\Services\Credentials\ProviderCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Tests\TestCase;

class ExpiredProviderCredentialTest extends TestCase
{
    use RefreshDatabase;

    private ProviderCredential $credential;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create();
        $this->credential = ProviderCredential::factory()->create(['provider' => IntegrationProvider::GitLab, 'token' => 'old', 'status' => ProviderCredentialStatus::Active]);
    }

    private function poll(): void
    {
        $binding = TaskProviderBinding::query()->first() ?? TaskProviderBinding::factory()->create([
            'kind' => TaskProviderKind::GitLab,
            'mode' => TaskProviderMode::Poll,
            'sync_status' => TaskProviderSyncStatus::Active,
            'external_project_ref' => 'acme/widget',
            'auth_method' => AuthMethod::Pat,
            'provider_credential_id' => $this->credential->id,
            'connected_account_id' => null,
        ]);
        PollIssueProviderJob::dispatchSync($binding->id);
    }

    public function test_a_401_marks_the_token_expired_and_tells_administrators_once(): void
    {
        Saloon::fake([ListIssues::class => MockResponse::make(['message' => '401 Unauthorized'], 401)]);

        $this->poll();
        $this->poll();

        $this->assertSame(ProviderCredentialStatus::Expired, $this->credential->fresh()->status);
        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_an_outage_does_not_expire_the_token(): void
    {
        Saloon::fake([ListIssues::class => MockResponse::make([], 503)]);

        $this->poll();

        $this->assertSame(ProviderCredentialStatus::Active, $this->credential->fresh()->status);
    }

    public function test_the_daily_check_finds_expired_tokens_nobody_uses(): void
    {
        Saloon::fake([ListProjects::class => MockResponse::make([], 401)]);

        $this->artisan('argos:credentials:check')->assertSuccessful();

        $this->assertSame(ProviderCredentialStatus::Expired, $this->credential->fresh()->status);
    }

    public function test_a_new_token_makes_the_credential_active_again(): void
    {
        $this->credential->forceFill(['status' => ProviderCredentialStatus::Expired])->save();
        $service = app(ProviderCredentialService::class);

        $service->update($this->credential, ['token' => 'old', 'status' => 'expired']);
        $this->assertSame(ProviderCredentialStatus::Expired, $this->credential->fresh()->status);

        $service->update($this->credential, ['token' => 'new', 'status' => 'expired']);
        $this->assertSame(ProviderCredentialStatus::Active, $this->credential->fresh()->status);
    }
}
