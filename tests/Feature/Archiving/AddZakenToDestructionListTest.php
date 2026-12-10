<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionListResource\Pages\EditDestructionList;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionListResource\RelationManagers\ItemsRelationManager;
use App\Models\Archiving\DestructionList;
use App\Models\Archiving\DestructionListItem;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

/**
 * Adding zaken to a destruction list stores the readable selectielijst
 * reference with each item, looked up once per selectielijst class. When the
 * Selectielijst API does not answer, the zaken are still added.
 */
const ADD_ZAKEN_RESULTAAT = 'https://selectielijst.openzaak.nl/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829';
const ADD_ZAKEN_PROCESTYPE = 'https://selectielijst.openzaak.nl/api/v1/procestypen/e1b73b12-b2f6-4c4e-8929-94f84dd2a57d';

beforeEach(function () {
    config()->set('services.selectielijst.base_url', 'https://selectielijst.openzaak.nl/api/v1/');

    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $this->municipality = Municipality::factory()->create();
    $this->zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $this->municipality->id,
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);

    $this->coordinator = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($this->coordinator, ['archive_role' => ArchiveRole::Coordinator->value]);

    $this->list = DestructionList::factory()->create(['municipality_id' => $this->municipality->id]);

    $this->zaken = collect([1, 2])->map(fn (int $number) => Zaak::factory()->create([
        'zaaktype_id' => $this->zaaktype->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/'.$number,
    ]));

    $this->actingAs($this->coordinator);
    Filament::setTenant($this->municipality);
    Filament::bootCurrentPanel();
});

/**
 * Fakes OpenZaak with both zaken eligible under the same selectielijst class,
 * and the Selectielijst API with the given responses.
 *
 * @param  array<string, mixed>  $selectielijst
 */
function fakeAddZakenApis(array $selectielijst): void
{
    Http::fake(function (Request $request) use ($selectielijst) {
        if (str_starts_with($request->url(), ZgwHttpFake::$baseUrl)) {
            return Http::response(ZgwHttpFake::envelope(collect([1, 2])->map(fn (int $number) => [
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/'.$number,
                'archiefnominatie' => 'vernietigen',
                'archiefactiedatum' => now()->subDay()->format('Y-m-d'),
                'archiefstatus' => 'nog_te_archiveren',
                '_expand' => ['resultaat' => ['_expand' => ['resultaattype' => [
                    'omschrijving' => 'Verleend',
                    'selectielijstklasse' => ADD_ZAKEN_RESULTAAT,
                    'archiefactietermijn' => 'P1Y',
                ]]]],
            ])->all()));
        }

        $response = $selectielijst[$request->url()] ?? Http::response(['detail' => 'Not found'], 404);

        return $response instanceof Closure ? $response($request) : $response;
    });
}

function addAllZaken(DestructionList $list, iterable $zaken): void
{
    livewire(ItemsRelationManager::class, [
        'ownerRecord' => $list,
        'pageClass' => EditDestructionList::class,
    ])
        ->callTableAction('add_zaken', null, [
            'zaak_ids' => collect($zaken)->pluck('id')->all(),
        ])
        ->assertHasNoTableActionErrors();
}

test('added zaken get the readable selectielijst reference, looked up once', function () {
    fakeAddZakenApis([
        ADD_ZAKEN_RESULTAAT => Http::response([
            'url' => ADD_ZAKEN_RESULTAAT,
            'procesType' => ADD_ZAKEN_PROCESTYPE,
            'volledigNummer' => '11.1',
            'naam' => 'Verleend',
        ]),
        ADD_ZAKEN_PROCESTYPE => Http::response([
            'url' => ADD_ZAKEN_PROCESTYPE,
            'nummer' => 11,
            'jaar' => 2020,
            'naam' => 'Verlenen vergunning',
        ]),
    ]);

    addAllZaken($this->list, $this->zaken);

    $items = DestructionListItem::query()->where('destruction_list_id', $this->list->id)->get();

    expect($items)->toHaveCount(2);

    foreach ($items as $item) {
        expect($item->selectielijstklasse)->toBe(ADD_ZAKEN_RESULTAAT)
            ->and($item->selectielijst_categorie)->toBe('Verleend')
            ->and($item->selectielijst_resultaat_nummer)->toBe('11.1')
            ->and($item->selectielijst_resultaat_naam)->toBe('Verleend')
            ->and($item->selectielijst_procestype_nummer)->toBe(11)
            ->and($item->selectielijst_procestype_naam)->toBe('Verlenen vergunning')
            ->and($item->selectielijst_procestype_jaar)->toBe(2020)
            ->and($item->toReportEntry())->toMatchArray([
                'selectielijst_resultaat_nummer' => '11.1',
                'selectielijst_procestype_naam' => 'Verlenen vergunning',
                'selectielijst_procestype_jaar' => 2020,
            ]);
    }

    // Two zaken under one class: the class and its procestype once each.
    expect(Http::recorded(fn (Request $request) => str_contains($request->url(), 'selectielijst'))->count())->toBe(2);
});

test('zaken are still added without a reference when the selectielijst api does not answer', function () {
    fakeAddZakenApis([
        ADD_ZAKEN_RESULTAAT => function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        },
    ]);

    addAllZaken($this->list, $this->zaken);

    $items = DestructionListItem::query()->where('destruction_list_id', $this->list->id)->get();

    expect($items)->toHaveCount(2);

    foreach ($items as $item) {
        expect($item->selectielijstklasse)->toBe(ADD_ZAKEN_RESULTAAT)
            ->and($item->selectielijst_categorie)->toBe('Verleend')
            ->and($item->selectielijst_resultaat_nummer)->toBeNull()
            ->and($item->selectielijst_procestype_nummer)->toBeNull();
    }
});
