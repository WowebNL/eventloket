<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\ListArchiveUsers;
use App\Livewire\AcceptInvites\AcceptMunicipalityInvite;
use App\Mail\MunicipalityInviteMail;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    Mail::fake();

    $this->municipality = Municipality::factory()->create();

    $this->municipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->municipality->users()->attach($this->municipalityAdmin);
});

function archiveInvite(Municipality $municipality, string $email, ArchiveRole $archiveRole = ArchiveRole::Coordinator): MunicipalityInvite
{
    $invite = MunicipalityInvite::create([
        'email' => $email,
        'role' => Role::Archivist,
        'archive_role' => $archiveRole,
        'token' => Str::uuid(),
    ]);

    $invite->municipalities()->attach($municipality->id);

    return $invite;
}

function signedArchiveInviteUrl(MunicipalityInvite $invite): string
{
    return URL::temporarySignedRoute('municipality-invites.accept', now()->addDays(config('invites.expiration_days')), [
        'token' => $invite->token,
    ]);
}

// --- Sending the invite ---

test('a municipality admin can invite an existing reviewer of the municipality', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer, 'email' => 'reviewer@example.com']);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->callAction('invite', [
            'email' => 'Reviewer@Example.com',
            'role' => ArchiveRole::Coordinator->value,
        ])
        ->assertHasNoActionErrors();

    $invite = MunicipalityInvite::where('email', 'reviewer@example.com')->sole();

    expect($invite->role)->toBe(Role::Archivist)
        ->and($invite->archive_role)->toBe(ArchiveRole::Coordinator)
        ->and($invite->municipalities()->pluck('municipalities.id')->all())->toBe([$this->municipality->id]);

    Mail::assertSent(MunicipalityInviteMail::class, fn (MunicipalityInviteMail $mail) => $mail->hasTo('reviewer@example.com'));
});

test('an invite is refused for an account that cannot hold an archive right here', function (Closure $makeUser) {
    $user = $makeUser($this->municipality);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->callAction('invite', [
            'email' => $user->email,
            'role' => ArchiveRole::Reviewer->value,
        ])
        ->assertHasActionErrors(['email']);

    expect(MunicipalityInvite::where('email', $user->email)->exists())->toBeFalse();
})->with([
    'already in the archive team' => [function (Municipality $municipality) {
        $user = User::factory()->create(['role' => Role::Reviewer]);
        $municipality->users()->attach($user, ['archive_role' => ArchiveRole::Coordinator->value]);

        return $user;
    }],
    'an organiser account' => [fn () => User::factory()->create(['role' => Role::Organiser])],
    'a deleted account' => [function () {
        $user = User::factory()->create(['role' => Role::Reviewer]);
        $user->delete();

        return $user;
    }],
    // Accepting would link the account to this municipality, and its own
    // role would then apply here too.
    'a reviewer of only another municipality' => [function () {
        $user = User::factory()->create(['role' => Role::Reviewer]);
        Municipality::factory()->create()->users()->attach($user);

        return $user;
    }],
    'a municipality admin of only another municipality' => [function () {
        $user = User::factory()->create(['role' => Role::MunicipalityAdmin]);
        Municipality::factory()->create()->users()->attach($user);

        return $user;
    }],
]);

test('an invite to a koppeling beheerder is refused with the reason', function () {
    $beheerder = User::factory()->create(['role' => Role::KoppelingBeheerder]);
    $this->municipality->users()->attach($beheerder);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->callAction('invite', [
            'email' => $beheerder->email,
            'role' => ArchiveRole::Reviewer->value,
        ])
        ->assertHasActionErrors([
            'email' => __('municipality/resources/archive_user.actions.invite.form.email.validation.koppeling_beheerder'),
        ]);

    expect(MunicipalityInvite::where('email', $beheerder->email)->exists())->toBeFalse();
});

test('an archivist of another municipality can be invited', function () {
    $archivist = User::factory()->create(['role' => Role::Archivist]);
    Municipality::factory()->create()->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->callAction('invite', [
            'email' => $archivist->email,
            'role' => ArchiveRole::Coordinator->value,
        ])
        ->assertHasNoActionErrors();

    expect(MunicipalityInvite::where('email', $archivist->email)->exists())->toBeTrue();
});

// --- Accepting as an existing account ---

test('an existing reviewer of the municipality accepts and keeps their role', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $invite = archiveInvite($this->municipality, $reviewer->email, ArchiveRole::Reviewer);

    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertRedirect(route('filament.municipality.pages.dashboard', ['tenant' => $this->municipality->id]));

    $user = User::find($reviewer->id);

    expect($user->role)->toBe(Role::Reviewer)
        ->and($user->archiveRoleIn($this->municipality->id))->toBe(ArchiveRole::Reviewer)
        ->and($user->municipalities()->count())->toBe(1)
        ->and(MunicipalityInvite::find($invite->id))->toBeNull();
});

test('an archivist of another municipality accepts and gains the right only here', function () {
    Filament::setTenant(null);
    $otherMunicipality = Municipality::factory()->create();

    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $otherMunicipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);

    $invite = archiveInvite($this->municipality, $archivist->email);

    $this->actingAs($archivist);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertRedirect();

    $user = User::find($archivist->id);

    expect($user->role)->toBe(Role::Archivist)
        ->and($user->archiveRoleIn($this->municipality->id))->toBe(ArchiveRole::Coordinator)
        // The right elsewhere stays as it was.
        ->and($user->archiveRoleIn($otherMunicipality->id))->toBe(ArchiveRole::Reviewer)
        ->and($user->municipalities()->pluck('municipalities.id')->sort()->values()->all())
        ->toBe(collect([$this->municipality->id, $otherMunicipality->id])->sort()->values()->all())
        ->and(MunicipalityInvite::find($invite->id))->toBeNull();
});

