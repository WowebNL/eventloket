<?php

declare(strict_types=1);

namespace App\Integrations;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Route;

/**
 * Renders the integrations documentation page from the {@see IntegrationCatalog}.
 *
 * The output depends on the catalog and the lang file only: no configured
 * value, no environment value and no date ends up in it, so the committed
 * page can be compared byte for byte with a fresh rendering. Addresses are
 * limited to the public defaults the catalog names and the path of the
 * application's own inbound endpoint.
 */
final class IntegrationsDocumentation
{
    /** Location of the generated page, relative to the project root. */
    public const PATH = 'docs/technisch/koppelingen.md';

    private const LOCALE = 'nl';

    private const ZGW_GUIDE = '../functionaliteiten/zgw-koppelingbeheer.md';

    public function __construct(private readonly IntegrationCatalog $catalog) {}

    public function render(): string
    {
        $previous = App::getLocale();
        App::setLocale(self::LOCALE);

        try {
            $lines = [
                ...$this->introduction(),
                ...$this->overview(),
                ...$this->zgwVersions(),
                ...$this->details(),
            ];
        } finally {
            App::setLocale($previous);
        }

        // The screen texts in the lang file say "het Eventloket"; the docs name
        // the product without the article.
        return str_replace('het Eventloket', 'Eventloket', implode("\n", $lines)."\n");
    }

    /**
     * @return list<string>
     */
    private function introduction(): array
    {
        return [
            '# Koppelingen',
            '',
            'Deze pagina is gegenereerd uit de koppelingencatalogus in de code (`app/Integrations/IntegrationCatalog.php`) met `php artisan integrations:docs`. Pas haar niet met de hand aan: wijzig de catalogus of de teksten in `lang/nl/admin/integrations.php` en genereer de pagina opnieuw. Een test faalt zodra de pagina en de catalogus uit elkaar lopen.',
            '',
            'De pagina noemt van omgevingsvariabelen alleen de naam, nooit de waarde. Een standaardadres staat er alleen bij als het een openbare dienst is. Platformbeheerders zien dezelfde koppelingen, met de adressen die op hun omgeving zijn ingesteld, onder **Koppelingen** in de beheeromgeving.',
            '',
            'Staan er bij een adres meer variabelen, dan geldt de eerste die gezet is.',
            '',
        ];
    }

