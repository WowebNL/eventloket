<?php

use App\Services\Archiving\SelectielijstLookup;
use App\ValueObjects\Archiving\SelectielijstReference;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const SELECTIELIJST_BASE = 'https://selectielijst.openzaak.nl/api/v1/';
const SELECTIELIJST_RESULTAAT = SELECTIELIJST_BASE.'resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829';
const SELECTIELIJST_OTHER_RESULTAAT = SELECTIELIJST_BASE.'resultaten/0f3b5c1d-7a8e-4f2b-9c6d-1e2f3a4b5c6d';
const SELECTIELIJST_PROCESTYPE = SELECTIELIJST_BASE.'procestypen/e1b73b12-b2f6-4c4e-8929-94f84dd2a57d';

function selectielijstResultaat(array $overrides = []): array
{
    return array_merge([
        'url' => SELECTIELIJST_RESULTAAT,
        'procesType' => SELECTIELIJST_PROCESTYPE,
        'nummer' => 1,
        'volledigNummer' => '11.1',
        'naam' => 'Verleend',
        'waardering' => 'vernietigen',
        'bewaartermijn' => 'P10Y',
    ], $overrides);
}

function selectielijstProcestype(array $overrides = []): array
{
    return array_merge([
        'url' => SELECTIELIJST_PROCESTYPE,
        'nummer' => 11,
        'jaar' => 2020,
        'naam' => 'Verlenen vergunning',
    ], $overrides);
}

beforeEach(function () {
    config()->set('services.selectielijst.base_url', SELECTIELIJST_BASE);
});

test('a selectielijst class resolves to its number, name and procestype', function () {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response(selectielijstResultaat()),
        SELECTIELIJST_PROCESTYPE => Http::response(selectielijstProcestype()),
    ]);

    $reference = app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT);

    expect($reference)->toBeInstanceOf(SelectielijstReference::class)
        ->and($reference->resultaatNummer)->toBe('11.1')
        ->and($reference->resultaatNaam)->toBe('Verleend')
        ->and($reference->procestypeNummer)->toBe(11)
        ->and($reference->procestypeNaam)->toBe('Verlenen vergunning')
        ->and($reference->procestypeJaar)->toBe(2020);

    Http::assertSent(fn (Request $request) => $request->url() === SELECTIELIJST_RESULTAAT
        && $request->hasHeader('Accept', 'application/json'));
});

test('each url is requested once and then served from the cache', function () {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response(selectielijstResultaat()),
        SELECTIELIJST_OTHER_RESULTAAT => Http::response(selectielijstResultaat(['url' => SELECTIELIJST_OTHER_RESULTAAT, 'volledigNummer' => '11.2', 'naam' => 'Geweigerd'])),
        SELECTIELIJST_PROCESTYPE => Http::response(selectielijstProcestype()),
    ]);

    $lookup = app(SelectielijstLookup::class);
    $lookup->resolve(SELECTIELIJST_RESULTAAT);
    $lookup->resolve(SELECTIELIJST_RESULTAAT);
    $other = $lookup->resolve(SELECTIELIJST_OTHER_RESULTAAT);

    // A new instance, as in a later request, reads from the cache.
    $again = app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT);

    expect($other->resultaatNummer)->toBe('11.2')
        ->and($other->procestypeNaam)->toBe('Verlenen vergunning')
        ->and($again->resultaatNummer)->toBe('11.1');

    // Two resultaten and the procestype they share.
    Http::assertSentCount(3);
});

test('no url gives no reference and no request', function (?string $url) {
    Http::fake();

    expect(app(SelectielijstLookup::class)->resolve($url))->toBeNull();

    Http::assertNothingSent();
})->with([
    'null' => [null],
    'empty' => [''],
]);

test('a url outside the selectielijst api is never requested', function (string $url) {
    Http::fake();
    Log::spy();

    expect(app(SelectielijstLookup::class)->resolve($url))->toBeNull();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => $context['reason'] === 'unexpected_url');
})->with([
    'other host' => ['https://internal.example.com/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'host as a suffix' => ['https://selectielijst.openzaak.nl.example.com/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'plain http' => ['http://selectielijst.openzaak.nl/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'other port' => ['https://selectielijst.openzaak.nl:8443/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'userinfo' => ['https://user@selectielijst.openzaak.nl/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'query string' => ['https://selectielijst.openzaak.nl/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829?redirect=https://example.com'],
    'path traversal' => ['https://selectielijst.openzaak.nl/api/v1/resultaten/../../admin/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'other resource' => ['https://selectielijst.openzaak.nl/api/v1/procestypen/cc5ae4e3-a9e6-4386-bcee-46be4986a829'],
    'not a uuid' => ['https://selectielijst.openzaak.nl/api/v1/resultaten/abc'],
    'trailing newline' => ["https://selectielijst.openzaak.nl/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829\n"],
    'not a url' => ['selectielijst'],
]);

test('the selectielijst host is configurable', function () {
    config()->set('services.selectielijst.base_url', 'https://selectielijst.example.com/api/v1');

    $url = 'https://selectielijst.example.com/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829';

    Http::fake([
        $url => Http::response(selectielijstResultaat(['url' => $url, 'procesType' => null])),
    ]);

    $lookup = app(SelectielijstLookup::class);

    expect($lookup->resolve($url)?->resultaatNummer)->toBe('11.1')
        ->and($lookup->resolve(SELECTIELIJST_RESULTAAT))->toBeNull();

    Http::assertSentCount(1);
});

test('a procestype url outside the selectielijst api is not followed', function () {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response(selectielijstResultaat(['procesType' => 'https://internal.example.com/api/v1/procestypen/e1b73b12-b2f6-4c4e-8929-94f84dd2a57d'])),
    ]);

    $reference = app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT);

    expect($reference->resultaatNummer)->toBe('11.1')
        ->and($reference->procestypeNummer)->toBeNull()
        ->and($reference->procestypeNaam)->toBeNull();

    Http::assertSentCount(1);
});

