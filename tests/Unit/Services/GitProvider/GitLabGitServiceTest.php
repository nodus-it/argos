<?php

declare(strict_types=1);

namespace Tests\Unit\Services\GitProvider;

use App\Integrations\GitLab\Requests\CommentOnMergeRequest;
use App\Integrations\GitLab\Requests\CreateMergeRequest;
use App\Integrations\GitLab\Requests\FindOpenMergeRequest;
use App\Services\GitProvider\GitLabGitService;
use Illuminate\Support\Sleep;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Laravel\Facades\Saloon;
use Tests\TestCase;

class GitLabGitServiceTest extends TestCase
{
    public function test_list_repositories_uses_bearer_auth(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects*' => MockResponse::make([
                ['id' => 1, 'path_with_namespace' => 'acme/widget'],
            ]),
        ]);

        (new GitLabGitService('glpat-test'))->listRepositories();

        Saloon::assertSent(fn (Request $request, $response): bool => $response->getPendingRequest()->headers()->get('Authorization') === 'Bearer glpat-test');
    }

    public function test_list_repositories_returns_array(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects*' => MockResponse::make([
                ['id' => 1, 'path_with_namespace' => 'acme/widget'],
                ['id' => 2, 'path_with_namespace' => 'acme/other'],
            ]),
        ]);

        $result = (new GitLabGitService('tok'))->listRepositories();

        $this->assertCount(2, $result);
        $this->assertSame('acme/widget', $result[0]['path_with_namespace']);
    }

    public function test_list_branches_encodes_project_path(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/acme%2Fwidget/repository/branches*' => MockResponse::make([
                ['name' => 'main'],
                ['name' => 'develop'],
            ]),
        ]);

        $result = (new GitLabGitService('tok'))->listBranches('acme', 'widget');

        $this->assertCount(2, $result);
        $this->assertSame('main', $result[0]['name']);
    }

    public function test_a_branch_gitlab_does_not_know_yet_is_retried(): void
    {
        Sleep::fake();
        $unknown = MockResponse::make(['message' => ['Source branch "feature" does not exist']], 400);
        Saloon::fake([$unknown, $unknown, MockResponse::make(['iid' => 3], 201)]);

        $this->assertSame(3, (new GitLabGitService('tok'))->createPullRequest('acme', 'widget', 'My MR', '', 'feature', 'main')['iid']);
        Saloon::assertSentCount(3);
    }

    public function test_a_draft_merge_request_carries_the_title_prefix(): void
    {
        Saloon::fake([MockResponse::make(['iid' => 3], 201)]);

        (new GitLabGitService('tok'))->createPullRequest('acme', 'widget', 'My MR', '', 'feature', 'main', ['draft' => true]);

        Saloon::assertSent(fn (Request $request): bool => $request instanceof CreateMergeRequest
            && $request->body()->get('title') === 'Draft: My MR'
            && $request->body()->get('draft') === null);
    }

    public function test_other_merge_request_errors_fail_at_once(): void
    {
        Sleep::fake();
        Saloon::fake([MockResponse::make(['message' => ['Another open merge request already exists']], 409)]);

        $this->expectException(RequestException::class);
        try {
            (new GitLabGitService('tok'))->createPullRequest('acme', 'widget', 'My MR', '', 'feature', 'main');
        } finally {
            Sleep::assertNeverSlept();
        }
    }

    public function test_create_pull_request_creates_merge_request(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/acme%2Fwidget/merge_requests' => MockResponse::make([
                'id' => 1,
                'web_url' => 'https://gitlab.com/acme/widget/-/merge_requests/1',
            ], 201),
        ]);

        $result = (new GitLabGitService('tok'))->createPullRequest(
            'acme', 'widget', 'My MR', 'Description', 'feature', 'main'
        );

        $this->assertSame('https://gitlab.com/acme/widget/-/merge_requests/1', $result['web_url']);

        Saloon::assertSent(function (Request $request): bool {
            $body = $request instanceof CreateMergeRequest ? $request->body()->all() : [];

            return ($body['source_branch'] ?? null) === 'feature' && ($body['target_branch'] ?? null) === 'main';
        });
    }

    public function test_get_repo_options_returns_path_with_namespace_map(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects*' => MockResponse::make([
                ['id' => 1, 'path_with_namespace' => 'acme/widget'],
                ['id' => 2, 'path_with_namespace' => 'acme/other'],
                ['id' => 3],
            ]),
        ]);

        $options = (new GitLabGitService('tok'))->getRepoOptions();

        $this->assertSame(['acme/widget' => 'acme/widget', 'acme/other' => 'acme/other'], $options);
    }

    public function test_get_branch_options_returns_branch_name_map(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/acme%2Fwidget/repository/branches*' => MockResponse::make([
                ['name' => 'main'],
                ['name' => 'develop'],
            ]),
        ]);

        $options = (new GitLabGitService('tok'))->getBranchOptions('acme/widget');

        $this->assertSame(['main' => 'main', 'develop' => 'develop'], $options);
    }

    public function test_get_branch_options_returns_empty_for_invalid_input(): void
    {
        $options = (new GitLabGitService('tok'))->getBranchOptions('');
        $this->assertSame([], $options);

        $options = (new GitLabGitService('tok'))->getBranchOptions('no-slash');
        $this->assertSame([], $options);
    }

    public function test_self_hosted_uses_custom_instance_url(): void
    {
        Saloon::fake([
            'https://git.example.com/api/v4/projects*' => MockResponse::make([
                ['id' => 1, 'path_with_namespace' => 'acme/widget'],
            ]),
        ]);

        (new GitLabGitService('tok', 'https://git.example.com'))->listRepositories();

        Saloon::assertSent(fn (Request $request, $response): bool => str_starts_with((string) $response->getPendingRequest()->getUrl(), 'https://git.example.com/api/v4/'));
    }

    public function test_no_private_token_header_sent(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects*' => MockResponse::make([]),
        ]);

        (new GitLabGitService('tok'))->listRepositories();

        Saloon::assertSent(fn (Request $request, $response): bool => $response->getPendingRequest()->headers()->get('PRIVATE-TOKEN') === null);
    }

    public function test_get_default_branch_returns_api_value(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/acme%2Fwidget' => MockResponse::make([
                'name' => 'widget',
                'default_branch' => 'develop',
            ]),
        ]);

        $branch = (new GitLabGitService('tok'))->getDefaultBranch('acme/widget');

        $this->assertSame('develop', $branch);
    }

    public function test_get_default_branch_returns_null_for_invalid_input(): void
    {
        $service = new GitLabGitService('tok');

        $this->assertNull($service->getDefaultBranch(''));
        $this->assertNull($service->getDefaultBranch('only-name-no-slash'));
    }

    public function test_get_default_branch_returns_null_on_http_failure(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/*' => MockResponse::make(['message' => 'Not Found'], 404),
        ]);

        $branch = (new GitLabGitService('tok'))->getDefaultBranch('acme/missing');

        $this->assertNull($branch);
    }

    public function test_get_default_branch_returns_null_when_field_missing(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/acme%2Fwidget' => MockResponse::make(['name' => 'widget']),
        ]);

        $branch = (new GitLabGitService('tok'))->getDefaultBranch('acme/widget');

        $this->assertNull($branch);
    }

    public function test_get_default_branch_uses_self_hosted_instance_url(): void
    {
        Saloon::fake([
            'https://gitlab.firma.de/api/v4/projects/acme%2Fwidget' => MockResponse::make([
                'default_branch' => 'main',
            ]),
        ]);

        $branch = (new GitLabGitService('tok', 'https://gitlab.firma.de'))->getDefaultBranch('acme/widget');

        $this->assertSame('main', $branch);
    }

    public function test_comment_on_pull_request_posts_to_merge_request_notes(): void
    {
        Saloon::fake([
            'https://gitlab.com/api/v4/projects/acme%2Fwidget/merge_requests/7/notes' => MockResponse::make([
                'id' => 9001, 'body' => 'hello',
            ]),
        ]);

        $response = (new GitLabGitService('tok'))->commentOnPullRequest('acme', 'widget', 7, 'hello');

        $this->assertSame(9001, $response['id']);
        Saloon::assertSent(function (Request $request): bool {
            $body = $request instanceof CommentOnMergeRequest ? $request->body()->all() : [];

            return $request instanceof CommentOnMergeRequest
                && str_contains($request->resolveEndpoint(), '/merge_requests/7/notes')
                && ($body['body'] ?? null) === 'hello';
        });
    }

    public function test_find_open_pull_request_looks_up_the_branch(): void
    {
        Saloon::fake([FindOpenMergeRequest::class => MockResponse::make([['iid' => 7, 'web_url' => 'https://gitlab.com/acme/widget/-/merge_requests/7', 'state' => 'opened']])]);

        $found = (new GitLabGitService('tok'))->findOpenPullRequest('acme', 'widget', 'argos/login');

        $this->assertSame(7, $found['iid'] ?? null);
        Saloon::assertSent(fn (Request $request): bool => $request instanceof FindOpenMergeRequest && $request->query()->all() === ['source_branch' => 'argos/login', 'state' => 'opened', 'per_page' => 1]);

        Saloon::fake([FindOpenMergeRequest::class => MockResponse::make([])]);
        $this->assertNull((new GitLabGitService('tok'))->findOpenPullRequest('acme', 'widget', 'argos/login'));
    }
}
