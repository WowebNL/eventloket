<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Integrations\ListIntegrations;
use App\Filament\Admin\Pages\Integrations\ViewIntegration;
use App\Filament\Admin\Resources\ZgwRequestLogs\Pages\ListZgwRequestLogs;
use App\Integrations\IntegrationCatalog;
use App\Models\Municipality;
use App\Models\MunicipalityZgwConnection;
use App\Models\User;
use App\Models\ZgwRequestLog;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

covers(
    ListIntegrations::class,
    ViewIntegration::class,
);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function actingAsPlatformAdmin(): User
{
    $admin = User::factory()->create(['role' => Role::Admin]);
    actingAs($admin);

    return $admin;
}

it('lists every integration of the catalog for a platform administrator', function () {
    actingAsPlatformAdmin();

    $component = livewire(ListIntegrations::class)->assertOk();

    foreach (app(IntegrationCatalog::class)->all() as $integration) {
        $component->assertSee($integration->name());
    }

    $component->assertSee(__('admin/integrations.badges.informational'))
        ->assertSee(__('admin/integrations.badges.map_tiles'));
});

it('counts the active municipality connections in the scope column', function () {
    actingAsPlatformAdmin();

    MunicipalityZgwConnection::factory()->active()->count(2)->create();
    MunicipalityZgwConnection::factory()->create();

    livewire(ListIntegrations::class)
        ->assertSee('Hoofdverbinding + 2 gemeenten');
});

it('shows the configured base url in the overview', function () {
    actingAsPlatformAdmin();

    config(['services.selectielijst.base_url' => 'https://selectielijst.example.test/api/v1/']);

    livewire(ListIntegrations::class)
        ->assertSee('https://selectielijst.example.test/api/v1/');
});

it('renders the detail page of every integration', function (string $key) {
    actingAsPlatformAdmin();

    $integration = app(IntegrationCatalog::class)->get($key);

    $component = livewire(ViewIntegration::class, ['integration' => $key])
        ->assertOk()
        ->assertSee($integration->name());

    foreach ($integration->exchange() as $line) {
        $component->assertSee($line);
    }

    foreach ($integration->documentation as $url) {
        $component->assertSee($url);
    }
})->with(fn (): array => array_keys(app(IntegrationCatalog::class)->all()));

it('shows the municipality connections of a ZGW integration with a filtered log link', function () {
    actingAsPlatformAdmin();

    $municipality = Municipality::factory()->create(['name' => 'Gemeente Voorbeeld']);
    $connection = MunicipalityZgwConnection::factory()->active()->create([
        'municipality_id' => $municipality->id,
        'name' => 'Voorbeeld ZGW',
        'zaken_url' => 'https://zgw.voorbeeld.example.test/zaken/api/v1/',
        'besluiten_url' => null,
    ]);

    livewire(ViewIntegration::class, ['integration' => 'zgw-zaken'])
        ->assertCanSeeTableRecords([$connection])
        ->assertSee('Gemeente Voorbeeld')
        ->assertSee('https://zgw.voorbeeld.example.test/zaken/api/v1/')
        ->assertSee(__('admin/integrations.detail.municipalities.status.active'))
        ->assertSee('filters%5Bconnection%5D%5Bvalue%5D=gemeente_'.$municipality->id, escape: false)
        ->assertSee('filters%5Bconnection%5D%5Bvalue%5D=main', escape: false);

    livewire(ViewIntegration::class, ['integration' => 'zgw-besluiten'])
        ->assertSee(__('admin/integrations.detail.municipalities.address_inherited'));
});

it('links the incoming webhook to the notification rows of the ZGW log', function () {
    actingAsPlatformAdmin();

    livewire(ViewIntegration::class, ['integration' => 'zgw-notificaties-webhook'])
        ->assertSee('filters%5Bmethod%5D%5Bvalue%5D=NOTIFY', escape: false)
        ->assertSee(route('api.open-notifications.listen'));
});

