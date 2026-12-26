<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages;

use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource;
use App\Support\DocsLinkAction;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListConfigRepositories extends ListRecords
{
    protected static string $resource = ConfigRepositoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DocsLinkAction::make('workspace-settings'),
            CreateAction::make(),
        ];
    }
}
