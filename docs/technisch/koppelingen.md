# Koppelingen

Deze pagina is gegenereerd uit de koppelingencatalogus in de code (`app/Integrations/IntegrationCatalog.php`) met `php artisan integrations:docs`. Pas haar niet met de hand aan: wijzig de catalogus of de teksten in `lang/nl/admin/integrations.php` en genereer de pagina opnieuw. Een test faalt zodra de pagina en de catalogus uit elkaar lopen.

De pagina noemt van omgevingsvariabelen alleen de naam, nooit de waarde. Een standaardadres staat er alleen bij als het een openbare dienst is. Platformbeheerders zien dezelfde koppelingen, met de adressen die op hun omgeving zijn ingesteld, onder **Koppelingen** in de beheeromgeving.

Staan er bij een adres meer variabelen, dan geldt de eerste die gezet is.

## Overzicht

| Naam | Categorie | Standaard | Richting | Bereik | Logboek |
| --- | --- | --- | --- | --- | --- |
| Zaken API | ZGW | ZGW Zaken API | Uitgaand | Hoofdverbinding en per gemeente | ZGW-logboek |
| Catalogi API | ZGW | ZGW Catalogi API | Uitgaand | Hoofdverbinding en per gemeente | ZGW-logboek |
| Documenten API | ZGW | ZGW Documenten API | Uitgaand | Hoofdverbinding en per gemeente | ZGW-logboek |
| Besluiten API | ZGW | ZGW Besluiten API | Uitgaand | Hoofdverbinding en per gemeente | ZGW-logboek |
| Notificaties API (abonnementen) | ZGW | ZGW Notificaties API | Uitgaand | Hoofdverbinding en per gemeente | ZGW-logboek |
| Notificaties (inkomend) | ZGW | ZGW Notificaties API | Inkomend | Hoofdverbinding en per gemeente | ZGW-logboek |
| PDOK Locatieserver | PDOK en Kadaster | PDOK Locatieserver | Uitgaand | Globaal | Koppelingenlogboek |
| Kadaster bestuurlijke gebieden | PDOK en Kadaster | OGC API Features | Uitgaand | Globaal | Koppelingenlogboek |
| BRT-achtergrondkaart | PDOK en Kadaster | WMTS | Uitgaand | Globaal | Geen |
| Objects API | Overig | Objects API | Uitgaand | Globaal | Koppelingenlogboek |
| Selectielijst API | Overig | Selectielijst API | Uitgaand | Globaal | Koppelingenlogboek |
| Slack | Overig | Slack incoming webhook | Uitgaand | Globaal | Koppelingenlogboek |
| E-mail | Overig | SMTP | Uitgaand | Globaal | Geen |
| Sentry | Overig | Geen | Uitgaand | Globaal | Geen |

## ZGW-versies per release

De ZGW-koppelingen volgen de ZGW-release van de verbinding: voor de hoofdverbinding de variabele `ZGW_VERSION`, voor een gemeente met een eigen verbinding de release die in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md) is gekozen. Per release verwacht het Eventloket deze versies:

| Koppeling | ZGW 1.5 | ZGW 1.6 | ZGW 1.7 |
| --- | --- | --- | --- |
| Zaken API | 1.5.1 | 1.6.0 | 1.7.0 |
| Catalogi API | 1.3.1 | 1.3.2 | 1.3.3 |
| Documenten API | 1.5.0 | 1.6.0 | 1.7.0 |
| Besluiten API | 1.0.2 | 1.1.0 | 1.1.0 |
| Notificaties API (abonnementen) | 1.0.1 | 1.0.1 | 1.0.1 |
| Notificaties (inkomend) | 1.0.1 | 1.0.1 | 1.0.1 |

Is voor een ZGW API de eigen variabele van het adres niet gezet, dan is het adres `OPENZAAK_URL` met het standaardpad van die API erachter (bijvoorbeeld `/zaken/api/v1/`). De Notificaties API heeft die terugval niet.

## Per koppeling

### Zaken API

