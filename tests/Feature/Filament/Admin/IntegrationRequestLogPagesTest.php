<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Integrations\ViewIntegration;
use App\Filament\Admin\Resources\IntegrationRequestLogs\IntegrationRequestLogResource;
use App\Filament\Admin\Resources\IntegrationRequestLogs\Pages\ListIntegrationRequestLogs;
use App\Filament\Admin\Resources\ZgwRequestLogs\Pages\ListZgwRequestLogs;
use App\Models\IntegrationRequestLog;
use App\Models\User;
use App\Models\ZgwRequestLog;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

covers(IntegrationRequestLogResource::class, ListIntegrationRequestLogs::class, ViewIntegration::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function integrationLogRow(string $integration, array $attributes = []): IntegrationRequestLog
{
    return IntegrationRequestLog::create($attributes + [
        'integration' => $integration,
        'method' => 'GET',
        'host' => 'api.example.test',
        'path' => '/search',
        'status_code' => 200,
        'failed' => false,
        'connection_failed' => false,
        'duration_ms' => 42,
        'created_at' => now(),
    ]);
}

it('lists the integration request log for a platform administrator', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    $ok = integrationLogRow('pdok-locatieserver');
    $down = integrationLogRow('kadaster-bestuurlijke-gebieden', ['status_code' => null, 'failed' => true, 'connection_failed' => true, 'duration_ms' => null]);
    $slack = integrationLogRow('slack', ['host' => 'hooks.example.test', 'path' => null, 'method' => 'POST']);

    livewire(ListIntegrationRequestLogs::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$ok, $down, $slack])
        ->assertSee('PDOK Locatieserver')
        ->assertSee(__('admin/resources/integration_request_log.columns.status_code.connection_failed'))
        ->assertSee(__('admin/resources/integration_request_log.columns.path.placeholder'))
        ->assertSee('42 ms');
});

it('filters the log on one integration from the link on the detail page', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    $own = integrationLogRow('selectielijst-api');
    $other = integrationLogRow('pdok-locatieserver');

    livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])
        ->assertSee('filters%5Bintegration%5D%5Bvalue%5D=selectielijst-api', escape: false)
        ->assertSee(__('admin/integrations.detail.view_integration_log'));

    Livewire::withQueryParams(['filters' => ['integration' => ['value' => 'selectielijst-api']]])
        ->test(ListIntegrationRequestLogs::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$other]);
});

it('filters the log on failed calls and on connection failures', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    $ok = integrationLogRow('pdok-locatieserver');
    $notFound = integrationLogRow('pdok-locatieserver', ['status_code' => 404, 'failed' => true]);
    $down = integrationLogRow('pdok-locatieserver', ['status_code' => null, 'failed' => true, 'connection_failed' => true]);

    livewire(ListIntegrationRequestLogs::class)
        ->filterTable('failed', true)
        ->assertCanSeeTableRecords([$notFound, $down])
        ->assertCanNotSeeTableRecords([$ok]);

    livewire(ListIntegrationRequestLogs::class)
        ->filterTable('connection_failed', true)
        ->assertCanSeeTableRecords([$down])
        ->assertCanNotSeeTableRecords([$ok, $notFound]);
});

it('shows the most recent requests of the integration on its detail page', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    $old = integrationLogRow('objects-api', ['path' => '/api/v2/objects/oldest', 'created_at' => now()->subHours(20)]);
    $recent = collect(range(1, ViewIntegration::RECENT_REQUESTS))
        ->map(fn (int $i): IntegrationRequestLog => integrationLogRow('objects-api', ['path' => "/api/v2/objects/{$i}", 'created_at' => now()->subMinutes($i)]));
    $otherIntegration = integrationLogRow('pdok-locatieserver', ['path' => '/other-integration']);

    livewire(ViewIntegration::class, ['integration' => 'objects-api'])
        ->assertSee(__('admin/integrations.detail.sections.recent_requests'))
        ->assertCanSeeTableRecords($recent)
        ->assertCanNotSeeTableRecords([$old, $otherIntegration]);
});

it('keeps the ZGW log link and shows no integration log for a ZGW integration', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    livewire(ViewIntegration::class, ['integration' => 'zgw-zaken'])
        ->assertSee(__('admin/integrations.detail.view_zgw_log'))
        ->assertDontSee(__('admin/integrations.detail.view_integration_log'))
        ->assertDontSee(__('admin/integrations.detail.sections.recent_requests'));
});

it('shows no integration log for an integration that is not logged', function (string $key) {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    livewire(ViewIntegration::class, ['integration' => $key])
        ->assertDontSee(__('admin/integrations.detail.view_integration_log'))
        ->assertDontSee(__('admin/integrations.detail.sections.recent_requests'));
})->with(['brt-achtergrondkaart', 'mail', 'sentry', 'zgw-notificaties-webhook']);

it('offers only the logged integrations as filter options', function () {
    expect(array_keys(IntegrationRequestLogResource::integrationOptions()))->toBe([
        'pdok-locatieserver',
        'kadaster-bestuurlijke-gebieden',
        'objects-api',
        'selectielijst-api',
        'slack',
    ]);
});

it('is only accessible for platform administrators', function (Role $role) {
    actingAs(User::factory()->create(['role' => $role]));

    expect(IntegrationRequestLogResource::canAccess())->toBeFalse();

    get(IntegrationRequestLogResource::getUrl('index', panel: 'admin'))->assertForbidden();
})->with(array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::Admin)));

it('grants access to platform administrators', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    expect(IntegrationRequestLogResource::canAccess())->toBeTrue();

    get(IntegrationRequestLogResource::getUrl('index', panel: 'admin'))->assertOk();
});

it('is not registered in any other panel', function (string $panel) {
    expect(Route::has("filament.{$panel}.resources.integration-request-logs.index"))->toBeFalse();
})->with(['municipality', 'organiser', 'advisor']);

it('is registered in the admin panel', function () {
    expect(Route::has('filament.admin.resources.integration-request-logs.index'))->toBeTrue();
});

it('shows a ZGW log row without a response as a failed connection', function () {
    actingAs(User::factory()->create(['role' => Role::Admin]));

    $row = ZgwRequestLog::create([
        'connection' => 'main',
        'method' => 'GET',
        'resource' => '/api/v1/abonnement',
        'status_code' => null,
        'failed' => true,
        'created_at' => now(),
    ]);

    livewire(ListZgwRequestLogs::class)
        ->assertCanSeeTableRecords([$row])
        ->assertSee(__('admin/resources/zgw_request_log.columns.status_code.no_response'));
});
