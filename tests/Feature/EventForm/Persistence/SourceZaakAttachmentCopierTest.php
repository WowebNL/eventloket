<?php

declare(strict_types=1);

use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\Role;
use App\Enums\ZaakDocumentAccess;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\State\FormState;
use App\Filament\Organiser\Pages\EventFormDraftsPage;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Jobs\Submit\UploadFormBijlagenToZGW;
use App\Models\Municipality;
use App\Models\MunicipalityZgwConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Services\Zgw\ZaakReadModel;
use App\Support\Uploads\FormUploadFiles;
use App\ValueObjects\ZGW\Informatieobject;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fakes\ZgwHttpFake;
use Woweb\Zgw\Data\Generated\Catalogi\InformatieObjectTypeData;

/**
 * "Repeat application": a concept copied from an earlier zaak gets its own
 * copies of that zaak's attachments, taken from the Documenten API, and is
 * told which files could not be copied.
 */
beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();

    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $this->dir = FormUploadFiles::directoryOf($this->organisation);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);

    $this->pdf = static fn (string $marker): string => "%PDF-1.4\n% {$marker}\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    // Download contents per document uuid; a missing entry fails the download.
    $this->downloads = [];
    $test = $this;
    Http::fake(function (HttpRequest $request) use ($test) {
        if (preg_match('#/enkelvoudiginformatieobject(?:en)?/([^/]+)/download$#', $request->url(), $match) === 1) {
            return array_key_exists($match[1], $test->downloads)
                ? Http::response($test->downloads[$match[1]])
                : Http::response(['detail' => 'unavailable'], 500);
        }

        // Anything else is left to a fake a test adds, or refused as stray.
        return null;
    });
});

/**
 * A document of the source zaak.
 */
function herhaalDocument(string $uuid, string $name, ?int $size = null, string $vertrouwelijkheid = 'zaakvertrouwelijk', ?string $titel = null, bool $withContent = true): Informatieobject
{
    return new Informatieobject(
        uuid: $uuid,
        url: ZgwHttpFake::documentUrl($uuid),
        creatiedatum: '2026-05-01',
        titel: $titel ?? $name,
        vertrouwelijkheidaanduiding: $vertrouwelijkheid,
        auteur: 'Test',
        versie: 1,
        bestandsnaam: $name,
        inhoud: $withContent ? ZgwHttpFake::documentUrl($uuid).'/download' : null,
        beschrijving: '',
        informatieobjecttype: ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
        formaat: 'application/pdf',
        locked: false,
        status: 'definitief',
        bestandsomvang: $size,
    );
}

/**
 * The source zaak, submitted by $submitter, with a single (veiligheidsplan)
 * and a multiple (bijlagen1) upload field, its documents in the zaak's
 * document cache, and per entry of $logged an activity as the submission
 * jobs write it.
 *
 * @param  list<Informatieobject>  $documents
 * @param  list<array<string, string>>  $logged
 */
function herhaalBronzaak(object $test, User $submitter, array $documents, array $logged = [], ?array $values = null): Zaak
{
    $dir = $test->dir;
    $values ??= [
        'watIsDeNaamVanHetEvenementVergunning' => 'Buurtfeest 2027',
        'veiligheidsplan' => "{$dir}01JSOURCEPLAN.pdf",
        'veiligheidsplan_namen' => 'Plan.pdf',
        'bijlagen1' => ["{$dir}01JSOURCEA.pdf", "{$dir}01JSOURCEB.pdf"],
        'bijlagen1_namen' => ["{$dir}01JSOURCEA.pdf" => 'Tekening.pdf', "{$dir}01JSOURCEB.pdf" => 'Polis.pdf'],
    ];

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create()->id,
        'organisation_id' => $test->organisation->id,
        'organiser_user_id' => $submitter->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/bron',
        'form_state_snapshot' => ['values' => $values, 'system' => []],
    ]);

    Cache::put("zaak.{$zaak->id}.documenten", collect($documents));

    foreach ($logged as $properties) {
        activity('document')
            ->event('created')
            ->causedBy($submitter)
            ->performedOn($zaak)
            ->withProperties($properties)
            ->log('created');
    }

    return $zaak;
}

