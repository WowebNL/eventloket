<?php

declare(strict_types=1);

use App\Enums\AdviceStatus;
use App\Enums\ArchiveRole;
use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\Role;
use App\Enums\ThreadType;
use App\Filament\Municipality\Widgets\MunicipalityCalendarWidget;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\Threads\AdviceThread;
use App\Models\Threads\OrganiserThread;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Policies\AdviceThreadPolicy;
use App\Policies\OrganiserThreadPolicy;
use App\Policies\ThreadPolicy;
use App\Policies\ZaakPolicy;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\ZgwHttpFake;

/*
 * An archivist works in a municipality through its archive right only. These
 * tests pin that every route to the zaken of a municipality follows that
 * right for an archivist, while members with another role keep their access.
 */

beforeEach(function () {
    Http::fake([ZgwHttpFake::$baseUrl.'*' => Http::response('pdf-content', 200)]);

    $this->withRight = Municipality::factory()->create();
    $this->withoutRight = Municipality::factory()->create();

    $organisation = Organisation::factory()->create();

    $this->zaakWithRight = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create(['municipality_id' => $this->withRight->id])->id,
        'organisation_id' => $organisation->id,
    ]);
    $this->zaakWithoutRight = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create(['municipality_id' => $this->withoutRight->id])->id,
        'organisation_id' => $organisation->id,
    ]);

    foreach ([$this->zaakWithRight, $this->zaakWithoutRight] as $zaak) {
        Cache::forever("zaak.{$zaak->id}.documenten", collect([
            new Informatieobject(
                uuid: 'doc-uuid-1',
                url: ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobject/doc-uuid-1',
                creatiedatum: now()->toIso8601String(),
                titel: 'Test Document',
                vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
                auteur: 'Test',
                versie: 1,
                bestandsnaam: 'test.pdf',
                inhoud: ZgwHttpFake::$baseUrl.'/documenten/api/v1/enkelvoudiginformatieobject/doc-uuid-1/download',
                beschrijving: 'Test beschrijving',
                informatieobjecttype: ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
                formaat: 'application/pdf',
                locked: false,
            ),
        ]));
    }

    // Linked to both municipalities, with an archive right in only one.
    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $this->withRight->users()->attach($archivist, ['archive_role' => ArchiveRole::Coordinator->value]);
    $this->withoutRight->users()->attach($archivist);

    $this->archivist = User::find($archivist->id);
});

function archivistZip(Zaak $zaak, User $user): string
{
    $token = (string) Str::uuid();
    Storage::put("zips/{$token}.zip", 'zip-content');
    Cache::put("document_zip.{$token}", [
        'path' => "zips/{$token}.zip",
        'zaak_id' => $zaak->id,
        'user_id' => $user->id,
    ], now()->addDay());

    return $token;
}

test('an archivist views a zaak and its activity only where they hold an archive right', function () {
    $policy = new ZaakPolicy;

    expect($policy->view($this->archivist, $this->zaakWithRight))->toBeTrue()
        ->and($policy->viewActivity($this->archivist, $this->zaakWithRight))->toBeTrue()
        ->and($policy->view($this->archivist, $this->zaakWithoutRight))->toBeFalse()
        ->and($policy->viewActivity($this->archivist, $this->zaakWithoutRight))->toBeFalse();
});

test('an archivist linked to a single municipality without a right sees none of its zaken', function () {
    $municipality = Municipality::factory()->create();
    $zaak = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create(['municipality_id' => $municipality->id])->id,
        'organisation_id' => Organisation::factory()->create()->id,
    ]);

    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $municipality->users()->attach($archivist);
    $archivist = User::find($archivist->id);

    $policy = new ZaakPolicy;

    expect($policy->view($archivist, $zaak))->toBeFalse()
        ->and($policy->viewActivity($archivist, $zaak))->toBeFalse()
        ->and($archivist->canAccessTenant($municipality))->toBeFalse()
        ->and($archivist->getTenants(filament()->getPanel('municipality')))->toBeEmpty();
});

test('an archivist enters only the municipalities where they hold an archive right', function () {
    /** @var MunicipalityUser $archivist */
    $archivist = $this->archivist;

    expect($archivist->canAccessTenant($this->withRight))->toBeTrue()
        ->and($archivist->canAccessTenant($this->withoutRight))->toBeFalse()
        ->and($archivist->getTenants(filament()->getPanel('municipality'))->pluck('id')->all())
        ->toBe([$this->withRight->id]);
});

