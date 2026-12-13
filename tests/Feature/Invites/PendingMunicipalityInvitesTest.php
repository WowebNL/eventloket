<?php

use App\Enums\Role;
use App\Filament\Municipality\Resources\ReviewerUserResource\Pages\ListReviewerUsers;
use App\Filament\Shared\Resources\MunicipalityAdminUsers\Widgets\PendingMunicipalityAdminUserInvitesWidget;
use App\Filament\Shared\Resources\ReviewerUsers\Widgets\PendingReviewerUserInvitesWidget;
use App\Mail\MunicipalityInviteMail;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\User;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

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
function pendingMunicipalityInvite(array $municipalities, string $email, Role $role): MunicipalityInvite
{
    $invite = MunicipalityInvite::create([
        'name' => 'Invitee',
        'email' => $email,
        'role' => $role,
        'token' => Str::uuid(),
    ]);

    $invite->municipalities()->attach(collect($municipalities)->pluck('id')->all());

    return $invite;
}

/**
 * The lists of municipality invites, with a role each list holds.
 */
dataset('municipality invite lists', [
    'reviewers' => [PendingReviewerUserInvitesWidget::class, Role::Reviewer],
    'coordinators, on the reviewers list' => [PendingReviewerUserInvitesWidget::class, Role::Coordinator],
    'municipality admins' => [PendingMunicipalityAdminUserInvitesWidget::class, Role::MunicipalityAdmin],
    'koppelingbeheerders, on the municipality admins list' => [PendingMunicipalityAdminUserInvitesWidget::class, Role::KoppelingBeheerder],
]);

// --- Coordinator invites ---

test('the reviewers list holds the reviewer and coordinator invites of the municipality', function () {
    $reviewerInvite = pendingMunicipalityInvite([$this->municipality], 'reviewer@example.com', Role::Reviewer);
    $coordinatorInvite = pendingMunicipalityInvite([$this->municipality], 'coordinator@example.com', Role::Coordinator);
    $adminInvite = pendingMunicipalityInvite([$this->municipality], 'admin@example.com', Role::MunicipalityAdmin);
    $otherCoordinatorInvite = pendingMunicipalityInvite([$this->otherMunicipality], 'other-coordinator@example.com', Role::Coordinator);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(PendingReviewerUserInvitesWidget::class)
        ->assertCanSeeTableRecords([$reviewerInvite, $coordinatorInvite])
        ->assertCanNotSeeTableRecords([$adminInvite, $otherCoordinatorInvite])
        ->assertSee(Role::Coordinator->getLabel())
        ->assertSee(Role::Reviewer->getLabel());
});

test('a coordinator invited from the reviewers page shows in its pending invites', function () {
    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire(ListReviewerUsers::class)
        ->callAction('invite', [
            'name' => 'Coordinator',
            'email' => 'coordinator@example.com',
            'is_coordinator' => true,
        ])
        ->assertHasNoActionErrors();

    $invite = MunicipalityInvite::where('email', 'coordinator@example.com')->sole();

    expect($invite->role)->toBe(Role::Coordinator);

    livewire(PendingReviewerUserInvitesWidget::class)
        ->assertCanSeeTableRecords([$invite]);
});

// --- Shown in every list ---

test('the date sent is shown in the date format of the app', function (string $widget, Role $role) {
    $this->travelTo(now()->setDate(2026, 3, 4)->setTime(5, 6, 7));

    pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', $role);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire($widget)
        // The municipality admins list hides the date by default.
        ->toggleAllTableColumns()
        ->assertSee('04-03-2026 05:06')
        ->assertDontSee('05:06:07');
})->with('municipality invite lists');

// --- Sending again ---

test('an invite can be sent again with a fresh expiry period and the same link', function (string $widget, Role $role) {
    $invite = pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', $role);
    $token = (string) $invite->token;

    $this->travel(config('invites.expiration_days') + 1)->days();

    $url = fn (): string => URL::temporarySignedRoute('municipality-invites.accept', now()->addDays(config('invites.expiration_days')), [
        'token' => $token,
    ]);

    // The invite has expired: its link no longer opens the accept page.
    $this->get($url())->assertNotFound();

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire($widget)
        ->callTableAction('resend', $invite)
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('shared/actions.pending_invites.resend.notification'));

    Mail::assertSent(MunicipalityInviteMail::class, fn (MunicipalityInviteMail $mail) => $mail->hasTo('invitee@example.com'));

    $invite->refresh();

    expect($invite->created_at->isSameSecond(now()))->toBeTrue()
        ->and($invite->token)->toBe($token)
        ->and(MunicipalityInvite::expired()->whereKey($invite->id)->exists())->toBeFalse();

    auth()->logout();

    $this->get($url())->assertOk();
})->with('municipality invite lists');

// --- Revoking ---

test('revoking an invite of only this municipality deletes it', function (string $widget, Role $role) {
    $invite = pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', $role);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire($widget)
        ->callTableAction('revoke', $invite)
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$invite]);

    expect(MunicipalityInvite::find($invite->id))->toBeNull();
})->with('municipality invite lists');

test('revoking an invite shared with another municipality only withdraws it here', function (string $widget, Role $role) {
    $invite = pendingMunicipalityInvite([$this->municipality, $this->otherMunicipality], 'invitee@example.com', $role);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire($widget)
        ->callTableAction('revoke', $invite)
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$invite]);

    expect(MunicipalityInvite::find($invite->id))->not->toBeNull()
        ->and($invite->municipalities()->pluck('municipalities.id')->all())->toBe([$this->otherMunicipality->id]);

    // The other municipality still has the invite in its list.
    $this->actingAs($this->otherMunicipalityAdmin);
    Filament::setTenant($this->otherMunicipality);

    livewire($widget)
        ->assertCanSeeTableRecords([$invite]);
})->with('municipality invite lists');

