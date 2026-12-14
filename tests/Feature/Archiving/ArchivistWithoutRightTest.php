<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\EditArchiveUser;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\ListArchiveUsers;
use App\Filament\Municipality\Resources\ReviewerUserResource\Pages\ListReviewerUsers;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use Filament\Facades\Filament;
use Spatie\Activitylog\Models\Activity;

use function Pest\Livewire\livewire;

/*
 * An archivist only works through an archive right. One that is linked to a
 * municipality without a right has to stay findable for the admins of that
 * municipality, so they can give a right or another role again.
 */

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $this->municipality = Municipality::factory()->create();

    // Records created while a tenant is booted are pinned to that tenant, so
    // the second municipality is made before booting one.
    $this->otherMunicipality = Municipality::factory()->create();

    $this->municipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin, 'email' => 'admin.a@example.com']);
    $this->municipality->users()->attach($this->municipalityAdmin);

    $this->otherAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin, 'email' => 'admin.b@example.com']);
    $this->otherMunicipality->users()->attach($this->otherAdmin);

    $this->withoutRight = User::factory()->create(['role' => Role::Archivist, 'email' => 'archivist.without.right@example.com']);
    $this->municipality->users()->attach($this->withoutRight);

    $this->withRight = User::factory()->create(['role' => Role::Archivist, 'email' => 'archivist.with.right@example.com']);
    $this->municipality->users()->attach($this->withRight, ['archive_role' => ArchiveRole::Reviewer->value]);

    $this->actingAs($this->municipalityAdmin);

    Filament::setTenant($this->municipality);
    Filament::bootCurrentPanel();
});

function rightIn(User $user, Municipality $municipality): ?ArchiveRole
{
    return User::find($user->id)->archiveRoleIn($municipality->id);
}

function actAsAdminOf(User $admin, Municipality $municipality): void
{
    test()->actingAs($admin);
    Filament::setTenant($municipality);
}

// --- Visibility ---

test('the archive list shows an archivist linked without a right, with that status', function () {
    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$this->withoutRight, $this->withRight])
        ->assertSee(__('municipality/resources/archive_user.columns.role.without_right'));
});

test('an archivist with a right is listed as before, without the status or the grant action', function () {
    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$this->withRight])
        ->assertTableActionHidden('grantArchiveRole', $this->withRight)
        ->assertTableActionVisible('revokeArchiveRole', $this->withRight)
        ->assertTableColumnStateSet('archive_role', ArchiveRole::Reviewer->value, $this->withRight);

    expect(User::find($this->withRight->id)->role)->toBe(Role::Archivist)
        ->and(rightIn($this->withRight, $this->municipality))->toBe(ArchiveRole::Reviewer);
});

test('the archive list still leaves out users without a right who are not archivists', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $admin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->municipality->users()->attach($admin);

    livewire(ListArchiveUsers::class)
        ->assertCanNotSeeTableRecords([$reviewer, $admin, $this->municipalityAdmin]);
});

test('an archivist detached from the municipality is not listed', function () {
    $detached = User::factory()->create(['role' => Role::Archivist]);

    livewire(ListArchiveUsers::class)
        ->assertCanNotSeeTableRecords([$detached]);
});

test('an admin of another municipality does not see an archivist without a right here', function () {
    $elsewhere = User::factory()->create(['role' => Role::Archivist]);
    $this->otherMunicipality->users()->attach($elsewhere);

    livewire(ListArchiveUsers::class)
        ->assertCanNotSeeTableRecords([$elsewhere]);

    actAsAdminOf($this->otherAdmin, $this->otherMunicipality);

    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$elsewhere])
        ->assertCanNotSeeTableRecords([$this->withoutRight, $this->withRight]);
});

test('an archivist with a right elsewhere but none here is listed here without a right', function () {
    $this->otherMunicipality->users()->attach($this->withoutRight, ['archive_role' => ArchiveRole::Coordinator->value]);

    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$this->withoutRight])
        ->assertTableActionVisible('grantArchiveRole', $this->withoutRight);
});

