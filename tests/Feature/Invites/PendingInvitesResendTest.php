<?php

use App\Enums\AdvisoryRole;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Filament\Admin\Resources\AdminUserResource\Widgets\PendingAdminInvitesWidget;
use App\Filament\Organiser\Clusters\Settings\Resources\OrganiserUserResource\Widgets\PendingOrganisationInvitesWidget as OrganiserPanelPendingOrganisationInvitesWidget;
use App\Filament\Shared\Resources\AdvisorUsers\Widgets\PendingAdvisoryInvitesWidget;
use App\Filament\Shared\Resources\OrganiserUsers\Widgets\PendingOrganisationInvitesWidget;
use App\Mail\AdminInviteMail;
use App\Mail\AdvisoryInviteMail;
use App\Mail\OrganisationInviteMail;
use App\Models\AdminInvite;
use App\Models\Advisory;
use App\Models\AdvisoryInvite;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\OrganisationInvite;
use App\Models\User;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Mail::fake();
});

/**
 * Asserts that sending again restarted the expiry period and kept the token,
 * so the link in the new mail opens the accept page again.
 */
function assertSentAgain(AdminInvite|AdvisoryInvite|OrganisationInvite $invite, string $token, string $route): void
{
    $invite->refresh();

    expect($invite->created_at->isSameSecond(now()))->toBeTrue()
        ->and((string) $invite->token)->toBe($token)
        ->and($invite::expired()->whereKey($invite->id)->exists())->toBeFalse();

    auth()->logout();

    test()->get(URL::temporarySignedRoute($route, now()->addDays(config('invites.expiration_days')), ['token' => $token]))
        ->assertOk();
}

// --- Admin invites ---

test('an admin invite can be sent again with a fresh expiry period', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $invite = AdminInvite::create(['email' => 'invitee@example.com', 'token' => Str::uuid()]);
    $token = (string) $invite->token;

    $this->travel(config('invites.expiration_days') + 1)->days();

    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    livewire(PendingAdminInvitesWidget::class)
        ->callTableAction('resend', $invite)
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('shared/actions.pending_invites.resend.notification'));

    Mail::assertSent(AdminInviteMail::class, fn (AdminInviteMail $mail) => $mail->hasTo('invitee@example.com'));

    assertSentAgain($invite, $token, 'admin-invites.accept');
});

test('only an application admin may send an admin invite again', function () {
    $invite = AdminInvite::create(['email' => 'invitee@example.com', 'token' => Str::uuid()]);

    expect(User::factory()->create(['role' => Role::Admin])->can('resend', $invite))->toBeTrue()
        ->and(User::factory()->create(['role' => Role::MunicipalityAdmin])->can('resend', $invite))->toBeFalse();
});

test('the admin invites list shows the date sent in the date format of the app', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->travelTo(now()->setDate(2026, 3, 4)->setTime(5, 6, 7));

    AdminInvite::create(['email' => 'invitee@example.com', 'token' => Str::uuid()]);

    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    livewire(PendingAdminInvitesWidget::class)
        ->assertSee('04-03-2026 05:06')
        ->assertDontSee('05:06:07');
});

// --- Advisory invites ---

test('an advisory invite can be sent again from the admin panel and from the municipality panel', function (string $panel) {
    Filament::setCurrentPanel(Filament::getPanel($panel));

    $municipality = Municipality::factory()->create();
    $advisory = Advisory::factory()->create();
    $advisory->municipalities()->attach($municipality);

    $invite = AdvisoryInvite::create([
        'advisory_id' => $advisory->id,
        'email' => 'invitee@example.com',
        'role' => AdvisoryRole::Member,
        'token' => Str::uuid(),
    ]);
    $token = (string) $invite->token;

    $this->travel(config('invites.expiration_days') + 1)->days();

    if ($panel === 'municipality') {
        $user = User::factory()->create(['role' => Role::MunicipalityAdmin]);
        $municipality->users()->attach($user);
        $this->actingAs($user);
        Filament::setTenant($municipality);
    } else {
        $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    }

    livewire(PendingAdvisoryInvitesWidget::class, ['record' => $advisory])
        ->callTableAction('resend', $invite)
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('shared/actions.pending_invites.resend.notification'));

    Mail::assertSent(AdvisoryInviteMail::class, fn (AdvisoryInviteMail $mail) => $mail->hasTo('invitee@example.com'));

    assertSentAgain($invite, $token, 'advisory-invites.accept');
})->with(['admin', 'municipality']);

