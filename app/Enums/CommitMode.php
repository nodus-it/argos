<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\ProvidesOptions;

/** Whether Claude commits its work in a workspace's tasks. */
enum CommitMode: string
{
    use ProvidesOptions;

    /** On its own, whenever a working part is done. */
    case Auto = 'auto';
    /** Only when someone asks; people commit in the change tray. */
    case OnRequest = 'on_request';

    public function label(): string
    {
        return __('enums.commit_mode.'.$this->value);
    }

    /** The instruction in the system prompt. */
    public function instruction(): string
    {
        $style = 'one logical change per commit, a Conventional Commits message (feat:, fix:, refactor:, test:, docs:, chore:; subject ≤ 72 characters, imperative; a short body with what and why) unless the project\'s or the shared instructions name another style, ending with the trailer "Co-Authored-By: Claude <noreply@anthropic.com>". The git author is already set to the task owner — do not change it.';

        return match ($this) {
            self::Auto => 'Commit on your own whenever a self-contained, working part is done and checked (tests and linters you ran are green): '.$style,
            self::OnRequest => 'Do not commit on your own: leave your changes in the working tree, the humans review and commit them in Argos. Only when someone asks you to commit: '.$style,
        };
    }
}