/**
 * The standard source zaak: three attachments and the application PDF, all
 * logged with source and field.
 */
function herhaalStandaardBronzaak(object $test): Zaak
{
    $test->downloads = [
        'doc-plan' => ($test->pdf)('plan'),
        'doc-tekening' => ($test->pdf)('tekening'),
        'doc-polis' => ($test->pdf)('polis'),
        'doc-aanvraag' => ($test->pdf)('aanvraag'),
    ];

    return herhaalBronzaak($test, $test->user, [
        herhaalDocument('doc-plan', 'Plan.pdf', strlen($test->downloads['doc-plan'])),
        herhaalDocument('doc-tekening', 'Tekening.pdf', strlen($test->downloads['doc-tekening'])),
        herhaalDocument('doc-polis', 'Polis.pdf', strlen($test->downloads['doc-polis'])),
        herhaalDocument('doc-aanvraag', 'aanvraagformulier.pdf', strlen($test->downloads['doc-aanvraag']), titel: 'Aanvraagformulier Buurtfeest'),
    ], [
        ['document_uuid' => 'doc-plan', 'filename' => 'Plan.pdf', 'titel' => 'Plan.pdf', 'form_field' => 'veiligheidsplan', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-tekening', 'filename' => 'Tekening.pdf', 'titel' => 'Tekening.pdf', 'form_field' => 'bijlagen1', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-polis', 'filename' => 'Polis.pdf', 'titel' => 'Polis.pdf', 'form_field' => 'bijlagen1', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-aanvraag', 'filename' => 'aanvraagformulier.pdf', 'titel' => 'Aanvraagformulier Buurtfeest', 'source' => 'application_pdf'],
    ]);
}

/**
 * Repeat the zaak through the drafts page and return the new concept's values.
 *
 * @return array<string, mixed>
 */
function herhaal(object $test, Zaak $zaak): array
{
    Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])->test(EventFormDraftsPage::class);

    $test->draft = Draft::query()->where('organisation_id', $test->organisation->id)->latest('id')->firstOrFail();

    return $test->draft->state['values'];
}

/**
 * The names the form will report as not copied for the latest concept.
 *
 * @return list<string>|null
 */
function nietOvergenomen(object $test): ?array
{
    return session(EventFormPage::attachmentsNotCopiedSessionKey($test->draft));
}

test('the attachments come from the Documenten API into new paths of the concept', function () {
    $zaak = herhaalStandaardBronzaak($this);

    $values = herhaal($this, $zaak);
    $disk = Storage::disk('local');

    expect($values['veiligheidsplan'])->toStartWith($this->dir)
        ->and($values['veiligheidsplan'])->not->toBe("{$this->dir}01JSOURCEPLAN.pdf")
        ->and($values['veiligheidsplan_namen'])->toBe('Plan.pdf')
        ->and($disk->get($values['veiligheidsplan']))->toBe($this->downloads['doc-plan'])
        ->and($values['bijlagen1'])->toHaveCount(2)
        ->and(array_values($values['bijlagen1_namen']))->toBe(['Tekening.pdf', 'Polis.pdf']);

    foreach ($values['bijlagen1'] as $path) {
        expect($path)->toStartWith($this->dir)
            ->and(FormUploadFiles::isInside($path, $this->dir))->toBeTrue()
            ->and($values['bijlagen1_namen'][$path])->toBeIn(['Tekening.pdf', 'Polis.pdf']);
    }
    expect($disk->get($values['bijlagen1'][0]))->toBe($this->downloads['doc-tekening'])
        ->and($disk->get($values['bijlagen1'][1]))->toBe($this->downloads['doc-polis']);

    // The source paths never reach the concept, and nothing is reported.
    expect(json_encode($values))->not->toContain('01JSOURCE')
        ->and(nietOvergenomen($this))->toBeNull();
});

