<?php

use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\ZgwHttpFake;

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');

    $this->organiser = User::factory()->create(['role' => Role::Organiser]);

    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin]);

    $this->zaaktype = Zaaktype::factory()->create([
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);
});

/**
 * Builds a zaak whose single document has an extensionless bestandsnaam,
 * mirroring the broken documents that already exist in production.
 */
function fakeZaakWithExtensionlessDocument(string $bestandsnaam, string $formaat): array
{
    $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();
    $documentUrl = ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobject/no-ext';
    // The client's download() targets the canonical /enkelvoudiginformatieobjecten/{uuid}/download
    // endpoint (plural), not the resource's inhoud URL.
    $downloadUrl = ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten/no-ext/download';

    Http::fake([
        ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response(ZgwHttpFake::envelope([
            [
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/1',
                'zaak' => $zgwZaakUrl,
                'informatieobject' => $documentUrl,
            ],
        ]), 200),
        $documentUrl => Http::response([
            'url' => $documentUrl,
            'uuid' => 'no-ext',
            'identificatie' => 'DOC-NOEXT',
            'creatiedatum' => now()->format('Y-m-d'),
            'titel' => 'Extensieloos document',
            'vertrouwelijkheidaanduiding' => DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            'auteur' => 'Test',
            'versie' => 1,
            'bestandsnaam' => $bestandsnaam,
            'inhoud' => $downloadUrl,
            'beschrijving' => '',
            'informatieobjecttype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
            'formaat' => $formaat,
            'locked' => false,
        ], 200),
        $downloadUrl.'*' => Http::response('%PDF-1.4 raw pdf bytes', 200),
    ]);

    return [$zgwZaakUrl, $documentUrl];
}

test('view appends a derived extension to the filename and sets the content type', function () {
    fakeZaakWithExtensionlessDocument('Vergunningaanvraag', 'application/pdf');

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'no-ext',
        'type' => 'view',
    ]));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf');
    expect($response->headers->get('Content-Disposition'))
        ->toContain('inline')
        ->toContain('Vergunningaanvraag.pdf');
});

test('download serves an extensionless document as an attachment with extension', function () {
    fakeZaakWithExtensionlessDocument('Vergunningaanvraag', 'application/pdf');

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'no-ext',
        'type' => 'download',
    ]));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))
        ->toContain('attachment')
        ->toContain('Vergunningaanvraag.pdf');
});

test('a filename with non-ascii characters keeps the utf-8 name and gets an ascii fallback', function () {
    fakeZaakWithExtensionlessDocument('Vergunning Café Zürich.pdf', 'application/pdf');

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'no-ext',
        'type' => 'download',
    ]));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))
        ->toContain('attachment')
        // ASCII fallback for legacy clients (ö/é transliterated).
        ->toContain('filename="Vergunning Cafe Zurich.pdf"')
        // RFC 6266 UTF-8 name preserves the original characters for modern browsers.
        ->toContain("filename*=utf-8''Vergunning%20Caf%C3%A9%20Z%C3%BCrich.pdf");
});

test('a fully non-ascii filename falls back to a neutral document name', function () {
    // Empty formaat means no extension is reconstructed, so the bestandsnaam is
    // used as-is. Transliterating "日本語" yields nothing, exercising the default.
    fakeZaakWithExtensionlessDocument('日本語', '');

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'no-ext',
        'type' => 'download',
    ]));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))
        // A bare token without spaces is emitted unquoted by Symfony.
        ->toContain('filename=document')
        ->toContain("filename*=utf-8''%E6%97%A5%E6%9C%AC%E8%AA%9E");
});

