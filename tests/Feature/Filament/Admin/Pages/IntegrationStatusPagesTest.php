<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Integrations\ListIntegrations;
use App\Filament\Admin\Pages\Integrations\ViewIntegration;
use App\Integrations\ConnectionProbe;
use App\Integrations\ConnectionTestLimiter;
use App\Integrations\IntegrationCatalog;
use App\Integrations\ProbeResult;
use App\Livewire\ConnectionVerifier;
use App\Models\IntegrationRequestLog;
use App\Models\MunicipalityZgwConnection;
use App\Models\User;
use App\Models\ZgwApiVersion;
use App\Models\ZgwRequestLog;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

covers(
    ListIntegrations::class,
    ViewIntegration::class,
    ConnectionProbe::class,
    ConnectionTestLimiter::class,
    ProbeResult::class,
    ConnectionVerifier::class,
);

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function statusPagesAdmin(): User
{
    $admin = User::factory()->create(['role' => Role::Admin]);
    actingAs($admin);

    return $admin;
}

/**
 * Empty list responses for the main connection's catalogi, zaken, documenten
 * and besluiten reads of the stepped ZGW check.
 *
 * @return array<string, mixed>
 */
function statusPagesMainReads(): array
{
    $empty = Http::response(['count' => 0, 'next' => null, 'previous' => null, 'results' => []], 200);
    $fakes = [];

    foreach (['catalogi' => 'catalogussen', 'zaken' => 'zaken', 'documenten' => 'enkelvoudiginformatieobjecten', 'besluiten' => 'besluiten'] as $api => $resource) {
        $fakes[rtrim((string) config("zgw.connections.main.urls.{$api}"), '/')."/{$resource}*"] = $empty;
    }

    return $fakes;
}

describe('versions and status on the overview', function () {
    it('shows the observed version next to the expected one and warns on a deviation', function () {
        statusPagesAdmin();
        config(['zgw.connections.main.version' => '1.5']);

        ZgwApiVersion::create(['connection' => 'main', 'api' => 'zaken', 'version' => '1.6.0', 'observed_at' => now()]);
        ZgwApiVersion::create(['connection' => 'main', 'api' => 'catalogi', 'version' => '1.3.1', 'observed_at' => now()]);

        livewire(ListIntegrations::class)
            ->assertOk()
            ->assertSee('1.6.0')
            ->assertSee(__('admin/integrations.version.differs', ['expected' => '1.5.1']))
            ->assertSee('1.3.1')
            ->assertSee(__('admin/integrations.version.not_observed'));
    });

    it('warns when only a municipality connection deviates', function () {
        statusPagesAdmin();
        config(['zgw.connections.main.version' => '1.5']);
        $connection = MunicipalityZgwConnection::factory()->create(['version' => '1.5']);

        ZgwApiVersion::create(['connection' => 'main', 'api' => 'zaken', 'version' => '1.5.1', 'observed_at' => now()]);
        ZgwApiVersion::create(['connection' => "gemeente_{$connection->municipality_id}", 'api' => 'zaken', 'version' => '1.7.0', 'observed_at' => now()]);

        livewire(ListIntegrations::class)
            ->assertSee(__('admin/integrations.version.differs_somewhere'));
    });

    it('shows the status from the right log, and no traffic when there is none', function () {
        statusPagesAdmin();

        IntegrationRequestLog::create([
            'integration' => 'selectielijst-api', 'method' => 'GET', 'host' => 'selectielijst.example.test',
            'path' => '/api/v1/', 'status_code' => 500, 'failed' => true, 'connection_failed' => false, 'created_at' => now(),
        ]);
        ZgwRequestLog::create([
            'connection' => 'main', 'method' => 'GET', 'resource' => '/zaken/api/v1/zaken',
            'status_code' => 200, 'failed' => false, 'created_at' => now(),
        ]);

        livewire(ListIntegrations::class)
            ->assertSee(__('admin/integrations.health.failing'))
            ->assertSee(__('admin/integrations.health.healthy'))
            ->assertSee(__('admin/integrations.health.no_traffic'))
            ->assertSee(__('admin/integrations.health.not_logged'))
            ->assertSee('100,0% mislukt (1/1)');
    });
});

