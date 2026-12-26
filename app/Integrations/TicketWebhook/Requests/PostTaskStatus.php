<?php

declare(strict_types=1);

namespace App\Integrations\TicketWebhook\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

/** POST <a task's callback URL> — its new status. */
class PostTaskStatus extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    /** @param  array<string, mixed>  $payload */
    public function __construct(private readonly array $payload) {}

    public function resolveEndpoint(): string
    {
        return '';
    }

    /** @return array<string, mixed> */
    protected function defaultBody(): array
    {
        return $this->payload;
    }

    /** @return array<string, string> */
    protected function defaultHeaders(): array
    {
        return ['X-Argos-Event' => 'task.status'];
    }

    /** @return array<string, mixed> */
    protected function defaultConfig(): array
    {
        // Only the given URL was checked, not where it redirects to.
        return ['allow_redirects' => false];
    }
}
