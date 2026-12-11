<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages\Integrations;

use App\Enums\Role;
use App\Integrations\Integration;
use App\Integrations\IntegrationCatalog;
use App\Integrations\IntegrationScope;
use App\Models\MunicipalityZgwConnection;
use BackedEnum;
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
                TextColumn::make('address')
                    ->label(__('admin/integrations.columns.address'))
                    ->placeholder(__('admin/integrations.values.not_configured'))
                    ->limit(60)
                    ->tooltip(fn (array $record): ?string => $record['address'])
                    ->fontFamily('mono')
                    ->size('sm'),
                TextColumn::make('scope')
                    ->label(__('admin/integrations.columns.scope')),
            ]);
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    private function rows(): array
    {
        $municipalityCount = MunicipalityZgwConnection::query()->active()->count();

        $rows = [];

        foreach (app(IntegrationCatalog::class)->all() as $key => $integration) {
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
            ];
        }

        return $rows;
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
