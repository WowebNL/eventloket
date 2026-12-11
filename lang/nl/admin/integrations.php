<?php

return [

    'navigation_label' => 'Koppelingen',
    'heading' => 'Koppelingen',
    'subheading' => 'Alle systemen waarmee het Eventloket gegevens uitwisselt, met de standaard, de versie en het adres.',

    'categories' => [
        'zgw' => 'ZGW',
        'pdok' => 'PDOK en Kadaster',
        'other' => 'Overig',
    ],

    'directions' => [
        'outgoing' => 'Uitgaand: het Eventloket roept dit systeem aan',
        'incoming' => 'Inkomend: dit systeem roept het Eventloket aan',
    ],

    'scopes' => [
        'global' => 'Globaal',
        'per_municipality' => 'Hoofdverbinding en per gemeente',
    ],

    'scope_summary' => [
        'global' => 'Globaal',
        'per_municipality' => 'Hoofdverbinding + :count gemeente|Hoofdverbinding + :count gemeenten',
    ],

    'columns' => [
        'name' => 'Naam',
        'category' => 'Categorie',
        'standard' => 'Standaard',
        'version' => 'Versie',
        'address' => 'Adres',
        'scope' => 'Bereik',
    ],

    'badges' => [
        'informational' => 'Alleen ter informatie',
        'map_tiles' => 'Kaarttegels',
    ],

    'values' => [
        'not_configured' => 'Niet ingesteld',
        'configured' => 'Ingesteld',
        'not_recorded' => 'Niet vastgelegd',
        'none' => 'Geen',
    ],

    'detail' => [
        'back' => 'Terug naar koppelingen',
        'view_zgw_log' => 'Bekijk het ZGW-logboek',
        'sections' => [
            'general' => 'Algemeen',
            'exchange' => 'Wat wordt er uitgewisseld',
            'documentation' => 'Documentatie',
            'addresses' => 'Adressen',
            'municipalities' => 'Gekoppelde gemeenten',
        ],
        'fields' => [
            'category' => 'Categorie',
            'standard' => 'Standaard',
            'expected_version' => 'Verwachte versie',
            'zgw_release' => 'ZGW-release van de hoofdverbinding',
            'direction' => 'Richting',
            'scope' => 'Bereik',
            'notes' => 'Bijzonderheden',
        ],
        'notes' => [
            'informational' => 'Deze koppeling staat hier ter informatie. Er is geen logboek en geen verbindingstest voor.',
            'map_tiles' => 'Levert kaarttegels. Die aanvragen worden niet gelogd, omdat het er veel zijn en een deel rechtstreeks vanuit de browser gaat.',
            'used_from_browser' => 'Wordt ook rechtstreeks vanuit de browser van de gebruiker aangeroepen.',
            'secret_addresses' => 'Bevat een geheim in het adres. Daarom wordt alleen getoond of het is ingesteld.',
        ],
        'documentation_labels' => [
            'standard' => 'Beschrijving van de standaard',
            'versions' => 'Versie-overzicht van de ZGW-standaarden',
            'api' => 'API-documentatie',
            'introduction' => 'Introductie',
            'implementation' => 'Documentatie van de implementatie',
        ],
        'no_documentation' => 'Voor deze koppeling is geen documentatie van een standaard.',
        'address_labels' => [
            'base_url' => 'Basis-URL',
            'endpoint' => 'Adres van het Eventloket waarop meldingen binnenkomen',
            'tiles' => 'URL van de kaarttegels',
            'mailer' => 'Mailer',
            'smtp_host' => 'SMTP-server',
            'failed_jobs_webhook' => 'Webhook voor mislukte taken',
            'log_channel_webhook' => 'Webhook voor het logkanaal',
            'dsn' => 'DSN',
        ],
        'municipalities' => [
            'description' => 'Een gemeente met een eigen ZGW-verbinding gebruikt die in plaats van de hoofdverbinding. Een leeg adres betekent dat de gemeente het adres van de hoofdverbinding gebruikt.',
            'empty' => 'Geen gemeente heeft een eigen ZGW-verbinding.',
            'columns' => [
                'municipality' => 'Gemeente',
                'connection' => 'Verbinding',
                'address' => 'Adres',
                'version' => 'ZGW-release',
                'status' => 'Status',
            ],
            'address_inherited' => 'Gelijk aan de hoofdverbinding',
            'status' => [
                'active' => 'Actief',
                'inactive' => 'Niet actief',
            ],
            'view_log' => 'Logboek',
        ],
    ],

    'items' => [
        'zgw-zaken' => [
            'name' => 'Zaken API',
            'exchange' => [
                'Een zaak aanmaken voor elke ingediende aanvraag.',
                'Status, resultaat, rollen, eigenschappen en zaakobjecten van een zaak zetten.',
                'Zaken opvragen voor de overzichten en de detailpagina\'s.',
            ],
        ],
        'zgw-catalogi' => [
            'name' => 'Catalogi API',
            'exchange' => [
                'Zaaktypen, statustypen, roltypen, eigenschappen en informatieobjecttypen opvragen.',
                'Zaaktypen bijwerken in de eigen catalogus bij synchronisatie en de import van doorkomstzaaktypen.',
            ],
        ],
        'zgw-documenten' => [
            'name' => 'Documenten API',
            'exchange' => [
                'Bijlagen en de PDF van de aanvraag opslaan bij de zaak.',
                'Nieuwe versies van documenten opslaan.',
                'Documenten downloaden.',
            ],
        ],
        'zgw-besluiten' => [
            'name' => 'Besluiten API',
            'exchange' => [
                'Besluiten bij een zaak aanmaken en opvragen.',
            ],
        ],
        'zgw-autorisaties' => [
            'name' => 'Autorisaties API',
            'exchange' => [
                'Ingesteld als onderdeel van de ZGW-verbinding. Het Eventloket roept deze API zelf niet aan.',
            ],
        ],
        'zgw-notificaties' => [
            'name' => 'Notificaties API (abonnementen)',
            'exchange' => [
                'Het abonnement van het Eventloket registreren, controleren, bijwerken en verwijderen.',
            ],
        ],
        'zgw-notificaties-webhook' => [
            'name' => 'Notificaties (inkomend)',
            'exchange' => [
                'Meldingen ontvangen over gewijzigde zaken, besluiten, documenten en zaaktypen.',
                'Alleen met een geldig token van het abonnement.',
            ],
        ],
        'pdok-locatieserver' => [
            'name' => 'PDOK Locatieserver',
            'exchange' => [
                'Adressen zoeken op postcode en huisnummer.',
                'Het adres bij een punt op de kaart opzoeken.',
                'Adressen zoeken in de kaartkiezer.',
            ],
        ],
        'kadaster-bestuurlijke-gebieden' => [
            'name' => 'Kadaster bestuurlijke gebieden',
            'exchange' => [
                'De grens van een gemeente opvragen.',
            ],
        ],
        'brt-achtergrondkaart' => [
            'name' => 'BRT-achtergrondkaart',
            'exchange' => [
                'Kaarttegels voor de kaarten in de applicatie.',
                'Kaarttegels voor de kaart in de PDF van de aanvraag.',
            ],
        ],
        'objects-api' => [
            'name' => 'Objects API',
            'exchange' => [
                'Het opgeslagen formulierobject van een zaak verwijderen bij vernietiging.',
            ],
        ],
        'selectielijst-api' => [
            'name' => 'Selectielijst API',
            'exchange' => [
                'Nummer en naam van een selectielijstklasse opvragen voor een vernietigingslijst.',
            ],
        ],
        'slack' => [
            'name' => 'Slack',
            'exchange' => [
                'Een korte melding als een taak op de achtergrond mislukt.',
                'Meldingen over de wachtrij en, als het logkanaal aan staat, logregels.',
            ],
        ],
        'mail' => [
            'name' => 'E-mail',
            'exchange' => [
                'Alle e-mail die het Eventloket verstuurt.',
            ],
        ],
        'sentry' => [
            'name' => 'Sentry',
            'exchange' => [
                'Foutmeldingen en prestatiegegevens van de applicatie.',
            ],
        ],
    ],

];
