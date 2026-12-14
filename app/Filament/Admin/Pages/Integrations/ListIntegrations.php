<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages\Integrations;

use App\Enums\Role;
use App\Integrations\Integration;
use App\Integrations\IntegrationCatalog;
use App\Integrations\IntegrationScope;
use App\Integrations\IntegrationStatusReader;
use App\Integrations\ObservedVersions;
use App\Models\MunicipalityZgwConnection;
use App\Services\Zgw\ZgwConnectionResolver;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * Overview of every integration in the {@see IntegrationCatalog}, for
 * platform administrators. Secrets are never part of a row: an integration
 * whose only addresses are secret shows whether they are configured.
 *
 * Per integration the overview also shows the version a ZGW API reported on
 * the main connection, with a warning when it, or the API on any municipality
 * connection, differs in major or minor version from the expected one, and the
 * status over the last 24 hours from the log that belongs to the integration.
 */
class ListIntegrations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 9;

    protected static ?string $slug = 'koppelingen';

    public static function canAccess(): bool
    {
        return auth()->user()?->role === Role::Admin;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin/integrations.navigation_label');
    }

    public function getTitle(): string
    {
        return __('admin/integrations.heading');
    }

    public function getSubheading(): ?string
    {
        return __('admin/integrations.subheading');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->recordUrl(fn (array $record): string => ViewIntegration::getUrl(['integration' => $record['key']]))
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin/integrations.columns.name'))
                    ->weight('medium')
                    ->description(fn (array $record): ?string => $record['badge']),
                TextColumn::make('category')
                    ->label(__('admin/integrations.columns.category'))
                    ->badge(),
                TextColumn::make('standard')
                    ->label(__('admin/integrations.columns.standard'))
                    ->placeholder('—')
                    ->description(fn (array $record): ?string => $record['version']),
                TextColumn::make('observed_version')
                    ->label(__('admin/integrations.columns.observed_version'))
                    ->placeholder('—')
                    ->color(fn (array $record): ?string => $record['main_version_differs'] ? 'warning' : null)
                    ->icon(fn (array $record): ?Heroicon => $record['version_differs'] ? Heroicon::OutlinedExclamationTriangle : null)
                    ->iconColor('warning')
                    ->description(fn (array $record): ?string => $record['version_note'])
                    ->wrap(),
                TextColumn::make('health')
                    ->label(__('admin/integrations.columns.status'))
                    ->badge()
                    ->color(fn (array $record): string => $record['health_color'])
                    ->description(fn (array $record): ?string => $record['error_rate'])
                    ->tooltip(fn (array $record): ?string => $record['status_summary']),
                TextColumn::make('scope')
                    ->label(__('admin/integrations.columns.scope')),
                TextColumn::make('address')
                    ->label(__('admin/integrations.columns.address'))
                    ->placeholder(__('admin/integrations.values.not_configured'))
                    ->limit(40)
                    ->tooltip(fn (array $record): ?string => $record['address'])
                    ->size('sm'),
            ]);
    }

    /**
     * @return array<string, array<string, string|bool|null>>
     */
    private function rows(): array
    {
        $municipalityCount = MunicipalityZgwConnection::query()->active()->count();
        $statusReader = app(IntegrationStatusReader::class);
        $observedVersions = app(ObservedVersions::class);

        $rows = [];

        foreach (app(IntegrationCatalog::class)->all() as $key => $integration) {
            $status = $statusReader->status($integration);
            $health = $status->health();
            $versions = $observedVersions->forIntegration($integration);
            $main = $versions[ZgwConnectionResolver::DEFAULT_CONNECTION] ?? null;
            $differs = in_array(true, array_column($versions, 'differs'), true);

            $rows[$key] = [
                'key' => $key,
                'name' => $integration->name(),
                'badge' => self::badge($integration),
                'category' => $integration->category->getLabel(),
                'standard' => $integration->standard,
                'version' => $integration->expectedVersion(),
                'address' => self::address($integration),
                'scope' => $integration->scope === IntegrationScope::PerMunicipality
                    ? trans_choice('admin/integrations.scope_summary.per_municipality', $municipalityCount, ['count' => $municipalityCount])
                    : __('admin/integrations.scope_summary.global'),
                'observed_version' => $main === null
                    ? null
                    : ($main['observed'] ?? __('admin/integrations.version.not_observed')),
                'version_differs' => $differs,
                'main_version_differs' => $main['differs'] ?? false,
                'version_note' => self::versionNote($main, $differs),
                'health' => $health->getLabel(),
                'health_color' => $health->getColor(),
                'status_summary' => $status->summary(),
                'error_rate' => $status->shortSummary(),
            ];
        }

        return $rows;
    }

    /**
     * @param  array{expected: string|null, observed: string|null, observed_at: CarbonInterface|null, differs: bool}|null  $main
     */
    private static function versionNote(?array $main, bool $differs): ?string
    {
        if ($main === null) {
            return null;
        }

        if ($main['differs']) {
            return __('admin/integrations.version.differs', ['expected' => $main['expected']]);
        }

        if ($differs) {
            return __('admin/integrations.version.differs_somewhere');
        }

        return null;
    }

    private static function address(Integration $integration): ?string
    {
        $address = $integration->primaryAddress();

        if ($address !== null || $integration->secretKeys === []) {
            return $address;
        }

        return in_array(true, $integration->secretStates(), true)
            ? __('admin/integrations.values.configured')
            : null;
    }

    private static function badge(Integration $integration): ?string
    {
        return match (true) {
            $integration->informational => __('admin/integrations.badges.informational'),
            $integration->mapTiles => __('admin/integrations.badges.map_tiles'),
            default => null,
        };
    }
}
