<?php

declare(strict_types=1);

/**
 * A second GPX file replaces the first.
 *
 * The upload field accepts more than one file so the browser widget never
 * removes the first file while it reads the second (which made the second
 * file disappear). The server then keeps only the file chosen last: that file
 * is the one in the field, its route is the one on the map, and it is the only
 * GPX file that goes with the submission.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\State\FormState;
use App\EventForm\Support\RouteGpxImport;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Jobs\Submit\UploadFormBijlagenToZGW;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Services\Zgw\ZaakReadModel;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Woweb\Zgw\Data\Generated\Catalogi\InformatieObjectTypeData;

/** A GPX track of `$points` positions along latitude 0, from `$from` eastwards. */
function replaceGpx(float $from, int $points): string
{
    $track = '';

    for ($index = 0; $index < $points; $index++) {
        $track .= sprintf('<trkpt lat="0.0" lon="%.6f"/>', $from + 0.001 * $index);
    }

    return '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1">'
        .'<trk><trkseg>'.$track.'</trkseg></trk></gpx>';
}

/** A GPX file with `$segments` track segments of `$points` positions each, side by side. */
function segmentedGpx(int $segments, int $points): string
{
    $tracks = '';

    for ($segment = 0; $segment < $segments; $segment++) {
        $tracks .= '<trkseg>';
        for ($index = 0; $index < $points; $index++) {
            $tracks .= sprintf('<trkpt lat="%.6f" lon="%.6f"/>', 0.001 * $segment, 0.5 + 0.0001 * $index);
        }
        $tracks .= '</trkseg>';
    }

    return '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1">'
        .'<trk>'.$tracks.'</trk></gpx>';
}

/** A finished upload as Livewire keeps it, with the original name embedded. */
function replaceUpload(string $contents, string $name): TemporaryUploadedFile
{
    $temporaryName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(
        UploadedFile::fake()->createWithContent($name, $contents),
    );

    FileUploadConfiguration::storage()->put('livewire-tmp/'.$temporaryName, $contents);

    return TemporaryUploadedFile::createFromLivewire($temporaryName);
}

/** The positions of the routes in the route map field, per route. */
function routePositions(EventFormPage $page): array
{
    $routes = $page->state()->get(RouteGpxImport::ROUTE_FIELD);

    return array_map(
        fn (array $feature): int => count($feature['geometry']['coordinates']),
        $routes['geojson']['features'] ?? [],
    );
}

/** What `submit()` hands on: the form state once uploads are stored. */
function submittedValues(EventFormPage $page): array
{
    $dehydrationState = [];
    $page->form->callBeforeStateDehydrated($dehydrationState);

    return $page->form->getStateSnapshot();
}

/**
 * Run the attachment job for a zaak with the given form values and return the
 * file names sent to the document store.
 *
 * @return list<string>
 */