test('requesting an older version fetches and downloads that version by its versie parameter', function () {
    $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();
    $base = ZgwHttpFake::$baseUrl.'/documenten/api/v1';
    $documentUrl = $base.'/enkelvoudiginformatieobject/multi';

    $metadata = function (int $versie, string $bestandsnaam) use ($documentUrl): array {
        return [
            'url' => $documentUrl,
            'uuid' => 'multi',
            'identificatie' => 'DOC-MULTI',
            'creatiedatum' => now()->format('Y-m-d'),
            'titel' => 'Versioned document',
            'vertrouwelijkheidaanduiding' => DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            'auteur' => 'Test',
            'versie' => $versie,
            'bestandsnaam' => $bestandsnaam,
            'inhoud' => $documentUrl.'/download',
            'beschrijving' => '',
            'informatieobjecttype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
            'formaat' => 'application/pdf',
            'locked' => false,
        ];
    };

    Http::fake([
        ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response(ZgwHttpFake::envelope([
            [
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/1',
                'zaak' => $zgwZaakUrl,
                'informatieobject' => $documentUrl,
            ],
        ]), 200),
        // Version-specific metadata (show) and binary (download) hit the plural endpoint with ?versie=.
        $base.'/enkelvoudiginformatieobjecten/multi/download*' => Http::response('%PDF-1.4 version one bytes', 200),
        $base.'/enkelvoudiginformatieobjecten/multi*' => Http::response($metadata(1, 'Vergunning v1.pdf'), 200),
        // The current version metadata used to build $zaak->documenten.
        $documentUrl => Http::response($metadata(2, 'Vergunning v2.pdf'), 200),
    ]);

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'multi',
        'type' => 'download',
        'version' => 1,
    ]));

    $response->assertOk();
    expect($response->getContent())->toBe('%PDF-1.4 version one bytes');
    // The download requested version 1, not the current version 2.
    Http::assertSent(fn ($request) => str_contains($request->url(), '/enkelvoudiginformatieobjecten/multi/download')
        && str_contains($request->url(), 'versie=1'));
});

test('an untrusted or empty formaat is served as octet-stream without inventing an extension', function () {
    fakeZaakWithExtensionlessDocument('Vergunningaanvraag', '');

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'no-ext',
        'type' => 'view',
    ]));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('application/octet-stream');
    expect($response->headers->get('Content-Disposition'))
        ->toContain('Vergunningaanvraag')
        ->not->toContain('Vergunningaanvraag.');
});

/**
 * Opens the single document of a fresh zaak the way "Bekijken" or the
 * download button does.
 */
function openSingleDocument(string $bestandsnaam, string $formaat, string $type): TestResponse
{
    fakeZaakWithExtensionlessDocument($bestandsnaam, $formaat);

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => test()->zaaktype->id,
        'organisation_id' => test()->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    test()->actingAs(test()->organiser);

    return test()->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'no-ext',
        'type' => $type,
    ]));
}

test('a document response carries the policy for uploaded files instead of the page policy', function (string $type) {
    $response = openSingleDocument('rapport.pdf', 'application/pdf', $type);

    $response->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('Content-Security-Policy', SecurityHeaders::STORED_FILE_CSP);
    expect($response->headers->get('Content-Security-Policy'))
        ->toContain('sandbox')
        ->toContain("default-src 'none'")
        ->not->toContain('script-src');
})->with(['view', 'download']);

test('viewing a pdf or a raster image opens it inline', function (string $bestandsnaam, string $formaat) {
    $response = openSingleDocument($bestandsnaam, $formaat, 'view');

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain($formaat)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline');
})->with([
    'pdf' => ['rapport.pdf', 'application/pdf'],
    'png' => ['foto.png', 'image/png'],
    'jpeg' => ['foto.jpg', 'image/jpeg'],
]);

test('viewing any other allowed type offers it as a download', function () {
    $response = openSingleDocument('notitie.txt', 'text/plain', 'view');

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/plain')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->toContain('notitie.txt');
});

test('an svg document stored earlier is still served, as a binary download', function (string $type) {
    $response = openSingleDocument('tekening.svg', 'image/svg+xml', $type);

    $response->assertOk();
    $response->assertHeader('Content-Security-Policy', SecurityHeaders::STORED_FILE_CSP);
    expect($response->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->toContain('tekening.svg');
})->with(['view', 'download']);

test('an unknown document gives a not found page, not a download', function () {
    fakeZaakWithExtensionlessDocument('rapport.pdf', 'application/pdf');

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->actingAs($this->organiser);

    $response = $this->get(route('zaak.documents.view', [
        'zaak' => $zaak->id,
        'documentuuid' => 'unknown-document',
        'type' => 'view',
    ]));

    $response->assertNotFound();
    $response->assertHeader('Content-Security-Policy', SecurityHeaders::STORED_FILE_CSP);
    expect((string) $response->headers->get('Content-Disposition'))->not->toContain('attachment');
});
