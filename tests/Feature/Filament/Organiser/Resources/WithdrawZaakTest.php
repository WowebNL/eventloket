<?php

declare(strict_types=1);

use App\Actions\FinishZaak;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Filament\Organiser\Resources\Zaken\Pages\ViewZaak;
use App\Jobs\Zaak\AddResultaatZGW;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

/**
 * Withdrawing puts a chain on the queue that records the resultaat in the
 * zaaksysteem. Until that chain has run, the zaaksysteem still shows the zaak
 * without a resultaat, so the button may not lean on that read alone: one
 * withdrawal is all a zaak can take.
 */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');

    $this->organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin]);

    $zgwZaakUrl = ZgwHttpFake::fakeSingleZaak();
    $zaaktypeUrl = ZgwHttpFake::fakeSingleZaaktype();
    ZgwHttpFake::fakeResultaatTypen();
    ZgwHttpFake::wildcardFake();

    $this->zaak = Zaak::factory()->create([
        'organisation_id' => $this->organisation->id,
        'zaaktype_id' => Zaaktype::factory()->create(['zgw_zaaktype_url' => $zaaktypeUrl])->id,
        'zgw_zaak_url' => $zgwZaakUrl,
    ]);

    Bus::fake();
    $this->actingAs($this->organiser);
    Filament::setTenant($this->organisation);
});

it('hides the button after one withdrawal, before the zaaksysteem has the resultaat', function () {
    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->assertActionVisible('withdraw')
        ->callAction('withdraw')
        ->assertActionHidden('withdraw');

    // The zaaksysteem fake still answers without a resultaat: only the local
    // mark hides the button.
    expect($this->zaak->fresh()->isClosed())->toBeTrue();
    Bus::assertDispatchedTimes(AddResultaatZGW::class, 1);
});

it('starts no second chain from a page that was loaded before the first withdrawal', function () {
    $staleTab = livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->assertActionVisible('withdraw');

    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->callAction('withdraw');

    $staleTab->callAction('withdraw');

    Bus::assertDispatchedTimes(AddResultaatZGW::class, 1);
});

it('starts nothing while another request is withdrawing or finishing the same zaak', function () {
    $claim = Cache::lock(FinishZaak::claimKey($this->zaak), FinishZaak::CLAIM_SECONDS);
    expect($claim->get())->toBeTrue();

    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->callAction('withdraw')
        ->assertNotified('Uw aanvraag wordt al ingetrokken');

    Bus::assertNothingDispatched();
    expect($this->zaak->fresh()->isClosed())->toBeFalse();

    $claim->release();
});

it('starts nothing for a zaak that was closed after the page was loaded', function () {
    // The page renders with the zaak open; the zaak is closed before the
    // action runs, past the visibility check that read it at render time.
    $page = livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->mountAction('withdraw');

    $zaak = $this->zaak->fresh();
    $zaak->reference_data = new ZaakReferenceData(...array_merge($zaak->reference_data->toArray(), ['resultaat' => 'Ingetrokken'])); // @phpstan-ignore assign.propertyReadOnly
    $zaak->save();

    $page->callMountedAction();

    Bus::assertNothingDispatched();
});

it('closes the confirmation after a refusal, so only the warning is left', function () {
    $claim = Cache::lock(FinishZaak::claimKey($this->zaak), FinishZaak::CLAIM_SECONDS);
    expect($claim->get())->toBeTrue();

    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->mountAction('withdraw')
        ->assertActionMounted('withdraw')
        ->callMountedAction()
        ->assertActionNotMounted('withdraw')
        ->assertNotified('Uw aanvraag wordt al ingetrokken');

    Bus::assertNothingDispatched();

    $claim->release();
});

it('says the withdrawal is being processed, not that it is done', function () {
    livewire(ViewZaak::class, ['record' => $this->zaak->id])
        ->callAction('withdraw')
        ->assertNotified(__('shared/finish-zaak.withdraw.started.title'));
});
