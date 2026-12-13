<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Archiving;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\EditArchiveUser;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\ListArchiveUsers;
use App\Filament\Municipality\Resources\ReviewerUserResource\Pages\ListReviewerUsers;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Users\ReviewerUser;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $this->municipality = Municipality::factory()->create();

    $this->municipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->municipality->users()->attach($this->municipalityAdmin);

    $this->actingAs($this->municipalityAdmin);

    Filament::setTenant($this->municipality);
    Filament::bootCurrentPanel();
});

function archiveRoleOf(User $user, Municipality $municipality): ?ArchiveRole
{
    return User::find($user->id)->archiveRoleIn($municipality->id);
}

test('a municipality admin can grant an archive right to a reviewer who keeps their role', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    livewire(ListReviewerUsers::class)
        ->assertCanSeeTableRecords([$reviewer])
        ->call('updateTableColumnState', 'archive_role', $reviewer->getKey(), ArchiveRole::Coordinator->value);

    expect(User::find($reviewer->id))->toBeInstanceOf(ReviewerUser::class)
        ->and($reviewer->refresh()->role)->toBe(Role::Reviewer)
        ->and(archiveRoleOf($reviewer, $this->municipality))->toBe(ArchiveRole::Coordinator);

    // The user shows up on both screens: as reviewer and in the archive team.
    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$reviewer]);

    livewire(ListReviewerUsers::class)
        ->assertCanSeeTableRecords([$reviewer]);
});

test('the reviewer role select no longer offers an archive right as a role', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    rescue(function () use ($reviewer) {
        livewire(ListReviewerUsers::class)
            ->call('updateTableColumnState', 'role', $reviewer->getKey(), 'archive_coordinator');
    }, report: false);

    expect($reviewer->refresh()->role)->toBe(Role::Reviewer);
});

test('a municipality admin can change the archive right of an archive user', function () {
    $archiveUser = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$archiveUser])
        ->call('updateTableColumnState', 'archive_role', $archiveUser->getKey(), ArchiveRole::Coordinator->value);

    expect(archiveRoleOf($archiveUser, $this->municipality))->toBe(ArchiveRole::Coordinator)
        ->and($archiveUser->refresh()->role)->toBe(Role::Archivist);
});

test('the archive list only shows users with an archive right in the current municipality', function () {
    $archiveUser = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    $plainReviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($plainReviewer);

    Filament::setTenant(null);
    $otherMunicipality = Municipality::factory()->create();
    Filament::setTenant($this->municipality);

    // An archive right in another municipality does not count here.
    $elsewhere = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($elsewhere);
    $otherMunicipality->users()->attach($elsewhere, ['archive_role' => ArchiveRole::Coordinator->value]);

    livewire(ListArchiveUsers::class)
        ->assertCanSeeTableRecords([$archiveUser])
        ->assertCanNotSeeTableRecords([$plainReviewer, $elsewhere]);
});

test('revoking the archive right keeps the account and role of a reviewer', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer, ['archive_role' => ArchiveRole::Coordinator->value]);

    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $reviewer)
        ->assertCanNotSeeTableRecords([$reviewer]);

    expect(User::find($reviewer->id))->not->toBeNull()
        ->and($reviewer->refresh()->role)->toBe(Role::Reviewer)
        ->and($reviewer->municipalities()->pluck('municipalities.id')->all())->toBe([$this->municipality->id])
        ->and(archiveRoleOf($reviewer, $this->municipality))->toBeNull();
});

test('revoking the archive right detaches an archivist from the municipality', function () {
    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $archivist);

    expect(User::find($archivist->id))->not->toBeNull()
        ->and($archivist->municipalities()->count())->toBe(0);
});

// --- Authorization on the archive user resource ---

test('a municipality admin can open the edit page of an archive user', function () {
    $archiveUser = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(EditArchiveUser::class, ['record' => $archiveUser->getRouteKey()])
        ->assertOk()
        ->assertSchemaStateSet(['archive_role' => ArchiveRole::Reviewer->value]);
});

