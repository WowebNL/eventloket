<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages\Integrations;

use App\Enums\Role;
use App\Filament\Admin\Resources\IntegrationRequestLogs\IntegrationRequestLogResource;
use App\Filament\Admin\Resources\ZgwRequestLogs\ZgwRequestLogResource;
use App\Integrations\ConnectionProbe;
use App\Integrations\ConnectionTestLimiter;
use App\Integrations\DisplayUrl;
use App\Integrations\Integration;
use App\Integrations\IntegrationCatalog;
use App\Integrations\IntegrationCategory;
use App\Integrations\IntegrationDirection;
use App\Integrations\IntegrationScope;
use App\Integrations\IntegrationStatus;
use App\Integrations\IntegrationStatusReader;
use App\Integrations\ObservedVersions;
use App\Models\IntegrationRequestLog;
use App\Models\MunicipalityZgwConnection;
use App\Services\Zgw\ZgwConnectionResolver;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

/**
 * Detail page of one integration from the {@see IntegrationCatalog}. Only the
 * addresses the catalog marks as showable are rendered; secret config keys
 * are shown as configured or not, never by value.
 *
 * The embedded table shows the municipality connections of a ZGW integration,
 * or the most recent requests of an integration with a request log of its own.
 *
 * The status section shows the figures over the last 24 hours from the log
 * that belongs to the integration and, for a ZGW API, the version the API
 * reported next to the expected one. The connection test runs the stepped
 * ZGW check against the main connection, or a light probe for an integration
 * outside ZGW; integrations that would send a real message when called have
 * no test. Both are limited per user.
 */