// --- Giving a right again ---

test('an admin can give an archivist without a right an archive right again', function (ArchiveRole $archiveRole) {
    livewire(ListArchiveUsers::class)
        ->assertTableActionVisible('grantArchiveRole', $this->withoutRight)
        ->callTableAction('grantArchiveRole', $this->withoutRight, data: ['archive_role' => $archiveRole->value])
        ->assertHasNoTableActionErrors();

    expect(rightIn($this->withoutRight, $this->municipality))->toBe($archiveRole)
        ->and(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist);
})->with([
    'coordinator' => [ArchiveRole::Coordinator],
    'reviewer' => [ArchiveRole::Reviewer],
]);

test('giving a right only accepts an archive right', function (string $value) {
    livewire(ListArchiveUsers::class)
        ->callTableAction('grantArchiveRole', $this->withoutRight, data: ['archive_role' => $value])
        ->assertHasTableActionErrors(['archive_role']);

    expect(rightIn($this->withoutRight, $this->municipality))->toBeNull()
        ->and(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist);
})->with([
    'empty' => [''],
    'a role' => [Role::MunicipalityAdmin->value],
]);

test('the right column of an archivist without a right shows none, and picking a right grants it', function () {
    livewire(ListArchiveUsers::class)
        ->assertTableColumnStateSet('archive_role', null, $this->withoutRight)
        ->call('updateTableColumnState', 'archive_role', $this->withoutRight->getKey(), '');

    expect(rightIn($this->withoutRight, $this->municipality))->toBeNull();

    livewire(ListArchiveUsers::class)
        ->call('updateTableColumnState', 'archive_role', $this->withoutRight->getKey(), ArchiveRole::Reviewer->value);

    expect(rightIn($this->withoutRight, $this->municipality))->toBe(ArchiveRole::Reviewer)
        ->and(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist);
});

test('the edit page opens for an archivist without a right and saving gives the right', function () {
    livewire(EditArchiveUser::class, ['record' => $this->withoutRight->getRouteKey()])
        ->assertOk()
        ->fillForm(['archive_role' => ArchiveRole::Coordinator->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(rightIn($this->withoutRight, $this->municipality))->toBe(ArchiveRole::Coordinator);
});

// --- Another role ---

test('an admin can give an archivist without a right another role', function (Role $role) {
    livewire(ListArchiveUsers::class)
        ->assertTableActionEnabled('changeRole', $this->withoutRight)
        ->callTableAction('changeRole', $this->withoutRight, data: ['role' => $role->value])
        ->assertHasNoTableActionErrors();

    expect(User::find($this->withoutRight->id)->role)->toBe($role)
        ->and(rightIn($this->withoutRight, $this->municipality))->toBeNull()
        ->and(User::find($this->withoutRight->id)->municipalities()->pluck('municipalities.id')->all())
        ->toBe([$this->municipality->id]);
})->with([
    'reviewer' => [Role::Reviewer],
    'coordinator' => [Role::Coordinator],
    'municipality admin' => [Role::MunicipalityAdmin],
    'reviewer municipality admin' => [Role::ReviewerMunicipalityAdmin],
]);

test('an archivist given the reviewer role moves to the reviewer list', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('changeRole', $this->withoutRight, data: ['role' => Role::Reviewer->value]);

    livewire(ListReviewerUsers::class)
        ->assertCanSeeTableRecords([User::find($this->withoutRight->id)]);

    livewire(ListArchiveUsers::class)
        ->assertCanNotSeeTableRecords([User::find($this->withoutRight->id)]);
});

test('an archivist with a right keeps that right when given another role', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('changeRole', $this->withRight, data: ['role' => Role::Reviewer->value])
        ->assertHasNoTableActionErrors();

    expect(User::find($this->withRight->id)->role)->toBe(Role::Reviewer)
        ->and(rightIn($this->withRight, $this->municipality))->toBe(ArchiveRole::Reviewer);
});