- **Categorie:** ZGW
- **Standaard:** ZGW Zaken API
- **Verwachte versie:** 1.5.1 bij ZGW 1.5, 1.6.0 bij ZGW 1.6, 1.7.0 bij ZGW 1.7
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Hoofdverbinding en per gemeente. De hoofdverbinding wordt ingesteld met de variabelen hieronder; een gemeente met een eigen verbinding legt die vast in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md).
- **Logboek:** Ja, in het [ZGW-logboek](../functionaliteiten/zgw-koppelingbeheer.md#12-het-zgw-logboek).

**Wat wordt er uitgewisseld**

- Een zaak aanmaken voor elke ingediende aanvraag.
- Status, resultaat, rollen, eigenschappen en zaakobjecten van een zaak zetten.
- Zaken opvragen voor de overzichten en de detailpagina's.

**Adressen**

- Basis-URL: `ZGW_ZAKEN_BASE_URL`, anders `OPENZAAK_URL`

**Documentatie**

- [Beschrijving van de standaard](https://vng-realisatie.github.io/gemma-zaken/standaard/zaken/)
- [Versie-overzicht van de ZGW-standaarden](https://vng-realisatie.github.io/gemma-zaken/standaard/versions)

### Catalogi API

- **Categorie:** ZGW
- **Standaard:** ZGW Catalogi API
- **Verwachte versie:** 1.3.1 bij ZGW 1.5, 1.3.2 bij ZGW 1.6, 1.3.3 bij ZGW 1.7
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Hoofdverbinding en per gemeente. De hoofdverbinding wordt ingesteld met de variabelen hieronder; een gemeente met een eigen verbinding legt die vast in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md).
- **Logboek:** Ja, in het [ZGW-logboek](../functionaliteiten/zgw-koppelingbeheer.md#12-het-zgw-logboek).

**Wat wordt er uitgewisseld**

- Zaaktypen, statustypen, roltypen, eigenschappen en informatieobjecttypen opvragen.
- Zaaktypen bijwerken in de eigen catalogus bij synchronisatie en de import van doorkomstzaaktypen.

**Adressen**

- Basis-URL: `ZGW_CATALOGI_BASE_URL`, anders `OPENZAAK_URL`

**Documentatie**

- [Beschrijving van de standaard](https://vng-realisatie.github.io/gemma-zaken/standaard/catalogi/)
- [Versie-overzicht van de ZGW-standaarden](https://vng-realisatie.github.io/gemma-zaken/standaard/versions)

### Documenten API

- **Categorie:** ZGW
- **Standaard:** ZGW Documenten API
- **Verwachte versie:** 1.5.0 bij ZGW 1.5, 1.6.0 bij ZGW 1.6, 1.7.0 bij ZGW 1.7
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Hoofdverbinding en per gemeente. De hoofdverbinding wordt ingesteld met de variabelen hieronder; een gemeente met een eigen verbinding legt die vast in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md).
- **Logboek:** Ja, in het [ZGW-logboek](../functionaliteiten/zgw-koppelingbeheer.md#12-het-zgw-logboek).

**Wat wordt er uitgewisseld**

- Bijlagen en de PDF van de aanvraag opslaan bij de zaak.
- Nieuwe versies van documenten opslaan.
- Documenten downloaden.

**Adressen**

- Basis-URL: `ZGW_DOCUMENTEN_BASE_URL`, anders `OPENZAAK_URL`

**Documentatie**

- [Beschrijving van de standaard](https://vng-realisatie.github.io/gemma-zaken/standaard/documenten/)
- [Versie-overzicht van de ZGW-standaarden](https://vng-realisatie.github.io/gemma-zaken/standaard/versions)

### Besluiten API

- **Categorie:** ZGW
- **Standaard:** ZGW Besluiten API
- **Verwachte versie:** 1.0.2 bij ZGW 1.5, 1.1.0 bij ZGW 1.6, 1.1.0 bij ZGW 1.7
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Hoofdverbinding en per gemeente. De hoofdverbinding wordt ingesteld met de variabelen hieronder; een gemeente met een eigen verbinding legt die vast in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md).
- **Logboek:** Ja, in het [ZGW-logboek](../functionaliteiten/zgw-koppelingbeheer.md#12-het-zgw-logboek).

**Wat wordt er uitgewisseld**

- Besluiten bij een zaak aanmaken en opvragen.

**Adressen**

- Basis-URL: `ZGW_BESLUITEN_BASE_URL`, anders `OPENZAAK_URL`

**Documentatie**

- [Beschrijving van de standaard](https://vng-realisatie.github.io/gemma-zaken/standaard/besluiten/)
- [Versie-overzicht van de ZGW-standaarden](https://vng-realisatie.github.io/gemma-zaken/standaard/versions)

### Notificaties API (abonnementen)

- **Categorie:** ZGW
- **Standaard:** ZGW Notificaties API
- **Verwachte versie:** 1.0.1 bij ZGW 1.5, 1.0.1 bij ZGW 1.6, 1.0.1 bij ZGW 1.7
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Hoofdverbinding en per gemeente. De hoofdverbinding wordt ingesteld met de variabelen hieronder; een gemeente met een eigen verbinding legt die vast in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md).
- **Logboek:** Ja, in het [ZGW-logboek](../functionaliteiten/zgw-koppelingbeheer.md#12-het-zgw-logboek).

**Wat wordt er uitgewisseld**

- Het abonnement van het Eventloket registreren, controleren, bijwerken en verwijderen.

**Adressen**

- Basis-URL: `ZGW_NOTIFICATIES_BASE_URL`

**Documentatie**

- [Beschrijving van de standaard](https://vng-realisatie.github.io/gemma-zaken/standaard/notificaties/)
- [Versie-overzicht van de ZGW-standaarden](https://vng-realisatie.github.io/gemma-zaken/standaard/versions)

### Notificaties (inkomend)

- **Categorie:** ZGW
- **Standaard:** ZGW Notificaties API
- **Verwachte versie:** 1.0.1 bij ZGW 1.5, 1.0.1 bij ZGW 1.6, 1.0.1 bij ZGW 1.7
- **Richting:** Inkomend: dit systeem roept het Eventloket aan
- **Bereik:** Hoofdverbinding en per gemeente. Een gemeente met een eigen verbinding legt die vast in het [koppelingbeheer](../functionaliteiten/zgw-koppelingbeheer.md).
- **Logboek:** Ja, in het [ZGW-logboek](../functionaliteiten/zgw-koppelingbeheer.md#12-het-zgw-logboek), met de methode NOTIFY.

**Wat wordt er uitgewisseld**

- Meldingen ontvangen over gewijzigde zaken, besluiten, documenten en zaaktypen.
- Alleen met een geldig token van het abonnement.

**Adressen**

- Adres van het Eventloket waarop meldingen binnenkomen: pad `/api/open-notifications/listen`

**Documentatie**

- [Beschrijving van de standaard](https://vng-realisatie.github.io/gemma-zaken/standaard/notificaties/)
- [Documentatie van de implementatie](https://open-notificaties.readthedocs.io/en/latest/)

### PDOK Locatieserver

- **Categorie:** PDOK en Kadaster
- **Standaard:** PDOK Locatieserver
- **Verwachte versie:** v3.1
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Ja, in het koppelingenlogboek.

**Wat wordt er uitgewisseld**

- Adressen zoeken op postcode en huisnummer.
- Het adres bij een punt op de kaart opzoeken.
- Adressen zoeken in de kaartkiezer.

**Adressen**

- Basis-URL: `LOCATIESERVER_BASE_URL`. Standaard: `https://api.pdok.nl/bzk/locatieserver`

**Documentatie**

- [API-documentatie](https://api.pdok.nl/bzk/locatieserver/search/v3_1/ui/)
- [Introductie](https://www.pdok.nl/introductie/-/article/pdok-locatieserver-1)

**Bijzonderheden**

- Wordt ook rechtstreeks vanuit de browser van de gebruiker aangeroepen.

### Kadaster bestuurlijke gebieden

- **Categorie:** PDOK en Kadaster
- **Standaard:** OGC API Features
- **Verwachte versie:** v1
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Ja, in het koppelingenlogboek.

**Wat wordt er uitgewisseld**

- De grens van een gemeente opvragen.

**Adressen**

- Basis-URL: `KADASTER_BASE_URL`. Standaard: `https://api.pdok.nl/kadaster`

**Documentatie**

- [API-documentatie](https://api.pdok.nl/kadaster/bestuurlijkegebieden/ogc/v1/)

### BRT-achtergrondkaart

- **Categorie:** PDOK en Kadaster
- **Standaard:** WMTS
- **Verwachte versie:** v2.0
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Nee.

**Wat wordt er uitgewisseld**

- Kaarttegels voor de kaarten in de applicatie.
- Kaarttegels voor de kaart in de PDF van de aanvraag.

**Adressen**

- URL van de kaarttegels: `MAP_TILES_URL`. Standaard: `https://service.pdok.nl/kadaster/brt-achtergrondkaart/wmts/v2_0/standaard/EPSG:3857/{z}/{x}/{y}.png`

**Documentatie**

- [Introductie](https://www.pdok.nl/introductie/-/article/basisregistratie-topografie-achtergrondkaarten-brt-a-)

**Bijzonderheden**

- Levert kaarttegels. Die aanvragen worden niet gelogd, omdat het er veel zijn.
- Wordt ook rechtstreeks vanuit de browser van de gebruiker aangeroepen.

### Objects API

- **Categorie:** Overig
- **Standaard:** Objects API
- **Verwachte versie:** Niet vastgelegd
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Ja, in het koppelingenlogboek.

**Wat wordt er uitgewisseld**

- Het opgeslagen formulierobject van een zaak verwijderen bij vernietiging.

**Adressen**

- Basis-URL: `OBJECTSAPI_URL`

**Documentatie**

- [Documentatie van de implementatie](https://objects-and-objecttypes-api.readthedocs.io/en/stable/)

### Selectielijst API

- **Categorie:** Overig
- **Standaard:** Selectielijst API
- **Verwachte versie:** v1
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Ja, in het koppelingenlogboek.

**Wat wordt er uitgewisseld**

- Nummer en naam van een selectielijstklasse opvragen voor een vernietigingslijst.

**Adressen**

- Basis-URL: `SELECTIELIJST_API_BASE_URL`. Standaard: `https://selectielijst.openzaak.nl/api/v1/`

**Documentatie**

- [API-documentatie](https://selectielijst.openzaak.nl/api/v1/schema/)

### Slack

- **Categorie:** Overig
- **Standaard:** Slack incoming webhook
- **Verwachte versie:** Niet vastgelegd
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Ja, in het koppelingenlogboek.

**Wat wordt er uitgewisseld**

- Een korte melding als een taak op de achtergrond mislukt.
- Meldingen over de wachtrij en, als het logkanaal aan staat, logregels.

**Adressen**

- Webhook voor mislukte taken: `HORIZON_SLACK_WEBHOOK_URL` (geheim, de waarde staat nooit in de documentatie of op het scherm)
- Webhook voor het logkanaal: `LOG_SLACK_WEBHOOK_URL` (geheim, de waarde staat nooit in de documentatie of op het scherm)

**Documentatie**

- [API-documentatie](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/)

### E-mail

- **Categorie:** Overig
- **Standaard:** SMTP
- **Verwachte versie:** Niet vastgelegd
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Nee.

**Wat wordt er uitgewisseld**

- Alle e-mail die het Eventloket verstuurt.

**Adressen**

- SMTP-server: `MAIL_HOST`
- Mailer: `MAIL_MAILER`

**Documentatie**

Voor deze koppeling is geen documentatie van een standaard.

**Bijzonderheden**

- Deze koppeling staat hier ter informatie. Er is geen logboek en geen verbindingstest voor.

### Sentry

- **Categorie:** Overig
- **Standaard:** Geen
- **Verwachte versie:** Niet vastgelegd
- **Richting:** Uitgaand: het Eventloket roept dit systeem aan
- **Bereik:** Globaal
- **Logboek:** Nee.

**Wat wordt er uitgewisseld**

- Foutmeldingen en prestatiegegevens van de applicatie.

**Adressen**

- DSN: `SENTRY_LARAVEL_DSN`, anders `SENTRY_DSN` (geheim, de waarde staat nooit in de documentatie of op het scherm)

**Documentatie**

Voor deze koppeling is geen documentatie van een standaard.

**Bijzonderheden**

- Deze koppeling staat hier ter informatie. Er is geen logboek en geen verbindingstest voor.

