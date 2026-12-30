<?php

declare(strict_types=1);

use App\Enums\AdvisoryRole;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Filament\Organiser\Pages\Register;
use App\Filament\Shared\Pages\Login;
use App\Models\AdminInvite;
use App\Models\Advisory;
use App\Models\AdvisoryInvite;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\Organisation;
use App\Models\OrganisationInvite;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/*
 * These tests go through the real pages and the real Livewire update endpoint.
 * The Livewire test helper skips the middleware of the page a component is on,
 * and that middleware is what is being tested here.
 */

beforeEach(function () {
    $this->secret = app(Google2FA::class)->generateSecretKey(16);
});

/**
 * An account for the panel, with a tenant where the panel has tenants.
 */
function panelUser(string $panelId, ?string $secret): User
{
    $user = User::factory()->create([
        'role' => match ($panelId) {
            'admin' => Role::Admin,
            'municipality' => Role::Reviewer,
            'organiser' => Role::Organiser,
            'advisor' => Role::Advisor,
        },
        'password' => 'password',
        'app_authentication_secret' => $secret,
        'app_authentication_recovery_codes' => null,
    ]);

    match ($panelId) {
        'admin' => null,
        'municipality' => Municipality::factory()->create()->users()->attach($user),
        'organiser' => Organisation::factory()->create()->users()->attach($user, ['role' => OrganisationRole::Admin]),
        'advisor' => Advisory::factory()->create()->users()->attach($user, ['role' => AdvisoryRole::Admin]),
    };

    return $user;
}

/**
 * The snapshot of a component on a rendered page, the way the browser has it.
 */
function componentSnapshot(TestResponse $page, string $component): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', (string) $page->getContent(), $matches);

    foreach ($matches[1] as $encoded) {
        $snapshot = html_entity_decode($encoded, ENT_QUOTES);

        if (json_decode($snapshot, true)['memo']['name'] === app('livewire.factory')->resolveComponentName($component)) {
            return $snapshot;
        }
    }

    throw new RuntimeException("No [{$component}] component on the page.");
}

/**
 * Send a component update the way the browser does.
 *
 * @param  array<string, mixed>  $updates
 * @param  array<int, mixed>  $params
 */
function updateComponent(string $snapshot, array $updates, string $method, array $params = []): TestResponse
{
    // In a test all requests share one process. In the browser each request
    // starts without the Livewire state of the one before.
    app('livewire')->flushState();

    return test()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => [['method' => $method, 'params' => $params, 'metadata' => []]],
        ]],
    ], ['X-Livewire' => '1'])->assertOk();
}

/**
 * Log in on a panel with password and app code, and return where the login
 * page sends the user. The callback runs while the code is being asked for.
 */
function logInWithCode(string $panelId, User $user, string $secret, ?Closure $whileAskingForCode = null): ?string
{
    $page = test()->get(Filament::getPanel($panelId)->getLoginUrl())->assertOk();

    $challenge = updateComponent(
        componentSnapshot($page, Login::class),
        ['data.email' => $user->email, 'data.password' => 'password'],
        'authenticate',
    );

    expect($challenge->json('components.0.effects.redirect'))->toBeNull();
    test()->assertGuest();

    if ($whileAskingForCode !== null) {
        $whileAskingForCode();
    }

    $response = updateComponent(
        $challenge->json('components.0.snapshot'),
        ['data.multiFactor.app.code' => app(Google2FA::class)->getCurrentOtp($secret)],
        'authenticate',
    );

    test()->assertAuthenticatedAs($user);

    return $response->json('components.0.effects.redirect');
}

/**
 * Follow the redirects from an address and return the final response.
 */
function openPage(string $url): TestResponse
{
    return test()->followingRedirects()->get($url);
}

dataset('panels with another panel', [
    'admin after municipality' => ['admin', 'municipality'],
    'admin after organiser' => ['admin', 'organiser'],
    'admin after advisor' => ['admin', 'advisor'],
    'municipality after admin' => ['municipality', 'admin'],
    'organiser after municipality' => ['organiser', 'municipality'],
    'advisor after organiser' => ['advisor', 'organiser'],
]);

test('logging in does not lead to a page of another panel', function (string $panelId, string $otherPanelId) {
    $user = panelUser($panelId, $this->secret);

    $this->get(url($otherPanelId))->assertRedirect(Filament::getPanel($otherPanelId)->getLoginUrl());

    $redirect = logInWithCode($panelId, $user, $this->secret);

    openPage($redirect)->assertOk();
    expect($redirect)->toStartWith(url($panelId));
})->with('panels with another panel');

test('a page of another panel that is opened while the code is being asked for is not followed', function (string $panelId, string $otherPanelId) {
    $user = panelUser($panelId, $this->secret);

    $redirect = logInWithCode($panelId, $user, $this->secret, function () use ($otherPanelId) {
        $this->get(url($otherPanelId))->assertRedirect(Filament::getPanel($otherPanelId)->getLoginUrl());
    });

    openPage($redirect)->assertOk();
    expect($redirect)->toStartWith(url($panelId));
})->with('panels with another panel');

test('logging in still leads to the page of the same panel that was asked for', function (string $panelId, string $path) {
    $user = panelUser($panelId, $this->secret);
    $url = url(str_replace('{tenant}', (string) match ($panelId) {
        'admin' => '',
        'municipality' => $user->municipalities()->value('municipalities.id'),
        'organiser' => $user->organisations()->first()?->getRouteKey(),
        'advisor' => $user->advisories()->value('advisories.id'),
    }, $path));

    $this->get($url)->assertRedirect(Filament::getPanel($panelId)->getLoginUrl());

    expect(logInWithCode($panelId, $user, $this->secret))->toBe($url);

    $this->get($url)->assertOk();
})->with([
    'admin' => ['admin', '/admin/calendar?month=2027-01'],
    'municipality' => ['municipality', '/municipality/{tenant}/calendar?month=2027-01'],
    'organiser' => ['organiser', '/organiser/{tenant}/calendar?month=2027-01'],
    'advisor' => ['advisor', '/advisor/{tenant}/calendar?month=2027-01'],
]);

