<?php

/**
 * A zaak shows links to related zaken: the vooraankondiging it replaces and
 * the aanvraag that replaced it (issue #10), and the two aanvragen of a route
 * between two municipalities (issue #9). Each link is only rendered when the
 * viewer may open the linked zaak (ZaakPolicy::view). Without that right the
 * entry is absent: no zaaknummer, no label, no URL.
 */

use App\Enums\AdviceStatus;
use App\Enums\AdvisoryRole;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Enums\ThreadType;
use App\Enums\ZaakRelatieType;
use App\Filament\Organiser\Resources\Zaken\Pages\ViewZaak as OrganiserViewZaak;
use App\Filament\Shared\Resources\Zaken\Pages\ViewZaak;
use App\Models\Advisory;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\Threads\AdviceThread;
use App\Models\User;
use App\Models\Zaak;
use App\Models\ZaakRelatie;
use App\Models\Zaaktype;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Config;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

const LINKED_ZAAK_PUBLIC_ID = 'ZAAK-LINKED-4711';

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');

    $this->ownMunicipality = Municipality::factory()->create(['name' => 'Westgemeente']);
    $this->otherMunicipality = Municipality::factory()->create(['name' => 'Oostgemeente']);

    $this->ownZaaktype = Zaaktype::factory()->create(['municipality_id' => $this->ownMunicipality->id]);
    $this->otherZaaktype = Zaaktype::factory()->create(['municipality_id' => $this->otherMunicipality->id]);

    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin]);

    $this->viewedZaak = Zaak::factory()->create([
        'zaaktype_id' => $this->ownZaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::fakeSingleZaak('1'),
    ]);

    ZgwHttpFake::wildcardFake();
});

/**
 * Create the zaak at the other end of the link, in the given municipality's
 * zaaktype and the same organisation, and write the relation in the
 * direction the entry under test reads it.
 */
function linkZaak(Zaak $viewedZaak, Zaaktype $zaaktype, ZaakRelatieType $type, bool $viewedIsSubject): Zaak
{
    $linkedZaak = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $viewedZaak->organisation_id,
        'public_id' => LINKED_ZAAK_PUBLIC_ID,
    ]);

    ZaakRelatie::create([
        'zaak_id' => $viewedIsSubject ? $viewedZaak->id : $linkedZaak->id,
        'gerelateerde_zaak_id' => $viewedIsSubject ? $linkedZaak->id : $viewedZaak->id,
        'type' => $type,
    ]);

    return $linkedZaak;
}

function reviewerOf(Municipality ...$municipalities): User
{
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    foreach ($municipalities as $municipality) {
        $reviewer->municipalities()->attach($municipality);
    }

    return $reviewer;
}

/**
 * An advisor of an advisory that was asked for advice on the given zaken,
 * so ZaakPolicy::view() lets it open exactly those.
 */
function advisorAskedOn(Zaak ...$zaken): array
{
    $advisory = Advisory::factory()->create(['can_view_any_zaak' => false]);
    $advisor = User::factory()->create(['role' => Role::Advisor]);
    $advisory->users()->attach($advisor, ['role' => AdvisoryRole::Member]);

    foreach ($zaken as $zaak) {
        AdviceThread::forceCreate([
            'zaak_id' => $zaak->id,
            'type' => ThreadType::Advice,
            'advisory_id' => $advisory->id,
            'advice_status' => AdviceStatus::Asked,
            'advice_due_at' => now()->addDays(7),
            'created_by' => null,
            'title' => 'Adviesvraag',
        ]);
    }

    return [$advisor, $advisory];
}

dataset('link entries', [
    'replaces a vooraankondiging' => ['vervangt_vooraankondiging', ZaakRelatieType::VervangtVooraankondiging, true],
    'vooraankondiging replaced by' => ['opgevolgd_door', ZaakRelatieType::VervangtVooraankondiging, false],
    'continues a route aanvraag' => ['vervolgt_route_aanvraag', ZaakRelatieType::VervolgtRouteAanvraag, true],
    'route continued by' => ['route_vervolgd_door', ZaakRelatieType::VervolgtRouteAanvraag, false],
]);

