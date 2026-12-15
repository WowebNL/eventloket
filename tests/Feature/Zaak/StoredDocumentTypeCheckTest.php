<?php

use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Filament\Shared\Resources\Zaken\Actions\NewDocumentVersionAction;
use App\Filament\Shared\Resources\Zaken\Actions\UploadDocumentAction;
use App\Jobs\Zaak\UploadDocumentsJob;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Fakes\ZgwHttpFake;

/**
 * The zaak document path checks the stored upload a second time, on its bytes,
 * before anything is sent to the Documenten API: the same check as the job
 * that sends the attachments of the event form.
 */
beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Storage::fake('local');

    $this->organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin]);
    $this->zaaktype = Zaaktype::factory()->create([
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);
    $this->documentTypeUrl = ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1';
});

function storedTypeCheckSvg(): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="green"/></svg>';
}

test('the upload job sends a fitting pdf and skips an svg and a pdf name on plain text', function () {
    Storage::put('documents/rapport.pdf', "%PDF-1.4\n%%EOF\n");
    Storage::put('documents/tekening.svg', storedTypeCheckSvg());
    Storage::put('documents/notulen.pdf', "plain words\n");

    $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();

    Http::fake([
        ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktype-informatieobjecttypen*' => Http::response(ZgwHttpFake::envelope([
            [
                'url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktype-informatieobjecttypen/1',
                'zaaktype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
                'informatieobjecttype' => $this->documentTypeUrl,
            ],
        ]), 200),
        $this->documentTypeUrl => Http::response([
            'uuid' => '1',
            'url' => $this->documentTypeUrl,
            'omschrijving' => 'Bijlage',
            'vertrouwelijkheidaanduiding' => DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            'zaaktype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
        ], 200),
        ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten*' => Http::response([
            'url' => ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobject/doc-1',
            'uuid' => 'doc-1',
            'identificatie' => 'DOC-1',
            'titel' => 'Rapport',
            'vertrouwelijkheidaanduiding' => DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            'auteur' => $this->organiser->name,
            'versie' => 1,
            'bestandsnaam' => 'rapport.pdf',
            'inhoud' => '',
            'beschrijving' => '',
            'formaat' => 'application/pdf',
            'locked' => false,
            'bestandsgrootte' => 0,
            'creatiedatum' => now()->format('Y-m-d'),
            'wijzigingsdatum' => now()->toIso8601String(),
            'informatieobjecttype' => $this->documentTypeUrl,
            'indicatieGebruiksrecht' => false,
        ], 201),
        ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response([
            'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/1',
            'zaak' => $zgwZaakUrl,
            'informatieobject' => '',
        ], 201),
    ]);

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => $zgwZaakUrl,
    ]);

    $file = fn (string $name): array => [
        'path' => "documents/{$name}",
        'titel' => $name,
        'original_name' => $name,
        'informatieobjecttype' => $this->documentTypeUrl,
    ];

    (new UploadDocumentsJob(
        zaak: $zaak,
        files: [$file('rapport.pdf'), $file('tekening.svg'), $file('notulen.pdf')],
        vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
        userId: $this->organiser->id,
    ))->handle();

    $sentNames = Http::recorded()
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'POST'
            && str_contains($pair[0]->url(), '/enkelvoudiginformatieobjecten'))
        ->map(fn (array $pair): string => (string) ($pair[0]->data()['bestandsnaam'] ?? ''))
        ->values()
        ->all();

    expect($sentNames)->toBe(['rapport.pdf'])
        ->and(Storage::exists('documents/tekening.svg'))->toBeFalse()
        ->and(Storage::exists('documents/notulen.pdf'))->toBeFalse();
});

test('uploading a single stored svg is refused on the upload field before anything is sent', function () {
    Http::fake();
    Storage::put('documents/tekening.svg', storedTypeCheckSvg());
    $this->actingAs($this->organiser);

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    expect(fn () => UploadDocumentAction::uploadDocument([
        'file' => 'documents/tekening.svg',
        'file_name' => 'tekening.svg',
        'titel' => 'Tekening',
    ], $zaak))->toThrow(ValidationException::class);

    Http::assertNothingSent();
    expect(Storage::exists('documents/tekening.svg'))->toBeFalse();
});

test('a new version whose name does not fit its content is refused before anything is sent', function () {
    Http::fake();
    Storage::put('documents/notulen.pdf', "plain words\n");
    $this->actingAs($this->organiser);

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    expect(fn () => NewDocumentVersionAction::createNewDocumentVersion('doc-1', [
        'file' => 'documents/notulen.pdf',
        'file_name' => 'notulen.pdf',
    ], $zaak))->toThrow(ValidationException::class);

    Http::assertNothingSent();
    expect(Storage::exists('documents/notulen.pdf'))->toBeFalse();
});
