<?php

use App\Console\Commands\Integrations\GenerateIntegrationsDocs;
use App\Integrations\Integration;
use App\Integrations\IntegrationCatalog;
use App\Integrations\IntegrationCategory;
use App\Integrations\IntegrationsDocumentation;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

covers(
    IntegrationsDocumentation::class,
    GenerateIntegrationsDocs::class,
);

const INTEGRATIONS_DOCS_SENTINEL = 'https://sentinel.invalid';

/**
 * Hosts of public services whose default address may appear on the page. A
 * default that points at an installation of the application never belongs here.
 */
const INTEGRATIONS_DOCS_PUBLIC_HOSTS = ['api.pdok.nl', 'service.pdok.nl', 'selectielijst.openzaak.nl'];

/**
 * Evaluates a config file the way the framework does at boot, so the result
 * follows the environment as it is set at this moment.
 */
function integrationsDocsConfigValue(string $configKey): mixed
{
    [$file, $path] = explode('.', $configKey, 2);

    $values = (static fn (string $configFile): array => require $configFile)(config_path("{$file}.php"));

    return Arr::get($values, $path);
}

/**
 * Runs the callback with the given environment variables set or unset (null),
 * in every place env() reads from, and restores them afterwards.
 *
 * @param  array<string, string|null>  $variables
 */
function integrationsDocsWithEnvironment(array $variables, Closure $callback): mixed
{
    $saved = [];

    foreach ($variables as $name => $value) {
        $saved[$name] = [
            'env' => $_ENV[$name] ?? null,
            // Read through Arr: the process environment, not the request.
            'server' => Arr::get($_SERVER, $name),
            'getenv' => getenv($name),
        ];

        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        } else {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    try {
        return $callback();
    } finally {
        foreach ($saved as $name => $previous) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            if ($previous['env'] !== null) {
                $_ENV[$name] = $previous['env'];
            }

            if ($previous['server'] !== null) {
                $_SERVER[$name] = $previous['server'];
            }

            if ($previous['getenv'] !== false) {
                putenv("{$name}={$previous['getenv']}");
            }
        }
    }
}

/**
 * @return array<string, Integration>
 */
function integrationsDocsCatalog(): array
{
    return app(IntegrationCatalog::class)->all();
}

it('matches the committed page', function () {
    $committed = file_get_contents(base_path(IntegrationsDocumentation::PATH));

    // On a mismatch, run `php artisan integrations:docs` and commit the result.
    expect(app(IntegrationsDocumentation::class)->render())->toBe($committed);
});

it('reports an up to date page with the check option', function () {
    $this->artisan('integrations:docs', ['--check' => true])
        ->expectsOutputToContain('is up to date')
        ->assertSuccessful();
});

it('renders the same page whatever addresses are configured', function () {
    $committed = file_get_contents(base_path(IntegrationsDocumentation::PATH));

    foreach (integrationsDocsCatalog() as $integration) {
        foreach ($integration->configKeys() as $configKey) {
            config([$configKey => 'https://configured-host.invalid/private-path?token=configured-token']);
        }
    }

    config(['zgw.connections.main.version' => '1.7']);

    $rendered = app(IntegrationsDocumentation::class)->render();

    expect($rendered)->toBe($committed)
        ->and($rendered)->not->toContain('configured-host')
        ->and($rendered)->not->toContain('configured-token');
});

it('has a section for every integration in the catalog', function () {
    $rendered = app(IntegrationsDocumentation::class)->render();

    foreach (integrationsDocsCatalog() as $integration) {
        expect($rendered)->toContain("\n### {$integration->name()}\n");
    }
});

it('states per integration the log the catalog keeps its traffic in', function () {
    $rendered = app(IntegrationsDocumentation::class)->render();
    $lines = explode("\n", $rendered);

    foreach (integrationsDocsCatalog() as $integration) {
        [$overview, $detail] = match (true) {
            $integration->category === IntegrationCategory::Zgw => ['ZGW-logboek', 'Ja, in het [ZGW-logboek]'],
            $integration->hasRequestLog() => ['Koppelingenlogboek', 'Ja, in het koppelingenlogboek.'],
            default => ['Geen', 'Nee.'],
        };

        $row = collect($lines)->first(
            fn (string $line): bool => str_starts_with($line, "| {$integration->name()} | "),
        );
        $section = Str::betweenFirst($rendered, "\n### {$integration->name()}\n", "\n### ");

        expect($row)->toEndWith("| {$overview} |", $integration->key)
            ->and(str_contains($section, "- **Logboek:** {$detail}"))->toBeTrue("{$integration->key}: {$detail}");
    }
});

it('names the environment variables of every address and secret', function () {
    $missing = [];

    foreach (integrationsDocsCatalog() as $integration) {
        foreach (array_keys([...$integration->addressKeys, ...$integration->secretKeys]) as $slug) {
            if (($integration->environment[$slug] ?? []) === []) {
                $missing[] = "{$integration->key}: {$slug}";
            }
        }

        foreach (array_keys($integration->environment) as $slug) {
            expect(array_key_exists($slug, $integration->addressKeys) || array_key_exists($slug, $integration->secretKeys))
                ->toBeTrue("{$integration->key}: environment for unknown address {$slug}");
        }
    }

    expect($missing)->toBe([]);
});

it('names environment variables that really set the config value, in order', function () {
    foreach (integrationsDocsCatalog() as $integration) {
        $configKeys = [...$integration->addressKeys, ...$integration->secretKeys];

        foreach ($integration->environment as $slug => $variables) {
            foreach ($variables as $position => $variable) {
                // Every variable before this one is unset, so this one decides.
                $environment = array_fill_keys(array_slice($variables, 0, $position), null);
                $environment[$variable] = INTEGRATIONS_DOCS_SENTINEL;

                $value = integrationsDocsWithEnvironment(
                    $environment,
                    fn (): mixed => integrationsDocsConfigValue($configKeys[$slug]),
                );

                $context = "{$integration->key}: {$variable} for {$configKeys[$slug]}";

                // Compared as a boolean, so a failure never prints the value:
                // a local config can hold a real secret here.
                if ($position === 0) {
                    expect($value === INTEGRATIONS_DOCS_SENTINEL)->toBeTrue($context);
                } else {
                    // A fallback may add a path to the variable (OPENZAAK_URL).
                    expect(is_string($value) && str_starts_with($value, INTEGRATIONS_DOCS_SENTINEL))->toBeTrue($context);
                }
            }
        }
    }
});

it('documents a public default only for an address, and only the one in config', function () {
    foreach (integrationsDocsCatalog() as $integration) {
        foreach ($integration->publicDefaults as $slug => $default) {
            expect(array_key_exists($slug, $integration->addressKeys))->toBeTrue("{$integration->key}: {$slug} is no showable address")
                ->and(parse_url($default, PHP_URL_SCHEME))->toBe('https', "{$integration->key}: {$default}")
                ->and(in_array(parse_url($default, PHP_URL_HOST), INTEGRATIONS_DOCS_PUBLIC_HOSTS, true))
                ->toBeTrue("{$integration->key}: {$default} is not on the list of public services");

            $value = integrationsDocsWithEnvironment(
                array_fill_keys($integration->environment[$slug] ?? [], null),
                fn (): mixed => integrationsDocsConfigValue($integration->addressKeys[$slug]),
            );

            expect($value)->toBe($default, "{$integration->key}: {$slug}");
        }
    }
});