test('a handler without access to the linked zaak does not see the link', function (string $entry, ZaakRelatieType $type, bool $viewedIsSubject) {
    linkZaak($this->viewedZaak, $this->otherZaaktype, $type, $viewedIsSubject);

    Filament::setCurrentPanel(Filament::getPanel('municipality'));
    $this->actingAs(reviewerOf($this->ownMunicipality));
    Filament::setTenant($this->ownMunicipality);

    livewire(ViewZaak::class, ['record' => $this->viewedZaak->id])
        ->assertOk()
        ->assertDontSee(LINKED_ZAAK_PUBLIC_ID)
        ->assertDontSee(__("resources/zaak.columns.{$entry}.label"));
})->with('link entries');

test('a handler with access to the linked zaak sees the link', function (string $entry, ZaakRelatieType $type, bool $viewedIsSubject) {
    $linkedZaak = linkZaak($this->viewedZaak, $this->otherZaaktype, $type, $viewedIsSubject);

    Filament::setCurrentPanel(Filament::getPanel('municipality'));
    $this->actingAs(reviewerOf($this->ownMunicipality, $this->otherMunicipality));
    Filament::setTenant($this->ownMunicipality);

    livewire(ViewZaak::class, ['record' => $this->viewedZaak->id])
        ->assertOk()
        ->assertSee(LINKED_ZAAK_PUBLIC_ID)
        ->assertSee(__("resources/zaak.columns.{$entry}.label"))
        ->assertSee(Filament::getResourceUrl($linkedZaak, 'view'));
})->with('link entries');

test('an advisor without access to the linked zaak does not see the link', function (string $entry, ZaakRelatieType $type, bool $viewedIsSubject) {
    linkZaak($this->viewedZaak, $this->otherZaaktype, $type, $viewedIsSubject);
    [$advisor, $advisory] = advisorAskedOn($this->viewedZaak);

    Filament::setCurrentPanel(Filament::getPanel('advisor'));
    $this->actingAs($advisor);
    Filament::setTenant($advisory);

    livewire(ViewZaak::class, ['record' => $this->viewedZaak->id])
        ->assertOk()
        ->assertDontSee(LINKED_ZAAK_PUBLIC_ID)
        ->assertDontSee(__("resources/zaak.columns.{$entry}.label"));
})->with('link entries');

test('an advisor with access to the linked zaak sees the link', function (string $entry, ZaakRelatieType $type, bool $viewedIsSubject) {
    $linkedZaak = linkZaak($this->viewedZaak, $this->otherZaaktype, $type, $viewedIsSubject);
    [$advisor, $advisory] = advisorAskedOn($this->viewedZaak, $linkedZaak);

    Filament::setCurrentPanel(Filament::getPanel('advisor'));
    $this->actingAs($advisor);
    Filament::setTenant($advisory);

    livewire(ViewZaak::class, ['record' => $this->viewedZaak->id])
        ->assertOk()
        ->assertSee(LINKED_ZAAK_PUBLIC_ID)
        ->assertSee(__("resources/zaak.columns.{$entry}.label"));
})->with('link entries');

test('the organiser sees the link to its own zaak in another municipality', function (string $entry, ZaakRelatieType $type, bool $viewedIsSubject) {
    $linkedZaak = linkZaak($this->viewedZaak, $this->otherZaaktype, $type, $viewedIsSubject);

    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    $this->actingAs($this->organiser);
    Filament::setTenant($this->organisation);

    livewire(OrganiserViewZaak::class, ['record' => $this->viewedZaak->id])
        ->assertOk()
        ->assertSee(LINKED_ZAAK_PUBLIC_ID)
        ->assertSee(__("resources/zaak.columns.{$entry}.label"))
        ->assertSee(Filament::getResourceUrl($linkedZaak, 'view'));
})->with('link entries');
