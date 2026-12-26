<?php

declare(strict_types=1);

return [
    'label' => 'Shared configuration',
    'plural' => 'Shared configurations',
    'description' => 'A repository with instructions for Claude that apply across projects: CLAUDE.md, rules (rules/*.md) and skills (skills/<name>/SKILL.md), at the top or under .claude/. Each task fetches it at its start, read-only, and keeps that commit until it is done.',
    'name' => 'Name',
    'repo_url' => 'Repository URL (HTTPS)',
    'branch' => 'Branch',
    'token' => 'Access token',
    'token_help' => 'For private repositories; read access is enough. Leave empty to keep the stored one.',
    'is_default' => 'Default',
    'is_default_help' => 'For every workspace that does not choose another one or none.',
    'off' => 'None',
    'inherit' => 'Installation default (:name)',
    'inherit_workspace' => 'As the workspace (:name)',
    'workspace_help' => 'Instructions and skills Claude gets in new tasks of this workspace, besides the project\'s own. Each task can choose differently.',
    'task_help' => 'Shared instructions and skills for this task. It keeps the state from its start.',
];