describe('versions and status on the detail page', function () {
    it('shows the status section with the error rate and the last success', function () {
        statusPagesAdmin();

        foreach ([false, false, false, true] as $failed) {
            IntegrationRequestLog::create([
                'integration' => 'objects-api', 'method' => 'GET', 'host' => 'objects.example.test', 'path' => '/',
                'status_code' => $failed ? 503 : 200, 'failed' => $failed, 'connection_failed' => false, 'created_at' => now(),
            ]);
        }

        livewire(ViewIntegration::class, ['integration' => 'objects-api'])
            ->assertSee(__('admin/integrations.detail.sections.status'))
            ->assertSee(__('admin/integrations.health.degraded'))
            ->assertSee('25,0% mislukt (1 van 4)')
            ->assertDontSee(__('admin/integrations.detail.fields.observed_version'));
    });

    it('shows no traffic and no success for an integration that was never called', function () {
        statusPagesAdmin();

        livewire(ViewIntegration::class, ['integration' => 'kadaster-bestuurlijke-gebieden'])
            ->assertSee(__('admin/integrations.health.no_traffic'))
            ->assertSee('Geen geslaagde aanvraag in de afgelopen 30 dagen');
    });

    it('shows other 4xx answers apart and keeps a low failure share healthy', function () {
        statusPagesAdmin();

        foreach ([200, 200, 404, 404, 422, ...array_fill(0, 20, 200), 500] as $code) {
            IntegrationRequestLog::create([
                'integration' => 'objects-api', 'method' => 'GET', 'host' => 'objects.example.test', 'path' => '/',
                'status_code' => $code, 'failed' => $code >= 400, 'connection_failed' => false, 'created_at' => now(),
            ]);
        }

        livewire(ViewIntegration::class, ['integration' => 'objects-api'])
            ->assertSee(__('admin/integrations.health.healthy'))
            ->assertSee('3,8% mislukt (1 van 26)')
            ->assertSee(__('admin/integrations.detail.fields.other_client_errors'));
    });

    it('says there is no status for an integration without a log', function () {
        statusPagesAdmin();

        livewire(ViewIntegration::class, ['integration' => 'mail'])
            ->assertSee(__('admin/integrations.detail.status.not_logged'));
    });

    it('shows the observed version of the main connection with a warning', function () {
        statusPagesAdmin();
        config(['zgw.connections.main.version' => '1.5']);
        ZgwApiVersion::create(['connection' => 'main', 'api' => 'zaken', 'version' => '2.0.0', 'observed_at' => now()]);

        livewire(ViewIntegration::class, ['integration' => 'zgw-zaken'])
            ->assertSee(__('admin/integrations.detail.fields.observed_version'))
            ->assertSee('2.0.0')
            ->assertSee(__('admin/integrations.version.differs', ['expected' => '1.5.1']));
    });

    it('shows the observed version next to the expected one and the status per municipality connection', function () {
        statusPagesAdmin();
        config(['zgw.connections.main.version' => '1.5']);
        $connection = MunicipalityZgwConnection::factory()->create(['version' => '1.6']);
        $name = "gemeente_{$connection->municipality_id}";

        ZgwApiVersion::create(['connection' => $name, 'api' => 'zaken', 'version' => '1.6.0', 'observed_at' => now()]);
        ZgwRequestLog::create([
            'connection' => $name, 'municipality_id' => $connection->municipality_id, 'method' => 'GET',
            'resource' => (string) parse_url((string) $connection->zaken_url, PHP_URL_PATH).'zaken',
            'status_code' => 500, 'failed' => true, 'created_at' => now(),
        ]);

        livewire(ViewIntegration::class, ['integration' => 'zgw-zaken'])
            ->assertCanSeeTableRecords([$connection])
            ->assertSee(__('admin/integrations.version.expected', ['version' => '1.6.0']))
            ->assertTableColumnStateSet('observed_version', '1.6.0', $connection)
            ->assertTableColumnStateSet('health', __('admin/integrations.health.failing'), $connection);
    });
});

