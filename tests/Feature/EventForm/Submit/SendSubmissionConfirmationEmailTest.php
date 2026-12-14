<?php

/**
 * Bevestigingsmail na submit. Dit vervangt OF's `send_confirmation_email`-
 * task. De mail moet:
 *
 *   1. Naar het e-mailadres van de organisator-user gaan.
 *   2. Het zaaknummer (`public_id`) in het onderwerp bevatten zodat de
 *      aanvrager de mail later terugvindt.
 *   3. De eerder gegenereerde PDF als bijlage meenemen.
 *   4. Als de organisator geen e-mail heeft: stil overslaan — niet
 *      crashen, niet proberen in het wilde weg een fallback-adres te
 *      gebruiken.
 */

use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Jobs\Submit\SendSubmissionConfirmationEmail;
use App\Jobs\Submit\UploadSubmissionPdfToZGW;
use App\Mail\SubmissionConfirmation;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Services\Zgw\ZaakReadModel;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\ZgwHttpFake;
use Woweb\Zgw\Data\Generated\Catalogi\InformatieObjectTypeData;

uses(RefreshDatabase::class);

function zaakMetOrganisator(?string $email = 'noah@example.net'): Zaak
{
    $municipality = Municipality::factory()->create(['name' => 'Heerlen']);
    $zaaktype = Zaaktype::factory()->create([
        'name' => 'Evenementenvergunning gemeente Heerlen',
        'municipality_id' => $municipality->id,
        'is_active' => true,
    ]);
    $organisation = Organisation::factory()->create(['name' => 'Media Tuin']);
    /** @var OrganiserUser $user */
    $user = User::factory()
        ->state(['role' => Role::Organiser, 'email' => $email])
        ->create();
    $user->organisations()->attach($organisation, ['role' => OrganisationRole::Admin->value]);

    return Zaak::factory()->create([
        'public_id' => 'ZAAK-2026-0000000001',
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $organisation->id,
        'organiser_user_id' => $user->id,
        'reference_data' => new ZaakReferenceData(
            start_evenement: '2026-06-14T14:00:00+02:00',
            eind_evenement: '2026-06-14T18:00:00+02:00',
            registratiedatum: now()->toIso8601String(),
            status_name: 'Ingediend',
            statustype_url: '',
            naam_evenement: 'Buurtfeest Testlaan',
        ),
    ]);
}

test('stuurt bevestigingsmail naar de organisator met PDF als bijlage', function () {
    Mail::fake();
    Storage::fake('local');

    $zaak = zaakMetOrganisator();

    // Simuleer de PDF die `GenerateSubmissionPdf` eerder zou hebben
    // geschreven — anders is er geen bijlage.
    Storage::disk('local')->put(
        "zaken/{$zaak->id}/aanvraagformulier.pdf",
        '%PDF-1.4 fake content'
    );

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertSent(SubmissionConfirmation::class, function (SubmissionConfirmation $mail) use ($zaak) {
        // Naar de organisator:
        $correctEmpfanger = $mail->hasTo('noah@example.net');

        // Subject bevat het zaaknummer:
        $envelope = $mail->envelope();
        $subjectOk = str_contains($envelope->subject, 'ZAAK-2026-0000000001');

        // Bijlage is aanwezig:
        $bijlagen = $mail->attachments();
        $heeftPdfBijlage = count($bijlagen) === 1;

        return $correctEmpfanger && $subjectOk && $heeftPdfBijlage
            && $mail->zaak->is($zaak);
    });
});

test('rendert de bevestigingsmail zonder datumregels als de zaak geen evenementdatums heeft', function () {
    // Een zaaktype hoeft de eigenschappen start_evenement/eind_evenement niet
    // te kennen; de mail moet dan gewoon renderen, zonder de datumregels.
    $zaak = zaakMetOrganisator();
    $zaak->reference_data = new ZaakReferenceData(
        registratiedatum: now()->toIso8601String(),
        status_name: 'Ingediend',
        statustype_url: '',
        naam_evenement: 'Buurtfeest Testlaan',
    );
    $zaak->save();

    // Rendering builds the attachments too; with the PDF on disk that stays a
    // local read instead of a lookup in the Documenten API.
    Http::preventStrayRequests();
    Storage::fake('local');
    Storage::disk('local')->put("zaken/{$zaak->id}/aanvraagformulier.pdf", '%PDF-1.4 fake content');

    $html = (new SubmissionConfirmation($zaak->fresh()))->render();

    expect($html)->toContain('Buurtfeest Testlaan')
        ->and($html)->not->toContain('>Start<')
        ->and($html)->not->toContain('>Einde<');
});

test('zaak zonder gekoppelde organiser-user → mail wordt stil overgeslagen', function () {
    Mail::fake();

    $zaak = zaakMetOrganisator();
    // Simuleer dat de zaak (om welke reden dan ook) geen organiser-user
    // meer heeft. De job moet dan stil blijven, niet crashen of een
    // vreemd fallback-adres gebruiken.
    $zaak->forceFill(['organiser_user_id' => null])->save();
    $zaak = $zaak->fresh(); // loose in-memory relation die nog geladen was

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertNothingSent();
});