class ViewIntegration extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'koppelingen/{integration}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $integrationKey = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->role === Role::Admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'koppelingen.detail';
    }

    public function mount(string $integration): void
    {
        abort_unless(app(IntegrationCatalog::class)->find($integration) instanceof Integration, 404);

        $this->integrationKey = $integration;
    }

    public function integration(): Integration
    {
        return app(IntegrationCatalog::class)->get($this->integrationKey);
    }

    public function getTitle(): string
    {
        return $this->integration()->name();
    }

    /**
     * @return array<string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ListIntegrations::getUrl() => __('admin/integrations.heading'),
            $this->integration()->name(),
        ];
    }

    /**
     * How many recent requests the detail page shows.
     */
    public const RECENT_REQUESTS = 10;

    /**
     * Per-render memo of the versions per connection (not Livewire state).
     *
     * @var array<string, array{expected: string|null, observed: string|null, observed_at: CarbonInterface|null, differs: bool}>|null
     */
    protected ?array $versionsByConnection = null;

    /**
     * Per-render memo of the status per connection (not Livewire state).
     *
     * @var array<string, IntegrationStatus>
     */
    protected array $statusByConnection = [];

    protected function getHeaderActions(): array
    {
        return [
            $this->connectionTestAction(),
            Action::make('integrationLog')
                ->label(__('admin/integrations.detail.view_integration_log'))
                ->icon(Heroicon::OutlinedQueueList)
                ->url(fn (): string => IntegrationRequestLogResource::getUrl('index', [
                    'filters' => ['integration' => ['value' => $this->integrationKey]],
                ], panel: 'admin'))
                ->visible(fn (): bool => $this->integration()->hasRequestLog()),
            Action::make('zgwLog')
                ->label(__('admin/integrations.detail.view_zgw_log'))
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->url(fn (): string => $this->zgwLogUrl())
                ->visible(fn (): bool => $this->integration()->category === IntegrationCategory::Zgw),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $integration = $this->integration();

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 2])->schema([
                Section::make(__('admin/integrations.detail.sections.general'))
                    ->schema($this->generalEntries($integration))
                    ->columns(2),
                Section::make(__('admin/integrations.detail.sections.exchange'))
                    ->schema([
                        TextEntry::make('exchange')
                            ->hiddenLabel()
                            ->state($integration->exchange())
                            ->bulleted(),
                    ]),
            ]),
            Section::make(__('admin/integrations.detail.sections.status'))
                ->description(__('admin/integrations.detail.status.description'))
                ->schema($this->statusEntries($integration))
                ->columns(['default' => 1, 'lg' => 4]),
            Section::make(__('admin/integrations.detail.sections.addresses'))
                ->schema($this->addressEntries($integration))
                ->visible($integration->addresses() !== [] || $integration->secretKeys !== []),
            Section::make(__('admin/integrations.detail.sections.documentation'))
                ->schema($this->documentationEntries($integration)),
            Section::make(__('admin/integrations.detail.sections.municipalities'))
                ->description(__('admin/integrations.detail.municipalities.description'))
                ->schema([EmbeddedTable::make()])
                ->visible($integration->scope === IntegrationScope::PerMunicipality),
            Section::make(__('admin/integrations.detail.sections.recent_requests'))
                ->description(__('admin/integrations.detail.recent_requests.description', ['count' => self::RECENT_REQUESTS]))
                ->schema([EmbeddedTable::make()])
                ->visible($integration->hasRequestLog()),
        ]);
    }

    /**
     * @return list<TextEntry>
     */
    private function generalEntries(Integration $integration): array
    {
        $entries = [
            TextEntry::make('category')
                ->label(__('admin/integrations.detail.fields.category'))
                ->state($integration->category->getLabel())
                ->badge(),
            TextEntry::make('standard')
                ->label(__('admin/integrations.detail.fields.standard'))
                ->state($integration->standard)
                ->placeholder(__('admin/integrations.values.none')),
            TextEntry::make('expected_version')
                ->label(__('admin/integrations.detail.fields.expected_version'))
                ->state($integration->expectedVersion())
                ->placeholder(__('admin/integrations.values.not_recorded')),
        ];

        if ($integration->versionsByZgwRelease !== []) {
            $entries[] = TextEntry::make('zgw_release')
                ->label(__('admin/integrations.detail.fields.zgw_release'))
                ->state((string) config('zgw.connections.main.version'));
        }

        $entries[] = TextEntry::make('direction')
            ->label(__('admin/integrations.detail.fields.direction'))
            ->state($integration->direction->getLabel());
        $entries[] = TextEntry::make('scope')
            ->label(__('admin/integrations.detail.fields.scope'))
            ->state($integration->scope->getLabel());

        $notes = array_values(array_filter([
            $integration->informational ? __('admin/integrations.detail.notes.informational') : null,
            $integration->mapTiles ? __('admin/integrations.detail.notes.map_tiles') : null,
            $integration->usedFromBrowser ? __('admin/integrations.detail.notes.used_from_browser') : null,
            $integration->secretKeys !== [] ? __('admin/integrations.detail.notes.secret_addresses') : null,
        ]));

        if ($notes !== []) {
            $entries[] = TextEntry::make('notes')
                ->label(__('admin/integrations.detail.fields.notes'))
                ->state($notes)
                ->bulleted()
                ->columnSpanFull();
        }

        return $entries;
    }

    /**
     * @return list<TextEntry|Text>
     */
    private function statusEntries(Integration $integration): array
    {
        $status = app(IntegrationStatusReader::class)->status($integration);
        $entries = [];

        if ($status->logged) {
            $health = $status->health();

            $entries[] = TextEntry::make('health')
                ->label(__('admin/integrations.detail.fields.health'))
                ->state($health->getLabel())
                ->badge()
                ->color($health->getColor());
            $entries[] = TextEntry::make('last_success')
                ->label(__('admin/integrations.detail.fields.last_success'))
                ->state($status->lastSuccessAt?->format('d-m-Y H:i:s'))
                ->placeholder(ucfirst(__('admin/integrations.status.no_success', ['days' => IntegrationStatusReader::LAST_SUCCESS_DAYS])))
                ->helperText($status->lastSuccessAt?->diffForHumans());
            $entries[] = TextEntry::make('error_rate')
                ->label(__('admin/integrations.detail.fields.error_rate'))
                ->state(self::errorRate($status));
            $entries[] = TextEntry::make('other_client_errors')
                ->label(__('admin/integrations.detail.fields.other_client_errors'))
                ->state((string) $status->otherClientErrors);
        } else {
            $entries[] = Text::make(__('admin/integrations.detail.status.not_logged'));
        }

        $main = app(ObservedVersions::class)->main($integration);

        if ($main !== null) {
            $entries[] = TextEntry::make('observed_version')
                ->label(__('admin/integrations.detail.fields.observed_version'))
                ->state($main['observed'])
                ->placeholder(__('admin/integrations.version.not_observed'))
                ->color($main['differs'] ? 'warning' : null)
                ->icon($main['differs'] ? Heroicon::OutlinedExclamationTriangle : null)
                ->helperText($main['differs']
                    ? __('admin/integrations.version.differs', ['expected' => $main['expected']])
                    : ($main['observed_at'] !== null
                        ? __('admin/integrations.version.observed_at', ['time' => $main['observed_at']->diffForHumans()])
                        : null));
        }

        return $entries;
    }

    private static function errorRate(IntegrationStatus $status): string
    {
        $rate = $status->errorRate();

        if ($rate === null) {
            return __('admin/integrations.health.no_traffic');
        }

        return __('admin/integrations.status.error_rate', [
            'rate' => number_format($rate, 1, ',', '.'),
            'failures' => $status->failures,
            'requests' => $status->requests,
        ]);
    }

    /**
     * "Verbinding testen": the stepped ZGW check of the main connection for a
     * ZGW API, a light probe for a probe-able integration outside ZGW, and
     * nothing for the rest. Platform administrators only, limited per user.
     */
    private function connectionTestAction(): Action
    {
        $integration = $this->integration();
        $isZgwApi = $integration->zgwApi !== null;

        $action = Action::make('connectionTest')
            ->label(__('admin/integrations.connection_test.label'))
            ->icon(Heroicon::OutlinedSignal)
            ->authorize(fn (): bool => auth()->user()?->role === Role::Admin)
            ->visible($isZgwApi || app(ConnectionProbe::class)->supports($integration));

        if ($isZgwApi) {
            return $action
                ->modalHeading(__('admin/integrations.connection_test.modal_heading'))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('admin/integrations.connection_test.close'))
                ->modalContent(fn () => view('filament.zgw.verify-main-modal'));
        }

        return $action->action(function (): void {
            $integration = $this->integration();

            if (! ConnectionTestLimiter::attempt($integration->key)) {
                Notification::make()
                    ->danger()
                    ->title(__('admin/integrations.connection_test.rate_limited', [
                        'seconds' => ConnectionTestLimiter::availableIn($integration->key),
                    ]))
                    ->send();

                return;
            }

            $result = app(ConnectionProbe::class)->probe($integration);

            Notification::make()
                ->status($result->successful() ? 'success' : 'danger')
                ->title($result->successful()
                    ? __('admin/integrations.connection_test.success_title')
                    : __('admin/integrations.connection_test.failure_title'))
                ->body($result->message())
                ->send();
        });
    }

    /**
     * @return list<TextEntry>
     */
    private function addressEntries(Integration $integration): array
    {
        $entries = [];

        foreach ($integration->addresses() as $slug => $address) {
            $entries[] = TextEntry::make("address_{$slug}")
                ->label(__("admin/integrations.detail.address_labels.{$slug}"))
                ->state($address)
                ->placeholder(__('admin/integrations.values.not_configured'))
                ->fontFamily('mono')
                ->copyable($address !== null);
        }

        foreach ($integration->secretStates() as $slug => $configured) {
            $entries[] = TextEntry::make("secret_{$slug}")
                ->label(__("admin/integrations.detail.address_labels.{$slug}"))
                ->state($configured
                    ? __('admin/integrations.values.configured')
                    : __('admin/integrations.values.not_configured'))
                ->badge()
                ->color($configured ? 'success' : 'gray');
        }

        return $entries;
    }

    /**
     * @return list<TextEntry|Text>
     */
    private function documentationEntries(Integration $integration): array
    {
        if ($integration->documentation === []) {
            return [Text::make(__('admin/integrations.detail.no_documentation'))];
        }

        $entries = [];

        foreach ($integration->documentation as $slug => $url) {
            $entries[] = TextEntry::make("documentation_{$slug}")
                ->label(__("admin/integrations.detail.documentation_labels.{$slug}"))
                ->state($url)
                ->url($url, shouldOpenInNewTab: true)
                ->color('primary')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->iconPosition('after');
        }

        return $entries;
    }

    public function table(Table $table): Table
    {
        $integration = $this->integration();

        if ($integration->hasRequestLog()) {
            return $this->recentRequestsTable($table, $integration);
        }

        $urlColumn = $integration->zgwApi !== null ? "{$integration->zgwApi}_url" : null;

        return $table
            ->query(fn (): Builder => MunicipalityZgwConnection::query()
                ->with('municipality')
                ->when(
                    $integration->scope !== IntegrationScope::PerMunicipality,
                    fn (Builder $query): Builder => $query->whereRaw('1 = 0'),
                ))
            ->defaultSort('municipality_id')
            ->paginated(false)
            ->emptyStateHeading(__('admin/integrations.detail.municipalities.empty'))
            ->columns([
                TextColumn::make('municipality.name')
                    ->label(__('admin/integrations.detail.municipalities.columns.municipality')),
                TextColumn::make('name')
                    ->label(__('admin/integrations.detail.municipalities.columns.connection'))
                    ->placeholder('—'),
                TextColumn::make('address')
                    ->label(__('admin/integrations.detail.municipalities.columns.address'))
                    ->state(fn (MunicipalityZgwConnection $record): ?string => $urlColumn !== null
                        ? DisplayUrl::from($record->getAttribute($urlColumn))
                        : null)
                    ->placeholder(__('admin/integrations.detail.municipalities.address_inherited'))
                    ->fontFamily('mono')
                    ->size('sm')
                    ->visible($urlColumn !== null),
                TextColumn::make('version')
                    ->label(__('admin/integrations.detail.municipalities.columns.version'))
                    ->placeholder((string) config('zgw.connections.main.version')),
                TextColumn::make('observed_version')
                    ->label(__('admin/integrations.detail.municipalities.columns.observed_version'))
                    ->state(fn (MunicipalityZgwConnection $record): ?string => $this->connectionVersions($record)['observed'] ?? null)
                    ->placeholder(__('admin/integrations.version.not_observed'))
                    ->color(fn (MunicipalityZgwConnection $record): ?string => ($this->connectionVersions($record)['differs'] ?? false) ? 'warning' : null)
                    ->icon(fn (MunicipalityZgwConnection $record): ?Heroicon => ($this->connectionVersions($record)['differs'] ?? false) ? Heroicon::OutlinedExclamationTriangle : null)
                    ->description(fn (MunicipalityZgwConnection $record): ?string => ($expected = $this->connectionVersions($record)['expected'] ?? null) !== null
                        ? __('admin/integrations.version.expected', ['version' => $expected])
                        : null)
                    ->visible($integration->zgwApi !== null),
                TextColumn::make('health')
                    ->label(__('admin/integrations.detail.municipalities.columns.health'))
                    ->state(fn (MunicipalityZgwConnection $record): string => $this->connectionStatus($record)->health()->getLabel())
                    ->badge()
                    ->color(fn (MunicipalityZgwConnection $record): string => $this->connectionStatus($record)->health()->getColor())
                    ->description(fn (MunicipalityZgwConnection $record): ?string => $this->connectionStatus($record)->shortSummary())
                    ->tooltip(fn (MunicipalityZgwConnection $record): ?string => $this->connectionStatus($record)->summary())
                    ->visible($integration->zgwApi !== null),
                TextColumn::make('status')
                    ->label(__('admin/integrations.detail.municipalities.columns.status'))
                    ->state(fn (MunicipalityZgwConnection $record): string => $record->isActive()
                        ? __('admin/integrations.detail.municipalities.status.active')
                        : __('admin/integrations.detail.municipalities.status.inactive'))
                    ->badge()
                    ->color(fn (MunicipalityZgwConnection $record): string => $record->isActive() ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('viewLog')
                    ->label(__('admin/integrations.detail.municipalities.view_log'))
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->url(fn (MunicipalityZgwConnection $record): string => $this->zgwLogUrl(
                        "gemeente_{$record->municipality_id}",
                    )),
            ]);
    }

    /**
     * Expected and observed version of this API on the municipality's connection.
     *
     * @return array{expected: string|null, observed: string|null, observed_at: CarbonInterface|null, differs: bool}|null
     */
    private function connectionVersions(MunicipalityZgwConnection $record): ?array
    {
        $this->versionsByConnection ??= app(ObservedVersions::class)->forIntegration($this->integration());

        return $this->versionsByConnection["gemeente_{$record->municipality_id}"] ?? null;
    }

    private function connectionStatus(MunicipalityZgwConnection $record): IntegrationStatus
    {
        $connection = "gemeente_{$record->municipality_id}";

        return $this->statusByConnection[$connection] ??= app(IntegrationStatusReader::class)
            ->zgwConnectionStatus($this->integration(), $connection);
    }

    /**
     * The most recent rows of the integration request log for this integration.
     */
    private function recentRequestsTable(Table $table, Integration $integration): Table
    {
        return IntegrationRequestLogResource::logTable($table, withIntegration: false)
            ->query(fn (): Builder => IntegrationRequestLog::query()
                ->with(['user', 'municipality'])
                ->where('integration', $integration->key)
                ->latest('created_at')
                ->limit(self::RECENT_REQUESTS))
            ->paginated(false)
            ->emptyStateHeading(__('admin/integrations.detail.recent_requests.empty'));
    }

    /**
     * The ZGW request log, filtered on one connection. Outgoing ZGW traffic
     * defaults to the main connection; the incoming webhook is filtered on its
     * own method, and on a connection only when one is given.
     */
    private function zgwLogUrl(?string $connection = null): string
    {
        $filters = [];

        if ($this->integration()->direction === IntegrationDirection::Incoming) {
            $filters['method'] = ['value' => 'NOTIFY'];
        } else {
            $connection ??= ZgwConnectionResolver::DEFAULT_CONNECTION;
        }

        if ($connection !== null) {
            $filters['connection'] = ['value' => $connection];
        }

        return ZgwRequestLogResource::getUrl('index', ['filters' => $filters], panel: 'admin');
    }
}
