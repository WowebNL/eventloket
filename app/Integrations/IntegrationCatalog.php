<?php

declare(strict_types=1);

namespace App\Integrations;

use InvalidArgumentException;

/**
 * The integrations the application actually uses, described in code.
 *
 * Only integrations that are called by the application (or call it) belong
 * here. Config that nothing reads any more is not an integration and is left
 * out rather than shown as "not in use".
 *
 * ZGW component versions per release follow the release matrix of the ZGW
 * client package; the main connection's release is config('zgw.connections.main.version').
 */
final class IntegrationCatalog
{
    private const ZGW_VERSIONS_OVERVIEW = 'https://vng-realisatie.github.io/gemma-zaken/standaard/versions';

    /** @var array<string, Integration>|null */
    private ?array $integrations = null;

    /**
     * @return array<string, Integration> keyed by integration key, in display order
     */
    public function all(): array
    {
        if ($this->integrations === null) {
            $this->integrations = [];

            foreach (self::definitions() as $integration) {
                $this->integrations[$integration->key] = $integration;
            }
        }

        return $this->integrations;
    }

    public function find(string $key): ?Integration
    {
        return $this->all()[$key] ?? null;
    }

    public function get(string $key): Integration
    {
        return $this->find($key) ?? throw new InvalidArgumentException("Unknown integration [{$key}].");
    }

    /**
     * @return list<Integration>
     */
    private static function definitions(): array
    {
        return [
            self::zgwApi('zaken', 'ZGW Zaken API', ['1.5' => '1.5.1', '1.6' => '1.6.0', '1.7' => '1.7.0']),
            self::zgwApi('catalogi', 'ZGW Catalogi API', ['1.5' => '1.3.1', '1.6' => '1.3.2', '1.7' => '1.3.3']),
            self::zgwApi('documenten', 'ZGW Documenten API', ['1.5' => '1.5.0', '1.6' => '1.6.0', '1.7' => '1.7.0']),
            self::zgwApi('besluiten', 'ZGW Besluiten API', ['1.5' => '1.0.2', '1.6' => '1.1.0', '1.7' => '1.1.0']),
            self::zgwApi('autorisaties', 'ZGW Autorisaties API', ['1.5' => '1.0.0', '1.6' => '1.0.0', '1.7' => '1.1.0']),
            self::zgwApi('notificaties', 'ZGW Notificaties API', ['1.5' => '1.0.1', '1.6' => '1.0.1', '1.7' => '1.0.1']),

            new Integration(
                key: 'zgw-notificaties-webhook',
                category: IntegrationCategory::Zgw,
                direction: IntegrationDirection::Incoming,
                scope: IntegrationScope::PerMunicipality,
                standard: 'ZGW Notificaties API',
                versionsByZgwRelease: ['1.5' => '1.0.1', '1.6' => '1.0.1', '1.7' => '1.0.1'],
                documentation: [
                    'standard' => 'https://vng-realisatie.github.io/gemma-zaken/standaard/notificaties/',
                    'implementation' => 'https://open-notificaties.readthedocs.io/en/latest/',
                ],
                inboundRoute: 'api.open-notifications.listen',
            ),

            new Integration(
                key: 'pdok-locatieserver',
                category: IntegrationCategory::Pdok,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'PDOK Locatieserver',
                version: 'v3.1',
                documentation: [
                    'api' => 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/ui/',
                    'introduction' => 'https://www.pdok.nl/introductie/-/article/pdok-locatieserver-1',
                ],
                addressKeys: ['base_url' => 'services.locatieserver.base_url'],
                usedFromBrowser: true,
            ),

            new Integration(
                key: 'kadaster-bestuurlijke-gebieden',
                category: IntegrationCategory::Pdok,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'OGC API Features',
                version: 'v1',
                documentation: [
                    'api' => 'https://api.pdok.nl/kadaster/bestuurlijkegebieden/ogc/v1/',
                ],
                addressKeys: ['base_url' => 'services.kadaster.base_url'],
            ),

            new Integration(
                key: 'brt-achtergrondkaart',
                category: IntegrationCategory::Pdok,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'WMTS',
                version: 'v2.0',
                documentation: [
                    'introduction' => 'https://www.pdok.nl/introductie/-/article/basisregistratie-topografie-achtergrondkaarten-brt-a-',
                ],
                addressKeys: ['tiles' => 'maps.tiles.url'],
                mapTiles: true,
                usedFromBrowser: true,
            ),

            new Integration(
                key: 'objects-api',
                category: IntegrationCategory::Other,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'Objects API',
                documentation: [
                    'implementation' => 'https://objects-and-objecttypes-api.readthedocs.io/en/stable/',
                ],
                addressKeys: ['base_url' => 'openzaak.objectsapi.url'],
            ),

            new Integration(
                key: 'selectielijst-api',
                category: IntegrationCategory::Other,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'Selectielijst API',
                version: 'v1',
                documentation: [
                    'api' => 'https://selectielijst.openzaak.nl/api/v1/schema/',
                ],
                addressKeys: ['base_url' => 'services.selectielijst.base_url'],
            ),

            new Integration(
                key: 'slack',
                category: IntegrationCategory::Other,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'Slack incoming webhook',
                documentation: [
                    'api' => 'https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/',
                ],
                // The token of an incoming webhook is part of its URL path.
                secretKeys: [
                    'failed_jobs_webhook' => 'services.slack.horizon_webhook_url',
                    'log_channel_webhook' => 'logging.channels.slack.url',
                ],
            ),

            new Integration(
                key: 'mail',
                category: IntegrationCategory::Other,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                standard: 'SMTP',
                addressKeys: [
                    'smtp_host' => 'mail.mailers.smtp.host',
                    'mailer' => 'mail.default',
                ],
                informational: true,
            ),

            new Integration(
                key: 'sentry',
                category: IntegrationCategory::Other,
                direction: IntegrationDirection::Outgoing,
                scope: IntegrationScope::Global,
                // The DSN carries the project key.
                secretKeys: ['dsn' => 'sentry.dsn'],
                informational: true,
            ),
        ];
    }

    /**
     * @param  array<string, string>  $versions  ZGW release => component version
     */
    private static function zgwApi(string $api, string $standard, array $versions): Integration
    {
        return new Integration(
            key: "zgw-{$api}",
            category: IntegrationCategory::Zgw,
            direction: IntegrationDirection::Outgoing,
            scope: IntegrationScope::PerMunicipality,
            standard: $standard,
            versionsByZgwRelease: $versions,
            documentation: [
                'standard' => "https://vng-realisatie.github.io/gemma-zaken/standaard/{$api}/",
                'versions' => self::ZGW_VERSIONS_OVERVIEW,
            ],
            addressKeys: ['base_url' => "zgw.connections.main.urls.{$api}"],
            zgwApi: $api,
        );
    }
}