test('a redirect is not followed', function () {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response('', 302, ['Location' => 'https://internal.example.com/']),
        '*' => Http::response(selectielijstResultaat()),
    ]);

    expect(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT))->toBeNull();

    Http::assertSentCount(1);
});

test('an error response gives no reference, and is logged and retried only after a while', function () {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response(['detail' => 'Server error'], 500),
    ]);
    Log::spy();

    expect(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT))->toBeNull()
        ->and(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT))->toBeNull();

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => $context['reason'] === 'status_500');

    $this->travel(11)->minutes();

    expect(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT))->toBeNull();

    Http::assertSentCount(2);
});

test('a timeout gives no reference and the other lookups of the batch do not wait again', function () {
    $attempts = 0;

    Http::fake(function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('cURL error 28: Operation timed out');
    });
    Log::spy();

    $lookup = app(SelectielijstLookup::class);

    expect($lookup->resolve(SELECTIELIJST_RESULTAAT))->toBeNull()
        ->and($lookup->resolve(SELECTIELIJST_OTHER_RESULTAAT))->toBeNull()
        ->and($attempts)->toBe(1);

    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => $context['reason'] === 'unreachable');
});

test('a response with an unexpected shape gives no reference', function (mixed $body) {
    Http::fake([
        SELECTIELIJST_RESULTAAT => is_string($body)
            ? Http::response($body, 200, ['Content-Type' => 'text/html'])
            : Http::response($body),
    ]);
    Log::spy();

    expect(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT))->toBeNull();

    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => $context['reason'] === 'unexpected_response');
})->with([
    'html page' => ['<html><body>Maintenance</body></html>'],
    'empty object' => [[]],
    'missing number' => [selectielijstResultaat(['volledigNummer' => null])],
    'number that is not a number' => [selectielijstResultaat(['volledigNummer' => '<script>'])],
    'number as an integer' => [selectielijstResultaat(['volledigNummer' => 11])],
    'missing name' => [selectielijstResultaat(['naam' => ''])],
    'name that is not a string' => [selectielijstResultaat(['naam' => ['Verleend']])],
    'name that does not fit' => [selectielijstResultaat(['naam' => str_repeat('x', 256)])],
]);

test('a procestype that cannot be read still gives the resultaat', function (mixed $procestypeResponse) {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response(selectielijstResultaat()),
        SELECTIELIJST_PROCESTYPE => $procestypeResponse,
    ]);

    $reference = app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT);

    expect($reference->resultaatNummer)->toBe('11.1')
        ->and($reference->resultaatNaam)->toBe('Verleend')
        ->and($reference->procestypeNummer)->toBeNull()
        ->and($reference->procestypeNaam)->toBeNull()
        ->and($reference->procestypeJaar)->toBeNull();
})->with([
    'not found' => fn () => Http::response(['detail' => 'Not found'], 404),
    'number as a string' => fn () => Http::response(selectielijstProcestype(['nummer' => '11'])),
    'missing name' => fn () => Http::response(selectielijstProcestype(['naam' => null])),
    'missing year' => fn () => Http::response(selectielijstProcestype(['jaar' => null])),
    'year as a string' => fn () => Http::response(selectielijstProcestype(['jaar' => '2020'])),
    'implausible year' => fn () => Http::response(selectielijstProcestype(['jaar' => 20])),
]);

test('a failing cache store does not stop the lookup from returning', function () {
    Http::fake();
    Log::spy();

    $store = Mockery::mock(Repository::class);
    $store->shouldReceive('get')->andThrow(new RuntimeException('Cache store unavailable'));
    Cache::swap($store);

    expect(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT))->toBeNull();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once();
});

test('a refused url does not keep the same url from being looked up as the other type', function () {
    Http::fake([
        SELECTIELIJST_RESULTAAT => Http::response(selectielijstResultaat()),
        SELECTIELIJST_PROCESTYPE => Http::response(selectielijstProcestype()),
    ]);

    // A procestype URL where a resultaat is expected is refused...
    expect(app(SelectielijstLookup::class)->resolve(SELECTIELIJST_PROCESTYPE))->toBeNull();

    // ...and that refusal does not stick to the URL when it is later looked
    // up as what it is.
    $reference = app(SelectielijstLookup::class)->resolve(SELECTIELIJST_RESULTAAT);

    expect($reference->procestypeNummer)->toBe(11)
        ->and($reference->procestypeNaam)->toBe('Verlenen vergunning');
});

test('a refused url is neither read from nor written to the cache', function () {
    Http::fake();
    Cache::spy();

    expect(app(SelectielijstLookup::class)->resolve('https://internal.example.com/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829'))->toBeNull();

    Cache::shouldNotHaveReceived('get');
    Cache::shouldNotHaveReceived('put');
    Http::assertNothingSent();
});