test('an account with another role of only another municipality cannot accept', function (Role $role) {
    Filament::setTenant(null);
    $otherMunicipality = Municipality::factory()->create();

    $user = User::factory()->create(['role' => $role]);
    $otherMunicipality->users()->attach($user);

    // The invite may predate the account joining another municipality, so
    // acceptance checks again.
    $invite = archiveInvite($this->municipality, $user->email);

    $this->actingAs($user);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertNotified(__('shared/pages/accept-invite.not_acceptable'))
        ->assertNoRedirect();

    expect(User::find($user->id)->municipalities()->pluck('municipalities.id')->all())->toBe([$otherMunicipality->id])
        ->and(MunicipalityInvite::find($invite->id))->not->toBeNull();
})->with([
    'reviewer' => [Role::Reviewer],
    'municipality admin' => [Role::MunicipalityAdmin],
]);

test('an account of another kind cannot accept an archive invite', function () {
    $organiser = User::factory()->create(['role' => Role::Organiser]);

    $invite = archiveInvite($this->municipality, $organiser->email);

    $this->actingAs($organiser);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite')
        ->assertNotified(__('shared/pages/accept-invite.not_acceptable'))
        ->assertNoRedirect();

    expect($organiser->refresh()->role)->toBe(Role::Organiser)
        ->and($organiser->municipalities()->count())->toBe(0)
        ->and(MunicipalityInvite::find($invite->id))->not->toBeNull();
});

test('an existing account that is not logged in is asked to log in instead of registering', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $invite = archiveInvite($this->municipality, $reviewer->email);
    $url = signedArchiveInviteUrl($invite);

    $this->get($url)
        ->assertOk()
        ->assertSee(__('shared/pages/accept-invite.existing_account'))
        ->assertSee(Filament::getPanel('municipality')->getLoginUrl(), false)
        ->assertDontSee(__('organiser/pages/auth/register.form.phone.label'));

    // After logging in, the login page sends the invitee back to the invite.
    expect(session('url.intended'))->toBe($url);
});

// --- Accepting as a new account ---

test('a new user registers through the invite as an archivist with the archive right', function () {
    $invite = archiveInvite($this->municipality, 'new-archivist@example.com', ArchiveRole::Reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->fillForm([
            'name' => 'New Archivist',
            'phone' => '0612345678',
            'password' => 'password',
            'passwordConfirmation' => 'password',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('filament.municipality.pages.dashboard', ['tenant' => $this->municipality->id]));

    $user = User::where('email', 'new-archivist@example.com')->sole();

    expect($user->role)->toBe(Role::Archivist)
        ->and($user->archiveRoleIn($this->municipality->id))->toBe(ArchiveRole::Reviewer)
        ->and(MunicipalityInvite::find($invite->id))->toBeNull();
});

// --- Logged in with another account ---

test('someone logged in with another account sees a notice with a logout button', function () {
    $invite = archiveInvite($this->municipality, 'invitee@example.com');
    $url = signedArchiveInviteUrl($invite);

    $this->actingAs($this->municipalityAdmin);

    $this->get($url)
        ->assertOk()
        ->assertSee(__('shared/pages/accept-invite.other_account', ['email' => $this->municipalityAdmin->email]))
        ->assertSee(__('shared/pages/accept-invite.logout'))
        ->assertDontSee(__('advisor/pages/auth/accept-advisory-invite.button'));
});

test('logging out from the invite leaves the invite open and logs the other account out', function () {
    $invite = archiveInvite($this->municipality, 'invitee@example.com');

    $this->actingAs($this->municipalityAdmin);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('logout')
        ->assertRedirect();

    $this->assertGuest();
    expect(MunicipalityInvite::find($invite->id))->not->toBeNull()
        ->and($this->municipalityAdmin->refresh()->municipalities()->pluck('municipalities.id')->all())
        ->toBe([$this->municipality->id]);
});

// --- Subheading per situation ---

test('the subheading of the invite page fits the situation', function (string $situation, string $expected) {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $email = $situation === 'new account' ? 'new-archivist@example.com' : $reviewer->email;
    $invite = archiveInvite($this->municipality, $email);

    if ($situation === 'other account') {
        $this->actingAs($this->municipalityAdmin);
    }

    $subheadings = [
        'existing account' => __('shared/pages/accept-invite.subheading_existing_account'),
        'other account' => __('shared/pages/accept-invite.subheading_other_account'),
        'new account' => __('municipality/pages/auth/accept-municipality-invite.subheading'),
    ];

    $response = $this->get(signedArchiveInviteUrl($invite))->assertOk();

    foreach ($subheadings as $key => $text) {
        $key === $expected ? $response->assertSee($text) : $response->assertDontSee($text);
    }
})->with([
    'an existing account that is not logged in' => ['existing account', 'existing account'],
    'logged in with another account' => ['other account', 'other account'],
    'a new account' => ['new account', 'new account'],
]);