function sentAttachmentNames(Organisation $organisation, array $values): array
{
    $zaak = Zaak::factory()->create([
        'zgw_zaak_url' => 'https://zgw.example.com/zaken/api/v1/zaken/abc-123',
        'organisation_id' => $organisation->id,
        'zaaktype_id' => Zaaktype::factory()->create()->id,
        'form_state_snapshot' => ['values' => $values],
    ]);

    Cache::put("zaak.{$zaak->id}.openzaak.v2", ZaakReadModel::fromArray([
        'uuid' => 'abc-123',
        'url' => $zaak->zgw_zaak_url,
        'identificatie' => $zaak->public_id,
        'zaaktype' => 'https://zgw.example.com/catalogi/api/v1/zaaktypen/zt-1',
        'omschrijving' => 'Test',
        'startdatum' => '2026-05-01',
        'registratiedatum' => '2026-05-01',
        'einddatum' => null,
        'einddatumGepland' => null,
        'uiterlijkeEinddatumAfdoening' => null,
        'bronorganisatie' => '820151130',
        'zaakgeometrie' => null,
    ]));
    Cache::put('zaaktype_document_types_v2_'.md5('main|https://zgw.example.com/catalogi/api/v1/zaaktypen/zt-1'), collect([
        InformatieObjectTypeData::from([
            'uuid' => 'iot-1',
            'url' => 'https://zgw.example.com/catalogi/api/v1/informatieobjecttypen/iot-1',
            'omschrijving' => 'Bijlage',
            'vertrouwelijkheidaanduiding' => 'zaakvertrouwelijk',
        ]),
    ]));

    Http::fake([
        '*/documenten/api/v1/enkelvoudiginformatieobjecten' => Http::response([
            'uuid' => 'doc-1',
            'url' => 'https://zgw.example.com/documenten/api/v1/enkelvoudiginformatieobjecten/doc-1',
            'creatiedatum' => '2026-05-06',
            'titel' => 'route.gpx',
            'vertrouwelijkheidaanduiding' => 'zaakvertrouwelijk',
            'auteur' => 'Test',
            'versie' => 1,
            'bestandsnaam' => 'route.gpx',
            'inhoud' => 'https://zgw.example.com/documenten/api/v1/enkelvoudiginformatieobjecten/doc-1/download',
            'beschrijving' => '',
            'informatieobjecttype' => 'https://zgw.example.com/catalogi/api/v1/informatieobjecttypen/iot-1',
            'formaat' => 'application/gpx+xml',
            'locked' => false,
        ], 201),
        '*/zaken/api/v1/zaakinformatieobjecten' => Http::response([
            'url' => 'https://zgw.example.com/zaken/api/v1/zaakinformatieobjecten/zio-1',
        ], 201),
        '*' => Http::response('', 404),
    ]);

    (new UploadFormBijlagenToZGW($zaak))->handle();

    return Http::recorded()
        ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/enkelvoudiginformatieobjecten') && $pair[0]->method() === 'POST')
        ->map(fn (array $pair): string => $pair[0]->data()['bestandsnaam'])
        ->values()
        ->all();
}

beforeEach(function () {
    Storage::fake('local');
    Http::fake(['*' => Http::response('', 404)]);

    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);

    $this->draft = Draft::create([
        'user_id' => $this->user->id,
        'organisation_id' => $this->organisation->id,
        'state' => FormState::empty()->toSnapshot(),
        'current_step_key' => null,
    ]);
});

test('a second file replaces the first one in the field and on the map', function () {
    $first = replaceUpload(replaceGpx(0.5, 300), 'route-a.gpx');

    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['a' => $first]);

    expect(routePositions($component->instance()))->toBe([300]);

    // Livewire adds a finished upload under its own key, next to the file
    // that is already there; nothing removed the first file beforehand.
    $component->set('data.gpxBestandVanDeRoute', ['a' => $first, 'b' => replaceUpload(replaceGpx(0.7, 400), 'route-b.gpx')]);

    /** @var EventFormPage $page */
    $page = $component->instance();
    $files = $page->data['gpxBestandVanDeRoute'];

    expect(array_keys($files))->toBe(['b'])
        ->and($files['b'])->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($files['b']->getClientOriginalName())->toBe('route-b.gpx')
        ->and(routePositions($page))->toBe([400])
        ->and($page->state()->get(RouteGpxImport::ROUTE_FIELD)['geojson']['features'][0]['geometry']['coordinates'][0])->toEqual([0.7, 0.0])
        // The earlier temporary upload is gone, not left behind.
        ->and($first->exists())->toBeFalse();
});

test('a second file above the point cap replaces the first one as well', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['a' => $first = replaceUpload(replaceGpx(0.5, 300), 'route-a.gpx')])
        ->set('data.gpxBestandVanDeRoute', ['a' => $first, 'b' => replaceUpload(replaceGpx(0.6, 5000), 'route-b.gpx')]);

    /** @var EventFormPage $page */
    $page = $component->instance();

    expect(array_keys($page->data['gpxBestandVanDeRoute']))->toBe(['b'])
        ->and(routePositions($page))->toBe([5000]);

    // The long route travels as a reference, not as positions.
    $snapshot = json_encode($component->snapshot);
    expect(strlen($snapshot))->toBeLessThan(200 * 1024);
});

