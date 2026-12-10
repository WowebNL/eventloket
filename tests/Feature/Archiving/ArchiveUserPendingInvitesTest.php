<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\ListArchiveUsers;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Widgets\PendingArchiveUserInvitesWidget;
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
    $this->otherMunicipality = Municipality::factory()->create();

    $this->municipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->municipality->users()->attach($this->municipalityAdmin);

    $this->otherMunicipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->otherMunicipality->users()->attach($this->otherMunicipalityAdmin);
});

/**
 * @param  array<int, Municipality>  $municipalities
 */
function pendingArchiveInvite(array $municipalities, string $email, ArchiveRole $archiveRole = ArchiveRole::Coordinator): MunicipalityInvite
{
    $invite = MunicipalityInvite::create([
        'name' => 'Invitee',
        'email' => $email,
        'role' => Role::Archivist,
        'archive_role' => $archiveRole,
        'token' => Str::uuid(),
    ]);

    $invite->municipalities()->attach(collect($municipalities)->pluck('id')->all());

    return $invite;
}

// --- Visibility ---

test('the archive users page offers the pending invites', function () {
    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->assertActionExists('pending-invites')
        ->assertActionEnabled('pending-invites')
        ->callAction('pending-invites')
        ->assertSuccessful();
});

test('the widget lists only the archive invites of the current municipality', function () {
    $ownInvite = pendingArchiveInvite([$this->municipality], 'own-invite@example.com', ArchiveRole::Reviewer);
    $sharedInvite = pendingArchiveInvite([$this->municipality, $this->otherMunicipality], 'shared-invite@example.com');
    $otherInvite = pendingArchiveInvite([$this->otherMunicipality], 'other-invite@example.com');

    $reviewerInvite = MunicipalityInvite::create([
        'email' => 'reviewer-invite@example.com',
        'role' => Role::Reviewer,
        'token' => Str::uuid(),
    ]);
    $reviewerInvite->municipalities()->attach($this->municipality->id);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->assertCanSeeTableRecords([$ownInvite, $sharedInvite])
        ->assertCanNotSeeTableRecords([$otherInvite, $reviewerInvite])
        ->assertSee('own-invite@example.com')
        ->assertSee(ArchiveRole::Reviewer->getLabel())
        ->assertDontSee('other-invite@example.com');

    $this->actingAs($this->otherMunicipalityAdmin);
    Filament::setTenant($this->otherMunicipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->assertCanSeeTableRecords([$sharedInvite, $otherInvite])
        ->assertCanNotSeeTableRecords([$ownInvite, $reviewerInvite]);
});

test('the date sent is shown in the date format of the app', function () {
    $this->travelTo(now()->setDate(2026, 3, 4)->setTime(5, 6, 7));

    pendingArchiveInvite([$this->municipality], 'invitee@example.com');

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->assertSee('04-03-2026 05:06')
        ->assertDontSee('05:06:07');
});

// --- Sending again ---

test('an invite can be sent again with a fresh expiry period', function () {
    $invite = pendingArchiveInvite([$this->municipality], 'invitee@example.com');

    $this->travel(config('invites.expiration_days') + 1)->days();

    $url = fn (): string => URL::temporarySignedRoute('municipality-invites.accept', now()->addDays(config('invites.expiration_days')), [
        'token' => $invite->token,
    ]);

    // The invite has expired: its link no longer opens the accept page.
    $this->get($url())->assertNotFound();

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->callTableAction('resend', $invite)
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('municipality/resources/archive_user.widgets.pending_invites.actions.resend.notification'));

    Mail::assertSent(MunicipalityInviteMail::class, fn (MunicipalityInviteMail $mail) => $mail->hasTo('invitee@example.com'));

    $invite->refresh();

    expect($invite->created_at->isSameSecond(now()))->toBeTrue()
        ->and(MunicipalityInvite::expired()->whereKey($invite->id)->exists())->toBeFalse();

    auth()->logout();

    $this->get($url())->assertOk();
});

// --- Revoking ---

test('revoking an invite of only this municipality deletes it', function () {
    $invite = pendingArchiveInvite([$this->municipality], 'invitee@example.com');

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->callTableAction('revoke', $invite)
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$invite]);

    expect(MunicipalityInvite::find($invite->id))->toBeNull();
});

test('revoking an invite shared with another municipality only withdraws it here', function () {
    $invite = pendingArchiveInvite([$this->municipality, $this->otherMunicipality], 'invitee@example.com');

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->callTableAction('revoke', $invite)
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$invite]);

    expect(MunicipalityInvite::find($invite->id))->not->toBeNull()
        ->and($invite->municipalities()->pluck('municipalities.id')->all())->toBe([$this->otherMunicipality->id]);
});

