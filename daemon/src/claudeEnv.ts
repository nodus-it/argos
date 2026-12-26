import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import type { Options } from '@anthropic-ai/claude-agent-sdk';

export interface SessionEnvironment {
    workspaceDir: string;
    agentsDir: string;
    claudeBin?: string;
    /** Entry script of the browser's MCP server; without it sessions have no browser. */
    browserMcp?: string;
    /** Base environment for the claude child process (defaults to process.env). */
    baseEnv?: NodeJS.ProcessEnv;
}

/** Variables no child process (claude, gate script) may inherit from the daemon. */
export const STRIPPED_ENV = ['ARGOS_DAEMON_TOKEN', 'ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'CLAUDE_CODE_OAUTH_TOKEN', 'CLAUDE_CONFIG_DIR'] as const;

/** A copy of `base` without the daemon's or anyone's tokens. */
export function strippedEnv(base: NodeJS.ProcessEnv = process.env): Record<string, string | undefined> {
    const env: Record<string, string | undefined> = { ...base };
    for (const key of STRIPPED_ENV) {
        delete env[key];
    }

    return env;
}

/** The agent's own Claude config dir (`CLAUDE_CONFIG_DIR`). */
export function agentConfigDir(environment: SessionEnvironment, agentId: string): string {
    return join(environment.agentsDir, agentId);
}

/**
 * Environment for a claude child running on `agentId`'s subscription: the
 * agent's own config dir (created on demand) and only its OAuth token.
 */
export function claudeChildEnv(environment: SessionEnvironment, agentId: string, oauthToken: string): Record<string, string | undefined> {
    const configDir = agentConfigDir(environment, agentId);
    mkdirSync(configDir, { recursive: true });

    const env = strippedEnv(environment.baseEnv ?? process.env);
    env.CLAUDE_CODE_OAUTH_TOKEN = oauthToken;
    env.CLAUDE_CONFIG_DIR = configDir;

    return env;
}

/** The headless browser every session gets to check its work with. */
export function browserServers(environment: SessionEnvironment): NonNullable<Options['mcpServers']> {
    if (environment.browserMcp === undefined || environment.browserMcp === '') {
        return {};
    }

    return {
        browser: {
            command: process.execPath,
            // Chromium's own sandbox needs privileges the container does not have.
            args: [environment.browserMcp, '--browser', 'chromium', '--headless', '--isolated', '--no-sandbox', '--output-dir', '/tmp/browser'],
            env: { PLAYWRIGHT_BROWSERS_PATH: '0' },
        },
    };
}

/**
 * Options for a one-off claude run on an agent's subscription with nothing
 * of the project: no tools, no settings files, no stored session.
 */
export function isolatedOptions(environment: SessionEnvironment, agentId: string, oauthToken: string): Options {
    const options: Options = {
        cwd: environment.workspaceDir,
        tools: [],
        settingSources: [],
        persistSession: false,
        env: claudeChildEnv(environment, agentId, oauthToken),
    };
    applyClaudeBin(options, environment);

    return options;
}

/** Point the SDK at a configured `claude` binary, if any. */
export function applyClaudeBin(options: Options, environment: SessionEnvironment): void {
    if (environment.claudeBin !== undefined && environment.claudeBin !== '') {
        options.pathToClaudeCodeExecutable = environment.claudeBin;
    }
}