test('the application PDF and a document of the municipality with the same name are not copied', function () {
    $zaak = herhaalStandaardBronzaak($this);
    // Same name as an attachment, added later by the municipality, listed first.
    $cached = Cache::get("zaak.{$zaak->id}.documenten");
    $this->downloads['doc-gemeente'] = ($this->pdf)('gemeente');
    Cache::put("zaak.{$zaak->id}.documenten", collect([herhaalDocument('doc-gemeente', 'Plan.pdf')])->concat($cached));

    $values = herhaal($this, $zaak);
    $disk = Storage::disk('local');

    $contents = collect($disk->allFiles())->map(fn (string $path) => $disk->get($path));
    expect($contents)->not->toContain($this->downloads['doc-aanvraag'])
        ->and($contents)->not->toContain($this->downloads['doc-gemeente'])
        ->and($disk->get($values['veiligheidsplan']))->toBe($this->downloads['doc-plan']);
});

test('a document the organiser may not see is skipped without a trace', function () {
    // Submitted before the uploads were logged: recognised by name.
    $this->downloads = ['doc-plan' => ($this->pdf)('plan'), 'doc-geheim' => ($this->pdf)('geheim')];
    $zaak = herhaalBronzaak($this, $this->user, [
        herhaalDocument('doc-geheim', 'Plan.pdf', vertrouwelijkheid: DocumentVertrouwelijkheden::Confidentieel->value),
        herhaalDocument('doc-plan', 'Plan.pdf'),
        herhaalDocument('doc-extra', 'Geheim verslag.pdf', vertrouwelijkheid: DocumentVertrouwelijkheden::Confidentieel->value),
    ], values: [
        'veiligheidsplan' => "{$this->dir}01JSOURCEPLAN.pdf",
        'veiligheidsplan_namen' => 'Plan.pdf',
    ]);

    $values = herhaal($this, $zaak);

    expect(Storage::disk('local')->get($values['veiligheidsplan']))->toBe($this->downloads['doc-plan'])
        ->and(nietOvergenomen($this))->toBeNull();
});

test('another organiser of the organisation can repeat the zaak with its attachments', function () {
    $zaak = herhaalStandaardBronzaak($this);

    $colleague = User::factory()->create(['role' => Role::Organiser]);
    $colleague->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $this->actingAs($colleague);

    $values = herhaal($this, $zaak);

    expect(Storage::disk('local')->get($values['veiligheidsplan']))->toBe($this->downloads['doc-plan'])
        ->and($values['bijlagen1'])->toHaveCount(2);
});

