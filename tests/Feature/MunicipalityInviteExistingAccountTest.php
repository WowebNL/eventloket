<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Settings\Resources\MunicipalityAdminUserResource\Pages\ListMunicipalityAdminUsers;
use App\Filament\Municipality\Resources\ReviewerUserResource\Pages\ListReviewerUsers;
use App\Livewire\AcceptInvites\AcceptMunicipalityInvite;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    Mail::fake();

    $this->municipality = Municipality::factory()->create();

    $this->municipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->municipality->users()->attach($this->municipalityAdmin);
});

function roleInvite(Municipality $municipality, string $email, Role $role): MunicipalityInvite
{
    $invite = MunicipalityInvite::create([
        'email' => $email,
        'role' => $role,
        'token' => Str::uuid(),
    ]);

    $invite->municipalities()->attach($municipality->id);

    return $invite;
}

// --- Accepting: the role is set ---

test('an account of only this municipality accepts and gets the invited role, keeping its archive right', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer, ['archive_role' => ArchiveRole::Reviewer->value]);

    $invite = roleInvite($this->municipality, $reviewer->email, Role::Coordinator);

    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertRedirect(route('filament.municipality.pages.dashboard', ['tenant' => $this->municipality->id]));

    $user = User::find($reviewer->id);

    expect($user->role)->toBe(Role::Coordinator)
        ->and($user->archiveRoleIn($this->municipality->id))->toBe(ArchiveRole::Reviewer)
        ->and($user->municipalities()->count())->toBe(1)
        ->and(MunicipalityInvite::find($invite->id))->toBeNull();

    // The role change is in the activity log, through the user's own logging.
    $activity = Activity::query()
        ->where('subject_id', $reviewer->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and((int) $activity->causer_id)->toBe($reviewer->id)
        ->and($activity->properties['attributes']['role'] ?? null)->toBe(Role::Coordinator->value)
        ->and($activity->properties['old']['role'] ?? null)->toBe(Role::Reviewer->value);
});

test('an account without any municipality accepts and gets the invited role', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);

    $invite = roleInvite($this->municipality, $reviewer->email, Role::MunicipalityAdmin);

    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertRedirect();

    $user = User::find($reviewer->id);

    expect($user->role)->toBe(Role::MunicipalityAdmin)
        ->and($user->municipalities()->pluck('municipalities.id')->all())->toBe([$this->municipality->id]);
});

// --- Accepting: refused ---

test('an account that also belongs to another municipality cannot accept', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);
    $other = Municipality::factory()->create();
    $other->users()->attach($reviewer);

    // The invite may predate the link to the other municipality.
    $invite = roleInvite($this->municipality, $reviewer->email, Role::Coordinator);

    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertNotified(__('shared/pages/accept-invite.not_acceptable'))
        ->assertNoRedirect();

    expect(User::find($reviewer->id)->role)->toBe(Role::Reviewer)
        ->and(MunicipalityInvite::find($invite->id))->not->toBeNull();
});

test('an account with a role the municipality cannot hand out cannot accept', function (Role $role) {
    $user = User::factory()->create(['role' => $role]);

    $invite = roleInvite($this->municipality, $user->email, Role::Reviewer);

    $this->actingAs($user);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertNotified(__('shared/pages/accept-invite.not_acceptable'))
        ->assertNoRedirect();

    expect(User::find($user->id)->role)->toBe($role)
        ->and(User::find($user->id)->municipalities()->count())->toBe(0);
})->with([
    'archivist' => [Role::Archivist],
    'organiser' => [Role::Organiser],
    'advisor' => [Role::Advisor],
    'koppeling beheerder' => [Role::KoppelingBeheerder],
    'admin' => [Role::Admin],
]);

test('an existing account cannot accept an invite as koppeling beheerder', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $invite = roleInvite($this->municipality, $reviewer->email, Role::KoppelingBeheerder);

    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertNotified(__('shared/pages/accept-invite.not_acceptable'))
        ->assertNoRedirect();

    expect(User::find($reviewer->id)->role)->toBe(Role::Reviewer);
});

// --- Inviting ---

test('the reviewer invite refuses an existing account that cannot take the role here', function (Closure $makeUser, string $reason) {
    $user = $makeUser($this->municipality);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListReviewerUsers::class)
        ->callAction('invite', [
            'email' => $user->email,
            'is_coordinator' => false,
        ])
        ->assertHasActionErrors(['email' => __("shared/municipality-invite.existing_account.$reason")]);

    expect(MunicipalityInvite::where('email', $user->email)->exists())->toBeFalse();
})->with([
    // Invited as reviewer, so the role would change in the other municipality.
    'a member of another municipality too, with another role' => [function (Municipality $municipality) {
        $user = User::factory()->create(['role' => Role::Coordinator]);
        $municipality->users()->attach($user);
        Municipality::factory()->create()->users()->attach($user);

        return $user;
    }, 'other_municipality'],
    'an archivist' => [fn () => User::factory()->create(['role' => Role::Archivist]), 'role_not_allowed'],
    'an organiser' => [fn () => User::factory()->create(['role' => Role::Organiser]), 'role_not_allowed'],
    'an advisor' => [fn () => User::factory()->create(['role' => Role::Advisor]), 'role_not_allowed'],
    'a koppeling beheerder' => [fn () => User::factory()->create(['role' => Role::KoppelingBeheerder]), 'role_not_allowed'],
    'an admin' => [fn () => User::factory()->create(['role' => Role::Admin]), 'role_not_allowed'],
    'a deleted account' => [function () {
        $user = User::factory()->create(['role' => Role::Reviewer]);
        $user->delete();

        return $user;
    }, 'deleted_account'],
]);

