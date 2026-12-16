<?php

declare(strict_types=1);

use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Filament\Organiser\Resources\Zaken\Pages\ViewZaak as OrganiserViewZaak;
use App\Filament\Shared\Resources\Zaken\Pages\ViewZaak;
use App\Jobs\Zaak\AddResultaatZGW;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\Fakes\ClosingZaaksysteem;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

/**
 * Before finishing or withdrawing, the zaak is read live from its zaaksysteem:
 * the local copy can be behind it, for instance when the zaak was closed there
 * and the notification never arrived. A zaak that is closed there is not
 * finished again, and nobody gets a message about it.
 */
beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');

    $this->municipality = Municipality::factory()->create();
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $this->municipality->id,
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);

    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->zaak = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);
    Cache::forever("zaak.{$this->zaak->id}.documenten", collect());

    $this->zgw = ClosingZaaksysteem::state();
    ClosingZaaksysteem::fake($this->zgw);

    Bus::fake();
});

function inZaaksysteemFinishData(): array
{
    return [
        'result_type' => ClosingZaaksysteem::REQUESTED_TYPE,
        'result_has_besluit' => false,
        'result_toelichting' => 'Afgehandeld.',
        'message_title' => 'Uw aanvraag is afgerond',
        'message_content' => '<p>Uw aanvraag is afgerond.</p>',
        'message_documenten' => [],
    ];
}

describe('finishing', function () {
    beforeEach(function () {
        Filament::setCurrentPanel(Filament::getPanel('municipality'));
        $reviewer = User::factory()->create(['role' => Role::Reviewer]);
        $reviewer->municipalities()->attach($this->municipality);
        $this->actingAs($reviewer);
        Filament::setTenant($this->municipality);
    });

    it('starts nothing for a zaak the zaaksysteem already closed, and shows what it holds', function () {
        $this->zgw->resultaattype = ClosingZaaksysteem::REQUESTED_TYPE;
        $this->zgw->einddatum = '2026-12-14';
        $this->zgw->statustype = ClosingZaaksysteem::EIND_STATUSTYPE;

        livewire(ViewZaak::class, ['record' => $this->zaak->id])
            ->callAction('finish_zaak', inZaaksysteemFinishData())
            ->assertNotified(__('shared/finish-zaak.finish.refused.closed_in_zaaksysteem.title'));

        Bus::assertNothingDispatched();
        // Read again: the local copy now has the resultaat of the zaaksysteem,
        // not the placeholder of a chain that never started.
        expect($this->zaak->fresh()->reference_data->resultaat)->toBe('Verleend');
    });

    it('starts nothing when the zaaksysteem holds a resultaat of another type', function () {
        $this->zgw->resultaattype = ClosingZaaksysteem::OTHER_TYPE;

        livewire(ViewZaak::class, ['record' => $this->zaak->id])
            ->callAction('finish_zaak', inZaaksysteemFinishData())
            ->assertNotified(__('shared/finish-zaak.finish.refused.other_resultaat.title'));

        Bus::assertNothingDispatched();
        expect($this->zaak->fresh()->isClosed())->toBeFalse();
    });

    it('starts the chain for a zaak with the same resultaat but no final status yet', function () {
        $this->zgw->resultaattype = ClosingZaaksysteem::REQUESTED_TYPE;

        livewire(ViewZaak::class, ['record' => $this->zaak->id])
            ->callAction('finish_zaak', inZaaksysteemFinishData())
            ->assertHasNoActionErrors();

        Bus::assertDispatchedTimes(AddResultaatZGW::class, 1);
    });

    it('starts the chain when the zaaksysteem cannot be read first', function () {
        $page = livewire(ViewZaak::class, ['record' => $this->zaak->id])
            ->mountAction('finish_zaak')
            ->setActionData(inZaaksysteemFinishData());

        $this->zgw->zaakReadFails = true;
        $page->callMountedAction()->assertHasNoActionErrors();

        Bus::assertDispatchedTimes(AddResultaatZGW::class, 1);
    });
});

describe('withdrawing', function () {
    beforeEach(function () {
        Filament::setCurrentPanel(Filament::getPanel('organiser'));
        $organiser = User::factory()->create(['role' => Role::Organiser]);
        $this->organisation->users()->attach($organiser, ['role' => OrganisationRole::Admin]);
        $this->actingAs($organiser);
        Filament::setTenant($this->organisation);
    });

    it('starts nothing for an aanvraag the zaaksysteem closed after the page was loaded', function () {
        $page = livewire(OrganiserViewZaak::class, ['record' => $this->zaak->id])
            ->assertActionVisible('withdraw');

        $this->zgw->resultaattype = ClosingZaaksysteem::REQUESTED_TYPE;
        $this->zgw->einddatum = '2026-12-14';
        $this->zgw->statustype = ClosingZaaksysteem::EIND_STATUSTYPE;

        $page->callAction('withdraw')
            ->assertNotified(__('shared/finish-zaak.withdraw.refused.closed_in_zaaksysteem.title'));

        Bus::assertNothingDispatched();
        expect($this->zaak->fresh()->reference_data->resultaat)->toBe('Verleend');
    });
});