test('another role is limited to the roles of the reviewer form', function (Role $role) {
    livewire(ListArchiveUsers::class)
        ->callTableAction('changeRole', $this->withoutRight, data: ['role' => $role->value])
        ->assertHasTableActionErrors(['role']);

    expect(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist);
})->with([
    'platform admin' => [Role::Admin],
    'organiser' => [Role::Organiser],
    'advisor' => [Role::Advisor],
    'koppeling beheerder' => [Role::KoppelingBeheerder],
]);

test('the role of an archivist who also belongs to another municipality cannot be changed here', function () {
    $this->otherMunicipality->users()->attach($this->withoutRight);

    livewire(ListArchiveUsers::class)
        ->assertTableActionDisabled('changeRole', $this->withoutRight);

    rescue(function () {
        livewire(ListArchiveUsers::class)
            ->callTableAction('changeRole', $this->withoutRight, data: ['role' => Role::MunicipalityAdmin->value]);
    }, report: false);

    expect(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist);
});

test('the change role action is not offered for users who are not archivists', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(ListArchiveUsers::class)
        ->assertTableActionHidden('changeRole', $reviewer)
        ->assertTableActionHidden('grantArchiveRole', $reviewer);
});

// --- Removing an archivist without a right ---

test('an archivist without a right can be removed from the municipality', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $this->withoutRight)
        ->assertNotified(__('municipality/resources/archive_user.actions.revoke.notification_without_right'))
        ->assertCanNotSeeTableRecords([$this->withoutRight]);

    expect(User::find($this->withoutRight->id))->not->toBeNull()
        ->and(User::find($this->withoutRight->id)->municipalities()->count())->toBe(0);
});

// --- Tenant isolation and authorization ---

test('an admin of another municipality cannot act on an archivist here through a forged record key', function (string $action, array $data) {
    actAsAdminOf($this->otherAdmin, $this->otherMunicipality);

    rescue(function () use ($action, $data) {
        livewire(ListArchiveUsers::class)
            ->callTableAction($action, $this->withoutRight->getKey(), data: $data);
    }, report: false);

    expect(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist)
        ->and(rightIn($this->withoutRight, $this->municipality))->toBeNull()
        ->and(User::find($this->withoutRight->id)->municipalities()->pluck('municipalities.id')->all())
        ->toBe([$this->municipality->id]);
})->with([
    'grant' => ['grantArchiveRole', ['archive_role' => ArchiveRole::Coordinator->value]],
    'change role' => ['changeRole', ['role' => Role::MunicipalityAdmin->value]],
    'remove' => ['revokeArchiveRole', []],
]);

test('an admin of another municipality cannot open the edit page of an archivist without a right here', function () {
    actAsAdminOf($this->otherAdmin, $this->otherMunicipality);

    rescue(function () {
        livewire(EditArchiveUser::class, ['record' => $this->withoutRight->getRouteKey()])
            ->fillForm(['archive_role' => ArchiveRole::Coordinator->value])
            ->call('save');
    }, report: false);

    expect(rightIn($this->withoutRight, $this->municipality))->toBeNull();
});

test('a reviewer of the municipality cannot give a right or role to an archivist without a right', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($reviewer);

    livewire(ListArchiveUsers::class)->assertForbidden();

    rescue(function () {
        livewire(ListArchiveUsers::class)
            ->callTableAction('changeRole', $this->withoutRight, data: ['role' => Role::MunicipalityAdmin->value]);
    }, report: false);

    expect(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist)
        ->and(rightIn($this->withoutRight, $this->municipality))->toBeNull();
});

// --- Activity log ---

test('removing an archivist without a right from the municipality is logged', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $this->withoutRight);

    $activities = Activity::query()->where('event', 'municipality_membership_removed')->get();

    expect($activities)->toHaveCount(1)
        ->and((int) $activities->first()->causer_id)->toBe($this->municipalityAdmin->id)
        ->and((int) $activities->first()->subject_id)->toBe($this->withoutRight->id)
        ->and($activities->first()->properties['municipality_id'])->toBe($this->municipality->id)
        ->and($activities->first()->properties['archive_role'])->toBeNull();
});