describe('connection test', function () {
    it('probes an integration outside ZGW and shows the outcome without the address', function (string $key, string $configKey, string $base, string $expectedUrl) {
        statusPagesAdmin();
        config([$configKey => $base]);
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        livewire(ViewIntegration::class, ['integration' => $key])
            ->callAction('connectionTest')
            ->assertNotified(__('admin/integrations.connection_test.success_title'));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === $expectedUrl);
    })->with([
        'locatieserver' => ['pdok-locatieserver', 'services.locatieserver.base_url', 'https://ls.example.test/bzk/locatieserver', 'https://ls.example.test/bzk/locatieserver/search/v3_1/free?q=Utrecht&rows=1&fl=id'],
        'kadaster' => ['kadaster-bestuurlijke-gebieden', 'services.kadaster.base_url', 'https://kad.example.test/kadaster', 'https://kad.example.test/kadaster/bestuurlijkegebieden/ogc/v1?f=json'],
        'tiles' => ['brt-achtergrondkaart', 'maps.tiles.url', 'https://tiles.example.test/wmts/{z}/{x}/{y}.png', 'https://tiles.example.test/wmts/0/0/0.png'],
        'objects' => ['objects-api', 'openzaak.objectsapi.url', 'https://objects.example.test/api/v2/', 'https://objects.example.test/api/v2/'],
        'selectielijst' => ['selectielijst-api', 'services.selectielijst.base_url', 'https://sl.example.test/api/v1/', 'https://sl.example.test/api/v1/'],
    ]);

    it('sends the Objects API token only to the Objects API', function () {
        statusPagesAdmin();
        config(['openzaak.objectsapi.url' => 'https://objects.example.test/', 'openzaak.objectsapi.api_token' => 'synthetic-token']);
        Http::fake(['*' => Http::response([], 200)]);

        livewire(ViewIntegration::class, ['integration' => 'objects-api'])->callAction('connectionTest');
        livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])->callAction('connectionTest');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://objects.example.test/')
            && $request->header('Authorization') === ['Token synthetic-token']);
        Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://objects.example.test/')
            && $request->hasHeader('Authorization'));
    });

    it('reports a failing integration with only the status, never the address or error text', function (mixed $fake, string $message) {
        statusPagesAdmin();
        config(['services.selectielijst.base_url' => 'https://internal-host.example.test/api/v1/']);
        Http::fake(['*' => $fake]);

        $result = app(ConnectionProbe::class)->probe(app(IntegrationCatalog::class)->get('selectielijst-api'));

        expect($result->successful())->toBeFalse()
            ->and($result->message())->toBe($message)
            ->not->toContain('internal-host')
            ->not->toContain('cURL');

        livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])
            ->callAction('connectionTest')
            ->assertNotified(__('admin/integrations.connection_test.failure_title'));
    })->with([
        'server error' => [fn () => Http::response('stack trace with internal-host', 503), 'De koppeling antwoordde met HTTP 503.'],
        'refused' => [fn () => Http::response([], 401), 'De koppeling is bereikbaar, maar weigerde de toegang (HTTP 401). Controleer de sleutel.'],
        'unreachable' => [fn () => Http::failedConnection('cURL error 6: Could not resolve host internal-host.example.test'), 'Geen verbinding: de koppeling is onbereikbaar of antwoordde niet op tijd.'],
    ]);

    it('does not follow a redirect', function () {
        statusPagesAdmin();
        config(['services.selectielijst.base_url' => 'https://sl.example.test/api/v1/']);
        Http::fake(['https://sl.example.test/*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/'])]);

        livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])
            ->callAction('connectionTest')
            ->assertNotified(__('admin/integrations.connection_test.success_title'));

        Http::assertSentCount(1);
    });

    it('tests nothing when no address is configured', function () {
        statusPagesAdmin();
        config(['services.selectielijst.base_url' => '']);
        Http::fake();

        livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])
            ->callAction('connectionTest')
            ->assertNotified(__('admin/integrations.connection_test.failure_title'));

        Http::assertNothingSent();
    });

    it('has no connection test for integrations that would send a real message or have no outgoing call', function (string $key) {
        statusPagesAdmin();

        livewire(ViewIntegration::class, ['integration' => $key])
            ->assertActionHidden('connectionTest');
    })->with(['slack', 'mail', 'sentry', 'zgw-notificaties-webhook']);

    it('limits the probe per user', function () {
        $this->freezeTime();
        statusPagesAdmin();
        config(['services.selectielijst.base_url' => 'https://sl.example.test/api/v1/']);
        Http::fake(['*' => Http::response([], 200)]);

        $component = livewire(ViewIntegration::class, ['integration' => 'selectielijst-api']);

        for ($i = 0; $i < ConnectionTestLimiter::MAX_ATTEMPTS; $i++) {
            $component->callAction('connectionTest');
        }

        $component->callAction('connectionTest')
            ->assertNotified(__('admin/integrations.connection_test.rate_limited', ['seconds' => ConnectionTestLimiter::DECAY_SECONDS]));

        Http::assertSentCount(ConnectionTestLimiter::MAX_ATTEMPTS);

        // Another administrator has a limit of their own.
        statusPagesAdmin();
        livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])
            ->callAction('connectionTest')
            ->assertNotified(__('admin/integrations.connection_test.success_title'));
    });

    it('offers the stepped ZGW check of the main connection on a ZGW API', function () {
        statusPagesAdmin();

        livewire(ViewIntegration::class, ['integration' => 'zgw-zaken'])
            ->assertActionVisible('connectionTest')
            ->mountAction('connectionTest')
            ->assertSeeLivewire(ConnectionVerifier::class);
    });
});

