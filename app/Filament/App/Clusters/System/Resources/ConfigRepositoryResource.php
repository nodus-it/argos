<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\System\Resources;

use App\Filament\App\Clusters\System;
use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages\CreateConfigRepository;
use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages\EditConfigRepository;
use App\Filament\App\Clusters\System\Resources\ConfigRepositoryResource\Pages\ListConfigRepositories;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Support\Actions\ServiceDeleteAction;
use App\Models\ConfigRepository;
use App\Services\Workspace\ConfigRepositoryService;
use App\Support\OutboundUrlRule;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ConfigRepositoryResource extends Resource
{
    use AdminOnly;

    protected static ?string $cluster = System::class;

    protected static ?string $model = ConfigRepository::class;

    protected static ?string $slug = 'config-repositories';

    public static function getNavigationLabel(): string
    {
        return __('config_repositories.plural');
    }

    public static function getNavigationSort(): ?int
    {
        return 5;
    }

    public static function getNavigationIcon(): string
    {
        return 'heroicon-o-book-open';
    }

    public static function getModelLabel(): string
    {
        return __('config_repositories.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('config_repositories.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('config_repositories.label'))
                ->description(__('config_repositories.description'))
                ->icon('heroicon-o-book-open')
                ->schema([
                    TextInput::make('name')
                        ->label(__('config_repositories.name'))
                        ->required()
                        ->maxLength(80)
                        ->notIn([ConfigRepository::OFF])
                        ->unique(ignoreRecord: true),
                    TextInput::make('repo_url')
                        ->label(__('config_repositories.repo_url'))
                        ->placeholder('https://github.com/acme/claude-config')
                        ->required()
                        ->maxLength(500)
                        // The token has its own field; in the URL it would be shown and logged.
                        ->rules(['url:https', 'not_regex:#^https://[^/]*@#i', new OutboundUrlRule]),
                    TextInput::make('branch')
                        ->label(__('config_repositories.branch'))
                        ->default('main')
                        ->required()
                        ->maxLength(255)
                        ->regex('/^[A-Za-z0-9_][A-Za-z0-9._\/-]*$/'),
                    TextInput::make('token')
                        ->label(__('config_repositories.token'))
                        ->helperText(__('config_repositories.token_help'))
                        ->password()
                        ->maxLength(500)
                        ->dehydrated(fn (?string $state): bool => filled($state)),
                    Toggle::make('is_default')
                        ->label(__('config_repositories.is_default'))
                        ->helperText(__('config_repositories.is_default_help')),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('config_repositories.name'))->searchable()->sortable(),
                TextColumn::make('repo_url')->label(__('config_repositories.repo_url'))->visibleFrom('md'),
                TextColumn::make('branch')->label(__('config_repositories.branch'))->visibleFrom('md'),
                IconColumn::make('is_default')->label(__('config_repositories.is_default'))->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                ServiceDeleteAction::make(ConfigRepositoryService::class),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConfigRepositories::route('/'),
            'create' => CreateConfigRepository::route('/create'),
            'edit' => EditConfigRepository::route('/{record}/edit'),
        ];
    }
}