test('the edit form changes the archive right and leaves the role alone', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(EditArchiveUser::class, ['record' => $reviewer->getRouteKey()])
        ->fillForm(['archive_role' => ArchiveRole::Coordinator->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($reviewer->refresh()->role)->toBe(Role::Reviewer)
        ->and(archiveRoleOf($reviewer, $this->municipality))->toBe(ArchiveRole::Coordinator);
});

test('the edit form only accepts an archive right', function () {
    $archiveUser = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(EditArchiveUser::class, ['record' => $archiveUser->getRouteKey()])
        ->fillForm(['archive_role' => Role::MunicipalityAdmin->value])
        ->call('save')
        ->assertHasFormErrors(['archive_role']);

    expect($archiveUser->refresh()->role)->toBe(Role::Archivist)
        ->and(archiveRoleOf($archiveUser, $this->municipality))->toBe(ArchiveRole::Reviewer);
});

test('a municipality admin of another municipality cannot edit an archive user', function () {
    $archiveUser = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    // Records created while a tenant is booted are pinned to that tenant, so
    // the second municipality is made outside the tenant context.
    Filament::setTenant(null);
    $otherMunicipality = Municipality::factory()->create();
    Filament::setTenant($this->municipality);

    $outsider = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $otherMunicipality->users()->attach($outsider);

    $this->actingAs($outsider);

    livewire(EditArchiveUser::class, ['record' => $archiveUser->getRouteKey()])->assertForbidden();
});

test('a reviewer of the same municipality is forbidden from the archive user list page', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($reviewer);

    // The cluster navigation hides this screen, but navigation does not gate
    // the route: opening the url directly has to be refused as well.
    livewire(ListArchiveUsers::class)->assertForbidden();
});

test('an archive coordinator is forbidden from managing archive users', function () {
    $coordinator = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($coordinator, ['archive_role' => ArchiveRole::Coordinator->value]);

    $this->actingAs($coordinator);

    livewire(ListArchiveUsers::class)->assertForbidden();
});

test('a reviewer cannot change an archive right through the inline column', function () {
    $archiveUser = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($reviewer);

    // The page is already out of reach for this role, so the call may never
    // arrive at the column; assert on the stored right either way.
    rescue(function () use ($archiveUser) {
        livewire(ListArchiveUsers::class)
            ->call('updateTableColumnState', 'archive_role', $archiveUser->getKey(), ArchiveRole::Coordinator->value);
    }, report: false);

    expect(archiveRoleOf($archiveUser, $this->municipality))->toBe(ArchiveRole::Reviewer);
});

test('the archive right column cannot hand out a role', function (Role $role) {
    $archiveUser = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archiveUser, ['archive_role' => ArchiveRole::Reviewer->value]);

    rescue(function () use ($archiveUser, $role) {
        livewire(ListArchiveUsers::class)
            ->call('updateTableColumnState', 'archive_role', $archiveUser->getKey(), $role->value);
    }, report: false);

    expect($archiveUser->refresh()->role)->toBe(Role::Archivist)
        ->and(archiveRoleOf($archiveUser, $this->municipality))->toBe(ArchiveRole::Reviewer);
})->with([
    'municipality admin' => [Role::MunicipalityAdmin],
    'reviewer municipality admin' => [Role::ReviewerMunicipalityAdmin],
]);

// --- Access to the archive module follows the right, not the role ---

test('the archive module opens for a reviewer with an archive right in the current municipality', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer, ['archive_role' => ArchiveRole::Reviewer->value]);

    $this->actingAs($reviewer);

    expect(Archiving::canAccess())->toBeTrue();
});

test('the archive module stays closed without an archive right', function (Role $role) {
    $user = User::factory()->create(['role' => $role]);
    $this->municipality->users()->attach($user);

    $this->actingAs($user);

    expect(Archiving::canAccess())->toBeFalse();
})->with([
    'reviewer' => [Role::Reviewer],
    'municipality admin' => [Role::MunicipalityAdmin],
    'archivist without a right' => [Role::Archivist],
]);

test('an archive right in another municipality does not open the module here', function () {
    Filament::setTenant(null);
    $otherMunicipality = Municipality::factory()->create();
    Filament::setTenant($this->municipality);

    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);
    $otherMunicipality->users()->attach($reviewer, ['archive_role' => ArchiveRole::Coordinator->value]);

    $this->actingAs($reviewer);

    expect(Archiving::canAccess())->toBeFalse();

    Filament::setTenant($otherMunicipality);

    expect(Archiving::canAccess())->toBeTrue();
});

test('the archive screen does not clear an archive right through an empty value', function (?string $value) {
    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);

    // Without a right the archivist would stay linked but drop out of every
    // user list; revoking goes through the revoke action, which detaches.
    rescue(function () use ($archivist, $value) {
        livewire(ListArchiveUsers::class)
            ->call('updateTableColumnState', 'archive_role', $archivist->getKey(), $value);
    }, report: false);

    expect(archiveRoleOf($archivist, $this->municipality))->toBe(ArchiveRole::Reviewer);
})->with([
    'empty string' => [''],
    'null' => [null],
    'unknown value' => ['archivist'],
]);