test('several invites can be revoked at once', function () {
    $first = pendingArchiveInvite([$this->municipality], 'first@example.com');
    $second = pendingArchiveInvite([$this->municipality, $this->otherMunicipality], 'second@example.com');
    $untouched = pendingArchiveInvite([$this->municipality], 'untouched@example.com');

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingArchiveUserInvitesWidget::class)
        ->callTableBulkAction('revoke', [$first, $second])
        ->assertCanNotSeeTableRecords([$first, $second])
        ->assertCanSeeTableRecords([$untouched]);

    expect(MunicipalityInvite::find($first->id))->toBeNull()
        ->and($second->municipalities()->pluck('municipalities.id')->all())->toBe([$this->otherMunicipality->id])
        ->and(MunicipalityInvite::find($untouched->id))->not->toBeNull();
});

// --- Authorization ---

test('an admin of another municipality cannot send again or revoke an invite', function (string $action) {
    $invite = pendingArchiveInvite([$this->municipality], 'invitee@example.com');
    $createdAt = $invite->created_at;

    $this->actingAs($this->otherMunicipalityAdmin);
    Filament::setTenant($this->otherMunicipality);

    $widget = livewire(PendingArchiveUserInvitesWidget::class)
        ->assertCanNotSeeTableRecords([$invite]);

    // The record is outside the table query, so the action cannot reach it.
    try {
        $widget->callTableAction($action, $invite);
    } catch (Throwable) {
        // A record the table does not hold may also fail to resolve.
    }

    Mail::assertNothingSent();

    expect(MunicipalityInvite::find($invite->id))->not->toBeNull()
        ->and($invite->municipalities()->pluck('municipalities.id')->all())->toBe([$this->municipality->id])
        ->and($invite->fresh()->created_at->equalTo($createdAt))->toBeTrue();
})->with(['resend', 'revoke']);

test('only admins of a municipality of the invite may send it again or revoke it', function (Closure $makeUser, bool $allowed) {
    $invite = pendingArchiveInvite([$this->municipality, $this->otherMunicipality], 'invitee@example.com');
    $outsideInvite = pendingArchiveInvite([Municipality::factory()->create()], 'outside@example.com');

    $user = $makeUser($this->municipality);

    expect($user->can('resend', $invite))->toBe($allowed)
        ->and($user->can('delete', $invite))->toBe($allowed);

    if ($user->role !== Role::Admin) {
        expect($user->can('resend', $outsideInvite))->toBeFalse()
            ->and($user->can('delete', $outsideInvite))->toBeFalse();
    }
})->with([
    'a municipality admin' => [function (Municipality $municipality) {
        $user = User::factory()->create(['role' => Role::MunicipalityAdmin]);
        $municipality->users()->attach($user);

        return $user;
    }, true],
    'a reviewer municipality admin' => [function (Municipality $municipality) {
        $user = User::factory()->create(['role' => Role::ReviewerMunicipalityAdmin]);
        $municipality->users()->attach($user);

        return $user;
    }, true],
    'an application admin' => [fn () => User::factory()->create(['role' => Role::Admin]), true],
    'a reviewer' => [function (Municipality $municipality) {
        $user = User::factory()->create(['role' => Role::Reviewer]);
        $municipality->users()->attach($user);

        return $user;
    }, false],
    'an archive coordinator' => [function (Municipality $municipality) {
        $user = User::factory()->create(['role' => Role::Archivist]);
        $municipality->users()->attach($user, ['archive_role' => ArchiveRole::Coordinator->value]);

        return $user;
    }, false],
]);

test('a reviewer cannot open the archive users page', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $this->actingAs($reviewer);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)->assertForbidden();
});

// --- Inviting an address that is already invited ---

test('inviting an address with a pending archive invite here points to the pending invites', function () {
    pendingArchiveInvite([$this->municipality], 'invitee@example.com');

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->callAction('invite', [
            'email' => 'Invitee@Example.com',
            'role' => ArchiveRole::Reviewer->value,
        ])
        ->assertHasActionErrors([
            'email' => __('municipality/resources/archive_user.actions.invite.form.email.validation.already_invited'),
        ]);

    Mail::assertNothingSent();
});

test('inviting an address with an invite this municipality cannot manage says so', function (Closure $makeInvite) {
    $makeInvite($this->municipality, $this->otherMunicipality);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListArchiveUsers::class)
        ->callAction('invite', [
            'email' => 'invitee@example.com',
            'role' => ArchiveRole::Reviewer->value,
        ])
        ->assertHasActionErrors([
            'email' => __('municipality/resources/archive_user.actions.invite.form.email.validation.already_invited_elsewhere'),
        ]);

    expect(MunicipalityInvite::where('email', 'invitee@example.com')->count())->toBe(1);
})->with([
    'an archive invite of another municipality' => [fn (Municipality $municipality, Municipality $otherMunicipality) => pendingArchiveInvite([$otherMunicipality], 'invitee@example.com')],
    'a reviewer invite of this municipality' => [function (Municipality $municipality) {
        $invite = MunicipalityInvite::create([
            'email' => 'invitee@example.com',
            'role' => Role::Reviewer,
            'token' => Str::uuid(),
        ]);
        $invite->municipalities()->attach($municipality->id);

        return $invite;
    }],
]);
