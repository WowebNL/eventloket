<?php

declare(strict_types=1);

/**
 * The intermediate stops on the zaak page: the aanvraag shows all of them, a
 * doorkomst zaak only the stops in its own municipality.
 */

use App\Enums\Role;
use App\Enums\ZaaktypeRole;
use App\EventForm\Support\Tussenstops;
use App\Filament\Shared\Resources\Zaken\Pages\ViewZaak;
use App\Filament\Shared\Resources\Zaken\Schemas\ZaakInfolist;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Config;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->hoofdgemeente = Municipality::factory()->create(['name' => 'Startgemeente', 'brk_identification' => 'GM9201']);
    $this->doorkomstgemeente = Municipality::factory()->create(['name' => 'Doorkomstgemeente', 'brk_identification' => 'GM9202']);

    $this->admin = User::factory()->create(['role' => Role::Admin]);
});

/** @return array<string, mixed> */
function tussenstopsViewSnapshot(): array
{
    return ['values' => [
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::BEPAALD_VARIABLE => [
            ['naam' => 'Rustpunt bij de start', 'omschrijving' => 'Koffie voor de deelnemers.', 'lng' => 0.5, 'lat' => 0.5, 'gemeenten' => [['brk_identification' => 'GM9201', 'name' => 'Startgemeente']]],
            ['naam' => 'Verzorgingspost onderweg', 'omschrijving' => "Zestig lopers tegelijk.\nGeen <b>muziek</b>.", 'lng' => 2.0, 'lat' => 2.0, 'gemeenten' => [['brk_identification' => 'GM9202', 'name' => 'Doorkomstgemeente']]],
        ],
    ], 'system' => []];
}

function tussenstopsViewZaak(Municipality $municipality, ZaaktypeRole $role, string $uuid): Zaak
{
    $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak($uuid);
    ZgwHttpFake::wildcardFake();

    return Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create(['municipality_id' => $municipality->id, 'role' => $role])->id,
        'role' => $role,
        'zgw_zaak_url' => $zgwZaakUrl,
        'form_state_snapshot' => tussenstopsViewSnapshot(),
        'reference_data' => new ZaakReferenceData(
            start_evenement: Carbon::now()->toString(),
            eind_evenement: Carbon::now()->addDay()->toString(),
            registratiedatum: Carbon::now()->toString(),
            status_name: 'Ingediend',
            statustype_url: 'https://example.com/statustype/1',
            naam_evenement: 'Wandeltocht',
        ),
    ]);
}

test('the aanvraag shows all stops with their municipality', function () {
    $zaak = tussenstopsViewZaak($this->hoofdgemeente, ZaaktypeRole::Vergunning, '1');

    expect(ZaakInfolist::tussenstopsFor($zaak))->toBe([
        ['naam' => 'Rustpunt bij de start', 'gemeente' => 'Startgemeente', 'omschrijving' => 'Koffie voor de deelnemers.'],
        ['naam' => 'Verzorgingspost onderweg', 'gemeente' => 'Doorkomstgemeente', 'omschrijving' => "Zestig lopers tegelijk.\nGeen <b>muziek</b>."],
    ]);

    $this->actingAs($this->admin);

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertSee('Tussenstops')
        ->assertSee('Rustpunt bij de start')
        ->assertSee('Verzorgingspost onderweg')
        ->assertSeeHtml("Zestig lopers tegelijk.<br>\nGeen &lt;b&gt;muziek&lt;/b&gt;.")
        ->assertDontSeeHtml('<b>muziek</b>');
});

test('a doorkomst zaak shows only the stops in its own municipality', function () {
    $deelzaak = tussenstopsViewZaak($this->doorkomstgemeente, ZaaktypeRole::Doorkomst, '2');

    expect(array_column(ZaakInfolist::tussenstopsFor($deelzaak), 'naam'))->toBe(['Verzorgingspost onderweg']);

    $this->actingAs($this->admin);

    livewire(ViewZaak::class, ['record' => $deelzaak->id])
        ->assertOk()
        ->assertSee('Tussenstops in deze gemeente')
        ->assertSee('Verzorgingspost onderweg')
        ->assertDontSee('Rustpunt bij de start');
});

test('a zaak without stops shows no stops entry', function () {
    $zaak = tussenstopsViewZaak($this->hoofdgemeente, ZaaktypeRole::Vergunning, '3');
    $zaak->update(['form_state_snapshot' => ['values' => ['waarVindtHetEvenementPlaats' => ['route']], 'system' => []]]);

    expect(ZaakInfolist::tussenstopsFor($zaak->fresh()))->toBe([]);

    $this->actingAs($this->admin);

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertDontSee('Tussenstops');
});
