<?php

declare(strict_types=1);

namespace App\Integrations;

use Illuminate\Support\Facades\Route;

/**
 * Static description of one external integration of the application: what it
 * is, which standard and version the code expects, where its documentation
 * lives and which config keys hold its addresses.
 *
 * The description is code on purpose: it changes together with the code that
 * uses the integration and goes through the same review. Texts for people
 * (name, explanation) live in the lang file under admin/integrations.items.{key}.
 *
 * Config keys come in two kinds. Address keys hold a value that may be shown to
 * a platform administrator (a base URL, a host). Secret keys hold a value that
 * is a credential or carries one (a webhook URL with a token in its path, a
 * DSN); for those only whether they are set is ever exposed.
 *
 * For the generated documentation the catalog also names the environment
 * variables behind each config key, and the default address when that default
 * is a public service. Values from the environment are never part of it.
 */
final readonly class Integration
{
    /**
     * @param  array<string, string>  $documentation  label slug => https URL
     * @param  array<string, string>  $addressKeys  label slug => config key holding a showable address
     * @param  array<string, string>  $secretKeys  label slug => config key holding a secret value
     * @param  array<string, string>  $versionsByZgwRelease  ZGW release => component version
     * @param  array<string, list<string>>  $environment  label slug => names of the environment variables that set it, the first one set wins
     * @param  array<string, string>  $publicDefaults  label slug => default address of a public service, used when no environment variable is set
     */
    public function __construct(
        public string $key,
        public IntegrationCategory $category,
        public IntegrationDirection $direction,
        public IntegrationScope $scope,
        public ?string $standard = null,
        public ?string $version = null,
        public array $versionsByZgwRelease = [],
        public array $documentation = [],
        public array $addressKeys = [],
        public array $secretKeys = [],
        public ?string $zgwApi = null,
        public ?string $inboundRoute = null,
        public bool $informational = false,
        public bool $mapTiles = false,
        public bool $usedFromBrowser = false,
        public array $environment = [],
        public array $publicDefaults = [],
    ) {}

    public function name(): string
    {
        return __("admin/integrations.items.{$this->key}.name");
    }

    /**
     * What is exchanged, in plain language, one item per line.
     *
     * @return list<string>
     */
    public function exchange(): array
    {
        $lines = __("admin/integrations.items.{$this->key}.exchange");

        return is_array($lines) ? array_values(array_map(strval(...), $lines)) : [];
    }

    public function isZgw(): bool
    {
        return $this->zgwApi !== null;
    }

    /**
     * Whether outgoing calls to this integration are kept in the integration
     * request log. ZGW has a log of its own, informational entries are not
     * called over HTTP by the application, and map tiles are too many to log.
     */
    public function hasRequestLog(): bool
    {
        return $this->category !== IntegrationCategory::Zgw
            && $this->direction === IntegrationDirection::Outgoing
            && ! $this->informational
            && ! $this->mapTiles;
    }

    /**
     * The version of the standard the code expects. For a ZGW API this follows
     * the ZGW release of the given connection, or of the main connection when
     * no release is given.
     */
    public function expectedVersion(?string $zgwRelease = null): ?string
    {
        if ($this->versionsByZgwRelease === []) {
            return $this->version;
        }

        $release = $zgwRelease ?? (string) config('zgw.connections.main.version');

        return $this->versionsByZgwRelease[$release] ?? null;
    }

    /**
     * Showable addresses, sanitised for display.
     *
     * @return array<string, string|null> label slug => address, null when not configured
     */
    public function addresses(): array
    {
        $addresses = [];

        if ($this->inboundRoute !== null && Route::has($this->inboundRoute)) {
            $addresses['endpoint'] = route($this->inboundRoute);
        }

        foreach ($this->addressKeys as $slug => $configKey) {
            $value = config($configKey);
            $addresses[$slug] = is_scalar($value) ? DisplayUrl::from((string) $value) : null;
        }

        return $addresses;
    }

    /**
     * The address shown in overviews: the first configured one.
     */
    public function primaryAddress(): ?string
    {
        foreach ($this->addresses() as $address) {
            if ($address !== null) {
                return $address;
            }
        }

        return null;
    }

    /**
     * For every secret key only whether it holds a value. The value itself is
     * never read into anything that leaves this method.
     *
     * @return array<string, bool> label slug => configured
     */
    public function secretStates(): array
    {
        return array_map(
            static fn (string $configKey): bool => filled(config($configKey)),
            $this->secretKeys,
        );
    }

    /**
     * Every config key this integration reads, addresses and secrets alike.
     *
     * @return list<string>
     */
    public function configKeys(): array
    {
        return array_values([...$this->addressKeys, ...$this->secretKeys]);
    }
}