test('the reviewer invite accepts an existing account of only this municipality', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListReviewerUsers::class)
        ->callAction('invite', [
            'email' => $reviewer->email,
            'is_coordinator' => true,
        ])
        ->assertHasNoActionErrors();

    expect(MunicipalityInvite::where('email', $reviewer->email)->sole()->role)->toBe(Role::Coordinator);
});

test('the municipality admin invite refuses an account of another municipality and an existing account as koppeling beheerder', function (Role $invitedRole, bool $otherMunicipality, string $reason) {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    if ($otherMunicipality) {
        Municipality::factory()->create()->users()->attach($reviewer);
    }

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListMunicipalityAdminUsers::class)
        ->callAction('invite', [
            'email' => $reviewer->email,
            'municipalities' => [$this->municipality->id],
            'role' => $invitedRole->value,
        ])
        ->assertHasActionErrors(['email' => __("shared/municipality-invite.existing_account.$reason")]);

    expect(MunicipalityInvite::where('email', $reviewer->email)->exists())->toBeFalse();
})->with([
    'another municipality' => [Role::MunicipalityAdmin, true, 'other_municipality'],
    'as koppeling beheerder' => [Role::KoppelingBeheerder, false, 'koppeling_beheerder'],
]);

test('the municipality admin invite accepts an existing account of only this municipality', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListMunicipalityAdminUsers::class)
        ->callAction('invite', [
            'email' => $reviewer->email,
            'municipalities' => [$this->municipality->id],
            'role' => Role::ReviewerMunicipalityAdmin->value,
        ])
        ->assertHasNoActionErrors();

    expect(MunicipalityInvite::where('email', $reviewer->email)->sole()->role)->toBe(Role::ReviewerMunicipalityAdmin);
});

// --- The same role in another municipality ---

test('an account of another municipality can be invited and accept with the role it already has', function () {
    $other = Municipality::factory()->create();
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $other->users()->attach($reviewer, ['archive_role' => ArchiveRole::Coordinator->value]);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListReviewerUsers::class)
        ->callAction('invite', [
            'email' => $reviewer->email,
            'is_coordinator' => false,
        ])
        ->assertHasNoActionErrors();

    $invite = MunicipalityInvite::where('email', $reviewer->email)->sole();

    Filament::setTenant(null);
    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertRedirect(route('filament.municipality.pages.dashboard', ['tenant' => $this->municipality->id]));

    $user = User::find($reviewer->id);

    expect($user->role)->toBe(Role::Reviewer)
        ->and($user->archiveRoleIn($other->id))->toBe(ArchiveRole::Coordinator)
        ->and($user->municipalities()->pluck('municipalities.id')->sort()->values()->all())
        ->toBe(collect([$this->municipality->id, $other->id])->sort()->values()->all())
        ->and(MunicipalityInvite::find($invite->id))->toBeNull();
});

test('the municipality admin invite allows the same role across several municipalities', function () {
    $other = Municipality::factory()->create();
    $second = Municipality::factory()->create();
    $second->users()->attach($this->municipalityAdmin);

    $admin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $other->users()->attach($admin);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListMunicipalityAdminUsers::class)
        ->callAction('invite', [
            'email' => $admin->email,
            'municipalities' => [$this->municipality->id, $second->id],
            'role' => Role::MunicipalityAdmin->value,
        ])
        ->assertHasNoActionErrors();

    expect(MunicipalityInvite::where('email', $admin->email)->sole()->municipalities()->count())->toBe(2);
});

test('a role that changed after the invite was sent is checked again on acceptance', function () {
    $other = Municipality::factory()->create();
    $user = User::factory()->create(['role' => Role::Reviewer]);
    $other->users()->attach($user);

    // Sent while the roles matched.
    $invite = roleInvite($this->municipality, $user->email, Role::Reviewer);

    $user->update(['role' => Role::Coordinator]);

    $this->actingAs(User::find($user->id));

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertNotified(__('shared/pages/accept-invite.not_acceptable'))
        ->assertNoRedirect();

    $user = User::find($user->id);

    expect($user->role)->toBe(Role::Coordinator)
        ->and($user->municipalities()->pluck('municipalities.id')->all())->toBe([$other->id])
        ->and(MunicipalityInvite::find($invite->id))->not->toBeNull();
});

test('a koppeling beheerder of another municipality can be invited as koppeling beheerder again', function () {
    $other = Municipality::factory()->create();
    $beheerder = User::factory()->create(['role' => Role::KoppelingBeheerder]);
    $other->users()->attach($beheerder);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListMunicipalityAdminUsers::class)
        ->callAction('invite', [
            'email' => $beheerder->email,
            'municipalities' => [$this->municipality->id],
            'role' => Role::KoppelingBeheerder->value,
        ])
        ->assertHasNoActionErrors();

    $invite = MunicipalityInvite::where('email', $beheerder->email)->sole();

    Filament::setTenant(null);
    $this->actingAs($beheerder);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertRedirect();

    $user = User::find($beheerder->id);

    expect($user->role)->toBe(Role::KoppelingBeheerder)
        ->and($user->municipalities()->count())->toBe(2);
});
