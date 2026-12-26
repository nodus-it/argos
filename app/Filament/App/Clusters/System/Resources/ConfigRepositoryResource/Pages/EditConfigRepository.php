<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages;

use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource;
use App\Filament\Concerns\HasArgosEditHeading;
use App\Filament\Support\Actions\ServiceDeleteAction;
use App\Filament\Support\Pages\EditRecord;
use App\Services\EntityService;
use App\Services\Workspace\ConfigRepositoryService;

class EditConfigRepository extends EditRecord
{
    use HasArgosEditHeading;

    protected static string $resource = ConfigRepositoryResource::class;

    protected function service(): EntityService
    {
        return app(ConfigRepositoryService::class);
    }

    protected function getHeaderActions(): array
    {
        return [
            ServiceDeleteAction::make(ConfigRepositoryService::class),
        ];
    }
}