test('after a replacement only the second file goes with the submission', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['a' => $first = replaceUpload(replaceGpx(0.5, 300), 'route-a.gpx')])
        ->set('data.gpxBestandVanDeRoute', ['a' => $first, 'b' => replaceUpload(replaceGpx(0.7, 400), 'route-b.gpx')]);

    $values = submittedValues($component->instance());

    expect($values['gpxBestandVanDeRoute'])->toHaveCount(1);

    $stored = array_values($values['gpxBestandVanDeRoute'])[0];

    expect($values['gpxBestandVanDeRoute_namen'])->toBe([$stored => 'route-b.gpx'])
        ->and(Storage::disk('local')->get($stored))->toContain('lon="0.700000"');

    $this->actingAs($this->user);

    expect(sentAttachmentNames($this->organisation, [
        'gpxBestandVanDeRoute' => $values['gpxBestandVanDeRoute'],
        'gpxBestandVanDeRoute_namen' => $values['gpxBestandVanDeRoute_namen'],
    ]))->toBe(['route-b.gpx']);
});

test('a file stored by an earlier draft is replaced by a new upload', function () {
    $path = "event-form-uploads/{$this->organisation->uuid}/01stored.gpx";
    Storage::disk('local')->put($path, replaceGpx(0.5, 300));

    $state = FormState::empty();
    $state->setField('waarVindtHetEvenementPlaats', ['route']);
    $state->setField('gpxBestandVanDeRoute', $path);
    $state->setField('gpxBestandVanDeRoute_namen', 'Eerste route.gpx');
    $this->draft->update(['state' => $state->toSnapshot()]);

    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id]);

    /** @var EventFormPage $page */
    $page = $component->instance();

    // The draft was saved while the field held one file, with one name.
    expect(array_values($page->data['gpxBestandVanDeRoute']))->toBe([$path])
        ->and($page->data['gpxBestandVanDeRoute_namen'])->toBe([$path => 'Eerste route.gpx']);

    $component->set('data.gpxBestandVanDeRoute', [
        ...$page->data['gpxBestandVanDeRoute'],
        'b' => replaceUpload(replaceGpx(0.7, 400), 'route-b.gpx'),
    ]);
    $page = $component->instance();

    expect($page->data['gpxBestandVanDeRoute'])->toHaveCount(1)
        ->and($page->data['gpxBestandVanDeRoute']['b'])->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($page->data['gpxBestandVanDeRoute_namen'])->toBe([])
        ->and(routePositions($page))->toBe([400]);

    $values = submittedValues($page);
    $stored = array_values($values['gpxBestandVanDeRoute'])[0];

    expect($values['gpxBestandVanDeRoute'])->toHaveCount(1)
        ->and($stored)->not->toBe($path)
        ->and($values['gpxBestandVanDeRoute_namen'])->toBe([$stored => 'route-b.gpx']);
});

test('a draft saved with one stored file still sends its original name', function () {
    $path = "event-form-uploads/{$this->organisation->uuid}/01stored.gpx";
    Storage::disk('local')->put($path, replaceGpx(0.5, 300));

    $state = FormState::empty();
    $state->setField('waarVindtHetEvenementPlaats', ['route']);
    $state->setField('gpxBestandVanDeRoute', $path);
    $state->setField('gpxBestandVanDeRoute_namen', 'Eerste route.gpx');
    $this->draft->update(['state' => $state->toSnapshot()]);

    $values = submittedValues(Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])->instance());

    expect(array_values($values['gpxBestandVanDeRoute']))->toBe([$path])
        ->and($values['gpxBestandVanDeRoute_namen'])->toBe([$path => 'Eerste route.gpx']);

    expect(sentAttachmentNames($this->organisation, [
        'gpxBestandVanDeRoute' => $values['gpxBestandVanDeRoute'],
        'gpxBestandVanDeRoute_namen' => $values['gpxBestandVanDeRoute_namen'],
    ]))->toBe(['Eerste route.gpx']);
});