test('when the documents cannot be listed the concept is made and names every attachment', function () {
    $zaak = herhaalStandaardBronzaak($this);
    Cache::forget("zaak.{$zaak->id}.documenten");

    $values = herhaal($this, $zaak);

    expect($this->draft->name)->toBe('Buurtfeest 2027')
        ->and($values)->not->toHaveKey('veiligheidsplan')
        ->and($values)->not->toHaveKey('bijlagen1')
        ->and(nietOvergenomen($this))->toEqualCanonicalizing(['Plan.pdf', 'Tekening.pdf', 'Polis.pdf'])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('a failed download only leaves that one file out', function () {
    $zaak = herhaalStandaardBronzaak($this);
    unset($this->downloads['doc-tekening']);

    $values = herhaal($this, $zaak);

    expect($values['veiligheidsplan_namen'])->toBe('Plan.pdf')
        ->and(array_values($values['bijlagen1_namen']))->toBe(['Polis.pdf'])
        ->and(nietOvergenomen($this))->toBe(['Tekening.pdf']);
});

test('a document without content only leaves that one file out, without an error to report', function () {
    Exceptions::fake();
    $this->downloads = [
        'doc-plan' => ($this->pdf)('plan'),
        'doc-polis' => ($this->pdf)('polis'),
    ];
    $zaak = herhaalBronzaak($this, $this->user, [
        herhaalDocument('doc-plan', 'Plan.pdf', strlen($this->downloads['doc-plan'])),
        herhaalDocument('doc-tekening', 'Tekening.pdf', withContent: false),
        herhaalDocument('doc-polis', 'Polis.pdf', strlen($this->downloads['doc-polis'])),
    ], [
        ['document_uuid' => 'doc-plan', 'filename' => 'Plan.pdf', 'titel' => 'Plan.pdf', 'form_field' => 'veiligheidsplan', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-tekening', 'filename' => 'Tekening.pdf', 'titel' => 'Tekening.pdf', 'form_field' => 'bijlagen1', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-polis', 'filename' => 'Polis.pdf', 'titel' => 'Polis.pdf', 'form_field' => 'bijlagen1', 'source' => 'form_upload'],
    ]);

    $values = herhaal($this, $zaak);

    expect($values['veiligheidsplan_namen'])->toBe('Plan.pdf')
        ->and(array_values($values['bijlagen1_namen']))->toBe(['Polis.pdf'])
        ->and(nietOvergenomen($this))->toBe(['Tekening.pdf']);
    Exceptions::assertNothingReported();
    Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/doc-tekening/'));
});

test('a size that differs from the recorded one, or a forbidden type, is not copied', function () {
    $this->downloads = [
        'doc-plan' => ($this->pdf)('plan'),
        'doc-tekening' => '<?php echo "not a document";',
        'doc-polis' => ($this->pdf)('polis'),
    ];
    $zaak = herhaalBronzaak($this, $this->user, [
        herhaalDocument('doc-plan', 'Plan.pdf', strlen($this->downloads['doc-plan']) + 1),
        herhaalDocument('doc-tekening', 'Tekening.pdf'),
        herhaalDocument('doc-polis', 'Polis.pdf', strlen($this->downloads['doc-polis'])),
    ], [
        ['document_uuid' => 'doc-plan', 'filename' => 'Plan.pdf', 'titel' => 'Plan.pdf', 'form_field' => 'veiligheidsplan', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-tekening', 'filename' => 'Tekening.pdf', 'titel' => 'Tekening.pdf', 'form_field' => 'bijlagen1', 'source' => 'form_upload'],
        ['document_uuid' => 'doc-polis', 'filename' => 'Polis.pdf', 'titel' => 'Polis.pdf', 'form_field' => 'bijlagen1', 'source' => 'form_upload'],
    ]);

    $values = herhaal($this, $zaak);

    expect($values)->not->toHaveKey('veiligheidsplan')
        ->and(array_values($values['bijlagen1_namen']))->toBe(['Polis.pdf'])
        ->and(nietOvergenomen($this))->toEqualCanonicalizing(['Plan.pdf', 'Tekening.pdf'])
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

test('a file the source zaak has not uploaded yet is copied from disk under a new name', function () {
    $this->downloads = ['doc-plan' => ($this->pdf)('plan')];
    $zaak = herhaalBronzaak($this, $this->user, [
        herhaalDocument('doc-plan', 'Plan.pdf', strlen($this->downloads['doc-plan'])),
    ], [
        ['document_uuid' => 'doc-plan', 'filename' => 'Plan.pdf', 'titel' => 'Plan.pdf', 'form_field' => 'veiligheidsplan', 'source' => 'form_upload'],
    ]);
    $local = ($this->pdf)('still local');
    Storage::disk('local')->put("{$this->dir}01JSOURCEA.pdf", $local);

    $values = herhaal($this, $zaak);
    $disk = Storage::disk('local');

    $tekening = array_search('Tekening.pdf', $values['bijlagen1_namen'], true);
    expect($tekening)->not->toBe("{$this->dir}01JSOURCEA.pdf")
        ->and($disk->get($tekening))->toBe($local)
        ->and($disk->get("{$this->dir}01JSOURCEA.pdf"))->toBe($local)
        ->and(nietOvergenomen($this))->toBe(['Polis.pdf']);
});

test('an old zaak without logged uploads is matched by name, never taking the application PDF', function () {
    $this->downloads = [
        'doc-plan' => ($this->pdf)('plan'),
        'doc-aanvraag' => ($this->pdf)('aanvraag'),
    ];
    $zaak = herhaalBronzaak($this, $this->user, [
        herhaalDocument('doc-aanvraag', 'aanvraagformulier.pdf'),
        herhaalDocument('doc-plan', 'Plan.pdf'),
    ], values: [
        'veiligheidsplan' => "{$this->dir}01JSOURCEPLAN.pdf",
        'veiligheidsplan_namen' => 'Plan.pdf',
        'bijlagen1' => ["{$this->dir}aanvraagformulier.pdf"],
    ]);

    $values = herhaal($this, $zaak);

    expect(Storage::disk('local')->get($values['veiligheidsplan']))->toBe($this->downloads['doc-plan'])
        ->and($values)->not->toHaveKey('bijlagen1')
        ->and(nietOvergenomen($this))->toBe(['aanvraagformulier.pdf']);
});

test('no files are written when the concept limit is reached', function () {
    foreach (range(1, DraftStore::MAX_DRAFTS) as $i) {
        Draft::create([
            'user_id' => $this->user->id,
            'organisation_id' => $this->organisation->id,
            'state' => ['values' => ['watIsDeNaamVanHetEvenementVergunning' => "Concept {$i}"], 'system' => []],
        ]);
    }
    $zaak = herhaalStandaardBronzaak($this);

    Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])
        ->test(EventFormDraftsPage::class)
        ->assertNotified('Hergebruik niet mogelijk');

    expect(Storage::disk('local')->allFiles())->toBe([]);
    Http::assertNothingSent();
});

test('the form names the attachments that were not copied', function () {
    $zaak = herhaalStandaardBronzaak($this);
    unset($this->downloads['doc-tekening']);
    herhaal($this, $zaak);

    Livewire::withQueryParams(['bron' => 'hergebruik'])
        ->test(EventFormPage::class, ['draft' => $this->draft->id]);

    // Read the sent notifications the way the notifications component does.

    $component = new Notifications;
    $component->mount();
    $warning = $component->notifications->first(fn (Notification $notification): bool => $notification->getTitle() === 'Niet alle bijlagen zijn overgenomen');

    expect($warning)->not->toBeNull()
        ->and($warning->getStatus())->toBe('warning')
        ->and($warning->getDuration())->toBe('persistent')
        ->and((string) $warning->getBody())->toContain('Deze bijlagen konden niet worden overgenomen uit de vorige aanvraag. Upload ze opnieuw:')
        ->and((string) $warning->getBody())->toContain('<li>Tekening.pdf</li>')
        ->and(nietOvergenomen($this))->toBeNull();
});

test('a repeated application submits the copied attachments and removes the copies', function () {
    $zaak = herhaalStandaardBronzaak($this);
    $values = herhaal($this, $zaak);
    $copied = [$values['veiligheidsplan'], ...$values['bijlagen1']];

    // The concept is submitted: its zaak holds the copied paths.
    $nieuw = Zaak::factory()->create([
        'zaaktype_id' => $zaak->zaaktype_id,
        'organisation_id' => $this->organisation->id,
        'organiser_user_id' => $this->user->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/nieuw',
        'form_state_snapshot' => ['values' => FormState::fromSnapshot($this->draft->state)->toSnapshot()['values'], 'system' => []],
    ]);
    app(DraftStore::class)->delete($this->draft);
    expect(collect($copied)->every(fn (string $path) => Storage::disk('local')->exists($path)))->toBeTrue();

    Cache::put("zaak.{$nieuw->id}.openzaak.v2", ZaakReadModel::fromArray([
        'uuid' => 'nieuw',
        'url' => $nieuw->zgw_zaak_url,
        'identificatie' => $nieuw->public_id,
        'zaaktype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/zt-1',
        'omschrijving' => 'Test',
        'startdatum' => '2027-05-01',
        'registratiedatum' => '2027-05-01',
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
            'omschrijving' => 'Bijlage',
            'vertrouwelijkheidaanduiding' => 'zaakvertrouwelijk',
        ]),
    ]));

    $stored = [];
    Http::fake(function (HttpRequest $request) use (&$stored) {
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten')) {
            $uuid = 'nieuw-'.count($stored);
            $stored[] = $request->data();

            return Http::response(ZgwHttpFake::documentBody($uuid, ['bestandsnaam' => $request->data()['bestandsnaam']]), 201);
        }
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/zaken/api/v1/zaakinformatieobjecten')) {
            return Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/zio'], 201);
        }

        return Http::response(['detail' => 'unexpected request'], 500);
    });

    (new UploadFormBijlagenToZGW($nieuw))->handle();

    expect(collect($stored)->pluck('bestandsnaam')->all())->toEqualCanonicalizing(['Plan.pdf', 'Tekening.pdf', 'Polis.pdf'])
        ->and(collect($stored)->pluck('inhoud')->map(fn (string $content) => base64_decode($content))->all())
        ->toEqualCanonicalizing([$this->downloads['doc-plan'], $this->downloads['doc-tekening'], $this->downloads['doc-polis']])
        ->and(collect($copied)->contains(fn (string $path) => Storage::disk('local')->exists($path)))->toBeFalse();
});

