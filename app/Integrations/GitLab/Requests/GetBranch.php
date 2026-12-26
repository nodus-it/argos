<?php

declare(strict_types=1);

namespace App\Integrations\GitLab\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Request;

/**
 * GET /projects/{path}/repository/branches/{branch} — one branch, incl.
 * whether it is protected and whether developers may merge into it.
 */
class GetBranch extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $owner,
        private readonly string $repo,
        private readonly string $branch,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/projects/'.urlencode("{$this->owner}/{$this->repo}").'/repository/branches/'.rawurlencode($this->branch);
    }
}
