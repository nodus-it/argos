<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Workspace\EgressPolicy;
use Illuminate\Console\Command;

class SyncEgressCommand extends Command
{
    protected $signature = 'argos:egress:sync {--show : Print the configuration instead of writing it}';

    protected $description = 'Write the allowlist of the proxy that workspace containers reach the internet through.';

    public function handle(EgressPolicy $egress): int
    {
        if ($this->option('show')) {
            $this->line($egress->render());

            return self::SUCCESS;
        }
        $egress->sync();

        return self::SUCCESS;
    }
}