test('logging in still leads back to the invite the user came from', function (string $panelId, Closure $createInviteUrl) {
    $user = panelUser($panelId, $this->secret);
    $url = $createInviteUrl($user);

    $this->get($url)->assertOk();

    expect(logInWithCode($panelId, $user, $this->secret))->toBe($url);

    $this->get($url)->assertOk();
})->with([
    'admin invite' => ['admin', fn (User $user): string => URL::signedRoute('admin-invites.accept', [
        'token' => AdminInvite::factory()->create(['email' => $user->email])->token,
    ])],
    'municipality invite' => ['municipality', fn (User $user): string => URL::signedRoute('municipality-invites.accept', [
        'token' => MunicipalityInvite::factory()->create(['email' => $user->email])->token,
    ])],
    'organisation invite' => ['organiser', fn (User $user): string => URL::signedRoute('organisation-invites.accept', [
        'token' => OrganisationInvite::factory()->create(['email' => $user->email, 'organisation_id' => Organisation::factory()->create()->id])->token,
    ])],
    'advisory invite, which is outside the panel path' => ['advisor', fn (User $user): string => URL::signedRoute('advisory-invites.accept', [
        'token' => AdvisoryInvite::factory()->create(['email' => $user->email, 'advisory_id' => Advisory::factory()->create()->id])->token,
    ])],
    'admin invite for an account of another panel' => ['municipality', fn (User $user): string => URL::signedRoute('admin-invites.accept', [
        'token' => AdminInvite::factory()->create(['email' => $user->email])->token,
    ])],
]);

test('logging in still leads to a document download that was asked for', function () {
    $user = panelUser('municipality', $this->secret);
    $zaak = Zaak::factory()->create(['zaaktype_id' => Zaaktype::factory()->create(['municipality_id' => $user->municipalities()->value('municipalities.id')])->id]);
    $url = route('zaak.documents.zip', ['zaak' => $zaak->id, 'token' => 'some-token']);

    $this->get($url, ['Referer' => url('municipality')])
        ->assertRedirect(Filament::getPanel('municipality')->getLoginUrl());

    expect(logInWithCode('municipality', $user, $this->secret))->toBe($url);
});

test('an address that only resembles the panel is not followed', function (string $url) {
    $user = panelUser('admin', $this->secret);

    $redirect = logInWithCode('admin', $user, $this->secret, fn () => session()->put('url.intended', $url));

    expect($redirect)->toBe(url('admin'));
})->with([
    'longer first segment' => fn () => url('administratie'),
    'panel path deeper in the path' => fn () => url('municipality/admin'),
    'panel path in the query' => fn () => url('municipality?next=/admin'),
    'site root' => fn () => url('/'),
    'other host' => 'https://example.org/admin',
    'host that starts with ours' => fn () => url('').'.example.org/admin',
    'our host as user info' => fn () => url('').'@example.org/admin',
    'our host behind a backslash' => fn () => 'https://example.org\\@'.request()->getHttpHost().'/admin',
    'other port' => fn () => url('').':8443/admin',
    'without scheme' => '//example.org/admin',
    'other scheme' => 'javascript:alert(1)',
    'invite on another host' => 'https://example.org/admin/admin-invites/token',
]);

test('the login page does not send a user who is already logged in to another panel', function () {
    $this->actingAs(panelUser('admin', $this->secret));

    session()->put('url.intended', url('municipality'));

    $this->get(Filament::getPanel('admin')->getLoginUrl())->assertRedirect(url('admin'));
});

test('setting up a required second factor does not lead to a page of another panel', function () {
    $user = panelUser('admin', null);
    $this->actingAs($user);

    $page = $this->get(Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationUrl())->assertOk();

    session()->put('url.intended', url('municipality'));
    $user->forceFill(['app_authentication_secret' => $this->secret])->save();

    $response = updateComponent(
        componentSnapshot($page, SetUpRequiredMultiFactorAuthentication::class),
        [],
        'mountAction',
        ['continue', [], ['schemaComponent' => 'content']],
    );

    expect($response->json('components.0.effects.redirect'))->toBe(url('admin'));
});

test('registering does not lead to a page of another panel', function () {
    $page = $this->get(Filament::getPanel('organiser')->getRegistrationUrl())->assertOk();

    session()->put('url.intended', url('municipality'));

    $response = updateComponent(componentSnapshot($page, Register::class), [
        'data.first_name' => 'New',
        'data.last_name' => 'Organiser',
        'data.email' => 'new-organiser@example.com',
        'data.phone' => '0612345678',
        'data.password' => 'password',
        'data.passwordConfirmation' => 'password',
    ], 'register');

    $this->assertAuthenticated();
    expect($response->json('components.0.effects.redirect'))->toBe(url('organiser'));
});

test('verifying the e-mail address does not lead to a page of another panel', function () {
    $user = panelUser('organiser', $this->secret);
    $user->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($user);

    session()->put('url.intended', url('municipality'));

    $this->get(Filament::getPanel('organiser')->getVerifyEmailUrl($user))
        ->assertRedirect(route('filament.organiser.pages.dashboard', ['tenant' => $user->organisations()->first()]));
});