test('revoking the right of an archivist logs both the right and the removal', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $this->withRight);

    $removal = Activity::query()->where('event', 'municipality_membership_removed')->sole();
    $rightChange = Activity::query()->where('event', 'archive_role_changed')->sole();

    expect((int) $removal->subject_id)->toBe($this->withRight->id)
        ->and($removal->properties['archive_role'])->toBe(ArchiveRole::Reviewer->value)
        ->and((int) $rightChange->subject_id)->toBe($this->withRight->id)
        ->and($rightChange->properties['old'])->toBe(ArchiveRole::Reviewer->value);
});

test('giving another role is logged with the old and the new role', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('changeRole', $this->withoutRight, data: ['role' => Role::Reviewer->value]);

    $activity = Activity::query()
        ->where('subject_id', $this->withoutRight->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and((int) $activity->causer_id)->toBe($this->municipalityAdmin->id)
        ->and($activity->properties['old']['role'] ?? null)->toBe(Role::Archivist->value)
        ->and($activity->properties['attributes']['role'] ?? null)->toBe(Role::Reviewer->value);
});

// --- Each layer on its own ---

test('the archive team scope only holds the team of the given municipality', function () {
    $archivistElsewhere = User::factory()->create(['role' => Role::Archivist]);
    $this->otherMunicipality->users()->attach($archivistElsewhere);

    $reviewerWithRightElsewhere = User::factory()->create(['role' => Role::Reviewer]);
    $this->otherMunicipality->users()->attach($reviewerWithRightElsewhere, ['archive_role' => ArchiveRole::Coordinator->value]);

    // The panel scopes resource models to the tenant globally; the scope has
    // to hold the team on its own, so that layer is left out here.
    $ids = MunicipalityUser::query()
        ->withoutGlobalScope(Filament::getCurrentPanel()->getTenancyScopeName())
        ->archiveTeam($this->municipality->id)
        ->get()
        ->pluck('id')
        ->sort()
        ->values()
        ->all();

    expect($ids)->toBe(collect([$this->withoutRight->id, $this->withRight->id])->sort()->values()->all());
});

test('the policy only lets admins of a shared municipality update an archivist', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $archivist = User::find($this->withoutRight->id);

    expect(User::find($this->otherAdmin->id)->can('update', $archivist))->toBeFalse()
        ->and(User::find($this->municipalityAdmin->id)->can('update', $archivist))->toBeTrue()
        ->and(User::find($reviewer->id)->can('update', $archivist))->toBeFalse();
});

test('an admin of two municipalities only changes the archivist in the current one', function () {
    $this->otherMunicipality->users()->attach($this->municipalityAdmin);
    $this->otherMunicipality->users()->attach($this->withoutRight, ['archive_role' => ArchiveRole::Coordinator->value]);

    livewire(ListArchiveUsers::class)
        ->callTableAction('grantArchiveRole', $this->withoutRight, data: ['archive_role' => ArchiveRole::Reviewer->value]);

    expect(rightIn($this->withoutRight, $this->municipality))->toBe(ArchiveRole::Reviewer)
        ->and(rightIn($this->withoutRight, $this->otherMunicipality))->toBe(ArchiveRole::Coordinator);

    rescue(function () {
        livewire(ListArchiveUsers::class)
            ->callTableAction('changeRole', $this->withoutRight, data: ['role' => Role::Reviewer->value]);
    }, report: false);

    expect(User::find($this->withoutRight->id)->role)->toBe(Role::Archivist);

    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $this->withoutRight);

    expect(User::find($this->withoutRight->id)->municipalities()->pluck('municipalities.id')->all())
        ->toBe([$this->otherMunicipality->id])
        ->and(rightIn($this->withoutRight, $this->otherMunicipality))->toBe(ArchiveRole::Coordinator);
});

test('revoking the right of an archivist with a right still says the right was revoked', function () {
    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $this->withRight)
        ->assertNotified(__('municipality/resources/archive_user.actions.revoke.notification'));
});
