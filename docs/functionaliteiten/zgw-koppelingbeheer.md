# ZGW-koppelingbeheer

Versie: 1.5
<br>Datum: 15-10-2026
<br>Door: Michel Verhoeven

Dit document beschrijft hoe een functioneel beheerder een ZGW-koppeling voor een gemeente opzet en onderhoudt in Eventloket. Het legt uit hoe de beheeromgeving werkt en geeft een volledig stappenplan, inclusief wat er aan de externe zaaksysteem-applicatie (bijvoorbeeld Open Zaak of OneGround) klaargezet moet worden.

Dit document is geschreven voor functioneel beheerders. Er is geen technische ontwikkelkennis nodig, maar wel toegang tot beheer van het zaaksysteem van de betreffende gemeente (of contact met de leverancier daarvan).

---

## Inhoudsopgave

1. [Achtergrond en begrippen](#1-achtergrond-en-begrippen)
2. [Wie mag koppelingen beheren?](#2-wie-mag-koppelingen-beheren)
3. [Waar vind je het koppelingbeheer?](#3-waar-vind-je-het-koppelingbeheer)
4. [Voorbereiding aan de kant van het zaaksysteem](#4-voorbereiding-aan-de-kant-van-het-zaaksysteem)
5. [De koppeling aanmaken in Eventloket](#5-de-koppeling-aanmaken-in-eventloket)
6. [De verbinding testen en activeren](#6-de-verbinding-testen-en-activeren)
7. [Zaaktype-koppelingen instellen](#7-zaaktype-koppelingen-instellen)
8. [Doorkomsten over meerdere zaaksystemen](#8-doorkomsten-over-meerdere-zaaksystemen)
9. [Nieuwe versies van een zaaktype](#9-nieuwe-versies-van-een-zaaktype)
10. [Eindcontrole met een proefaanvraag](#10-eindcontrole-met-een-proefaanvraag)
11. [Onderhoud en wijzigingen](#11-onderhoud-en-wijzigingen)
12. [Het ZGW-logboek](#12-het-zgw-logboek)
13. [Beknopte checklist](#13-beknopte-checklist)

---

## 1. Achtergrond en begrippen

### Wat is een ZGW-koppeling?

Eventloket maakt van elke ingediende evenementenaanvraag een zaak aan in een zaaksysteem dat de ZGW-API-standaarden ondersteunt. ZGW staat voor "Zaakgericht Werken" en is de Nederlandse standaard waarmee gemeenten hun zaken, documenten, besluiten en notificaties uitwisselen. Bekende implementaties zijn Open Zaak en OneGround van Rx.Mission.

Welke ZGW API's Eventloket gebruikt, welke versie van elke API per ZGW-release verwacht wordt en met welke omgevingsvariabelen de hoofdkoppeling wordt ingesteld, staat in het [overzicht van alle koppelingen](../technisch/koppelingen.md).

Standaard schrijven alle gemeenten naar één gedeelde zaaksysteem-verbinding, in dit document de **hoofdkoppeling** genoemd (intern heet deze `main`). Dit is de gezamenlijke Open Zaak van de veiligheidsregio.

Een gemeente kan er echter voor kiezen om haar eigen zaaksysteem te gebruiken. Daarvoor richt de beheerder een **eigen ZGW-koppeling** in voor die gemeente. Vanaf het moment dat die koppeling actief is, worden alle zaken van die gemeente naar haar eigen zaaksysteem geschreven in plaats van naar de hoofdkoppeling.

### Erven van de hoofdkoppeling

Een eigen koppeling hoeft niet volledig ingevuld te worden. Elk veld dat leeg blijft, erft automatisch de waarde van de hoofdkoppeling. Zo kan een gemeente bijvoorbeeld alleen andere inloggegevens en een andere zaken-URL opgeven en de rest van het gedrag identiek aan de hoofdkoppeling houden.

### Levenscyclus van een koppeling

Een koppeling doorloopt drie toestanden:

1. **Aangemaakt maar niet getest.** De koppeling bestaat, maar Eventloket heeft nog niet gecontroleerd of de gegevens kloppen.
2. **Getest.** De verbinding is met succes gecontroleerd. Pas dan kan de koppeling geactiveerd worden.
3. **Actief.** De koppeling verwerkt daadwerkelijk de zaken van de gemeente. Zolang een koppeling niet actief is, blijft de gemeente op de hoofdkoppeling draaien.

Belangrijk: het wijzigen van een cruciale instelling (een endpoint, inloggegeven of de versie) zet een actieve koppeling automatisch terug op inactief. De verbinding moet dan opnieuw getest en opnieuw geactiveerd worden. Dit voorkomt dat een verkeerde wijziging stil doorwerkt op productiezaken. Zie [sectie 11](#11-onderhoud-en-wijzigingen).

---

## 2. Wie mag koppelingen beheren?

Toegang tot het koppelingbeheer is voorbehouden aan twee rollen:

| Rol | Kan koppelingen beheren | Kan zaken behandelen |
|-----|-------------------------|----------------------|
| Gemeentebeheerder (MunicipalityAdmin) | Ja | Ja |
| Gemeentelijk beheerder (behandelaar) (ReviewerMunicipalityAdmin) | Nee | Ja |
| Koppelingbeheerder (KoppelingBeheerder) | Ja | Nee (alleen inzien) |

Let op het verschil tussen de twee gemeentelijke beheerdersrollen: alleen de reguliere Gemeentebeheerder heeft toegang tot het koppelingbeheer. De variant "Gemeentelijk beheerder (behandelaar)" kan zaken behandelen en gebruikers beheren, maar ziet de onderdelen ZGW-koppeling en Zaaktype-koppelingen niet.

De rol **Koppelingbeheerder** is speciaal bedoeld voor functioneel of technisch beheer. Iemand met deze rol beheert de ZGW-instellingen en kan zaken inzien, maar kan zaken niet inhoudelijk behandelen. Dit is de aangewezen rol voor een leverancier of applicatiebeheerder die alleen de techniek moet inrichten.

### Een koppelingbeheerder uitnodigen

1. Ga naar het gemeentepaneel op `/municipality`.
2. Open het onderdeel waar gemeentegebruikers worden beheerd (de beheerders-tab binnen Instellingen).
3. Kies "Uitnodigen".
4. Vul naam en e-mailadres in, kies de betreffende gemeente(n) en selecteer bij **Rol** de optie "Koppelingbeheerder".
5. Verstuur de uitnodiging. De genodigde ontvangt een e-mail met een link om een account aan te maken.

![Uitnodigingsformulier met het rol-keuzemenu waarin de optie Koppelingbeheerder zichtbaar is](../assets/zgw-koppelingbeheer/uitnodigen-koppelingbeheerder.webp)

### Een koppelingbeheerder aanmaken vanuit het adminpaneel

Een systeembeheerder kan een koppelingbeheerder ook vanuit het adminpaneel uitnodigen, zonder toegang tot het gemeentepaneel te hebben. Dit gaat via de betreffende gemeente:

1. Ga naar het adminpaneel op `/admin` en open **Gemeenten**.
2. Open de gemeente waarvoor je een beheerder wilt toevoegen.
3. Ga naar het tabblad **Gemeentelijk beheerders**.
4. Kies **Beheerder uitnodigen**.
5. Vul naam en e-mailadres in en selecteer bij **Rol** de optie "Koppelingbeheerder".
6. Verstuur de uitnodiging. De genodigde ontvangt dezelfde uitnodigingsmail als bij een uitnodiging vanuit het gemeentepaneel.

De uitnodiging en de aangemaakte gebruiker zijn identiek, ongeacht vanuit welk paneel je ze aanmaakt. Openstaande uitnodigingen zie je in beide panelen terug bij de beheerders van de gemeente.

---

## 3. Waar vind je het koppelingbeheer?

Alle beheerschermen zitten in het gemeentepaneel onder het menu **Instellingen** (in de navigatiegroep "Overig"). Binnen Instellingen staan de volgende onderdelen die met de ZGW-koppeling te maken hebben:

| Menu-onderdeel | Doel |
|----------------|------|
| ZGW-koppeling | De technische verbinding: endpoints, inloggegevens, functies en vertrouwelijkheid. |
| Zaaktype-koppelingen | Het koppelen van Eventloket-rollen aan zaaktypen uit het externe zaaksysteem, plus eigenschappen en flow-instellingen. |
| ZGW-logboek | Een read-only overzicht van alle verkeer tussen Eventloket en het zaaksysteem, voor diagnose. |

![De navigatie van het gemeentepaneel met het menu Instellingen en de onderdelen ZGW-koppeling, Zaaktype-koppelingen en ZGW-logboek](../assets/zgw-koppelingbeheer/instellingen-menu.webp)

Elke gemeente ziet alleen haar eigen koppeling en haar eigen gegevens. Er kan per gemeente maximaal één ZGW-koppeling bestaan.

---

## 4. Voorbereiding aan de kant van het zaaksysteem

Voordat je in Eventloket iets invult, moet het externe zaaksysteem van de gemeente klaargezet worden. Zonder deze voorbereiding zal de verbindingstest mislukken. Deze stappen voer je uit in het zaaksysteem zelf, of je laat ze uitvoeren door de leverancier van dat systeem.

### 4.1 Zorg dat de ZGW-API's beschikbaar zijn

Eventloket praat met vijf tot zes losse ZGW-API-componenten. Zorg dat de volgende componenten actief en bereikbaar zijn en noteer per component de volledige base-URL, inclusief het versiepad en een afsluitende slash:

| Component | Voorbeeld base-URL | Verplicht |
|-----------|--------------------|-----------|
| Zaken API | `https://zaken.preprod-rx-services.nl/api/v1/` | Ja |
| Catalogi API | `https://catalogi.preprod-rx-services.nl/api/v1/` | Ja |
| Documenten API | `https://documenten.preprod-rx-services.nl/api/v1/` | Ja |
| Besluiten API | `https://besluiten.preprod-rx-services.nl/api/v1/` | Ja |
| Notificaties API | `https://notificaties.preprod-rx-services.nl/api/v1/` | Aanbevolen (nodig voor statusupdates) |

De voorbeeld-URL's hierboven zijn die van de preprod-omgeving van Rx.Mission (OneGround); deze zijn voor iedere gemeente hetzelfde. Gebruikt de gemeente een ander zaaksysteem, vraag de base-URL's dan op bij de leverancier.

De Autorisaties API wordt niet apart in Eventloket ingevuld omdat die op dit moment niet gebruikt wordt.

**Let op de afsluitende slash aan het einde van elke URL. Deze is verplicht.**

### 4.2 Maak een API-client (inloggegevens) aan

Eventloket authenticeert zich met een client-ID en een client-secret (dit is de manier waarop ZGW-systemen JWT-tokens ondertekenen). Maak in het zaaksysteem een API-toepassing aan en noteer:

- **Client ID**
- **Client secret.** Dit secret moet minimaal 32 tekens lang zijn. Kortere secrets worden door Eventloket geweigerd omdat de onderliggende beveiliging (HS256-ondertekening) een sleutel van minstens 32 bytes vereist. Als het zaaksysteem een korter secret genereert, genereer dan een langere.

### 4.3 Ken de juiste autorisaties (scopes) toe

De aangemaakte API-client moet voldoende rechten (autorisaties/scopes) hebben op de betreffende zaaktypen om zaken te kunnen aanmaken, bijwerken, lezen, documenten toe te voegen, besluiten vast te leggen en notificaties te ontvangen. Ken minimaal toe:

- Aanmaken, lezen en bijwerken van zaken.
- Lezen van de catalogi (zaaktypen, statustypen, roltypen, resultaattypen, eigenschappen, informatieobjecttypen).
- Aanmaken, lezen, vergrendelen en bijwerken van documenten.
- Lezen van de audittrail van documenten.
- Aanmaken en lezen van besluiten.
- Rechten om notificatie-abonnementen te registreren en te beheren (`notificaties.consumeren`, zie de tabel Notificaties API hieronder).

Een autorisatie geldt in de ZGW-standaard niet voor een hele API, maar voor een zaaktype (Zaken API), een informatieobjecttype (Documenten API) of een besluittype (Besluiten API). Bij zaken en documenten hoort er ook een maximale vertrouwelijkheidaanduiding bij. Ken de scopes daarom toe voor alle zaaktypen, informatieobjecttypen en besluittypen die de koppeling gebruikt, en kies een maximale vertrouwelijkheid die minstens zo hoog is als het hoogste niveau dat Eventloket bij het uploaden meegeeft (zie [sectie 5.6](#56-vertrouwelijkheid)).

#### Scopes per API

De tabellen hieronder noemen per scope de aanroep in Eventloket die hem nodig heeft. De scopenamen zijn die uit de ZGW-standaard; een zaaksysteem kan ze in zijn eigen beheerscherm anders tonen.

**Zaken API**

| Scope | Nodig voor |
|-------|------------|
| `zaken.aanmaken` | Het aanmaken van de zaak bij het indienen van een aanvraag (`POST /zaken`), en van deelzaken bij een doorkomst. |
| `zaken.lezen` | Het ophalen van zaken, statussen, zaakeigenschappen en de documenten bij een zaak (`GET`). |
| `zaken.bijwerken` | Het bijwerken van de zaak (`PATCH /zaken/{uuid}`, zoals de einddatum en de zaakgeometrie), het vastleggen, wijzigen en verwijderen van zaakeigenschappen, het vastleggen van rollen, zaakobjecten en resultaten, en het koppelen van documenten aan de zaak (`POST /zaakinformatieobjecten`). De standaard accepteert voor het koppelen van documenten ook `zaken.aanmaken`. |
| `zaken.statussen.toevoegen` | Het zetten van een nieuwe status (`POST /statussen`), bijvoorbeeld bij het afronden van een zaak. De standaard accepteert voor deze aanroep ook `zaken.aanmaken`. |
| `zaken.verwijderen` | Alleen nodig als bij het verwijderen van een zaak in Eventloket ook gekozen wordt voor verwijderen in het zaaksysteem (`DELETE /zaken/{uuid}`). |

**Catalogi API**

| Scope | Nodig voor |
|-------|------------|
| `catalogi.lezen` | Het lezen van zaaktypen, statustypen, roltypen, resultaattypen, eigenschappen en informatieobjecttypen. |
| `catalogi.schrijven` | Niet nodig voor een koppeling met een extern zaaksysteem. Drie beheercommando's schrijven naar de catalogus, maar alleen naar de eigen standaardkoppeling van Eventloket; bij een andere koppeling controleren ze alleen (lezen): `app:import-doorkomst-zaaktypen` (`POST /zaaktypen`, `/statustypen`, `/roltypen`, `/resultaattypen`, `/eigenschappen`, `/zaaktype-informatieobjecttypen` en `POST /zaaktypen/{uuid}/publish`), `app:sync-zaaktype-eigenschappen` (`POST /eigenschappen`) en `app:sync-deelzaaktypen` (`PATCH /zaaktypen/{uuid}`). |

**Documenten API**

| Scope | Nodig voor |
|-------|------------|
| `documenten.aanmaken` | Het uploaden van documenten: de aanvraag-PDF, de formulierbijlagen, "Nieuw bestand toevoegen" en documenten bij een deelzaak (`POST /enkelvoudiginformatieobjecten`). |
| `documenten.lezen` | Het tonen en downloaden van documenten, ook een eerdere versie (`GET`, `/download`). |
| `documenten.lock` | "Nieuwe versie" van een bestaand document, op het tabblad Bestanden en bij een bericht. Eventloket vergrendelt het document eerst (`POST /enkelvoudiginformatieobjecten/{uuid}/lock`) en ontgrendelt het daarna weer (`POST .../unlock`). |
| `documenten.bijwerken` | "Nieuwe versie" van een bestaand document: het opslaan van de nieuwe inhoud (`PATCH /enkelvoudiginformatieobjecten/{uuid}`). |
| `documenten.verwijderen` | Het opruimen van een net geüpload document als het zaaksysteem weigert het aan de zaak te koppelen, bijvoorbeeld omdat de zaak inmiddels is afgesloten (`DELETE /enkelvoudiginformatieobjecten/{uuid}`). Zonder deze scope blijft het document los in het zaaksysteem staan. |
| `audittrails.lezen` | De knop "Audit trail" bij een document op het tabblad Bestanden (`GET /enkelvoudiginformatieobjecten/{uuid}/audittrail`). |

**Let op bij "Nieuwe versie".** Dat documenten aanmaken lukt, zegt niets over `documenten.lock` en `documenten.bijwerken`: dat zijn aparte scopes. Ontbreken ze voor het informatieobjecttype van het document, of ligt de vertrouwelijkheid van het document boven het toegestane maximum, dan weigert het zaaksysteem de vergrendeling, doorgaans met HTTP 403. Bij zo'n weigering krijgt de gebruiker de melding dat het zaaksysteem geen toestemming geeft om een nieuwe versie te maken. Een organisator leest daarbij dat hij contact moet opnemen met de gemeente; in de andere portalen staat dat de beheerder van de zaaksysteemkoppeling dit moet nakijken. Er wordt dan geen nieuwe versie opgeslagen.

**Besluiten API**

| Scope | Nodig voor |
|-------|------------|
| `besluiten.aanmaken` | Het vastleggen van een besluit bij het afronden van een zaak (`POST /besluiten`) en het koppelen van documenten aan dat besluit (`POST /besluitinformatieobjecten`). |
| `besluiten.lezen` | Het tonen van de besluiten en de besluitdocumenten bij een zaak (`GET`). |

**Notificaties API**

| Scope | Nodig voor |
|-------|------------|
| `notificaties.consumeren` | Het registreren en beheren van het abonnement van Eventloket. Opvragen (`GET /abonnement` en `GET` op het abonnement) bij **Abonnement registreren** en de abonnementcontrole in **Verbinding controleren**, en bij `app:register-zgw-abonnementen` en `app:list-zgw-abonnementen`. Aanmaken (`POST /abonnement`) bij registreren. Bijwerken (`PATCH` op het abonnement) bij opnieuw registreren en bij het dagelijks vernieuwen van het token. Verwijderen (`DELETE` op het abonnement) bij `app:list-zgw-abonnementen --delete=<url>`. Voor het opvragen accepteert de standaard ook `notificaties.publiceren`. |

Zonder de juiste autorisaties lukt de verbinding technisch wel, maar mislukt het aanmaken van een zaak later alsnog. Test daarom altijd ook met een echte proefaanvraag (zie [sectie 10](#10-eindcontrole-met-een-proefaanvraag)).

### 4.4 Richt de zaaktypecatalogus in

Eventloket verwacht dat er in de catalogi zaaktypen bestaan voor de verschillende soorten aanvragen. Standaard zijn dat er vier:

| Eventloket-rol | Bedoeld voor |
|----------------|--------------|
| Vergunning | Een reguliere evenementenvergunning. |
| Melding | Een meldingsplichtig (klein) evenement. |
| Vooraankondiging | Een vooraankondiging van een evenement. |
| Doorkomst | Een doorkomst van een route (optocht of wedstrijd) door de gemeente. |

Een gemeente kiest zelf of ze per rol een eigen zaaktype gebruikt, of één zaaktype voor meerdere rollen (tot en met één zaaktype voor alle vier). Eventloket legt bij elke zaak vast om welke rol het gaat, en houdt de rollen daardoor ook op een gedeeld zaaktype uit elkaar. In het zaaksysteem zelf is dat onderscheid bij een gedeeld zaaktype alleen te zien via de eigenschap `aanvraag_type` (zie de tabel hieronder). Een gedeeld zaaktype heeft één set statustypen en resultaattypen, en autorisaties in het zaaksysteem gelden per zaaktype; houd daar rekening mee bij de keuze.

Zorg dat elk zaaktype dat de gemeente wil gebruiken bestaat en gepubliceerd is, en dat het beschikt over:

- De **eigenschappen** die bij een evenement horen (zie de tabel hieronder). In de gedeelde hoofdkoppeling heten deze eigenschappen exact zoals de logische sleutels in Eventloket. In een eigen zaaksysteem mogen ze anders heten; die vertaling leg je later vast in de zaaktype-koppeling (zie [sectie 7](#7-zaaktype-koppelingen-instellen)).
- De **statustypen** die de zaak doorloopt, met minimaal een begin-status en een eindstatus.
- Een **roltype** voor de initiator (de organisator/aanvrager).
- De **resultaattypen**, waaronder een resultaattype voor "Ingetrokken".
- De **informatieobjecttypen** (documenttypen) voor de aanvraag-PDF en voor bijlagen.

#### Overzicht van de eigenschappen

De onderstaande tabel toont alle eigenschappen die Eventloket bij een zaak kan aanleveren, met de specificatie die het bijbehorende eigenschap in de zaaktypecatalogus moet hebben.

| Logische sleutel | Omschrijving | Formaat | Lengte |
|------------------|--------------|---------|--------|
| `start_evenement` | Startdatum en -tijd van het evenement | datum_tijd | 14 |
| `eind_evenement` | Einddatum en -tijd van het evenement | datum_tijd | 14 |
| `start_opbouw` | Startdatum en -tijd van de opbouw | datum_tijd | 14 |
| `eind_opbouw` | Einddatum en -tijd van de opbouw | datum_tijd | 14 |
| `start_afbouw` | Startdatum en -tijd van de afbouw | datum_tijd | 14 |
| `eind_afbouw` | Einddatum en -tijd van de afbouw | datum_tijd | 14 |
| `naam_evenement` | Naam van het evenement | tekst | 255 |
| `types_evenement` | Soort(en) evenement | tekst | 255 |
| `aanwezigen` | Maximum aantal personen dat op enig moment tegelijk aanwezig is (bij een vooraankondiging het opgegeven aantal verwachte aanwezigen) | getal | 9 |
| `risico_classificatie` | Risicoclassificatie van het evenement | tekst | 255 |
| `locaties_evenement` | Namen van de locatie(s), kommagescheiden | tekst | 255 |
| `aanvraag_type` | Soort aanvraag: `Vergunning`, `Melding`, `Vooraankondiging` of `Doorkomst` | tekst | 255 |

De eigenschap `intern_zaaknummer` is niet nodig voor een koppeling. Vult een behandelaar het interne zaaknummer in, dan schrijft Eventloket het naar het zaaksysteem als het zaaktype die eigenschap kent; anders blijft het alleen in Eventloket.

Toelichting bij de formaten:

- **Datums.** Datumvelden krijgen het formaat datum_tijd; de waarde wordt aangeleverd als `jjjjmmdduummss` (lengte 14).
- **Getal.** Het aantal aanwezigen wordt als geheel getal aangeleverd; een lengte van 9 cijfers is ruim voldoende.
- **Tekst.** Voor de tekstvelden is een lengte van 255 karakters de veilige keuze; dit is ook de lengte die Eventloket in de eigen hoofdkoppeling gebruikt.
- **Soort aanvraag.** `aanvraag_type` krijgt altijd een van de vier waarden uit de tabel, met hoofdletter. Een deelzaak voor een doorkomst krijgt `Doorkomst`, ook als de hoofdzaak een vergunning is. De eigenschap is vooral nuttig als meerdere rollen hetzelfde zaaktype gebruiken: dan kan het zaaksysteem er op filteren en rapporteren.
- **Risicoclassificatie.** Een deelzaak voor een doorkomst krijgt de risicoclassificatie en de toelichting van de hoofdzaak niet, omdat die beoordeling hoort bij het evenement op de hoofdzaak. Bestaande deelzaken houden wat ze al hebben.

Alle eigenschappen zijn optioneel; ontbreekt een eigenschap in het zaaktype, dan wordt die waarde overgeslagen (zie ook [sectie 7](#7-zaaktype-koppelingen-instellen)). Gebruik voor elke eigenschap een kardinaliteit van 1.

Houd bij het uitbrengen van nieuwe versies van een zaaktype de namen van statustypen, roltypen, resultaattypen, documenttypen en eigenschappen gelijk. Eventloket herkent deze onderdelen op naam. Zolang de namen gelijk blijven, werkt een nieuwe versie automatisch door zonder aanpassing in Eventloket (zie [sectie 9](#9-nieuwe-versies-van-een-zaaktype)).

### 4.5 Bereid notificaties voor

Als de gemeente wil dat wijzigingen vanuit het zaaksysteem terugkomen in Eventloket (bijvoorbeeld wanneer een behandelaar in het zaaksysteem iets wijzigt), moet de Notificaties API beschikbaar zijn en moet Eventloket daarop een abonnement hebben. Dat abonnement wordt niet automatisch aangemaakt. De verbindingstest controleert alleen of er een geldig abonnement bestaat; registreren doe je zelf met de knop **Abonnement registreren** in het venster van de verbindingstest (zie [sectie 6.1](#61-verbinding-testen)). Het abonnement omvat de kanalen zaken, besluiten, documenten en zaaktypen; via dat laatste kanaal verwerkt Eventloket ook automatisch nieuwe versies van zaaktypen (zie [sectie 9](#9-nieuwe-versies-van-een-zaaktype)). Zorg dat:

- De Notificaties API bereikbaar is vanaf Eventloket.
- De API-client rechten heeft om een abonnement te registreren.
- De callback-URL van Eventloket bereikbaar is vanaf het zaaksysteem. Eventloket vult deze callback zelf in bij het registreren van het abonnement.

Een geregistreerd en werkend abonnement is een voorwaarde om de koppeling te kunnen activeren (zie [sectie 6.2](#62-activeren)), tenzij de meldingen van deze koppeling binnenkomen via het abonnement van een andere koppeling (zie hieronder).

Per Notificaties API heeft Eventloket maar één abonnement. Alle koppelingen gebruiken dezelfde callback-URL, dus een tweede abonnement op dezelfde Notificaties API zou elke melding dubbel afleveren. Een koppeling krijgt daarom geen eigen abonnement als:

- het veld Notificaties API base-URL leeg is, zodat de koppeling de Notificaties API-URL van de hoofdkoppeling overneemt, net als bij elk ander leeg veld (zie [Erven van de hoofdkoppeling](#erven-van-de-hoofdkoppeling));
- de ingevulde Notificaties API-URL dezelfde is als die van de hoofdkoppeling;
- er op die Notificaties API al een abonnement staat van een koppeling die eerder geregistreerd is.

In die gevallen komen de meldingen binnen via het abonnement dat er al staat, en Eventloket ontvangt alleen de notificaties die via die notificatiedienst verstuurd worden. De verbindingstest toont dan een waarschuwing in plaats van de knop **Abonnement registreren**, en de controle slaagt wel. Gebruikt de gemeente een eigen zaaksysteem, vul dan de Notificaties API-URL van dat zaaksysteem in.

Een uitzondering zijn OneGround-koppelingen. Een OneGround Notificaties API koppelt elk client-ID aan een eigen tenant. Is minstens één van twee koppelingen op dezelfde Notificaties API-URL een OneGround-koppeling en verschillen hun client-ID's, dan krijgt elk een eigen abonnement. Vul daarom bij elke OneGround-koppeling een eigen client-ID in en zet het vinkje **Dit is een OneGround koppeling** aan. Een leeg client-ID neemt dat van de hoofdkoppeling over, en dan geldt de regel van één abonnement weer.

Heeft ook de hoofdkoppeling geen Notificaties API-URL, dan kan er geen abonnement geregistreerd worden. De verbindingstest slaagt dan niet en de koppeling kan niet geactiveerd worden.

---

## 5. De koppeling aanmaken in Eventloket

Nu de gegevens uit sectie 4 verzameld zijn, kan de koppeling in Eventloket worden ingevoerd.

1. Ga naar het gemeentepaneel op `/municipality`, open **Instellingen** en klik op **ZGW-koppeling**.
2. Klik op de knop om een nieuwe koppeling aan te maken. Deze knop is alleen zichtbaar als er nog geen koppeling voor de gemeente bestaat.

Het formulier is opgedeeld in secties. Hieronder wordt elke sectie en elk veld toegelicht.

### 5.1 Naam

Een optioneel, vrij in te vullen label ter herkenning (bijvoorbeeld "Rx.Mission gemeente X"). Dit heeft geen invloed op de werking; het maakt de koppeling alleen makkelijker terug te vinden in overzichten en in het logboek.

### 5.2 Endpoints

Vul hier de base-URL's in die je in [sectie 4.1](#41-zorg-dat-de-zgw-apis-beschikbaar-zijn) hebt genoteerd:

- Zaken API base-URL
- Catalogi API base-URL
- Documenten API base-URL
- Besluiten API base-URL
- Notificaties API base-URL

### 5.3 Authenticatie

- **ZGW-versie.** Kies de ZGW-standaardversie die het zaaksysteem ondersteunt. Bij twijfel: overleg met de leverancier.
- **Client ID.** Het client-ID uit [sectie 4.2](#42-maak-een-api-client-inloggegevens-aan).
- **Client secret.** Het secret uit sectie 4.2 (minimaal 32 tekens). Bij het aanmaken is dit veld verplicht. Bij een latere bewerking kun je het leeg laten om het bestaande secret ongewijzigd te houden; het opgeslagen secret wordt om veiligheidsredenen nooit teruggetoond in het formulier.
- **User ID** en **User representation.** Optionele velden die het zaaksysteem gebruikt om vast te leggen namens wie Eventloket handelt. Laat leeg om de standaard van de hoofdkoppeling te erven.

### 5.4 Technische parameters

- **Toegestane hosts.** Extra origins (naast de vijf base-URL's) waarvandaan deze koppeling documenten mag ophalen. Meestal leeg te laten.
- **Bronorganisatie RSIN.** Het RSIN dat als bronorganisatie op elke zaak wordt gezet. Vul het RSIN van de gemeente in als het zaaksysteem dit vereist; laat leeg om de waarde van de hoofdkoppeling te erven (RSIN van de veiligheidsregio). Bij een Rx.Mission (OneGround) koppeling is het RSIN terug te vinden in het client-ID; vul dat RSIN hier in.

Datums in zaakeigenschappen hebben geen instelling nodig. Eventloket leest per eigenschap in de catalogus of het om een datum of een datum met tijd gaat en levert de waarde automatisch in het bijbehorende formaat aan.

### 5.5 Eventloket-functies

In deze sectie bepaal je hoe Eventloket zaken van deze koppeling toont en notificeert. De standaardwaarden houden het volledige gedrag aan; pas ze alleen aan als de werkwijze van de gemeente daarom vraagt.

- **Dit is een OneGround koppeling.** Standaard uit. Zet dit aan wanneer de koppeling naar een OneGround (Rx.Mission) zaaksysteem wijst. OneGround wijkt op een paar punten af van de ZGW-standaard en dit vinkje schakelt het bijbehorende gedrag in. De globale locatie van een evenement wordt dan als kale tekst meegestuurd in plaats van als object, en het intrekken door een organisator wordt geblokkeerd (zie de instelling hieronder). Zet dit vinkje aan als eerste stap bij het inrichten van een OneGround-koppeling. De volledige lijst van OneGround-bijzonderheden staat in [OneGround aandachtspunten](oneground-aandachtspunten.md).
- **Het blok Acties verbergen.** Als dit aan staat, toont Eventloket het blok Acties niet bij een zaak. De behandelaar kan de status dan niet meer wijzigen, de risicoclassificatie niet meer aanpassen en de zaak niet meer afronden via Eventloket; dat gebeurt dan via het gekoppelde zaaksysteem. Ook het interne zaaknummer is dan niet meer vanuit Eventloket te bewerken. Of de organisator een aanvraag kan intrekken regel je apart met de instelling "Intrekken door organisator toestaan".
- **Tabblad besluiten tonen.** Toont het tabblad Besluiten bij een zaak.
- **Tabblad bestanden tonen.** Toont het tabblad Bestanden. Bij uitschakelen ziet de organisator nog wel de eigen aanvraag-bestanden, maar kunnen er geen nieuwe bestanden bijkomen.
- **Bestanden tonen aan adviesdiensten met inzage in alle zaken (alleen lezen).** Standaard uit, en alleen te kiezen als het tabblad bestanden uit staat. Adviesdiensten met "Alle zaken inzien" zien dan bij zaken van deze koppeling het tabblad Bestanden, ook als ze niet aan je gemeente gekoppeld zijn. Ze kunnen bestanden bekijken en downloaden, maar geen bestanden toevoegen en geen nieuwe versie maken. Welke bestanden ze zien, volgt het maximaal zichtbare niveau van de rolgroep Adviseur (zie [sectie 5.6](#56-vertrouwelijkheid)). Andere adviesdiensten, behandelaars en beheerders zien het tabblad niet. Zet je het tabblad bestanden weer aan, dan gaat deze instelling vanzelf uit.
- **Tabblad adviesvragen tonen.** Toont het tabblad Adviesvragen bij een zaak.
- **Tabblad organisatievragen tonen.** Toont het tabblad Organisatievragen bij een zaak.
- **Geen notificaties versturen.** Onderdrukt alle notificaties voor zaken van deze koppeling. Alleen de ontvangstbevestiging bij het indienen wordt dan nog verstuurd.
- **Intrekken door organisator toestaan.** Standaard aan. Als dit aan staat, kan een organisator een ingediende aanvraag intrekken via Eventloket. Bij een OneGround (Rx.Mission) koppeling mislukt het intrekken, omdat het zetten van de eindstatus de zaak direct archiveert en dat pas is toegestaan als alle documenten gearchiveerd zijn. Zodra het vinkje "Dit is een OneGround koppeling" aan staat, wordt deze instelling daarom automatisch uitgezet en vergrendeld, en is intrekken niet mogelijk. Staat intrekken uit, dan hoef je in de zaaktype-koppeling ook geen eind-statustype en ingetrokken-resultaattype in te stellen; die velden verdwijnen daar dan (zie [sectie 7](#7-zaaktype-koppelingen-instellen)).

### 5.6 Vertrouwelijkheid

Hier bepaal je per rolgroep het maximaal zichtbare vertrouwelijkheidsniveau en welk niveau standaard wordt gebruikt bij het uploaden van een document. De rolgroepen zijn Organisator, Adviseur en Gemeente (behandelaars en beheerders).

- **Maximaal zichtbaar niveau.** Het hoogste vertrouwelijkheidsniveau dat deze rolgroep mag zien.
- **Standaard bij uploaden.** Het niveau dat vooraf is ingevuld wanneer iemand uit deze rolgroep een document uploadt.
- **Standaard voor systeemdocumenten.** Het niveau voor automatisch gegenereerde documenten, namelijk de aanvraag-PDF en de formulier-bijlagen.

**Een maximum is inclusief.** De ZGW-standaard ordent de acht niveaus van open naar gesloten: openbaar, beperkt openbaar, intern, zaakvertrouwelijk, vertrouwelijk, confidentieel, geheim, zeer geheim. Een maximale vertrouwelijkheidaanduiding betekent in die standaard "dit niveau en alles wat opener is". Zet je de gemeente op "Intern", dan ziet de gemeente dus ook "Beperkt openbaar" en "Openbaar", en niets daarboven. Je hoeft de opener niveaus niet apart aan te vinken.

**Houd de maxima oplopend.** Het maximum van de organisator mag niet hoger liggen dan dat van de adviseur, en dat van de adviseur niet hoger dan dat van de gemeente. Zo blijven de doelgroepen genest: organisator binnen adviseur binnen gemeente. Een instelling die daarvan afwijkt wordt bij het opslaan geweigerd met een foutmelding die de betrokken rolgroepen noemt.

Laat een veld leeg om de standaardwaarden van Eventloket aan te houden. Die standaardwaarden zijn de vaste drietrap vanaf zaakvertrouwelijk (organisator zaakvertrouwelijk, adviseur ook vertrouwelijk, gemeente ook confidentieel) en volgen niet het maximum-model. De rol-gebaseerde filtering blijft altijd actief, ongeacht deze instellingen. Als alle drie de document-tabbladen zijn uitgeschakeld, verdwijnen de per-rol velden vanzelf, omdat er dan toch niet geüpload kan worden. De standaard voor systeemdocumenten blijft dan wel relevant.

**Wat een behandelaar hiervan ziet bij het uploaden.** In het uploadvenster staat de keuze "Wie mag dit document inzien?". Elk ingesteld maximum levert één regel in die keuze, met daarbij de rolgroepen die dat niveau mogen zien. Zet je de organisator op "Openbaar", de adviseur op "Beperkt openbaar" en de gemeente op "Intern", dan krijgt de behandelaar drie keuzes: openbaar voor iedereen, beperkt openbaar voor gemeente en adviseur, en intern alleen voor de gemeente. Maken de maxima voor geen enkele rolgroep verschil, dan verdwijnt de keuze en krijgt het document het niveau uit "Standaard bij uploaden". Een keuze die niets verandert wordt dus niet voorgelegd.

**Systeemdocumenten op openbaar.** Omdat "Openbaar" het meest open niveau is, valt het altijd binnen elk ingesteld maximum. Zet een zaaksysteem zijn eigen uploads op openbaar, dan zijn die documenten op een koppeling met ingestelde maxima voor elke rolgroep zichtbaar. Op een koppeling zonder ingestelde maxima gelden de standaardwaarden, en die bevatten openbaar niet.

Twee vaste gedragsregels gelden altijd, los van deze instellingen:

- Een organisator ziet de documenten die hij zelf heeft ingediend altijd terug, ook als het vertrouwelijkheidsniveau van die documenten buiten de zichtbare niveaus van de organisator valt.
- Documenten uit het zaaksysteem worden alleen getoond wanneer ze definitief zijn (documentstatus "definitief", of een document zonder status). Concepten blijven voor alle rollen verborgen. Gearchiveerde documenten worden nooit getoond, ook niet aan iemand die documenten wel mag zien.

3. Sla het formulier op. De koppeling is nu aangemaakt, maar nog **niet actief**. De gemeente draait dus nog steeds op de hoofdkoppeling totdat de koppeling is getest en geactiveerd.

---

## 6. De verbinding testen en activeren

Een nieuwe of gewijzigde koppeling moet eerst getest worden voordat je hem kunt activeren. Dit gebeurt vanuit de lijstweergave ZGW-koppeling.

### 6.1 Verbinding testen

1. Klik in de lijstweergave bij de koppeling op de actie **Verbinding testen**.
2. Er opent een venster dat automatisch vier controles na elkaar uitvoert. Mislukt een stap, dan worden de volgende stappen overgeslagen.
   - **Samenhang van de endpoints.** Controleert, voordat er iets wordt aangeroepen, dat de Zaken API en de Catalogi API naar dezelfde instantie wijzen. Gebruikt de koppeling een eigen instantie maar is een van deze twee velden leeg, dan neemt dat veld de URL van de hoofdkoppeling over en mislukt deze stap.
   - **Verbinding met de ZGW-instantie.** Controleert of Eventloket het zaaksysteem kan bereiken met de opgegeven endpoints en inloggegevens.
   - **Toegang tot de losse API's.** Doet een leesaanroep op de Zaken API, de Documenten API en de Besluiten API, en meldt welke daarvan niet leesbaar is.
   - **Notificatie-abonnement.** Controleert of er een geldig notificatie-abonnement bestaat. De test maakt het abonnement niet zelf aan. Ontbreekt het, of is het niet meer geldig (bijvoorbeeld verwijderd in het zaaksysteem, met ontbrekende kanalen of met een verlopen token), dan verschijnt de knop **Abonnement registreren**. Pas met die knop wordt het abonnement aangemaakt, waarna de stap opnieuw controleert. Komen de meldingen van deze koppeling binnen via het abonnement van een andere koppeling op dezelfde Notificaties API (zie [sectie 4.5](#45-bereid-notificaties-voor)), dan verschijnt de knop niet. De stap toont dan een waarschuwing die uitlegt dat er voor deze koppeling geen eigen abonnement wordt geregistreerd, en telt als geslaagd. Staat hetzelfde abonnement bij twee koppelingen vastgelegd, dan mislukt de stap; neem dan contact op met de beheerder. Heeft de koppeling geen eigen Notificaties API-URL en de hoofdkoppeling ook niet, dan meldt de stap dat er geen abonnement mogelijk is (zie [sectie 4.5](#45-bereid-notificaties-voor)).

![Het venster Verbinding controleren met de twee stappen en de knop Abonnement registreren](../assets/zgw-koppelingbeheer/verbinding-testen.webp)

3. Als alle stappen slagen, wordt de datum en tijd van de geslaagde controle vastgelegd bij de koppeling ("Laatste controle"). Dat gebeurt pas als het notificatie-abonnement geregistreerd is en werkt, of als de meldingen binnenkomen via het abonnement van een andere koppeling; zolang de knop **Abonnement registreren** nog zichtbaar is, is de controle niet geslaagd. Sluit het venster.

Als een stap mislukt, toont het venster bij die stap een melding. Bij de samenhang van de endpoints en de toegang tot de losse API's noemt die melding welke velden of API's het betreft; bij de andere stappen is het een algemene foutmelding. De precieze technische oorzaak wordt niet aan de gebruiker getoond, maar wel intern gelogd. Controleer in dat geval de endpoints, de inloggegevens en de autorisaties in het zaaksysteem, en raadpleeg zonodig het ZGW-logboek (zie [sectie 12](#12-het-zgw-logboek)).

### 6.2 Activeren

1. Bij een inactieve koppeling staat de actie **Activeren**. Deze actie is uitgeschakeld zolang er nog geen geslaagde controle is; de tooltip legt dan uit dat je eerst de verbinding moet testen. Een geslaagde controle vraagt ook een geregistreerd en werkend notificatie-abonnement (zie [sectie 6.1](#61-verbinding-testen)), dus activeren kan pas nadat het abonnement geregistreerd is. Komen de meldingen binnen via het abonnement van een andere koppeling, dan is geen eigen abonnement nodig.
2. Klik op **Activeren** en bevestig in het venster. Vanaf dat moment worden alle nieuwe zaken van deze gemeente via haar eigen zaaksysteem verwerkt. **Let op dat je een koppeling pas activeert nadat je de zaaktype-koppelingen hebt ingesteld (zie [sectie 7](#7-zaaktype-koppelingen-instellen)).**

De status van de koppeling in de lijst verspringt naar **Actief** (groen).


### 6.3 Deactiveren

Wil je de gemeente tijdelijk terugzetten op de hoofdkoppeling, klik dan op **Deactiveren** en bevestig. De koppeling blijft bewaard, maar zaken van de gemeente vallen terug op de gedeelde hoofdkoppeling tot je de koppeling opnieuw activeert.

---

## 7. Zaaktype-koppelingen instellen

De ZGW-koppeling uit de vorige secties regelt de verbinding. Daarnaast moet Eventloket weten welk zaaktype uit het externe zaaksysteem bij welke Eventloket-rol hoort, en hoe de velden van een aanvraag zich verhouden tot de eigenschappen in dat zaaktype. Dat leg je vast onder **Instellingen, Zaaktype-koppelingen**.

Zonder zaaktype-koppeling valt Eventloket terug op de naam-conventie (zie [sectie 4.4](#44-richt-de-zaaktypecatalogus-in)). Werkt het externe zaaksysteem met afwijkende namen, dan is een expliciete koppeling noodzakelijk. Een extern zaaksysteem werkt vrijwel altijd met afwijkende namen dus stel altijd de zaaktype-koppelingen in om er zeker van te zijn dat de zaken goed worden aangemaakt.

De keuzelijsten in dit scherm worden live geladen uit de catalogi van de eigen ZGW-koppeling van de gemeente. Ze werken al voordat de koppeling geactiveerd is, zodat je alles vooraf kunt inrichten. De koppeling moet dus wel aangemaakt en getest zijn, zodat de catalogi bereikbaar zijn.

Maak per gebruikte type in Eventloket (Vergunning, vooraankondiging, melding en doorkomstgemeente) een koppeling aan:

1. Klik op de knop om een nieuwe zaaktype-koppeling aan te maken.
2. Vul de sectie **Zaaktype** in:
   - **Zaaktype Eventloket.** Kies de rol (Vergunning, Melding, Vooraankondiging of Doorkomst). Elke rol kan per gemeente maar één keer gekoppeld worden. Deze keuze kan na aanmaken niet meer gewijzigd worden.
   - **Zaaktype ZGW.** Kies het bijbehorende zaaktype uit de catalogi van het externe zaaksysteem. Hetzelfde zaaktype mag bij meerdere rollen gekozen worden (zie [sectie 4.4](#44-richt-de-zaaktypecatalogus-in)). Elke rol houdt dan een eigen koppeling, met eigen eigenschappen, flow-blockers en gedrag; Eventloket gebruikt voor een zaak altijd de koppeling van de rol van die zaak.

![Het formulier Zaaktype-koppeling met de sectie Zaaktype en het geopende menu Zaaktype ZGW](../assets/zgw-koppelingbeheer/zaaktype-koppeling.webp)

3. Vul de sectie **Eigenschappen** in. Voor elke logische Eventloket-sleutel (bijvoorbeeld "start evenement", "naam evenement", "aanwezigen") kies je de bijbehorende eigenschap-naam in het gekozen zaaktype. Laat een sleutel leeg als het zaaktype die eigenschap niet kent; die wordt dan overgeslagen. Voor de gedeelde hoofdkoppeling zijn de namen identiek en is invullen niet nodig.
4. Vul de sectie **Flow-blockers** in. Dit zijn de sleutelpunten in de zaakflow:
   - **Begin-statustype.** De status die de zaak krijgt bij aanmaken.
   - **Eind-statustype.** De status die de zaak krijgt bij afronden (Ook wanneer een organisator een aanvraag intrekt).
   - **Initiator-roltype.** Het roltype waaronder de aanvrager als initiator wordt vastgelegd.
   - **Ingetrokken-resultaattype.** Het resultaattype dat wordt gezet als een aanvraag wordt ingetrokken.
   - **Aanvraag-documenttype.** Het informatieobjecttype voor de aanvraag-PDF.
   - **Bijlage-documenttype.** Het informatieobjecttype voor de bijlagen bij de aanvraag én voor documenten die een organisator later bij de zaak uploadt. Een organisator kiest zelf geen documenttype meer; die uploads krijgen dit type. Behandelaars en adviseurs kiezen het type nog wel per document.

   Laat een veld leeg om terug te vallen op de standaard-heuristiek (Eventloket kiest dan zelf een passend type op basis van naam).

   Staat op de ZGW-koppeling de instelling "Intrekken door organisator toestaan" uit, dan zijn de velden Eind-statustype en Ingetrokken-resultaattype hier niet zichtbaar; die zijn dan niet nodig omdat intrekken via Eventloket is uitgeschakeld.

   Alle keuzes in dit scherm worden opgeslagen op naam, niet op technische verwijzing. Bij een nieuwe versie van het zaaktype blijft de koppeling daardoor gewoon werken zolang de namen gelijk blijven (zie [sectie 9](#9-nieuwe-versies-van-een-zaaktype)).

5. De sectie **Gedrag** verschijnt alleen bij een gemeente met een eigen ZGW-koppeling en een gekozen zaaktype. Hierin regel je:
   - **Route-check activeren.** Als aangevinkt, controleert Eventloket na het aanmaken van een zaak of de route door andere gemeenten loopt en maakt het automatisch deelzaken aan. Zet dit aan bij het Doorkomst-zaaktype. Hoe die deelzaken over de verschillende zaaksystemen worden verdeeld, staat in [sectie 8](#8-doorkomsten-over-meerdere-zaaksystemen).
   - **Te verbergen resultaten.** Selecteer welke resultaattypen (bijvoorbeeld "Ingetrokken") niet zichtbaar moeten zijn in de kalender en de lijstweergave.

6. Sla de koppeling op. Herhaal dit voor elke rol die de gemeente gebruikt.

![Het formulier Zaaktype-koppeling met de secties Eigenschappen, Flow-blockers en Gedrag](../assets/zgw-koppelingbeheer/zaaktype-koppeling-flow.webp)

### Een type dat niet is gekoppeld valt terug op de hoofdkoppeling

Het kan voorkomen dat een gemeente met een eigen ZGW-koppeling niet elk type in het eigen zaaksysteem heeft ingericht. Bijvoorbeeld: de gemeente heeft Vergunning en Vooraankondiging gekoppeld, maar Melding niet.

Komt er dan toch een aanvraag binnen voor zo'n niet-gekoppeld type, dan blokkeert Eventloket die aanvraag niet. In plaats daarvan valt de aanvraag voor dat ene type automatisch terug op de hoofdkoppeling, zodat de zaak daar wordt aangemaakt en de aanvraag niet vastloopt. De overige types van de gemeente blijven gewoon op het eigen zaaksysteem draaien; de terugval geldt alleen voor het type dat niet is gekoppeld.

Voorwaarde is wel dat de hoofdkoppeling een passend zaaktype voor die gemeente bevat (met dezelfde rol en een naam die eindigt op "gemeente" gevolgd door de gemeentenaam). Dat is doorgaans het geval, omdat de gedeelde hoofdkoppeling van de veiligheidsregio de zaaktypen voor alle gemeenten bevat. Ontbreekt zo'n zaaktype, dan kan de aanvraag voor dat type niet worden aangemaakt.

Koppel je het type later alsnog in het eigen zaaksysteem, dan neemt het eigen zaaksysteem automatisch weer over voor nieuwe aanvragen. Reeds aangemaakte zaken blijven staan in het zaaksysteem waar ze zijn aangemaakt.

Deze terugval is bedoeld als vangnet, niet als vervanging voor een volledige inrichting. Koppel dus bij voorkeur elk type dat de gemeente gebruikt expliciet, zodat aanvragen in het eigen zaaksysteem belanden en niet op de hoofdkoppeling.

---

## 8. Doorkomsten over meerdere zaaksystemen

Bij een doorkomst (een route die door meerdere gemeenten loopt, zoals een optocht of wielerwedstrijd) maakt Eventloket één hoofdzaak aan voor de gemeente waar de aanvraag binnenkomt, en daarnaast automatisch een deelzaak voor elke andere gemeente op de route. Dit gebeurt via de route-check uit [sectie 7](#7-zaaktype-koppelingen-instellen).

Sinds gemeenten een eigen zaaksysteem kunnen hebben, belandt elke deelzaak in het zaaksysteem van de betreffende doorkomstgemeente. Heeft die gemeente een eigen actieve ZGW-koppeling, dan wordt de deelzaak daar aangemaakt; anders in de hoofdkoppeling. De hoofdzaak en de deelzaken kunnen dus in verschillende zaaksystemen staan.

Eventloket regelt daarbij per deelzaak automatisch het volgende:

- **Aanvrager.** De initiator wordt opnieuw vastgelegd op basis van de gegevens uit het aanvraagformulier, op dezelfde manier als bij de hoofdzaak. Er wordt dus niets uit het andere zaaksysteem gekopieerd dat daar niet zou passen.
- **Organisator.** De organisator die Eventloket bij de deelzaak toont (in de zakenlijst, de zaakdetails en de export) komt uit de aanvraag, net als bij de hoofdzaak, en niet uit de rol in het zaaksysteem van de hoofdzaak. Bij een zaaksysteem dat de identificatie van een rol niet teruggeeft bleef die kolom anders leeg.
- **Documenten.** De aanvraag-PDF en de bijlagen van de hoofdzaak komen ook bij elke deelzaak terecht. Staan hoofdzaak en deelzaak in hetzelfde zaaksysteem, dan wordt het bestaande document gekoppeld. Staan ze in verschillende zaaksystemen, dan downloadt Eventloket het document uit het bronzaaksysteem en maakt het opnieuw aan in het doelzaaksysteem.
- **Documenttype.** Bij het kopiëren zoekt Eventloket in het doelzaaksysteem een documenttype met exact dezelfde naam als in de bron. Bestaat dat niet, dan gebruikt het het aanvraag- of bijlage-documenttype uit de zaaktype-koppeling van de doorkomstgemeente.
- **Vertrouwelijkheid.** Een gekopieerd document krijgt het vertrouwelijkheidsniveau dat bij de doelkoppeling is ingesteld als "Standaard voor systeemdocumenten" (zie [sectie 5.6](#56-vertrouwelijkheid)), niet het niveau uit het bronzaaksysteem. De vertrouwelijkheidsschema's van twee zaaksystemen hoeven immers niet overeen te komen.

Als het kopiëren van één document mislukt, wordt dat document overgeslagen en intern gelogd; de deelzaak zelf, de overige documenten en de beginstatus komen gewoon door. Controleer bij een melding hierover het ZGW-logboek (zie [sectie 12](#12-het-zgw-logboek)).

Voor een goede werking moet elke doorkomstgemeente met een eigen zaaksysteem het volgende ingericht hebben:

- Een zaaktype-koppeling voor de rol Doorkomst, inclusief de documenttypen voor aanvraag en bijlagen.
- Een geteste en geactiveerde ZGW-koppeling.

---

## 9. Nieuwe versies van een zaaktype

Zaaktypen veranderen: een gemeente publiceert bijvoorbeeld een nieuwe versie met een extra statustype of aangepaste eigenschappen. Eventloket verwerkt zulke wijzigingen automatisch, zolang de Notificaties API is ingericht (zie [sectie 4.5](#45-bereid-notificaties-voor)). Er is dan geen handmatige actie in Eventloket nodig.

### Wat gebeurt er als er een nieuwe versie wordt gepubliceerd?

1. **Het zaaksysteem meldt de wijziging.** Bij het publiceren van een zaaktype stuurt het zaaksysteem een reeks berichten naar Eventloket (het zaaktype zelf plus alle onderliggende status-, rol- en resultaattypen). Eventloket wacht kort en bundelt die berichten tot één bijwerkactie, zodat de wijziging in één keer wordt verwerkt.
2. **Eventloket schakelt over naar de nieuwe versie.** Eventloket zoekt de nieuwste gepubliceerde versie van het zaaktype op en gebruikt die vanaf dat moment voor alle nieuwe aanvragen. Tijdelijk opgeslagen gegevens die nog op de oude versie waren gebaseerd (zoals lijsten met statustypen) worden ververst.
3. **Eventloket controleert de nieuwe versie.** Direct daarna controleert Eventloket of de nieuwe versie alles bevat wat nodig is om aanvragen te verwerken: een begin- en eindstatustype, het initiator-roltype, het resultaattype voor intrekken, de documenttypen voor aanvraag en bijlagen, en de eigenschappen die in de zaaktype-koppeling zijn vastgelegd. Eigenschappen die het zaaktype niet kent, worden overgeslagen en leveren geen waarschuwing op; alleen een in de koppeling ingevulde eigenschapsnaam die niet (meer) bestaat wordt gemeld. Onderdelen die door instellingen niet nodig zijn, worden ook overgeslagen; staat intrekken door de organisator bijvoorbeeld uit, dan worden het eindstatustype en het ingetrokken-resultaattype niet gecontroleerd. Is in de zaaktype-koppeling geen Bijlage-documenttype ingevuld, dan wordt dat gemeld: uploads van organisatoren krijgen dan een documenttype dat Eventloket zelf kiest.
4. **Bij problemen krijg je een waarschuwing.** Ontbreekt er iets, of verwijst een naam in de zaaktype-koppeling naar iets dat in de nieuwe versie niet meer bestaat, dan ontvangen de gemeentebeheerders en koppelingbeheerders van de gemeente en de platformbeheerders een waarschuwing per e-mail en als melding in Eventloket. De waarschuwing benoemt precies welke onderdelen aandacht nodig hebben. Dezelfde onopgeloste waarschuwing wordt maximaal één keer per 24 uur herhaald; verandert de situatie, dan volgt direct een nieuwe melding.

De controle draait ook wanneer je zelf een zaaktype-koppeling opslaat en wanneer een platformbeheerder een handmatige synchronisatie uitvoert. Zo wordt een probleem ook opgemerkt als een notificatie gemist is.

### Waarom namen belangrijk zijn

Eventloket onthoudt de keuzes uit de zaaktype-koppeling op naam (bijvoorbeeld de naam van het statustype), niet op technische verwijzing naar één specifieke versie. Daardoor geldt:

- Blijven de namen in de nieuwe versie gelijk, dan werkt alles direct door zonder aanpassing in Eventloket.
- Is een naam gewijzigd of verwijderd, dan wijst de waarschuwing je daarop en pas je de zaaktype-koppeling aan naar de nieuwe naam.

### Automatische terugval op de hoofdkoppeling

Het kan gebeuren dat een gekoppeld zaaktype tijdelijk helemaal geen geldige gepubliceerde versie meer heeft, bijvoorbeeld omdat het is ingetrokken of omdat er alleen nog een conceptversie bestaat. Eventloket schakelt dan voor dat ene zaaktype automatisch terug naar het overeenkomstige zaaktype van de hoofdkoppeling, zodat organisatoren aanvragen kunnen blijven indienen. Dit werkt per zaaktype: de andere zaaktypen van de gemeente blijven gewoon op het eigen zaaksysteem draaien.

Daarbij geldt:

- Lopende zaken blijven in het zaaksysteem waar ze zijn aangemaakt; alleen nieuwe aanvragen gaan tijdelijk naar de hoofdkoppeling.
- Zodra er weer een geldige gepubliceerde versie van het eigen zaaktype is, neemt het eigen zaaksysteem het automatisch weer over.
- Bij beide overgangen (terugval en herstel) ontvangen de beheerders een melding per e-mail en in Eventloket.
- De terugval werkt alleen als de catalogus van de hoofdkoppeling een passend zaaktype voor de gemeente bevat (met dezelfde rol en een naam die eindigt op "gemeente" gevolgd door de gemeentenaam).

---

## 10. Eindcontrole met een proefaanvraag

Een geslaagde verbindingstest bewijst dat Eventloket het zaaksysteem kan bereiken, maar niet dat alle autorisaties en zaaktype-instellingen kloppen. Voer daarom altijd een echte proef uit:

1. Dien via het organisatorpaneel een testaanvraag in voor de betreffende gemeente.
2. Controleer in het externe zaaksysteem dat:
   - De zaak is aangemaakt onder het juiste zaaktype.
   - De zaakeigenschappen correct gevuld zijn.
   - De initiator (aanvrager) is vastgelegd.
   - De aanvraag-PDF en eventuele bijlagen als documenten zijn toegevoegd.
   - De beginstatus correct is gezet.
3. Controleer in Eventloket dat de zaak zichtbaar is in het gemeentepaneel en dat de status klopt.
4. Test zonodig een statuswijziging in het zaaksysteem en controleer of die via notificaties terugkomt in Eventloket.
5. Staat het tabblad Bestanden aan, voeg daar dan een nieuwe versie toe aan een document van de testaanvraag. Het indienen gebruikt alleen het aanmaken van documenten; deze stap test ook `documenten.lock` en `documenten.bijwerken` (zie [sectie 4.3](#43-ken-de-juiste-autorisaties-scopes-toe)).

Pas als deze proef slaagt is de koppeling volledig bruikbaar.

---

## 11. Onderhoud en wijzigingen

### Cruciale wijzigingen zetten de koppeling offline

Het wijzigen van een van de volgende velden wordt als cruciaal beschouwd: de endpoints, de ZGW-versie, het client-ID, het client-secret, het User ID, de User representation, het bronorganisatie-RSIN en de toegestane hosts.

Als je zo'n veld wijzigt en opslaat, verschijnt een bevestigingsvenster dat waarschuwt dat de koppeling automatisch op inactief wordt gezet. Bevestig je, dan wordt de koppeling gedeactiveerd en valt de gemeente terug op de gedeelde hoofdkoppeling totdat je de verbinding opnieuw hebt getest en geactiveerd.

![Het bevestigingsvenster Kritieke instelling wijzigen met de knop Opslaan en deactiveren](../assets/zgw-koppelingbeheer/kritieke-wijziging.webp)

De juiste volgorde bij een cruciale wijziging is dus altijd:

1. Wijzig het veld en sla op (bevestig de deactivering).
2. Test de verbinding opnieuw.
3. Activeer de koppeling opnieuw.

Niet-cruciale wijzigingen (naam, functie-schakelaars, vertrouwelijkheid) hoeven niet opnieuw getest te worden en laten een actieve koppeling actief.

### Alle wijzigingen worden vastgelegd

Elke wijziging aan een koppeling wordt geregistreerd in de activiteitenlog: wie welk veld heeft aangepast en van welke naar welke waarde. Het client-secret wordt daarbij nooit als leesbare waarde vastgelegd.

---

## 12. Het ZGW-logboek

Onder **Instellingen, ZGW-logboek** staat een read-only overzicht van al het verkeer tussen Eventloket en het zaaksysteem van de gemeente. Dit is het eerste hulpmiddel bij het onderzoeken van problemen.

Per regel zie je:

- Het tijdstip van de aanroep.
- De methode (GET, POST, PUT, PATCH, DELETE of NOTIFY).
- De aangeroepen resource (het pad, zonder gevoelige querygegevens).
- De statuscode (groen bij succes, rood bij een fout).
- De gebruiker die de aanroep veroorzaakte, indien bekend.
- De koppeling waarop de aanroep plaatsvond.

Je kunt filteren op mislukte aanroepen en op methode, en zoeken op resource of gebruiker. Het logboek bevat alleen metadata, geen berichtinhoud. Oude regels worden automatisch opgeschoond volgens de ingestelde bewaartermijn (standaard 90 dagen).

![De lijstweergave van het ZGW-logboek met aanroepen en filters](../assets/zgw-koppelingbeheer/zgw-logboek.webp)

---

## 13. Beknopte checklist

Gebruik deze checklist als samenvatting bij het opzetten van een nieuwe gemeente-koppeling.

**In het zaaksysteem:**

- [ ] De vijf tot zes ZGW-API-componenten zijn actief; de base-URL's zijn genoteerd (met versiepad en afsluitende slash).
- [ ] Er is een API-client aangemaakt; client-ID en een client-secret van minimaal 32 tekens zijn genoteerd.
- [ ] De client heeft autorisaties voor zaken, catalogi, documenten, besluiten en notificaties, voor documenten ook `documenten.lock`, `documenten.bijwerken` en `documenten.verwijderen` (zie [sectie 4.3](#43-ken-de-juiste-autorisaties-scopes-toe)).
- [ ] De zaaktypen bestaan en zijn gepubliceerd, met de juiste eigenschappen, statustypen, roltypen, resultaattypen en documenttypen.
- [ ] De Notificaties API is bereikbaar; bij een eigen zaaksysteem is ook de base-URL daarvan genoteerd (zie [sectie 4.5](#45-bereid-notificaties-voor)).

**In Eventloket:**

- [ ] (Optioneel) Een koppelingbeheerder is uitgenodigd.
- [ ] De ZGW-koppeling is aangemaakt met endpoints, inloggegevens, functies en vertrouwelijkheid.
- [ ] Het notificatie-abonnement is geregistreerd met de knop **Abonnement registreren**, of de verbindingstest meldt dat de meldingen via het abonnement van een andere koppeling binnenkomen, en de verbindingstest is volledig geslaagd (zie [sectie 6.1](#61-verbinding-testen)).
- [ ] Bij een OneGround (Rx.Mission) koppeling met een eigen abonnement: het vinkje "Dit is een OneGround koppeling" staat aan en er is een eigen client-ID ingevuld (zie [sectie 4.5](#45-bereid-notificaties-voor)).
- [ ] De zaaktype-koppelingen zijn ingesteld per rol (zaaktype, eigenschappen, flow-blockers, gedrag).
- [ ] Bij een OneGround (Rx.Mission) koppeling: de instelling "Intrekken door organisator toestaan" staat uit.
- [ ] Bij het Doorkomst-zaaktype: de route-check staat aan en de documenttypen voor aanvraag en bijlagen zijn ingesteld.
- [ ] De koppeling is geactiveerd.
- [ ] Een proefaanvraag is met succes doorgekomen in het zaaksysteem.
</content>
</invoke>
