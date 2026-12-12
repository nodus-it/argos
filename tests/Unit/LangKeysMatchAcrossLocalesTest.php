<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;

/** A key that exists in only one locale renders as the raw key (`workspaces.task.…`) in the other. */
class LangKeysMatchAcrossLocalesTest extends TestCase
{
    public function test_english_and_german_files_define_the_same_keys(): void
    {
        $lang = dirname(__DIR__, 2).'/lang';
        $mismatches = [];
        foreach (glob($lang.'/en/*.php') ?: [] as $enFile) {
            $file = basename($enFile);
            $en = array_keys(Arr::dot(require $enFile));
            $de = array_keys(Arr::dot(require $lang.'/de/'.$file));
            foreach (array_diff($en, $de) as $key) {
                $mismatches[] = "de/{$file}: {$key}";
            }
            foreach (array_diff($de, $en) as $key) {
                $mismatches[] = "en/{$file}: {$key}";
            }
        }

        $this->assertSame([], $mismatches);
    }
}
