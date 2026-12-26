import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * The shared configuration the manager fetched for this task and mounted
 * read-only (see WorkspaceContainerManager::fetchTaskConfig):
 *
 *   CLAUDE.md, rules/**\/*.md   instructions for the system prompt
 *   plugin/skills/<name>        skills, as a local Claude Code plugin
 */
export interface SharedConfig {
    instructions: string;
    plugins: { type: 'local'; path: string }[];
}

/** Keeps a runaway repository from filling the context window. */
const MAX_CHARS = 100_000;

export function sharedConfig(workspaceDir: string): SharedConfig {
    const dir = join(workspaceDir, '.argos', 'config');
    const texts = [read(join(dir, 'CLAUDE.md')), ...markdownFiles(join(dir, 'rules')).map(read)].filter((text) => text !== '');
    const plugin = join(dir, 'plugin');

    return {
        instructions:
            texts.length === 0
                ? ''
                : ['Shared instructions of this Argos installation. They apply besides the project\'s own CLAUDE.md, which wins where the two disagree:', ...texts].join('\n\n').slice(0, MAX_CHARS),
        plugins: existsSync(join(plugin, 'skills')) ? [{ type: 'local', path: plugin }] : [],
    };
}

function read(file: string): string {
    try {
        return readFileSync(file, 'utf8').trim();
    } catch {
        return '';
    }
}

function markdownFiles(dir: string): string[] {
    try {
        return readdirSync(dir, { recursive: true, encoding: 'utf8' })
            .filter((name) => name.endsWith('.md'))
            .sort()
            .map((name) => join(dir, name));
    } catch {
        return [];
    }
}
