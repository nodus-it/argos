<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Support\OutboundUrlRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /workspaces/{workspace}/tasks and POST /tasks: an automatic task with its run settings. */
class StartAutoRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Auth + ability enforced by route middleware.
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // POST /tasks names the repository instead of a workspace.
            'repo_url' => [Rule::requiredIf($this->route('workspace') === null), 'string', 'max:500'],
            'callback_url' => ['nullable', 'url:http,https', 'max:2000', new OutboundUrlRule],
            'prompt' => ['required', 'string', 'max:20000'],
            'base_branch' => ['nullable', 'string', 'max:255'],
            'auto_merge' => ['nullable', 'boolean'],
            'config_repository' => ['nullable', 'string', 'max:80'],
            'issue' => ['nullable', 'string', 'max:64', 'prohibits:ticket'],
            // A ticket of an own system (custom integration of the workspace).
            'ticket' => ['nullable', 'array'],
            'ticket.key' => ['required_with:ticket', 'string', 'max:64'],
            'ticket.title' => ['required_with:ticket', 'string', 'max:300'],
            'ticket.url' => ['nullable', 'url', 'max:2000'],
            'ticket.body' => ['nullable', 'string', 'max:20000'],
            'title' => ['nullable', 'string', 'max:120'],
            'agent_id' => ['nullable', 'string'],
            'model' => ['nullable', 'string', 'max:90'],
            'plan' => ['nullable', 'in:off,auto,approve'],
            'ship' => ['nullable', 'in:pr,draft_pr,none'],
            'max_fix_rounds' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_turns' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'max_cost_usd' => ['nullable', 'numeric', 'min:0'],
            'max_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ];
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        return $this->only(['plan', 'ship', 'max_fix_rounds', 'max_turns', 'max_cost_usd', 'max_minutes']);
    }
}
