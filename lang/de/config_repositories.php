<?php

declare(strict_types=1);

return [
    'label' => 'Gemeinsame Konfiguration',
    'plural' => 'Gemeinsame Konfigurationen',
    'description' => 'Ein Repository mit Anweisungen für Claude, die projektübergreifend gelten: CLAUDE.md, Regeln (rules/*.md) und Skills (skills/<name>/SKILL.md), ganz oben oder unter .claude/. Jede Aufgabe holt es beim Start, nur lesbar, und behält diesen Commit, bis sie fertig ist.',
    'name' => 'Name',
    'repo_url' => 'Repository-URL (HTTPS)',
    'branch' => 'Branch',
    'token' => 'Zugriffstoken',
    'token_help' => 'Für private Repositories; Leserechte genügen. Leer lassen, um das gespeicherte zu behalten.',
    'is_default' => 'Standard',
    'is_default_help' => 'Für jeden Workspace, der keine andere oder keine wählt.',
    'off' => 'Keine',
    'inherit' => 'Standard der Installation (:name)',
    'inherit_workspace' => 'Wie im Workspace (:name)',
    'workspace_help' => 'Anweisungen und Skills, die Claude in neuen Aufgaben dieses Workspaces bekommt, zusätzlich zu denen des Projekts. Jede Aufgabe kann anders wählen.',
    'task_help' => 'Gemeinsame Anweisungen und Skills für diese Aufgabe. Sie behält den Stand von ihrem Start.',
];
