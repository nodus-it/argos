<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Composer resolves `@name` in a script only against other scripts, not
 * against plugin commands such as the dev-tools `qa`.
 */
class ComposerScriptsTest extends TestCase
{
    private const BUILTIN_REFERENCES = ['php', 'composer', 'putenv'];

    public function test_every_script_reference_points_to_a_defined_script(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $scripts = $composer['scripts'] ?? [];

        $unresolved = [];
        foreach ($scripts as $name => $steps) {
            foreach ((array) $steps as $step) {
                if (preg_match('/^@([\w:-]+)/', (string) $step, $m) !== 1) {
                    continue;
                }
                if (! in_array($m[1], self::BUILTIN_REFERENCES, true) && ! array_key_exists($m[1], $scripts)) {
                    $unresolved[] = "{$name} → @{$m[1]}";
                }
            }
        }

        $this->assertSame([], $unresolved);
    }
}
