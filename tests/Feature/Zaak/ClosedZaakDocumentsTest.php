<?php

declare(strict_types=1);

use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Enums\ThreadType;
use App\Jobs\Zaak\UploadDocumentsJob;
use App\Livewire\Thread\MessageForm;
use App\Livewire\Zaken\ZaakDocumentsTable;
use App\Models\Message;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\Threads\OrganiserThread;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Support\Documents\DocumentVersionAuthorizer;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use App\ValueObjects\ZGW\Informatieobject;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\ZgwHttpFake;
use Woweb\Zgw\Exceptions\ApiRequestException;

use function Pest\Livewire\livewire;

/**
 * A closed zaak (a resultaat has been recorded) takes no new documents and no
 * new versions of its documents, on any route: the documents table, the
 * attach flow of a message, and the queued upload job.
 */
function closeZaak(Zaak $zaak): void
{
    $zaak->reference_data = new ZaakReferenceData(...array_merge($zaak->reference_data->toArray(), ['resultaat' => 'Verleend'])); // @phpstan-ignore assign.propertyReadOnly
    $zaak->save();
}

function closedZaakDocument(string $uuid): Informatieobject
{
    return new Informatieobject(
        uuid: $uuid,
        url: ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten/'.$uuid,
        creatiedatum: now()->toIso8601String(),
        titel: 'Document',
        vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
        auteur: 'Test',
        versie: 1,
        bestandsnaam: 'document.pdf',
        inhoud: 'base64content',
        beschrijving: 'Test beschrijving',
        informatieobjecttype: ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
        formaat: 'application/pdf',
        locked: false,
    );
}

function closedZaakDocumentResponse(string $uuid): array
{
    return [
        'url' => ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten/'.$uuid,
        'uuid' => $uuid,
        'identificatie' => 'DOC-'.$uuid,
        'titel' => 'Document',
        'vertrouwelijkheidaanduiding' => DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
        'auteur' => 'Test',
        'versie' => 1,
        'bestandsnaam' => 'document.pdf',
        'inhoud' => '',
        'beschrijving' => '',
        'formaat' => 'application/pdf',
        'locked' => false,
        'bestandsgrootte' => 0,
        'creatiedatum' => now()->format('Y-m-d'),
        'wijzigingsdatum' => now()->toIso8601String(),
        'informatieobjecttype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
        'indicatieGebruiksrecht' => false,
    ];
}