test('several invites can be revoked at once, each only for this municipality', function (string $widget, Role $role) {
    $first = pendingMunicipalityInvite([$this->municipality], 'first@example.com', $role);
    $shared = pendingMunicipalityInvite([$this->municipality, $this->otherMunicipality], 'shared@example.com', $role);
    $untouched = pendingMunicipalityInvite([$this->municipality], 'untouched@example.com', $role);

    $this->actingAs($this->municipalityAdmin);
    Filament::setTenant($this->municipality);

    livewire($widget)
        ->callTableBulkAction('revoke', [$first, $shared])
        ->assertCanNotSeeTableRecords([$first, $shared])
        ->assertCanSeeTableRecords([$untouched]);

    expect(MunicipalityInvite::find($first->id))->toBeNull()
        ->and($shared->municipalities()->pluck('municipalities.id')->all())->toBe([$this->otherMunicipality->id])
        ->and(MunicipalityInvite::find($untouched->id))->not->toBeNull();
})->with('municipality invite lists');

// --- Tenant isolation ---

test('an admin of another municipality cannot reach an invite through a forged record key', function (string $widget, Role $role, string $action) {
    $invite = pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', $role);
    $createdAt = $invite->created_at;

    $this->actingAs($this->otherMunicipalityAdmin);
    Filament::setTenant($this->otherMunicipality);

    $component = livewire($widget)
        ->assertCanNotSeeTableRecords([$invite]);

    // The record is outside the table query of this municipality, so the
    // action cannot resolve it.
    expect(fn () => $component->callTableAction($action, $invite->getKey()))
        ->toThrow(ActionNotResolvableException::class);

    Mail::assertNothingSent();

    expect(MunicipalityInvite::find($invite->id))->not->toBeNull()
        ->and($invite->municipalities()->pluck('municipalities.id')->all())->toBe([$this->municipality->id])
        ->and($invite->fresh()->created_at->equalTo($createdAt))->toBeTrue();
})->with('municipality invite lists')->with(['resend', 'revoke']);

test('a forged record key in a bulk revoke leaves the invite of another municipality alone', function (string $widget, Role $role) {
    $ownInvite = pendingMunicipalityInvite([$this->otherMunicipality], 'own@example.com', $role);
    $invite = pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', $role);

    $this->actingAs($this->otherMunicipalityAdmin);
    Filament::setTenant($this->otherMunicipality);

    livewire($widget)
        ->callTableBulkAction('revoke', [$ownInvite->getKey(), $invite->getKey()]);

    expect(MunicipalityInvite::find($ownInvite->id))->toBeNull()
        ->and(MunicipalityInvite::find($invite->id))->not->toBeNull()
        ->and($invite->municipalities()->pluck('municipalities.id')->all())->toBe([$this->municipality->id]);
})->with('municipality invite lists');

test('the municipality a list was opened for cannot be swapped from the browser', function (string $widget, Role $role) {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = livewire($widget, ['record' => $this->municipality]);

    expect(fn () => $component->set('record', $this->otherMunicipality))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with('municipality invite lists');

test('in the municipality panel the list follows the tenant, not the record it was given', function (string $widget, Role $role) {
    $invite = pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', $role);

    $this->actingAs($this->otherMunicipalityAdmin);
    Filament::setTenant($this->otherMunicipality);

    livewire($widget, ['record' => $this->municipality])
        ->assertCanNotSeeTableRecords([$invite]);
})->with('municipality invite lists');

// --- Authorization ---

test('a coordinator sees the reviewer invites but cannot send them again or revoke them', function () {
    $invite = pendingMunicipalityInvite([$this->municipality], 'invitee@example.com', Role::Reviewer);

    $coordinator = User::factory()->create(['role' => Role::Coordinator]);
    $this->municipality->users()->attach($coordinator);

    $this->actingAs($coordinator);
    Filament::setTenant($this->municipality);

    livewire(PendingReviewerUserInvitesWidget::class)
        ->assertCanSeeTableRecords([$invite])
        ->assertTableActionHidden('resend', $invite)
        ->assertTableActionHidden('revoke', $invite);
});

// --- Admin panel ---

test('in the admin panel an invite is sent again and revoked for the municipality the list was opened for', function (string $widget, Role $role) {
    $admin = User::factory()->create(['role' => Role::Admin]);
    $shared = pendingMunicipalityInvite([$this->municipality, $this->otherMunicipality], 'shared@example.com', $role);
    $otherInvite = pendingMunicipalityInvite([$this->otherMunicipality], 'other@example.com', $role);

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    livewire($widget, ['record' => $this->municipality])
        ->assertCanSeeTableRecords([$shared])
        ->assertCanNotSeeTableRecords([$otherInvite])
        ->callTableAction('resend', $shared)
        ->assertHasNoTableActionErrors()
        ->callTableAction('revoke', $shared)
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$shared]);

    Mail::assertSent(MunicipalityInviteMail::class, fn (MunicipalityInviteMail $mail) => $mail->hasTo('shared@example.com'));

    expect($shared->municipalities()->pluck('municipalities.id')->all())->toBe([$this->otherMunicipality->id]);
})->with('municipality invite lists');