test('in the municipality panel the advisory invites list only holds an advisory of the current municipality', function (string $action) {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $municipality = Municipality::factory()->create();
    $otherMunicipality = Municipality::factory()->create();

    $otherAdvisory = Advisory::factory()->create();
    $otherAdvisory->municipalities()->attach($otherMunicipality);

    $invite = AdvisoryInvite::create([
        'advisory_id' => $otherAdvisory->id,
        'email' => 'invitee@example.com',
        'role' => AdvisoryRole::Member,
        'token' => Str::uuid(),
    ]);

    $user = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $municipality->users()->attach($user);
    $this->actingAs($user);
    Filament::setTenant($municipality);

    // Even when the list is opened for an advisory of another municipality,
    // it holds nothing of it.
    $component = livewire(PendingAdvisoryInvitesWidget::class, ['record' => $otherAdvisory])
        ->assertCanNotSeeTableRecords([$invite]);

    expect(fn () => $component->callTableAction($action, $invite->getKey()))
        ->toThrow(ActionNotResolvableException::class);

    Mail::assertNothingSent();

    expect(AdvisoryInvite::find($invite->id))->not->toBeNull();
})->with(['resend', 'delete']);

test('the advisory a list was opened for cannot be swapped from the browser', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    $component = livewire(PendingAdvisoryInvitesWidget::class, ['record' => Advisory::factory()->create()]);

    expect(fn () => $component->set('record', Advisory::factory()->create()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('only admins of a municipality of the advisory may send an advisory invite again', function () {
    $municipality = Municipality::factory()->create();
    $advisory = Advisory::factory()->create();
    $advisory->municipalities()->attach($municipality);

    $invite = AdvisoryInvite::create([
        'advisory_id' => $advisory->id,
        'email' => 'invitee@example.com',
        'role' => AdvisoryRole::Member,
        'token' => Str::uuid(),
    ]);

    $ownAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $municipality->users()->attach($ownAdmin);

    $otherAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    Municipality::factory()->create()->users()->attach($otherAdmin);

    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $municipality->users()->attach($reviewer);

    expect(User::factory()->create(['role' => Role::Admin])->can('resend', $invite))->toBeTrue()
        ->and($ownAdmin->can('resend', $invite))->toBeTrue()
        ->and($otherAdmin->can('resend', $invite))->toBeFalse()
        ->and($reviewer->can('resend', $invite))->toBeFalse();
});

// --- Organisation invites ---

test('an organisation invite can be sent again from the organiser panel and from the admin panel', function (string $panel) {
    Filament::setCurrentPanel(Filament::getPanel($panel));

    $organisation = Organisation::factory()->create();

    $invite = OrganisationInvite::create([
        'organisation_id' => $organisation->id,
        'email' => 'invitee@example.com',
        'role' => OrganisationRole::Member,
        'token' => Str::uuid(),
    ]);
    $token = (string) $invite->token;

    $this->travel(config('invites.expiration_days') + 1)->days();

    if ($panel === 'organiser') {
        $user = User::factory()->create(['role' => Role::Organiser]);
        $organisation->users()->attach($user, ['role' => OrganisationRole::Admin->value]);
        $this->actingAs($user);
        Filament::setTenant($organisation);
    } else {
        $this->actingAs(User::factory()->create(['role' => Role::Admin]));
    }

    livewire(PendingOrganisationInvitesWidget::class, ['record' => $organisation])
        ->callTableAction('resend', $invite)
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('shared/actions.pending_invites.resend.notification'));

    Mail::assertSent(OrganisationInviteMail::class, fn (OrganisationInviteMail $mail) => $mail->hasTo('invitee@example.com'));

    assertSentAgain($invite, $token, 'organisation-invites.accept');
})->with(['organiser', 'admin']);

test('an organisation admin cannot reach an invite of another organisation through a forged record key', function (string $widget, string $action) {
    Filament::setCurrentPanel(Filament::getPanel('organiser'));

    $organisation = Organisation::factory()->create();
    $otherOrganisation = Organisation::factory()->create();

    $invite = OrganisationInvite::create([
        'organisation_id' => $otherOrganisation->id,
        'email' => 'invitee@example.com',
        'role' => OrganisationRole::Member,
        'token' => Str::uuid(),
    ]);
    $createdAt = $invite->created_at;

    $user = User::factory()->create(['role' => Role::Organiser]);
    $organisation->users()->attach($user, ['role' => OrganisationRole::Admin->value]);
    $this->actingAs($user);
    Filament::setTenant($organisation);

    // The list follows the tenant, also when it was given another record.
    $component = livewire($widget, ['record' => $otherOrganisation])
        ->assertCanNotSeeTableRecords([$invite]);

    expect(fn () => $component->callTableAction($action, $invite->getKey()))
        ->toThrow(ActionNotResolvableException::class);

    Mail::assertNothingSent();

    expect(OrganisationInvite::find($invite->id))->not->toBeNull()
        ->and($invite->fresh()->created_at->equalTo($createdAt))->toBeTrue();
})->with([
    'shared list' => PendingOrganisationInvitesWidget::class,
    'organiser panel list' => OrganiserPanelPendingOrganisationInvitesWidget::class,
])->with(['resend', 'delete']);

test('the organisation a list was opened for cannot be swapped from the browser', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    $component = livewire(PendingOrganisationInvitesWidget::class, ['record' => Organisation::factory()->create()]);

    expect(fn () => $component->set('record', Organisation::factory()->create()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('an organisation member cannot send an invite again', function () {
    Filament::setCurrentPanel(Filament::getPanel('organiser'));

    $organisation = Organisation::factory()->create();

    $invite = OrganisationInvite::create([
        'organisation_id' => $organisation->id,
        'email' => 'invitee@example.com',
        'role' => OrganisationRole::Member,
        'token' => Str::uuid(),
    ]);

    $member = User::factory()->create(['role' => Role::Organiser]);
    $organisation->users()->attach($member, ['role' => OrganisationRole::Member->value]);
    $this->actingAs($member);
    Filament::setTenant($organisation);

    expect($member->can('resend', $invite))->toBeFalse();

    livewire(OrganiserPanelPendingOrganisationInvitesWidget::class)
        ->assertTableActionHidden('resend', $invite);
});

// --- Advisory invites in the advisor panel ---

/**
 * An advisor of the advisory in the given role, read back from the database
 * so it is the advisor model the policy sees in the panel.
 */
function advisoryMember(Advisory $advisory, AdvisoryRole $role): User
{
    $user = User::factory()->create(['role' => Role::Advisor]);
    $advisory->users()->attach($user, ['role' => $role]);

    return User::find($user->id);
}

function pendingAdvisoryInvite(Advisory $advisory, string $email): AdvisoryInvite
{
    return AdvisoryInvite::create([
        'advisory_id' => $advisory->id,
        'email' => $email,
        'role' => AdvisoryRole::Member,
        'token' => Str::uuid(),
    ]);
}

test('an advisory admin can send again and delete an invite of their own advisory', function () {
    Filament::setCurrentPanel(Filament::getPanel('advisor'));

    $advisory = Advisory::factory()->create();
    $admin = advisoryMember($advisory, AdvisoryRole::Admin);

    $resent = pendingAdvisoryInvite($advisory, 'resent@example.com');
    $deleted = pendingAdvisoryInvite($advisory, 'deleted@example.com');
    $token = (string) $resent->token;

    $this->travel(config('invites.expiration_days') + 1)->days();

    $this->actingAs($admin);
    Filament::setTenant($advisory);

    expect($admin->can('resend', $resent))->toBeTrue()
        ->and($admin->can('delete', $deleted))->toBeTrue();

    livewire(PendingAdvisoryInvitesWidget::class, ['record' => $advisory])
        ->callTableAction('resend', $resent)
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('shared/actions.pending_invites.resend.notification'))
        ->callTableAction('delete', $deleted)
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$deleted]);

    Mail::assertSent(AdvisoryInviteMail::class, fn (AdvisoryInviteMail $mail) => $mail->hasTo('resent@example.com'));

    expect(AdvisoryInvite::find($deleted->id))->toBeNull();

    assertSentAgain($resent, $token, 'advisory-invites.accept');
});

test('an advisory admin may not send again or delete an invite of another advisory', function () {
    $advisory = Advisory::factory()->create();
    $otherAdvisory = Advisory::factory()->create();
    $admin = advisoryMember($advisory, AdvisoryRole::Admin);

    // An admin of the other advisory as well as a member here does not count
    // for this advisory.
    $otherAdmin = advisoryMember($otherAdvisory, AdvisoryRole::Admin);
    $advisory->users()->attach($otherAdmin, ['role' => AdvisoryRole::Member]);

    $invite = pendingAdvisoryInvite($otherAdvisory, 'invitee@example.com');
    $ownInvite = pendingAdvisoryInvite($advisory, 'own@example.com');

    expect($admin->can('resend', $invite))->toBeFalse()
        ->and($admin->can('delete', $invite))->toBeFalse()
        ->and(User::find($otherAdmin->id)->can('resend', $ownInvite))->toBeFalse()
        ->and(User::find($otherAdmin->id)->can('delete', $ownInvite))->toBeFalse();
});

test('an advisory member cannot send again or delete an invite', function () {
    Filament::setCurrentPanel(Filament::getPanel('advisor'));

    $advisory = Advisory::factory()->create();
    $member = advisoryMember($advisory, AdvisoryRole::Member);
    $invite = pendingAdvisoryInvite($advisory, 'invitee@example.com');

    expect($member->can('resend', $invite))->toBeFalse()
        ->and($member->can('delete', $invite))->toBeFalse();

    $this->actingAs($member);
    Filament::setTenant($advisory);

    livewire(PendingAdvisoryInvitesWidget::class, ['record' => $advisory])
        ->assertTableActionHidden('resend', $invite)
        ->assertTableActionHidden('delete', $invite);
});

test('an advisory admin cannot reach an invite of another advisory through a forged record key', function (string $action) {
    Filament::setCurrentPanel(Filament::getPanel('advisor'));

    $advisory = Advisory::factory()->create();
    $otherAdvisory = Advisory::factory()->create();
    $admin = advisoryMember($advisory, AdvisoryRole::Admin);

    $invite = pendingAdvisoryInvite($otherAdvisory, 'invitee@example.com');
    $createdAt = $invite->created_at;

    $this->actingAs($admin);
    Filament::setTenant($advisory);

    // The list follows the tenant, also when it was given another record.
    $component = livewire(PendingAdvisoryInvitesWidget::class, ['record' => $otherAdvisory])
        ->assertCanNotSeeTableRecords([$invite]);

    expect(fn () => $component->callTableAction($action, $invite->getKey()))
        ->toThrow(ActionNotResolvableException::class);

    Mail::assertNothingSent();

    expect(AdvisoryInvite::find($invite->id))->not->toBeNull()
        ->and($invite->fresh()->created_at->equalTo($createdAt))->toBeTrue();
})->with(['resend', 'delete']);
