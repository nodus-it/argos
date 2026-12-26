import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { sharedConfig } from '../src/sharedConfig.js';

describe('sharedConfig', () => {
    let root: string;
    beforeEach(() => {
        root = mkdtempSync(join(tmpdir(), 'argos-config-'));
    });
    afterEach(() => rmSync(root, { recursive: true, force: true }));

    const write = (path: string, content: string) => {
        const file = join(root, '.argos', 'config', path);
        mkdirSync(join(file, '..'), { recursive: true });
        writeFileSync(file, content);
    };

    it('is empty without a configuration', () => {
        expect(sharedConfig(root)).toEqual({ instructions: '', plugins: [] });
    });

    it('joins CLAUDE.md and the rules, and loads skills as a plugin', () => {
        write('CLAUDE.md', 'Write tests.');
        write('rules/b.md', 'Rule B');
        write('rules/php/a.md', 'Rule A');
        write('rules/ignored.txt', 'nope');
        write('plugin/skills/release/SKILL.md', '---\nname: release\n---');

        const config = sharedConfig(root);
        expect(config.instructions).toMatch(/Write tests\.\n\nRule B\n\nRule A$/);
        expect(config.plugins).toEqual([{ type: 'local', path: join(root, '.argos', 'config', 'plugin') }]);
    });
});