test('removing the only file empties the field and its names', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['a' => replaceUpload(replaceGpx(0.5, 300), 'route-a.gpx')])
        ->set('data.gpxBestandVanDeRoute', []);

    /** @var EventFormPage $page */
    $page = $component->instance();

    expect($page->data['gpxBestandVanDeRoute'])->toBe([])
        ->and(routePositions($page))->toBe([300]);
});

test('a file with more long lines than the form can carry is refused and changes nothing', function () {
    $limit = (int) config('maps.editing.max_references_per_field');
    $long = (int) config('maps.editing.max_points') + 1;
    $first = replaceUpload(replaceGpx(0.5, 300), 'route-a.gpx');

    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['a' => $first]);

    $routeBefore = $component->instance()->state()->get(RouteGpxImport::ROUTE_FIELD);
    $refused = replaceUpload(segmentedGpx($limit + 1, $long), 'te-veel.gpx');

    $component->set('data.gpxBestandVanDeRoute', ['a' => $first, 'b' => $refused])
        ->assertNotified('GPX bestand niet ingeladen');

    /** @var EventFormPage $page */
    $page = $component->instance();

    // The file and the route that were there stay; the refused file is gone.
    expect(array_keys($page->data['gpxBestandVanDeRoute']))->toBe(['a'])
        ->and($page->data['gpxBestandVanDeRoute']['a']->getClientOriginalName())->toBe('route-a.gpx')
        ->and($page->state()->get(RouteGpxImport::ROUTE_FIELD))->toEqual($routeBefore)
        ->and(routePositions($page))->toBe([300])
        ->and($refused->exists())->toBeFalse();
});

test('the message names the limit from the configuration', function () {
    config(['maps.editing.max_references_per_field' => 2]);

    Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['b' => replaceUpload(segmentedGpx(3, 501), 'drie.gpx')])
        ->assertNotified(
            Notification::make()
                ->title('GPX bestand niet ingeladen')
                ->body('Dit GPX-bestand bevat meer dan 2 lange routes of routedelen en dat kan Eventloket niet in één keer op de kaart zetten. Verdeel de routes over meerdere aanvragen of upload een bestand met minder routes.')
                ->danger()
                ->persistent(),
        )
        ->assertSet('data.gpxBestandVanDeRoute', []);
});

test('a file with as many long lines as the form can carry is loaded completely', function () {
    $limit = (int) config('maps.editing.max_references_per_field');
    $long = (int) config('maps.editing.max_points') + 1;

    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['b' => replaceUpload(segmentedGpx($limit, $long), 'precies.gpx')]);

    expect(routePositions($component->instance()))->toBe(array_fill(0, $limit, $long))
        ->and(array_keys($component->instance()->data['gpxBestandVanDeRoute']))->toBe(['b']);

    // Every line still comes back in the next request, after travelling as a
    // reference.
    $component->set('data.naamVanDeRoute', 'Rondje');

    expect(routePositions($component->instance()))->toBe(array_fill(0, $limit, $long));
});

test('a file with many short routes is loaded completely', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.waarVindtHetEvenementPlaats', ['route'])
        ->set('data.gpxBestandVanDeRoute', ['b' => replaceUpload(segmentedGpx(80, 20), 'kort.gpx')])
        ->assertNotified('Route op de kaart gezet');

    expect(routePositions($component->instance()))->toBe(array_fill(0, 80, 20));
});

test('stored names follow the stored files that are left', function () {
    expect(RouteGpxImport::storedNames(['x' => 'a.gpx', 'y' => 'b.gpx'], ['a.gpx' => 'A', 'c.gpx' => 'C']))->toBe(['a.gpx' => 'A'])
        ->and(RouteGpxImport::storedNames(['x' => 'a.gpx', 'y' => 'b.gpx'], 'A'))->toBe([])
        ->and(RouteGpxImport::storedNames('a.gpx', 'A'))->toBe(['a.gpx' => 'A'])
        ->and(RouteGpxImport::storedNames([], 'A'))->toBe([])
        ->and(RouteGpxImport::storedNames(null, null))->toBe([]);
});
