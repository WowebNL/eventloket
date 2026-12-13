<?php

use App\Filament\Shared\Resources\Locations\Schemas\LocationForm;
use App\Services\LocatieserverService;
use App\Support\UrlOrigin;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Component;

covers(
    LocatieserverService::class,
    UrlOrigin::class,
);

it('builds the free search url from the configured base url', function () {
    expect(LocatieserverService::freeSearchUrl())
        ->toBe('https://api.pdok.nl/bzk/locatieserver/search/v3_1/free')
        ->and(LocatieserverService::origin())->toBe('https://api.pdok.nl');

    config(['services.locatieserver.base_url' => 'https://locatieserver.example.test/bzk/locatieserver/']);

    expect(LocatieserverService::freeSearchUrl())
        ->toBe('https://locatieserver.example.test/bzk/locatieserver/search/v3_1/free')
        ->and(LocatieserverService::origin())->toBe('https://locatieserver.example.test');
});

it('looks up the address of a location at the configured Locatieserver', function () {
    config(['services.locatieserver.base_url' => 'https://locatieserver.example.test/bzk/locatieserver']);

    Http::fake([
        'locatieserver.example.test/*' => Http::response([
            'response' => [
                'numFound' => 1,
                'docs' => [[
                    'straatnaam' => 'Voorbeeldstraat',
                    'woonplaatsnaam' => 'Voorbeeldstad',
                ]],
            ],
        ]),
        '*' => Http::response(status: 500),
    ]);

    $values = ['postal_code' => '1234AB', 'house_number' => '1'];
    $set = [];

    $get = Mockery::mock(Get::class);
    $get->shouldReceive('__invoke')->andReturnUsing(fn (string $path) => $values[$path] ?? null);

    $setter = Mockery::mock(Set::class);
    $setter->shouldReceive('__invoke')->andReturnUsing(function (string $path, mixed $state) use (&$set) {
        $set[$path] = $state;

        return $state;
    });

    $method = new ReflectionMethod(LocationForm::class, 'fetchAddressData');
    $method->invoke(null, $get, $setter, Mockery::mock(Component::class));

    Http::assertSent(fn (Request $request): bool => str_starts_with(
        $request->url(),
        'https://locatieserver.example.test/bzk/locatieserver/search/v3_1/free?',
    ));

    expect($set)->toMatchArray([
        'street_name' => 'Voorbeeldstraat',
        'city_name' => 'Voorbeeldstad',
    ]);
});

it('derives an origin only from a url with scheme and host', function (string $url, string $expected) {
    expect(UrlOrigin::of($url))->toBe($expected);
})->with([
    ['https://api.example.test/path', 'https://api.example.test'],
    ['http://localhost:8080/x', 'http://localhost:8080'],
    ['not a url', ''],
    ['//no-scheme.example.test/x', ''],
    ['https://[::1]:8443/x', 'https://[::1]:8443'],
    'injected directive' => ['https://a.test; frame-ancestors *', ''],
    'space and wildcard' => ['https://a.test *', ''],
    'wildcard host' => ['https://*', ''],
    'wildcard subdomain' => ['https://*.a.test', ''],
    'tab in host' => ["https://a.test\tb", ''],
    'other scheme' => ['ftp://a.test', ''],
    'javascript scheme' => ['javascript://a.test', ''],
]);
