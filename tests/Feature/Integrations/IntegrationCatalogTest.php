<?php

use App\Integrations\DisplayUrl;
use App\Integrations\Integration;
use App\Integrations\IntegrationCatalog;
use App\Models\MunicipalityZgwConnection;
use Illuminate\Support\Facades\Config;

covers(
    IntegrationCatalog::class,
    Integration::class,
    DisplayUrl::class,
);

function catalogIntegrations(): array
{
    return app(IntegrationCatalog::class)->all();
}

it('reads only config keys that exist', function () {
    $missing = [];

    foreach (catalogIntegrations() as $integration) {
        foreach ($integration->configKeys() as $key) {
            if (! Config::has($key)) {
                $missing[] = "{$integration->key}: {$key}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('links only to https documentation', function () {
    foreach (catalogIntegrations() as $integration) {
        foreach ($integration->documentation as $url) {
            expect(filter_var($url, FILTER_VALIDATE_URL))->not->toBeFalse()
                ->and(parse_url($url, PHP_URL_SCHEME))->toBe('https', "{$integration->key}: {$url}");
        }
    }
});

it('has a name, an explanation and labels for every integration', function () {
    foreach (catalogIntegrations() as $key => $integration) {
        expect($integration->key)->toBe($key)
            ->and($integration->name())->not->toStartWith('admin/integrations.')
            ->and($integration->exchange())->not->toBeEmpty();

        foreach (array_keys([...$integration->addressKeys, ...$integration->secretKeys]) as $slug) {
            expect(__("admin/integrations.detail.address_labels.{$slug}"))->not->toStartWith('admin/integrations.');
        }

        foreach (array_keys($integration->documentation) as $slug) {
            expect(__("admin/integrations.detail.documentation_labels.{$slug}"))->not->toStartWith('admin/integrations.');
        }
    }
});

it('maps every ZGW integration to a URL column of a municipality connection', function () {
    $fillable = (new MunicipalityZgwConnection)->getFillable();

    $zgw = array_filter(catalogIntegrations(), fn (Integration $integration): bool => $integration->isZgw());

    expect($zgw)->toHaveCount(5);

    foreach ($zgw as $integration) {
        expect($fillable)->toContain("{$integration->zgwApi}_url")
            ->and(Config::has("zgw.connections.main.urls.{$integration->zgwApi}"))->toBeTrue();
    }
});

it('takes the expected ZGW component version from the configured release', function () {
    $zaken = app(IntegrationCatalog::class)->get('zgw-zaken');

    config(['zgw.connections.main.version' => '1.5']);
    expect($zaken->expectedVersion())->toBe('1.5.1');

    config(['zgw.connections.main.version' => '1.7']);
    expect($zaken->expectedVersion())->toBe('1.7.0')
        ->and($zaken->expectedVersion('1.6'))->toBe('1.6.0')
        ->and($zaken->expectedVersion('9.9'))->toBeNull();
});

it('never classifies a credential config key as a showable address', function () {
    foreach (catalogIntegrations() as $integration) {
        foreach ($integration->addressKeys as $key) {
            expect($key)->not->toMatch('/(secret|token|password|dsn|webhook|api_key)/i');
        }
    }
});

it('exposes no secret value through addresses or secret states', function () {
    $sentinel = 'sentinel-secret-value-7f3a';

    config([
        'services.slack.horizon_webhook_url' => "https://hooks.example.test/services/{$sentinel}",
        'logging.channels.slack.url' => "https://hooks.example.test/services/{$sentinel}",
        'sentry.dsn' => "https://{$sentinel}@sentry.example.test/1",
        'openzaak.objectsapi.api_token' => $sentinel,
        'zgw.connections.main.client_secret' => $sentinel,
        'mail.mailers.smtp.password' => $sentinel,
        // A credential smuggled into a showable address is stripped as well.
        'services.kadaster.base_url' => "https://user:{$sentinel}@kadaster.example.test/api?token={$sentinel}#{$sentinel}",
    ]);

    $exposed = [];

    foreach (catalogIntegrations() as $integration) {
        $exposed[] = json_encode([
            $integration->addresses(),
            $integration->primaryAddress(),
            $integration->secretStates(),
        ], JSON_THROW_ON_ERROR);
    }

    expect(implode("\n", $exposed))->not->toContain($sentinel);

    expect(app(IntegrationCatalog::class)->get('slack')->secretStates())
        ->toBe(['failed_jobs_webhook' => true, 'log_channel_webhook' => true])
        ->and(app(IntegrationCatalog::class)->get('kadaster-bestuurlijke-gebieden')->primaryAddress())
        ->toBe('https://kadaster.example.test/api');
});

it('reduces a configured address to what may be shown', function (?string $value, ?string $expected) {
    expect(DisplayUrl::from($value))->toBe($expected);
})->with([
    'plain url' => ['https://api.example.test/zaken/api/v1/', 'https://api.example.test/zaken/api/v1/'],
    'with port' => ['http://localhost:8000/api', 'http://localhost:8000/api'],
    'user info' => ['https://user:pass@api.example.test/x', 'https://api.example.test/x'],
    'query and fragment' => ['https://api.example.test/x?key=abc#frag', 'https://api.example.test/x'],
    'tile template' => [
        'https://tiles.example.test/wmts/{z}/{x}/{y}.png',
        'https://tiles.example.test/wmts/{z}/{x}/{y}.png',
    ],
    'bare host' => ['smtp.example.test', 'smtp.example.test'],
    'empty' => ['', null],
    'null' => [null, null],
    'not a url' => ['user:pass@', null],
    'backslash before user info' => ['https://host.example.test\\@other.example.test/x', null],
    'control character' => ["https://api.example.test/x\ty", null],
]);

it('knows the incoming notification endpoint', function () {
    $addresses = app(IntegrationCatalog::class)->get('zgw-notificaties-webhook')->addresses();

    expect($addresses['endpoint'])->toBe(route('api.open-notifications.listen'));
});

it('returns null for an unknown integration and throws on get', function () {
    expect(app(IntegrationCatalog::class)->find('does-not-exist'))->toBeNull();

    app(IntegrationCatalog::class)->get('does-not-exist');
})->throws(InvalidArgumentException::class);