describe('the stepped ZGW check of the main connection', function () {
    it('checks the main connection read-only for a platform administrator', function () {
        statusPagesAdmin();
        config(['zgw.connections.main.urls.notificaties' => null]);
        Http::fake(statusPagesMainReads());

        livewire(ConnectionVerifier::class)
            ->assertSet('main', true)
            ->call('start')
            ->assertSet('steps.connection.status', 'success')
            ->assertSet('steps.apis.status', 'success')
            ->assertSet('steps.abonnement.status', 'fail')
            ->assertSet('needsRegister', false)
            ->assertSet('finished', true)
            ->assertDontSee(__('municipality/resources/zgw_connection.actions.verify.steps.urls'));

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    });

    it('never offers or runs a registration for the main connection', function () {
        statusPagesAdmin();
        config(['zgw.connections.main.urls.notificaties' => 'https://nc.example.test/api/v1/']);
        Http::fake(statusPagesMainReads() + [
            'https://nc.example.test/*' => Http::response(['count' => 0, 'results' => []], 200),
        ]);

        livewire(ConnectionVerifier::class)
            ->call('start')
            ->assertSet('needsRegister', false)
            ->assertDontSee(__('municipality/resources/zgw_connection.actions.verify.abonnement.register'))
            ->call('register');

        Http::assertNotSent(fn (Request $request): bool => in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true));
    });

    it('does not stamp any municipality connection', function () {
        statusPagesAdmin();
        $connection = MunicipalityZgwConnection::factory()->create(['last_verified_at' => null]);
        Http::fake(statusPagesMainReads());

        livewire(ConnectionVerifier::class)->call('start');

        expect($connection->refresh()->last_verified_at)->toBeNull();
    });

    it('limits the check of the main connection per user', function () {
        statusPagesAdmin();
        Http::fake(statusPagesMainReads());

        for ($i = 0; $i < ConnectionTestLimiter::MAX_ATTEMPTS; $i++) {
            livewire(ConnectionVerifier::class)->call('start')->assertSet('rateLimited', false);
        }

        $sent = count(Http::recorded());

        livewire(ConnectionVerifier::class)
            ->call('start')
            ->assertSet('rateLimited', true)
            ->assertSet('success', false)
            ->assertSee(__('municipality/resources/zgw_connection.actions.verify.result.rate_limited'));

        expect(count(Http::recorded()))->toBe($sent);
    });

    it('refuses the main connection to anyone but a platform administrator', function (Role $role) {
        actingAs(User::factory()->create(['role' => $role]));
        Http::fake();

        livewire(ConnectionVerifier::class)->assertForbidden();

        Http::assertNothingSent();
    })->with(array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::Admin)));
});

it('keeps the detail page and its connection test closed to other roles', function (Role $role) {
    actingAs(User::factory()->create(['role' => $role]));
    Http::fake();

    livewire(ViewIntegration::class, ['integration' => 'selectielijst-api'])->assertForbidden();

    Http::assertNothingSent();
})->with(array_values(array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::Admin)));
