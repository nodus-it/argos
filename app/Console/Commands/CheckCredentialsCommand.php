<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ProviderCredentialStatus;
use App\Models\ProviderCredential;
use App\Services\Credentials\ProviderCredentialService;
use Illuminate\Console\Command;

/**
 * Probes every active access token once, so an expired one is reported before
 * someone needs it. Tokens that are in use are noticed by their first 401.
 */
class CheckCredentialsCommand extends Command
{
    protected $signature = 'argos:credentials:check';

    protected $description = 'Check the stored access tokens and report the ones their provider rejects';

    public function handle(ProviderCredentialService $credentials): int
    {
        ProviderCredential::query()->where('status', ProviderCredentialStatus::Active->value)->get()
            ->each(function (ProviderCredential $credential) use ($credentials): void {
                $credentials->testAndActivate($credential);
                $this->line("{$credential->label}: {$credential->status->value}");
            });

        return self::SUCCESS;
    }
}