test('the mail still carries the PDF when the upload job removed the local copy first', function () {
    // The mail job and the upload job run independently; the upload removes the
    // local PDF once it is in the Documenten API. Run in that order, the mail
    // must take the PDF from the zaak's documents instead of going without.
    Mail::fake();
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => Role::Organiser]));

    $zaak = zaakMetOrganisator();
    $zaak->forceFill(['zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-pdf'])->save();
    $zaak = $zaak->fresh();

    $pdf = '%PDF-1.4 generated submission';
    Storage::disk('local')->put("zaken/{$zaak->id}/aanvraagformulier.pdf", $pdf);

    Cache::put("zaak.{$zaak->id}.openzaak.v2", ZaakReadModel::fromArray([
        'uuid' => 'zaak-pdf',
        'url' => $zaak->zgw_zaak_url,
        'identificatie' => $zaak->public_id,
        'zaaktype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/zt-1',
        'omschrijving' => 'Test',
        'startdatum' => '2026-05-01',
        'registratiedatum' => '2026-05-01',
        'einddatum' => null,
        'einddatumGepland' => null,
        'uiterlijkeEinddatumAfdoening' => null,
        'bronorganisatie' => '820151130',
        'zaakgeometrie' => null,
    ]));
    Cache::put('zaaktype_document_types_v2_'.md5('main|'.ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/zt-1'), collect([
        InformatieObjectTypeData::from([
            'uuid' => 'iot-1',
            'url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/iot-1',
            'omschrijving' => 'Aanvraagformulier',
            'vertrouwelijkheidaanduiding' => 'zaakvertrouwelijk',
        ]),
    ]));

    // A small stand-in for the Documenten API: what the upload stores is what
    // the zaak's document list and the download hand back afterwards.
    $documentUrl = ZgwHttpFake::documentUrl('pdf-1');
    $stored = null;
    Http::fake(function (HttpRequest $request) use ($documentUrl, $zaak, &$stored) {
        $url = $request->url();

        if ($request->method() === 'POST' && str_ends_with($url, '/documenten/api/v1/enkelvoudiginformatieobjecten')) {
            $stored = $request->data();

            return Http::response(ZgwHttpFake::documentBody('pdf-1', [
                'bestandsnaam' => $stored['bestandsnaam'],
                'inhoud' => $documentUrl.'/download',
            ]), 201);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/zaken/api/v1/zaakinformatieobjecten')) {
            return Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio-1'], 201);
        }
        if ($request->method() === 'GET' && str_contains($url, '/zaken/api/v1/zaakinformatieobjecten')) {
            return Http::response(ZgwHttpFake::envelope($stored === null ? [] : [[
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio-1',
                'zaak' => $zaak->zgw_zaak_url,
                'informatieobject' => $documentUrl,
            ]]));
        }
        if ($request->method() === 'GET' && $url === $documentUrl && $stored !== null) {
            return Http::response(ZgwHttpFake::documentBody('pdf-1', [
                'bestandsnaam' => $stored['bestandsnaam'],
                'inhoud' => $documentUrl.'/download',
            ]));
        }
        if ($request->method() === 'GET' && $url === $documentUrl.'/download' && $stored !== null) {
            return Http::response(base64_decode($stored['inhoud']));
        }

        return Http::response(['detail' => 'unexpected request'], 500);
    });

    (new UploadSubmissionPdfToZGW($zaak))->handle();
    expect(Storage::disk('local')->exists("zaken/{$zaak->id}/aanvraagformulier.pdf"))->toBeFalse();

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertSent(SubmissionConfirmation::class, function (SubmissionConfirmation $mail) use ($pdf) {
        $mail->assertHasAttachedData($pdf, 'aanvraagformulier-ZAAK-2026-0000000001.pdf', ['mime' => 'application/pdf']);

        return true;
    });
});

test('the mail goes without an attachment when the zaak holds no PDF at all', function () {
    Mail::fake();
    Storage::fake('local');
    Http::preventStrayRequests();

    $zaak = zaakMetOrganisator();
    $zaak->forceFill(['zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-leeg'])->save();
    $zaak = $zaak->fresh();

    Http::fake([
        ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response(ZgwHttpFake::envelope([])),
    ]);

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertSent(SubmissionConfirmation::class, fn (SubmissionConfirmation $mail) => $mail->attachments() === []);
});

