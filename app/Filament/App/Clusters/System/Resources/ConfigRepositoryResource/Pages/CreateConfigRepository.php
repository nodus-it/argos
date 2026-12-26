<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages;

use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource;
use App\Filament\Support\Pages\CreateRecord;
use App\Services\EntityService;
use App\Services\Workspace\ConfigRepositoryService;

class CreateConfigRepository extends CreateRecord
{
    protected static string $resource = ConfigRepositoryResource::class;

    protected function service(): EntityService
    {
        return app(ConfigRepositoryService::class);
    }
}
