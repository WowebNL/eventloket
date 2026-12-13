<?php

namespace App\Filament\Admin\Resources\IntegrationRequestLogs;

use App\Enums\Role;
use App\Filament\Admin\Resources\IntegrationRequestLogs\Pages\ListIntegrationRequestLogs;
use App\Integrations\Integration;
use App\Integrations\IntegrationCatalog;
use App\Models\IntegrationRequestLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only list of the integration request log: outgoing calls to the
 * integrations outside ZGW. Platform administrators only.
 */
class IntegrationRequestLogResource extends Resource
{
    protected static ?string $model = IntegrationRequestLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 11;

    public static function canAccess(): bool
    {
        return auth()->user()?->role === Role::Admin;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('admin/resources/integration_request_log.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin/resources/integration_request_log.plural_label');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user', 'municipality']);
    }

    public static function table(Table $table): Table
    {
        return self::logTable($table)
            ->filters([
                SelectFilter::make('integration')
                    ->label(__('admin/resources/integration_request_log.filters.integration.label'))
                    ->options(fn (): array => self::integrationOptions()),
                TernaryFilter::make('failed')
                    ->label(__('admin/resources/integration_request_log.filters.failed.label')),
                TernaryFilter::make('connection_failed')
                    ->label(__('admin/resources/integration_request_log.filters.connection_failed.label')),
                SelectFilter::make('municipality')
                    ->label(__('admin/resources/integration_request_log.filters.municipality.label'))
                    ->relationship('municipality', 'name'),
            ]);
    }

    /**
     * The columns, shared with the recent-requests table on an integration's
     * detail page.
     */
    public static function logTable(Table $table, bool $withIntegration = true): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('admin/resources/integration_request_log.columns.created_at.label'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('integration')
                    ->label(__('admin/resources/integration_request_log.columns.integration.label'))
                    ->formatStateUsing(fn (string $state): string => self::integrationName($state))
                    ->visible($withIntegration),
                TextColumn::make('method')
                    ->label(__('admin/resources/integration_request_log.columns.method.label'))
                    ->badge(),
                TextColumn::make('status_code')
                    ->label(__('admin/resources/integration_request_log.columns.status_code.label'))
                    ->state(fn (IntegrationRequestLog $record): string => $record->connection_failed
                        ? __('admin/resources/integration_request_log.columns.status_code.connection_failed')
                        : (string) $record->status_code)
                    ->badge()
                    ->color(fn (IntegrationRequestLog $record): string => $record->failed ? 'danger' : 'success'),
                TextColumn::make('duration_ms')
                    ->label(__('admin/resources/integration_request_log.columns.duration_ms.label'))
                    ->suffix(' ms')
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('host')
                    ->label(__('admin/resources/integration_request_log.columns.host.label'))
                    ->fontFamily('mono')
                    ->searchable(),
                TextColumn::make('path')
                    ->label(__('admin/resources/integration_request_log.columns.path.label'))
                    ->placeholder(__('admin/resources/integration_request_log.columns.path.placeholder'))
                    ->fontFamily('mono')
                    ->limit(40)
                    ->tooltip(fn (IntegrationRequestLog $record): ?string => $record->path)
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label(__('admin/resources/integration_request_log.columns.user.label'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('municipality.name')
                    ->label(__('admin/resources/integration_request_log.columns.municipality.label'))
                    ->placeholder('—')
                    ->toggleable(),
            ]);
    }

    /**
     * @return array<string, string> integration key => name, for the integrations that are logged here
     */
    public static function integrationOptions(): array
    {
        return collect(app(IntegrationCatalog::class)->all())
            ->filter(fn (Integration $integration): bool => $integration->hasRequestLog())
            ->map(fn (Integration $integration): string => $integration->name())
            ->all();
    }

    private static function integrationName(string $key): string
    {
        return app(IntegrationCatalog::class)->find($key)?->name() ?? $key;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIntegrationRequestLogs::route('/'),
        ];
    }
}
