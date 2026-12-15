<?php

declare(strict_types=1);

use App\Actions\FinishZaak;
use App\Enums\Role;
use App\Filament\Shared\Resources\Zaken\Pages\ViewZaak;
use App\Jobs\Zaak\AddResultaatZGW;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

/**
 * Finishing puts a chain on the queue that writes a resultaat and a final
 * status. The button only checks the zaak when the page is rendered, so the
 * start of the chain is claimed: two requests for the same zaak start one
 * chain.
 */
beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $this->municipality = Municipality::factory()->create();
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $this->municipality->id,
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);

    $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();
    ZgwHttpFake::fakeSingleZaaktype();
    $resultaattype = [
        'url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen/1',
        'zaaktype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
        'omschrijving' => 'Verleend',
        'omschrijvingGeneriek' => 'Afgehandeld',
        'besluittypen' => [],
    ];
    Http::fake([
        ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen/1' => Http::response($resultaattype, 200),
        ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen*' => Http::response(ZgwHttpFake::envelope([$resultaattype]), 200),
    ]);
    ZgwHttpFake::wildcardFake();

    $this->zaak = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => Organisation::factory()->create()->id,
        'zgw_zaak_url' => $zgwZaakUrl,
    ]);
    Cache::forever("zaak.{$this->zaak->id}.documenten", collect());

    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $reviewer->municipalities()->attach($this->municipality);

    Bus::fake();
    $this->actingAs($reviewer);
    Filament::setTenant($this->municipality);
});

function claimFinishData(): array
{
    return [
        'result_type' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen/1',
        'result_has_besluit' => false,
        'result_toelichting' => 'Afgehandeld.',
        'message_title' => 'Uw aanvraag is afgerond',
        'message_content' => '<p>Uw aanvraag is afgerond.</p>',
        'message_documenten' => [],
    ];
}

it('starts one chain, hides the button and gives the claim back', function () {
    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->callAction('finish_zaak', claimFinishData())
        ->assertHasNoActionErrors()
        ->assertActionHidden('finish_zaak');

    Bus::assertDispatchedTimes(AddResultaatZGW::class, 1);
    expect($this->zaak->fresh()->isClosed())->toBeTrue()
        ->and(Cache::lock(FinishZaak::claimKey($this->zaak), 1)->get())->toBeTrue();
});

it('starts nothing while another request is finishing or withdrawing the same zaak', function () {
    $claim = Cache::lock(FinishZaak::claimKey($this->zaak), FinishZaak::CLAIM_SECONDS);
    expect($claim->get())->toBeTrue();

    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->callAction('finish_zaak', claimFinishData())
        ->assertNotified(__('shared/finish-zaak.finish.refused.in_progress.title'));

    Bus::assertNothingDispatched();
    expect($this->zaak->fresh()->isClosed())->toBeFalse();

    $claim->release();
});

it('starts nothing for a zaak that was closed after the form was opened', function () {
    $page = livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->mountAction('finish_zaak');

    $zaak = $this->zaak->fresh();
    $zaak->reference_data = new ZaakReferenceData(...array_merge($zaak->reference_data->toArray(), ['resultaat' => 'Verleend'])); // @phpstan-ignore assign.propertyReadOnly
    $zaak->save();

    $page->setActionData(claimFinishData())->callMountedAction();

    Bus::assertNothingDispatched();
});

it('closes the form after a refusal, so only the warning is left', function () {
    $claim = Cache::lock(FinishZaak::claimKey($this->zaak), FinishZaak::CLAIM_SECONDS);
    expect($claim->get())->toBeTrue();

    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->mountAction('finish_zaak')
        ->assertActionMounted('finish_zaak')
        ->setActionData(claimFinishData())
        ->callMountedAction()
        ->assertActionNotMounted('finish_zaak')
        ->assertNotified(__('shared/finish-zaak.finish.refused.in_progress.title'));

    Bus::assertNothingDispatched();

    $claim->release();
});

it('says the finish is being processed, not that it is done', function () {
    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->callAction('finish_zaak', claimFinishData())
        ->assertNotified(__('shared/finish-zaak.finish.started.title'));
});
