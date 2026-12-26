<?php

declare(strict_types=1);

namespace App\Services\Credentials;

use App\Enums\AuthMethod;
use App\Enums\ProviderCredentialStatus;
use App\Events\Credentials\CredentialVerified;
use App\Models\ProviderCredential;
use App\Models\TaskProviderBinding;
use App\Models\User;
use App\Services\EntityService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Operations on a stored provider credential: plain CRUD via the base, plus the
 * domain-specific connection test that activates the credential.
 */
class ProviderCredentialService extends EntityService
{
    public function __construct(private readonly CredentialVerifier $verifier) {}

    protected function model(): string
    {
        return ProviderCredential::class;
    }

    /**
     * Probe the stored token with a cheap authenticated call. On success the
     * credential is marked active, timestamped, and a {@see CredentialVerified}
     * event is emitted; a 401 marks it expired, anything else leaves the status.
     * Returns the verification so the caller can surface the provider's message.
     */
    public function testAndActivate(ProviderCredential $credential): CredentialVerification
    {
        $result = $this->verifier->verifyProvider(
            $credential->provider->value,
            $credential->token,
            $credential->getInstanceUrl(),
        );

        if ($result->isValid()) {
            $credential->forceFill([
                'status' => ProviderCredentialStatus::Active,
                'last_validated_at' => now(),
            ])->save();

            $this->emit(new CredentialVerified($credential));
        } elseif ($result->unauthorized) {
            $this->markExpired($credential);
        }

        return $result;
    }

    /**
     * A new token revives an expired credential without switching its status
     * back by hand.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Model $record, array $data): Model
    {
        /** @var ProviderCredential $record */
        $status = $data['status'] ?? ProviderCredentialStatus::Expired;
        $newToken = (string) ($data['token'] ?? '');
        if ($record->status === ProviderCredentialStatus::Expired && $newToken !== '' && $newToken !== $record->token
            && in_array($status, [ProviderCredentialStatus::Expired, ProviderCredentialStatus::Expired->value], true)) {
            $data['status'] = ProviderCredentialStatus::Active;
        }

        return parent::update($record, $data);
    }

    /** A call to the binding's tracker failed: a 401 means its token expired. */
    public function noteFailure(TaskProviderBinding $binding, Throwable $e): void
    {
        $credential = $binding->auth_method === AuthMethod::Pat ? $binding->providerCredential : null;
        if ($credential !== null && CredentialVerifier::httpStatusOf($e) === 401) {
            $this->markExpired($credential);
        }
    }

    /** The provider refuses the token: say so on the credential and tell the administrators, once. */
    public function markExpired(ProviderCredential $credential): void
    {
        $changed = ProviderCredential::query()->whereKey($credential->id)->where('status', ProviderCredentialStatus::Active->value)
            ->update(['status' => ProviderCredentialStatus::Expired->value]);
        $credential->refresh();
        if ($changed === 0) {
            return;
        }

        foreach (User::query()->where('is_admin', true)->get() as $admin) {
            Notification::make()
                ->title(__('workspaces.notifications.token_expired', ['token' => $credential->label]))
                ->body(__('workspaces.notifications.token_expired_body'))
                ->icon('heroicon-o-key')
                ->danger()
                ->actions([Action::make('renew')->label(__('workspaces.notifications.agent_renew'))->url(route('filament.app.system.resources.tokens.edit', $credential))])
                ->sendToDatabase($admin);
        }
    }
}
