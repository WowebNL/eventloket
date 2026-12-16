<?php

declare(strict_types=1);

use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Enums\ThreadType;
use App\Jobs\Zaak\UploadDocumentsJob;
use App\Jobs\ZaakStatusNotificationReceived;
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
use App\ValueObjects\OpenNotification;
use App\ValueObjects\ZGW\Informatieobject;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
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

/**
 * Fake the document store and the link to the zaak. The document is
 * created at a url whose uuid differs from the uuid in the response body,
 * so a removal can be checked to use the url. The link answers with
 * $linkStatus; the link lookup answers per $linkLookup: 'exists' returns
 * the link of this document, 'other' only the link of another document,
 * 'none' no links and 'error' a 500. A DELETE answers with $deleteStatus.
 */
function fakeDocumentLink(int $linkStatus, string $linkLookup = 'none', int $deleteStatus = 204): void
{
    ZgwHttpFake::fakeSingleZaak();

    Http::fake(function (Request $request) use ($linkStatus, $linkLookup, $deleteStatus) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (str_contains($path, '/documenten/api/v1/enkelvoudiginformatieobjecten')) {
            if ($request->method() === 'DELETE') {
                return Http::response($deleteStatus === 204 ? null : ['code' => 'error'], $deleteStatus);
            }

            return Http::response([
                ...closedZaakDocumentResponse('body-uuid'),
                'url' => ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten/url-uuid',
            ], 201);
        }

        if (str_ends_with($path, '/zaken/api/v1/zaakinformatieobjecten')) {
            if ($request->method() === 'GET') {
                if ($linkLookup === 'error') {
                    return Http::response(['code' => 'error'], 500);
                }

                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return Http::response(match ($linkLookup) {
                    'exists' => [[
                        'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio-1',
                        'zaak' => $query['zaak'] ?? '',
                        'informatieobject' => $query['informatieobject'] ?? '',
                    ]],
                    'other' => [[
                        'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio-2',
                        'zaak' => $query['zaak'] ?? '',
                        'informatieobject' => ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten/other-uuid',
                    ]],
                    default => [],
                }, 200);
            }

            return $linkStatus === 201
                ? Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio-1'], 201)
                : Http::response(['code' => 'error'], $linkStatus);
        }

        return null;
    });
}

function documentDeletesSent(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')->count();
}

function documentCreatesSent(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten'))->count();
}