it('shows no municipality table and no ZGW log link for a global integration', function () {
    actingAsPlatformAdmin();

    MunicipalityZgwConnection::factory()->active()->create();

    livewire(ViewIntegration::class, ['integration' => 'pdok-locatieserver'])
        ->assertDontSee(__('admin/integrations.detail.sections.municipalities'))
        ->assertDontSee(__('admin/integrations.detail.view_zgw_log'))
        ->assertSee(__('admin/integrations.detail.notes.used_from_browser'));
});

it('opens the ZGW log with the connection filter from the link applied', function () {
    actingAsPlatformAdmin();

    $municipality = Municipality::factory()->create();
    $own = ZgwRequestLog::create([
        'connection' => "gemeente_{$municipality->id}",
        'method' => 'GET',
        'resource' => '/zaken/api/v1/zaken',
        'status_code' => 200,
        'created_at' => now(),
    ]);
    $main = ZgwRequestLog::create([
        'connection' => 'main',
        'method' => 'GET',
        'resource' => '/zaken/api/v1/zaken',
        'status_code' => 200,
        'created_at' => now(),
    ]);

    Livewire::withQueryParams(['filters' => ['connection' => ['value' => "gemeente_{$municipality->id}"]]])
        ->test(ListZgwRequestLogs::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$main]);
});

it('returns not found for an unknown integration', function () {
    actingAsPlatformAdmin();

    livewire(ViewIntegration::class, ['integration' => 'does-not-exist'])
        ->assertNotFound();
});

it('never renders a secret on the overview or a detail page', function () {
    actingAsPlatformAdmin();

    $sentinel = 'sentinel-secret-value-7f3a';

    config([
        'services.slack.horizon_webhook_url' => "https://hooks.example.test/services/{$sentinel}",
        'logging.channels.slack.url' => null,
        'sentry.dsn' => "https://{$sentinel}@sentry.example.test/1",
        'openzaak.objectsapi.api_token' => $sentinel,
        'zgw.connections.main.client_secret' => $sentinel,
        'mail.mailers.smtp.password' => $sentinel,
    ]);

    MunicipalityZgwConnection::factory()->active()->create([
        'client_secret' => "{$sentinel}-municipality-at-least-32-bytes",
    ]);

    livewire(ListIntegrations::class)->assertDontSee($sentinel);

    foreach (array_keys(app(IntegrationCatalog::class)->all()) as $key) {
        livewire(ViewIntegration::class, ['integration' => $key])->assertDontSee($sentinel);
    }

    livewire(ViewIntegration::class, ['integration' => 'slack'])
        ->assertSee(__('admin/integrations.values.configured'))
        ->assertSee(__('admin/integrations.values.not_configured'))
        ->assertDontSee('hooks.example.test');
});

it('is only accessible for platform administrators', function (Role $role) {
    actingAs(User::factory()->create(['role' => $role]));

    expect(ListIntegrations::canAccess())->toBeFalse()
        ->and(ViewIntegration::canAccess())->toBeFalse();

    get(ListIntegrations::getUrl(panel: 'admin'))->assertForbidden();
    get(ViewIntegration::getUrl(['integration' => 'zgw-zaken'], panel: 'admin'))->assertForbidden();
})->with(array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::Admin)));

it('grants access to platform administrators', function () {
    actingAsPlatformAdmin();

    expect(ListIntegrations::canAccess())->toBeTrue()
        ->and(ViewIntegration::canAccess())->toBeTrue();
});

it('is not registered in any other panel', function (string $panel) {
    expect(Route::has("filament.{$panel}.pages.koppelingen"))->toBeFalse()
        ->and(Route::has("filament.{$panel}.pages.koppelingen.detail"))->toBeFalse();
})->with(['municipality', 'organiser', 'advisor']);

it('is registered in the admin panel', function () {
    expect(Route::has('filament.admin.pages.koppelingen'))->toBeTrue()
        ->and(Route::has('filament.admin.pages.koppelingen.detail'))->toBeTrue();
});