function isDocumentWrite(Request $request): bool
{
    return str_contains($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten')
        && $request->method() !== 'GET';
}

beforeEach(function () {
    $this->municipality = Municipality::factory()->create();
    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->zaaktype = Zaaktype::factory()->create(['municipality_id' => $this->municipality->id]);

    $this->organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin->value]);

    $this->reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($this->reviewer);

    $this->admin = User::factory()->create(['role' => Role::Admin]);

    $this->zaak = Zaak::factory()->create([
        'organisation_id' => $this->organisation->id,
        'zaaktype_id' => $this->zaaktype->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    // A document the organiser created, so the organiser and the admin may
    // add a version to it while the zaak is open.
    Cache::forever("zaak.{$this->zaak->id}.documenten", collect([closedZaakDocument('own-doc-uuid')]));
    activity('document')
        ->event('created')
        ->causedBy($this->organiser)
        ->performedOn($this->zaak)
        ->withProperties(['document_uuid' => 'own-doc-uuid'])
        ->log('created');
});

test('a zaak is closed once a resultaat is recorded', function () {
    expect($this->zaak->isClosed())->toBeFalse();

    closeZaak($this->zaak);

    expect($this->zaak->fresh()->isClosed())->toBeTrue();
});

test('the upload policy allows an open zaak and refuses a closed zaak for every role', function () {
    expect($this->organiser->can('uploadDocument', $this->zaak))->toBeTrue()
        ->and($this->reviewer->can('uploadDocument', $this->zaak))->toBeTrue()
        ->and($this->admin->can('uploadDocument', $this->zaak))->toBeTrue();

    closeZaak($this->zaak);

    expect($this->organiser->can('uploadDocument', $this->zaak))->toBeFalse()
        ->and($this->reviewer->can('uploadDocument', $this->zaak))->toBeFalse()
        ->and($this->admin->can('uploadDocument', $this->zaak))->toBeFalse();
});

test('a new version is allowed on an open zaak and refused on a closed zaak', function () {
    expect(DocumentVersionAuthorizer::canAddVersion($this->organiser, $this->zaak, 'own-doc-uuid'))->toBeTrue()
        ->and(DocumentVersionAuthorizer::canAddVersion($this->admin, $this->zaak, 'own-doc-uuid'))->toBeTrue();

    closeZaak($this->zaak);

    expect(DocumentVersionAuthorizer::canAddVersion($this->organiser, $this->zaak, 'own-doc-uuid'))->toBeFalse()
        ->and(DocumentVersionAuthorizer::canAddVersion($this->admin, $this->zaak, 'own-doc-uuid'))->toBeFalse();
});

test('the authorizer refuses a closed zaak without asking ZGW for its documents', function () {
    Http::preventStrayRequests();
    Http::fake();
    Cache::forget("zaak.{$this->zaak->id}.documenten");
    closeZaak($this->zaak);

    expect(DocumentVersionAuthorizer::canAddVersion($this->admin, $this->zaak, 'own-doc-uuid'))->toBeFalse();

    Http::assertNothingSent();
});

test('the documents table offers upload and new version on an open zaak', function () {
    ZgwHttpFake::wildcardFake();
    $this->actingAs($this->organiser);

    livewire(ZaakDocumentsTable::class, ['zaak' => $this->zaak])
        ->assertTableActionVisible('upload')
        ->assertTableActionVisible('new-version', 'own-doc-uuid');
});

test('the documents table hides upload and new version on a closed zaak', function () {
    ZgwHttpFake::wildcardFake();
    closeZaak($this->zaak);

    foreach ([$this->organiser, $this->admin] as $user) {
        $this->actingAs($user);

        livewire(ZaakDocumentsTable::class, ['zaak' => $this->zaak])
            ->assertTableActionHidden('upload')
            ->assertTableActionHidden('new-version', 'own-doc-uuid');
    }
});

test('the documents table refuses to open upload or new version on a closed zaak', function () {
    ZgwHttpFake::wildcardFake();
    $this->actingAs($this->admin);

    // On an open zaak both actions open.
    livewire(ZaakDocumentsTable::class, ['zaak' => $this->zaak])
        ->mountTableAction('upload')
        ->assertTableActionMounted('upload');

    closeZaak($this->zaak);

    // A request that tries to open them anyway gets nothing, so nothing can
    // be submitted to the Documenten API either.
    livewire(ZaakDocumentsTable::class, ['zaak' => $this->zaak])
        ->mountTableAction('upload')
        ->assertTableActionNotMounted('upload')
        ->mountTableAction('new-version', 'own-doc-uuid')
        ->assertTableActionNotMounted('new-version')
        ->callMountedAction();

    Http::assertNotSent(fn (Request $request): bool => isDocumentWrite($request));
});

describe('the attach flow of a message', function () {
    beforeEach(function () {
        ZgwHttpFake::wildcardFake();

        $this->thread = OrganiserThread::forceCreate([
            'zaak_id' => $this->zaak->id,
            'type' => ThreadType::Organiser,
            'created_by' => $this->organiser->id,
            'title' => 'Test thread',
        ]);

        Message::forceCreate([
            'thread_id' => $this->thread->id,
            'user_id' => $this->organiser->id,
            'body' => 'Initial message',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('organiser'));
        $this->actingAs($this->organiser);
        Filament::setTenant($this->organisation);
    });

    test('is offered on an open zaak', function () {
        livewire(MessageForm::class, ['thread' => $this->thread])
            ->assertActionVisible('attach');
    });

    test('is hidden on a closed zaak and cannot be opened', function () {
        closeZaak($this->zaak);

        // Fresh, because creating the thread already loaded its zaak.
        livewire(MessageForm::class, ['thread' => $this->thread->fresh()])
            ->assertActionHidden('attach')
            ->mountAction('attach')
            ->assertActionNotMounted('attach')
            ->callMountedAction();

        Http::assertNotSent(fn (Request $request): bool => isDocumentWrite($request));
    });
});

describe('the upload job', function () {
    beforeEach(function () {
        Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
        Storage::fake('local');
        Storage::put('documents/file.pdf', '%PDF-1.4 content');

        $this->files = [[
            'path' => 'documents/file.pdf',
            'titel' => 'Document',
            'original_name' => 'file.pdf',
            'informatieobjecttype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
        ]];
    });

    test('creates nothing for a closed zaak and removes the stored upload', function () {
        Http::preventStrayRequests();
        Http::fake();
        closeZaak($this->zaak);

        (new UploadDocumentsJob(
            zaak: $this->zaak->fresh(),
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->handle();

        Http::assertNothingSent();
        Storage::assertMissing('documents/file.pdf');
    });

    test('removes the created document when the zaak refuses the link', function () {
        ZgwHttpFake::fakeSingleZaak();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten')) {
                return $request->method() === 'DELETE'
                    ? Http::response(null, 204)
                    : Http::response(closedZaakDocumentResponse('unlinked-uuid'), 201);
            }

            if (str_contains($request->url(), '/zaken/api/v1/zaakinformatieobjecten')) {
                return Http::response(['detail' => 'De zaak is afgesloten.'], 400);
            }

            return null;
        });

        $zaak = $this->zaak;

        $job = new UploadDocumentsJob(
            zaak: $zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        );

        // The refusal of the link is passed on, so the job fails and retries.
        expect(fn () => $job->handle())->toThrow(ApiRequestException::class);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten/unlinked-uuid'));
        // The upload stays for the retry, which creates the document again.
        Storage::assertExists('documents/file.pdf');
    });

    test('still uploads and links a document for an open zaak', function () {
        $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();

        Http::fake([
            ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten*' => Http::response(closedZaakDocumentResponse('open-uuid'), 201),
            ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response(['url' => '', 'zaak' => $zgwZaakUrl, 'informatieobject' => ''], 201),
        ]);

        $zaak = $this->zaak;

        (new UploadDocumentsJob(
            zaak: $zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->handle();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten'));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/zaken/api/v1/zaakinformatieobjecten'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
        Storage::assertMissing('documents/file.pdf');
    });
});
