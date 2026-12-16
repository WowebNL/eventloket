<?php

use App\Mail\AdminInviteMail;
use App\Models\AdminInvite;

// An environment variable always reaches the configuration as a string. Carbon's
// add* methods reject a string ("must be of type int|float, string given"), so
// these tests set the variables the way a deployment does and evaluate the
// configuration files again, instead of writing an int into config() directly.

function setStringEnv(string $name, string $value): void
{
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

function clearStringEnv(string $name): void
{
    putenv($name);
    unset($_ENV[$name], $_SERVER[$name]);
}

afterEach(function () {
    clearStringEnv('INVITES_EXPIRATION_DAYS');
    clearStringEnv('APP_API_TOKEN_EXPIRE_IN_DAYS');
});

it('reads the invite expiry from the environment as a number', function () {
    setStringEnv('INVITES_EXPIRATION_DAYS', '30');

    $config = (static fn (): array => require config_path('invites.php'))();

    expect($config['expiration_days'])->toBe(30);
});

it('builds the invite link when the expiry comes from the environment', function () {
    $this->freezeTime();
    setStringEnv('INVITES_EXPIRATION_DAYS', '30');
    config(['invites' => (static fn (): array => require config_path('invites.php'))()]);

    $invite = AdminInvite::factory()->create();

    $acceptUrl = (new AdminInviteMail($invite))->content()->with['acceptUrl'];
    parse_str((string) parse_url($acceptUrl, PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBe(now()->addDays(30)->getTimestamp())
        ->and(AdminInvite::expired()->whereKey($invite->id)->exists())->toBeFalse();
});

it('reads the API token lifetime from the environment as a number', function () {
    setStringEnv('APP_API_TOKEN_EXPIRE_IN_DAYS', '30');

    $config = (static fn (): array => require config_path('app.php'))();

    expect($config['api']['token_expire_in_days'])->toBe(30);
});