test('the mail goes without an attachment when the uploaded PDF has no content', function () {
    // The Documenten API allows a document without content. The mail must not
    // fail on it, and there is nothing to download.
    Mail::fake();
    Storage::fake('local');
    Http::preventStrayRequests();

    $zaak = zaakMetOrganisator();
    $zaak->forceFill(['zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-zonder-inhoud'])->save();
    $zaak = $zaak->fresh();

    $documentUrl = ZgwHttpFake::documentUrl('pdf-1');
    Http::fake(function (HttpRequest $request) use ($documentUrl, $zaak) {
        $url = $request->url();

        if (str_contains($url, '/zaken/api/v1/zaakinformatieobjecten')) {
            return Http::response(ZgwHttpFake::envelope([[
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio-1',
                'zaak' => $zaak->zgw_zaak_url,
                'informatieobject' => $documentUrl,
            ]]));
        }
        if ($url === $documentUrl) {
            return Http::response(ZgwHttpFake::documentBody('pdf-1', [
                'bestandsnaam' => 'aanvraagformulier.pdf',
                'inhoud' => null,
            ]));
        }

        return Http::response(['detail' => 'unexpected request'], 500);
    });

    activity('document')
        ->event('created')
        ->causedBy($zaak->organiserUser)
        ->performedOn($zaak)
        ->withProperties(['document_uuid' => 'pdf-1', 'filename' => 'aanvraagformulier.pdf', 'titel' => 'Aanvraagformulier', 'source' => 'application_pdf'])
        ->log('created');

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertSent(SubmissionConfirmation::class, fn (SubmissionConfirmation $mail) => $mail->attachments() === []);
    Http::assertNotSent(fn (HttpRequest $request): bool => ! str_contains($request->url(), '/zaken/api/v1/zaakinformatieobjecten')
        && $request->url() !== $documentUrl);
});

/**
 * A zaak whose local PDF is gone, with two documents named like the
 * application PDF in the Documenten API. Returns the zaak.
 */
function zaakMetTweeAanvraagformulieren(): Zaak
{
    $zaak = zaakMetOrganisator();
    $zaak->forceFill(['zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-twee'])->save();

    $documents = [
        // Listed first, same file name, not the one that was uploaded.
        'other-1' => ['content' => 'a document of someone else', 'vertrouwelijkheid' => 'zaakvertrouwelijk'],
        'pdf-1' => ['content' => '%PDF-1.4 the uploaded application', 'vertrouwelijkheid' => 'zaakvertrouwelijk'],
    ];

    Http::fake(function (HttpRequest $request) use ($documents, $zaak) {
        $url = $request->url();

        if (str_contains($url, '/zaken/api/v1/zaakinformatieobjecten')) {
            return Http::response(ZgwHttpFake::envelope(array_map(fn (string $uuid) => [
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/'.$uuid,
                'zaak' => $zaak->zgw_zaak_url,
                'informatieobject' => ZgwHttpFake::documentUrl($uuid),
            ], array_keys($documents))));
        }
        foreach ($documents as $uuid => $document) {
            if ($url === ZgwHttpFake::documentUrl($uuid)) {
                return Http::response(ZgwHttpFake::documentBody($uuid, [
                    'bestandsnaam' => 'aanvraagformulier.pdf',
                    'vertrouwelijkheidaanduiding' => $document['vertrouwelijkheid'],
                    'inhoud' => ZgwHttpFake::documentUrl($uuid).'/download',
                ]));
            }
            if ($url === ZgwHttpFake::documentUrl($uuid).'/download') {
                return Http::response($document['content']);
            }
        }

        return Http::response(['detail' => 'unexpected request'], 500);
    });

    return $zaak->fresh();
}

test('the mail takes the uploaded PDF by its logged uuid, not by its file name', function () {
    Mail::fake();
    Storage::fake('local');
    Http::preventStrayRequests();

    $zaak = zaakMetTweeAanvraagformulieren();

    activity('document')
        ->event('created')
        ->causedBy($zaak->organiserUser)
        ->performedOn($zaak)
        ->withProperties(['document_uuid' => 'pdf-1', 'filename' => 'aanvraagformulier.pdf', 'titel' => 'Aanvraagformulier', 'source' => 'application_pdf'])
        ->log('created');

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertSent(SubmissionConfirmation::class, function (SubmissionConfirmation $mail) {
        $mail->assertHasAttachedData('%PDF-1.4 the uploaded application', 'aanvraagformulier-ZAAK-2026-0000000001.pdf', ['mime' => 'application/pdf']);

        return true;
    });
});

test('without a logged PDF upload the mail does not pick a document by name', function () {
    Mail::fake();
    Storage::fake('local');
    Http::preventStrayRequests();

    $zaak = zaakMetTweeAanvraagformulieren();

    (new SendSubmissionConfirmationEmail($zaak))->handle();

    Mail::assertSent(SubmissionConfirmation::class, fn (SubmissionConfirmation $mail) => $mail->attachments() === []);
});

test('the mail job retries with a backoff', function () {
    $job = new SendSubmissionConfirmationEmail(zaakMetOrganisator());

    expect($job->tries)->toBe(4)
        ->and($job->backoff)->toBe([30, 120, 600]);
});