test('with the documents tab switched off only the delivered attachments are copied', function () {
    $municipality = Municipality::factory()->create();
    MunicipalityZgwConnection::factory()->active()->create([
        'municipality_id' => $municipality->id,
        'zaken_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/',
        'catalogi_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/',
        'documenten_url' => ZgwHttpFake::$baseUrl.'/documenten/api/v1/',
        'besluiten_url' => ZgwHttpFake::$baseUrl.'/besluiten/api/v1/',
        'autorisaties_url' => ZgwHttpFake::$baseUrl.'/autorisaties/api/v1/',
        'notificaties_url' => ZgwHttpFake::$baseUrl.'/notificaties/api/v1/',
        'show_bestanden_tab' => false,
    ]);
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $municipality->id,
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
        'connection' => "gemeente_{$municipality->id}",
    ]);

    // Submitted before the field was logged: the entries carry no source.
    $this->downloads = ['doc-plan' => ($this->pdf)('plan'), 'doc-gemeente' => ($this->pdf)('gemeente')];
    $zaak = herhaalBronzaak($this, $this->user, [
        herhaalDocument('doc-gemeente', 'Plan.pdf'),
        herhaalDocument('doc-plan', 'Plan.pdf'),
    ], [
        ['document_uuid' => 'doc-plan', 'filename' => 'Plan.pdf', 'titel' => 'Plan.pdf'],
    ], values: [
        'veiligheidsplan' => "{$this->dir}01JSOURCEPLAN.pdf",
        'veiligheidsplan_namen' => 'Plan.pdf',
    ]);
    $zaak->update(['zaaktype_id' => $zaaktype->id]);
    Cache::forever("zaak.{$zaak->id}.besluiten", collect());

    expect($zaak->fresh()->documentAccessFor($this->user->fresh()))->toBe(ZaakDocumentAccess::SubmissionOnly);

    $values = herhaal($this, $zaak->fresh());

    expect(Storage::disk('local')->get($values['veiligheidsplan']))->toBe($this->downloads['doc-plan'])
        ->and(nietOvergenomen($this))->toBeNull();
});