function linkLookupsSent(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'GET'
        && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/zaken/api/v1/zaakinformatieobjecten'))->count();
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
            ->assertActionVisible('attach')
            ->assertSee('Bestand bijvoegen');
    });

    test('is hidden on a closed zaak and cannot be opened', function () {
        closeZaak($this->zaak);

        // Fresh, because creating the thread already loaded its zaak.
        livewire(MessageForm::class, ['thread' => $this->thread->fresh()])
            ->assertActionHidden('attach')
            // Not only hidden as an action, also not rendered in the form.
            ->assertDontSee('Bestand bijvoegen')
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

    test('removes the created document by the uuid from its url and stops when the zaak refuses the link', function (int $status) {
        Exceptions::fake();
        fakeDocumentLink(linkStatus: $status);

        $job = (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->withFakeQueueInteractions();

        $job->handle();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten/url-uuid'));
        expect(documentDeletesSent())->toBe(1)
            ->and(documentCreatesSent())->toBe(1)
            // A refused link was certainly not created: nothing to look up.
            ->and(linkLookupsSent())->toBe(0);
        // A refusal gets the same answer on every attempt, and every attempt
        // would create the document again first, so the job fails for good.
        $job->assertFailedWith(ApiRequestException::class);
        Exceptions::assertReported(fn (ApiRequestException $e): bool => $e->getResponse()->status() === $status);
        // Nothing will send the upload any more.
        Storage::assertMissing('documents/file.pdf');
    })->with([400, 403]);

    test('stops without a retry when the documents API refuses the document', function () {
        Exceptions::fake();
        ZgwHttpFake::fakeSingleZaak();
        Http::fake([
            ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten*' => Http::response(['code' => 'permission_denied'], 403),
        ]);

        $job = (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->withFakeQueueInteractions();

        $job->handle();

        expect(documentCreatesSent())->toBe(1);
        $job->assertFailedWith(ApiRequestException::class);
        Storage::assertMissing('documents/file.pdf');
    });

    test('stops without a retry but keeps the stored upload when the refusal is about the connection or the address', function (int $status) {
        Exceptions::fake();
        ZgwHttpFake::fakeSingleZaak();
        Http::fake([
            ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten*' => Http::response(['code' => 'refused'], $status),
        ]);

        $job = (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->withFakeQueueInteractions();

        $job->handle();

        expect(documentCreatesSent())->toBe(1);
        $job->assertFailed();
        Exceptions::assertReported(fn (ApiRequestException $e): bool => $e->getResponse()->status() === $status);
        // The files themselves were not refused: once the connection is
        // fixed they can still be sent.
        Storage::assertExists('documents/file.pdf');
    })->with([401, 404]);

    test('leaves a documents API that is down to the retries', function () {
        ZgwHttpFake::fakeSingleZaak();
        Http::fake([
            ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten*' => Http::response(['code' => 'error'], 503),
        ]);

        $job = (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->withFakeQueueInteractions();

        expect(fn () => $job->handle())->toThrow(ApiRequestException::class);

        $job->assertNotFailed();
        Storage::assertExists('documents/file.pdf');
    });

    test('keeps the documents uploaded before a refusal and drops the uploads after it', function () {
        Exceptions::fake();
        Storage::put('documents/second.pdf', '%PDF-1.4 second');
        Storage::put('documents/third.pdf', '%PDF-1.4 third');
        $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();

        Http::fake([
            ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobjecten*' => Http::sequence()
                ->push(closedZaakDocumentResponse('first-uuid'), 201)
                ->push(['code' => 'permission_denied'], 403),
            ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response(['url' => '', 'zaak' => $zgwZaakUrl, 'informatieobject' => ''], 201),
        ]);

        $files = [
            ...$this->files,
            ['path' => 'documents/second.pdf', 'titel' => 'Tweede', 'original_name' => 'second.pdf', 'informatieobjecttype' => $this->files[0]['informatieobjecttype']],
            ['path' => 'documents/third.pdf', 'titel' => 'Derde', 'original_name' => 'third.pdf', 'informatieobjecttype' => $this->files[0]['informatieobjecttype']],
        ];

        $job = (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->withFakeQueueInteractions();

        $job->handle();

        // The first document was created and linked, the second refused, the
        // third not tried.
        expect(documentCreatesSent())->toBe(2)
            ->and(Activity::where('log_name', 'document')->where('event', 'created')
                ->where('properties->document_uuid', 'first-uuid')->exists())->toBeTrue();
        $job->assertFailed();
        Storage::assertMissing('documents/file.pdf');
        Storage::assertMissing('documents/second.pdf');
        Storage::assertMissing('documents/third.pdf');
    });

    test('counts a link that timed out but exists as uploaded', function () {
        fakeDocumentLink(linkStatus: 504, linkLookup: 'exists');

        (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->handle();

        expect(documentDeletesSent())->toBe(0)
            ->and(Activity::where('log_name', 'document')->where('event', 'created')
                ->where('properties->document_uuid', 'body-uuid')->exists())->toBeTrue();
        Storage::assertMissing('documents/file.pdf');
    });

    test('removes the document when a link that timed out does not exist', function (string $linkLookup) {
        fakeDocumentLink(linkStatus: 504, linkLookup: $linkLookup);

        $job = new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        );

        expect(fn () => $job->handle())->toThrow(ApiRequestException::class);

        // A lookup that only returns the link of another document (a backend
        // that ignores the filter) does not count as the link of this one.
        expect(documentDeletesSent())->toBe(1);
        Storage::assertExists('documents/file.pdf');
    })->with(['none', 'other']);

    test('keeps the document when it cannot tell whether a link that timed out exists', function () {
        fakeDocumentLink(linkStatus: 504, linkLookup: 'error');

        $job = new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        );

        expect(fn () => $job->handle())->toThrow(ApiRequestException::class);

        // Removing it could break a link the zaak already has.
        expect(documentDeletesSent())->toBe(0);
        Storage::assertExists('documents/file.pdf');
    });

    test('fails with the refusal of the link when removing the document fails', function () {
        Exceptions::fake();
        fakeDocumentLink(linkStatus: 400, deleteStatus: 500);

        $job = (new UploadDocumentsJob(
            zaak: $this->zaak,
            files: $this->files,
            vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
            userId: $this->reviewer->id,
        ))->withFakeQueueInteractions();

        $job->handle();

        $job->assertFailedWith(fn (ApiRequestException $e): bool => $e->getResponse()->status() === 400);
        expect(documentDeletesSent())->toBe(1);
        // The failed removal is reported, apart from the error of the link.
        Exceptions::assertReported(fn (ApiRequestException $e): bool => $e->getResponse()->status() === 500);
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

function fakeZaakWithFinalStatus(?string $resultaat): void
{
    $expand = [
        'status' => [
            'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/statussen/2',
            '_expand' => [
                'statustype' => [
                    'url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/statustypen/9',
                    'omschrijving' => 'Afgehandeld',
                ],
            ],
        ],
    ];

    if ($resultaat !== null) {
        $expand['resultaat'] = [
            'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/resultaten/1',
            'resultaattype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen/1',
            'toelichting' => '',
            '_expand' => [
                'resultaattype' => [
                    'url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen/1',
                    'omschrijving' => $resultaat,
                ],
            ],
        ];
    }

    ZgwHttpFake::fakeSingleZaak('1', ['_expand' => $expand]);
}

function receiveFinalStatusNotification(): void
{
    (new ZaakStatusNotificationReceived(new OpenNotification(
        actie: 'create',
        kanaal: 'zaken',
        resource: 'status',
        hoofdObject: ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
        resourceUrl: ZgwHttpFake::$baseUrl.'/zaken/api/v1/statussen/2',
        aanmaakdatum: now()->toIso8601String(),
    )))->handle();
}

/**
 * The blockade rests on the resultaat in the reference data. When a zaak is
 * closed in the zaaksysteem, the notification of its final status refreshes
 * that reference data, and the resultaat recorded before the final status
 * comes along with it.
 */
describe('the final status notification', function () {
    beforeEach(function () {
        Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
        NotificationFacade::fake();
    });

    test('closes the zaak when the zaaksysteem recorded a resultaat', function () {
        fakeZaakWithFinalStatus('Verleend');
        expect($this->zaak->isClosed())->toBeFalse();

        receiveFinalStatusNotification();

        $zaak = $this->zaak->fresh();
        expect($zaak->reference_data->resultaat)->toBe('Verleend')
            ->and($zaak->reference_data->status_name)->toBe('Afgehandeld')
            ->and($zaak->isClosed())->toBeTrue()
            ->and($this->organiser->can('uploadDocument', $zaak))->toBeFalse();
    });

    test('leaves the zaak open when no resultaat is recorded', function () {
        fakeZaakWithFinalStatus(null);

        receiveFinalStatusNotification();

        $zaak = $this->zaak->fresh();
        expect($zaak->reference_data->status_name)->toBe('Afgehandeld')
            ->and($zaak->isClosed())->toBeFalse();
    });
});