test('an archivist reads the threads of a zaak only where they hold an archive right', function () {
    foreach ([$this->zaakWithRight, $this->zaakWithoutRight] as $zaak) {
        $threads[$zaak->id] = [
            'organiser' => OrganiserThread::create([
                'zaak_id' => $zaak->id,
                'type' => ThreadType::Organiser,
                'title' => 'Test thread',
            ]),
            'advice' => AdviceThread::create([
                'zaak_id' => $zaak->id,
                'type' => ThreadType::Advice,
                'title' => 'Test advice',
                'advice_status' => AdviceStatus::Concept,
            ]),
        ];
    }

    foreach ([$this->zaakWithRight->id => true, $this->zaakWithoutRight->id => false] as $zaakId => $expected) {
        expect((new OrganiserThreadPolicy)->view($this->archivist, $threads[$zaakId]['organiser']))->toBe($expected)
            ->and((new AdviceThreadPolicy)->view($this->archivist, $threads[$zaakId]['advice']))->toBe($expected)
            ->and((new ThreadPolicy)->view($this->archivist, $threads[$zaakId]['organiser']))->toBe($expected);
    }
});

test('an archivist opens a document only where they hold an archive right', function () {
    $this->actingAs($this->archivist)
        ->get(route('zaak.documents.view', [$this->zaakWithRight, 'doc-uuid-1', 'view']))
        ->assertOk();

    $this->actingAs($this->archivist)
        ->get(route('zaak.documents.view', [$this->zaakWithoutRight, 'doc-uuid-1', 'download']))
        ->assertForbidden();
});

test('an archivist downloads a document zip only where they hold an archive right', function () {
    $this->actingAs($this->archivist)
        ->get(route('zaak.documents.zip', [$this->zaakWithRight, archivistZip($this->zaakWithRight, $this->archivist)]))
        ->assertOk();

    $this->actingAs($this->archivist)
        ->get(route('zaak.documents.zip', [$this->zaakWithoutRight, archivistZip($this->zaakWithoutRight, $this->archivist)]))
        ->assertForbidden();
});

test('an archivist reaches the zaken pages only of a municipality where they hold an archive right', function () {
    $this->archivist->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

    $this->actingAs($this->archivist)
        ->get(route('filament.municipality.resources.zaken.index', ['tenant' => $this->withRight->id]))
        ->assertOk();

    $this->actingAs($this->archivist)
        ->get(route('filament.municipality.resources.zaken.index', ['tenant' => $this->withoutRight->id]))
        ->assertNotFound();

    $this->actingAs($this->archivist)
        ->get(route('filament.municipality.resources.zaken.view', ['tenant' => $this->withoutRight->id, 'record' => $this->zaakWithoutRight->id]))
        ->assertNotFound();
});

test('an archive right covers no zaak whose zaaktype has no municipality', function () {
    $zaak = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create(['municipality_id' => null])->id,
        'organisation_id' => Organisation::factory()->create()->id,
    ]);

    $policy = new ZaakPolicy;

    expect($policy->view($this->archivist, $zaak))->toBeFalse()
        ->and($policy->viewActivity($this->archivist, $zaak))->toBeFalse();
});

test('the calendar links an archivist to a zaak only where they hold an archive right', function () {
    $this->actingAs($this->archivist);

    $action = (new MunicipalityCalendarWidget)->viewActionFooterAction();

    expect($action->record($this->zaakWithRight)->isVisible())->toBeTrue()
        ->and($action->record($this->zaakWithoutRight)->isVisible())->toBeFalse();
});

test('members with another role keep their access to the zaken of their municipality', function (Role $role, ?ArchiveRole $archiveRole) {
    $user = User::factory()->create(['role' => $role]);
    $this->withoutRight->users()->attach($user, ['archive_role' => $archiveRole?->value]);
    $user = User::find($user->id);

    $policy = new ZaakPolicy;

    expect($policy->view($user, $this->zaakWithoutRight))->toBeTrue()
        ->and($policy->viewActivity($user, $this->zaakWithoutRight))->toBeTrue()
        ->and($user->canAccessTenant($this->withoutRight))->toBeTrue()
        ->and($policy->view($user, $this->zaakWithRight))->toBeFalse();
})->with([
    'reviewer without an archive right' => [Role::Reviewer, null],
    'reviewer with an archive right' => [Role::Reviewer, ArchiveRole::Reviewer],
    'coordinator with an archive right' => [Role::Coordinator, ArchiveRole::Coordinator],
    'municipality admin without an archive right' => [Role::MunicipalityAdmin, null],
]);