    /**
     * @return list<string>
     */
    private function overview(): array
    {
        $lines = [
            '## Overzicht',
            '',
            '| Naam | Categorie | Standaard | Richting | Bereik | Logboek |',
            '| --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($this->catalog->all() as $integration) {
            $lines[] = '| '.implode(' | ', [
                $integration->name(),
                $integration->category->getLabel(),
                $integration->standard ?? __('admin/integrations.values.none'),
                $this->shortDirection($integration),
                $integration->scope->getLabel(),
                $this->logName($integration),
            ]).' |';
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * The expected component version of every ZGW integration per ZGW release.
     *
     * @return list<string>
     */
    private function zgwVersions(): array
    {
        $zgw = array_filter(
            $this->catalog->all(),
            static fn (Integration $integration): bool => $integration->versionsByZgwRelease !== [],
        );

        if ($zgw === []) {
            return [];
        }

        $releases = [];

        foreach ($zgw as $integration) {
            foreach (array_keys($integration->versionsByZgwRelease) as $release) {
                $releases[(string) $release] = true;
            }
        }

        $releases = array_keys($releases);
        usort($releases, version_compare(...));

        $lines = [
            '## ZGW-versies per release',
            '',
            'De ZGW-koppelingen volgen de ZGW-release van de verbinding: voor de hoofdverbinding de variabele `ZGW_VERSION`, voor een gemeente met een eigen verbinding de release die in het [koppelingbeheer]('.self::ZGW_GUIDE.') is gekozen. Per release verwacht Eventloket deze versies:',
            '',
            '| Koppeling | '.implode(' | ', array_map(static fn (string $release): string => "ZGW {$release}", $releases)).' |',
            '| --- |'.str_repeat(' --- |', count($releases)),
        ];

        foreach ($zgw as $integration) {
            $versions = array_map(
                static fn (string $release): string => $integration->versionsByZgwRelease[$release] ?? '',
                $releases,
            );

            $lines[] = '| '.$integration->name().' | '.implode(' | ', $versions).' |';
        }

        $lines[] = '';
        $lines[] = 'Is voor een ZGW API de eigen variabele van het adres niet gezet, dan is het adres `OPENZAAK_URL` met het standaardpad van die API erachter (bijvoorbeeld `/zaken/api/v1/`). De Notificaties API heeft die terugval niet.';
        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function details(): array
    {
        $lines = ['## Per koppeling', ''];

        foreach ($this->catalog->all() as $integration) {
            array_push($lines, ...$this->detail($integration));
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function detail(Integration $integration): array
    {
        $lines = [
            "### {$integration->name()}",
            '',
            '- **Categorie:** '.$integration->category->getLabel(),
            '- **Standaard:** '.($integration->standard ?? __('admin/integrations.values.none')),
            '- **Verwachte versie:** '.$this->expectedVersion($integration),
            '- **Richting:** '.$integration->direction->getLabel(),
            '- **Bereik:** '.$this->scope($integration),
            '- **Logboek:** '.$this->logbook($integration),
            '',
        ];

        $exchange = $integration->exchange();

        if ($exchange !== []) {
            $lines[] = '**'.__('admin/integrations.detail.sections.exchange').'**';
            $lines[] = '';

            foreach ($exchange as $line) {
                $lines[] = "- {$line}";
            }

            $lines[] = '';
        }

        $addresses = $this->addresses($integration);

        if ($addresses !== []) {
            $lines[] = '**'.__('admin/integrations.detail.sections.addresses').'**';
            $lines[] = '';
            array_push($lines, ...$addresses);
            $lines[] = '';
        }

        $lines[] = '**'.__('admin/integrations.detail.sections.documentation').'**';
        $lines[] = '';

        if ($integration->documentation === []) {
            $lines[] = __('admin/integrations.detail.no_documentation');
        } else {
            foreach ($integration->documentation as $slug => $url) {
                $lines[] = '- ['.__("admin/integrations.detail.documentation_labels.{$slug}")."]({$url})";
            }
        }

        $lines[] = '';

        $notes = $this->notes($integration);

        if ($notes !== []) {
            $lines[] = '**'.__('admin/integrations.detail.fields.notes').'**';
            $lines[] = '';

            foreach ($notes as $note) {
                $lines[] = "- {$note}";
            }

            $lines[] = '';
        }

        return $lines;
    }

    private function expectedVersion(Integration $integration): string
    {
        if ($integration->versionsByZgwRelease !== []) {
            $versions = [];

            foreach ($integration->versionsByZgwRelease as $release => $version) {
                $versions[] = "{$version} bij ZGW {$release}";
            }

            return implode(', ', $versions);
        }

        return $integration->version ?? __('admin/integrations.values.not_recorded');
    }

    private function scope(Integration $integration): string
    {
        $label = $integration->scope->getLabel();

        if ($integration->scope !== IntegrationScope::PerMunicipality) {
            return $label;
        }

        $guide = '[koppelingbeheer]('.self::ZGW_GUIDE.')';

        if ($integration->environment === []) {
            return "{$label}. Een gemeente met een eigen verbinding legt die vast in het {$guide}.";
        }

        return "{$label}. De hoofdverbinding wordt ingesteld met de variabelen hieronder; een gemeente met een eigen verbinding legt die vast in het {$guide}.";
    }

    private function shortDirection(Integration $integration): string
    {
        return match ($integration->direction) {
            IntegrationDirection::Outgoing => 'Uitgaand',
            IntegrationDirection::Incoming => 'Inkomend',
        };
    }

    /**
     * Whether calls of this integration show up in the ZGW request log: the
     * ZGW APIs and the incoming notifications, the same set the detail page
     * links to that log.
     */
    private function isLoggedInZgwLog(Integration $integration): bool
    {
        return $integration->category === IntegrationCategory::Zgw;
    }

    /**
     * The log in the overview table. Whether an integration outside ZGW is
     * logged is the catalog's decision ({@see Integration::hasRequestLog()}).
     */
    private function logName(Integration $integration): string
    {
        return match (true) {
            $this->isLoggedInZgwLog($integration) => 'ZGW-logboek',
            $integration->hasRequestLog() => 'Koppelingenlogboek',
            default => 'Geen',
        };
    }

    private function logbook(Integration $integration): string
    {
        if ($this->isLoggedInZgwLog($integration)) {
            $where = 'het [ZGW-logboek]('.self::ZGW_GUIDE.'#12-het-zgw-logboek)';

            return $integration->direction === IntegrationDirection::Incoming
                ? "Ja, in {$where}, met de methode NOTIFY."
                : "Ja, in {$where}.";
        }

        if ($integration->hasRequestLog()) {
            return 'Ja, in het koppelingenlogboek.';
        }

        // Map tiles and informational entries explain why under their notes.
        return 'Nee.';
    }

    /**
     * One list line per address: the environment variables behind it, and the
     * public default when the catalog names one. Secret values are marked as
     * such; their default is never shown.
     *
     * @return list<string>
     */
    private function addresses(Integration $integration): array
    {
        $lines = [];

        if ($integration->inboundRoute !== null) {
            $route = Route::getRoutes()->getByName($integration->inboundRoute);

            if ($route !== null) {
                $lines[] = '- '.__('admin/integrations.detail.address_labels.endpoint').': pad `/'.ltrim($route->uri(), '/').'`';
            }
        }

        foreach (array_keys([...$integration->addressKeys, ...$integration->secretKeys]) as $slug) {
            $line = '- '.__("admin/integrations.detail.address_labels.{$slug}").': ';
            $variables = $integration->environment[$slug] ?? [];

            $line .= $variables === []
                ? 'geen omgevingsvariabele'
                : implode(', anders ', array_map(static fn (string $name): string => "`{$name}`", $variables));

            if (array_key_exists($slug, $integration->secretKeys)) {
                $line .= ' (geheim, de waarde staat nooit in de documentatie of op het scherm)';
            } elseif (isset($integration->publicDefaults[$slug])) {
                $line .= '. Standaard: `'.$integration->publicDefaults[$slug].'`';
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function notes(Integration $integration): array
    {
        return array_values(array_filter([
            $integration->informational ? __('admin/integrations.detail.notes.informational') : null,
            $integration->mapTiles ? __('admin/integrations.detail.notes.map_tiles') : null,
            $integration->usedFromBrowser ? __('admin/integrations.detail.notes.used_from_browser') : null,
        ]));
    }
}
