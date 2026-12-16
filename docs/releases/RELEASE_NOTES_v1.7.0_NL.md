# Eventloket versie 1.7.0: wat is er nieuw?

**Releasedatum:** nog in te vullen

---

In deze versie krijgt de routekaart in het aanvraagformulier eigen knoppen onder de kaart, zodat een route tekenen, afronden, aanpassen en verwijderen een stuk makkelijker gaat. Een route kan nu tussenstops hebben, en loopt een route van de ene gemeente naar de andere, dan start je de aanvraag voor de tweede gemeente met één knop. De vlakken- en puntenkaarten bewaren je wijzigingen nu betrouwbaar. Voor beheerders van Eventloket is er een nieuw overzicht van alle koppelingen, met een logboek en de status en versie per koppeling, en Eventloket meldt het nu als een zaaksysteem geen notificaties meer stuurt. Afronden en intrekken van een zaak gaat betrouwbaarder, en je krijgt een melding als het klaar is. In de archiefmodule zijn het vernietigingsrapport en de archiefschermen beter leesbaar. In alle lijsten met openstaande uitnodigingen kun je een uitnodiging nu opnieuw versturen. Een aantal bestandsformaten wordt niet meer geaccepteerd als bijlage. Wat verdwenen of anders is, staat hieronder als eerste.

---

## 🚫 Niet meer mogelijk of verdwenen

### Routekaart: de tekenbalk rechts op de kaart is weg

**Voor wie:** Organisatoren

Op de kaart waarop je de route van je evenement tekent, staat de tekenbalk met icoontjes (lijn tekenen, aanpassen, gum) niet meer. In plaats daarvan staan er knoppen onder de kaart; die staan hieronder bij "Nieuw". Een route haal je dus niet meer weg met de gum, maar met de knop **Route verwijderen**. De uitleg bij de kaart is herschreven en noemt geen tekenbalk rechts en geen dubbelklik als enige manier om af te ronden meer.

Dit geldt alleen voor de routekaart. De kaarten voor vlakken en punten houden de tekenbalk zoals die was.

### Puntenkaart zonder punt telt als leeg

**Voor wie:** Organisatoren

Bij een verplichte puntenkaart kon je na het weghalen van het laatste punt toch op **Volgende** drukken. Dat kan niet meer: een kaart zonder punt is leeg, en je ziet de melding dat het veld verplicht is. Het gaat om deze kaarten in de stappen van de vergunningsaanvraag:

- Positie van de doorgang
- Positie van het voorwerp
- Locatie van opvang van de kinderen onder 12 jaar
- Locatie van overnachten door publiek/deelnemers
- Locatie van overnachten door personeel/organisatie

Dit raakt ook bestaande concepten. Staat in een concept een van deze kaarten zonder punt, bijvoorbeeld omdat het punt eerder is weggehaald, dan kom je bij **Volgende** pas verder als je weer een punt zet. Dat is bewust. Meerdere punten op één kaart blijven toegestaan. Al ingediende aanvragen veranderen niet.

### Een aantal bestandsformaten wordt niet meer geaccepteerd

**Voor wie:** Organisatoren, behandelaars en adviseurs (iedereen die bestanden uploadt)

Bij het uploaden van een bijlage in het aanvraagformulier, een document bij een zaak of een nieuwe versie van een document, worden deze formaten niet meer geaccepteerd:

- SVG
- TIFF
- BMP
- HEIC (de standaard fotonotatie van veel iPhones)
- Markdown (`.md`)
- XML (`.xml`)

Afbeeldingen kunnen nog als PNG, JPEG, GIF of WebP. Gegevens die je als XML had, lever je aan als PDF of CSV. GPX en GeoJSON blijven gewoon werken.

Eventloket kijkt bij elk bestand nu ook of de inhoud past bij de extensie. Een bestand dat `.pdf` heet maar geen PDF is, wordt dus geweigerd. Een bestand dat zich voordoet als tekst maar eigenlijk een webpagina is, wordt ook geweigerd.

### Bijlagen in een oud formaat gaan niet mee

**Voor wie:** Organisatoren, behandelaars

Heeft een organisator vóór deze versie een bijlage in een van de formaten hierboven, zoals een SVG, aan een concept gehangen, dan gaat die bijlage bij het indienen niet mee naar de zaak. De organisator krijgt daar geen melding van, en de behandelaar ziet de bijlage dus niet bij de zaak. Hetzelfde geldt bij **Nieuwe aanvraag met deze gegevens** en bij de tweede aanvraag voor een route: een bijlage in zo'n formaat wordt niet overgenomen, en het formulier noemt het bestand als bijlage die opnieuw moet worden geüpload.

Documenten die al bij een zaak staan, blijven staan. Je ziet ze in de lijst, ze zitten in de ZIP met alle documenten, en je kunt ze nog openen en downloaden. Ze worden dan als download aangeboden.

### Gekoppelde zaak alleen zichtbaar voor wie hem mag openen

**Voor wie:** Behandelaars, adviseurs

Op een zaak staan links naar zaken die erbij horen: de vooraankondiging die een aanvraag vervangt, de aanvraag die een vooraankondiging verving, en de andere aanvraag van een route tussen twee gemeenten (zie "Nieuw"). Zo'n link staat er nu alleen als je die andere zaak zelf mag openen. Mag dat niet, dan zie je geen zaaknummer, label of link. Een behandelaar van de ene gemeente ziet dus geen link naar de aanvraag bij de andere gemeente. Organisatoren zien beide links, omdat beide aanvragen van hun eigen organisatie zijn.

---

## 🔄 Wat is er anders

### Afronden en intrekken: eerst "wordt verwerkt", daarna een melding

**Voor wie:** Behandelaars, organisatoren

Rondt een behandelaar een zaak af, dan stond er meteen een groene melding dat de afronding op de achtergrond werd verwerkt. Trok een organisator een aanvraag in, dan stond er meteen een groene melding "De aanvraag is ingetrokken", ook als dat nog niet klaar was. Die groene meldingen zijn weg. Nu zie je eerst een melding dat het wordt verwerkt:

- bij afronden: "De afronding wordt verwerkt. U krijgt een melding als die klaar is."
- bij intrekken: "Uw intrekking wordt verwerkt. U krijgt een melding als die klaar is. De behandelaar krijgt dan ook bericht."

Is het klaar, dan krijg je een melding in de meldingenbel: "Zaak ... is afgerond" of "Aanvraag ... is ingetrokken". Lukt het niet, dan krijg je ook een melding in de bel, met de stand van de zaak: weer open (je kunt het opnieuw proberen), wel afgesloten maar het bericht is mogelijk niet verstuurd, een resultaat zonder eindstatus, of niet in te lezen. Waar nodig staat erbij dat je contact opneemt met een beheerder of met de gemeente.

### Twee keer afronden of intrekken kan niet meer

**Voor wie:** Behandelaars, organisatoren

Wie twee keer snel op afronden of intrekken klikte, startte de afhandeling twee keer. Nu loopt hij maar één keer, en bij de tweede keer zie je de waarschuwing "Deze zaak wordt al afgerond" of "Uw aanvraag wordt al ingetrokken". Er wordt dan niets opnieuw verstuurd.

De knop **Aanvraag intrekken** verdwijnt nu zodra de aanvraag in Eventloket is afgesloten. Voorheen bleef hij staan tot het zaaksysteem het intrekken had verwerkt.

### Zaak die in het zaaksysteem al is afgehandeld

**Voor wie:** Behandelaars, organisatoren

Voor het afronden of intrekken kijkt Eventloket eerst in het zaaksysteem hoe de zaak ervoor staat:

- Is de zaak daar al afgesloten, dan gebeurt er niets en gaat er geen bericht naar de organisator. Je ziet de waarschuwing "Deze zaak is al afgehandeld in het zaaksysteem" met het resultaat, en Eventloket werkt de zaak bij zodat hij ook hier als afgesloten staat. Een organisator ziet "Deze aanvraag is al afgehandeld".
- Heeft de zaak in het zaaksysteem al een ander resultaat, dan gebeurt er ook niets, zodat dat resultaat niet wordt overschreven. Je ziet de waarschuwing "Deze zaak heeft in het zaaksysteem al een ander resultaat".

### Documenten op een zaak die elders is afgesloten

**Voor wie:** Behandelaars, adviseurs, organisatoren

Upload je documenten bij een zaak die in het zaaksysteem al is afgesloten, dan worden ze niet meer toegevoegd. Je krijgt een melding in de bel: "Zaak ... is afgesloten", met "Het document is niet toegevoegd" of het aantal documenten dat niet is toegevoegd. De geüploade bestanden worden daarna weggegooid; upload ze niet opnieuw bij deze zaak. Eventloket werkt de zaak bij zodat hij ook hier als afgesloten staat.

### Bestanden openen: alleen PDF en afbeeldingen in de browser

**Voor wie:** Iedereen die documenten bekijkt

Bij **Bekijken** opent Eventloket alleen nog PDF-bestanden en afbeeldingen (PNG, JPEG, GIF en WebP) in de browser. Alle andere bestanden, zoals Word, Excel, tekst, CSV, GPX en e-mails, worden gedownload. Dat geldt ook voor documenten die al bij een zaak stonden.

### Het hele aanvraagformulier spreekt aan met "u"

**Voor wie:** Organisatoren

Het aanvraagformulier sprak de organisator bijna overal aan met "u", maar een aantal teksten gebruikte "je". Die teksten gebruiken nu ook "u", met dezelfde betekenis. Het gaat om de uitleg en de hulpteksten bij de routekaart, de inleiding over een route tekenen of uploaden en de hulptekst bij het GPX-bestand, de hulptekst bij de omschrijving van het evenement, de opmerking over indieningstermijnen, en de inleiding en vier hulpteksten van de risicoscan. Vragen, antwoordopties en de werking zijn niet veranderd.

### Tekst bij een route door twee gemeenten

**Voor wie:** Organisatoren

Start en eindigt de route in verschillende gemeenten, dan verwees de tekst in de locatiestap naar de knop **Nieuwe aanvraag met deze gegevens** om de tweede aanvraag zelf te regelen. Nu staat er dat na het indienen de knop **Aanvraag voor de andere gemeente starten** klaarstaat (zie "Nieuw").

### Kaart voor overnachten door personeel verschijnt nu wel

**Voor wie:** Organisatoren

De vraag of personeel of de organisatie blijft overnachten werd al gesteld, maar bij "Ja" gebeurde er niets. Nu verschijnt dan de kaart **Locatie van overnachten door personeel/organisatie**, net als bij overnachten door publiek. Die kaart is verplicht, dus wie "Ja" antwoordt, moet daar een punt zetten.

### Gemeente verdwijnt als er geen vlak of route meer op de kaart staat

**Voor wie:** Organisatoren

Haal je het laatste vlak of de laatste route van de kaart, dan noemde de locatiestap nog steeds de gemeente die daarbij was gevonden. Nu wordt die gemeente gewist zodra er geen vlak of route meer staat.

### Archiefmedewerkers zien alleen de gemeenten waar ze een archiefrecht hebben

**Voor wie:** Archiefmedewerkers, gemeentebeheerders

Een account met de rol Archiefmedewerker werkt in een gemeente via het archiefrecht dat het daar heeft. Is zo'n account ook aan een gemeente gekoppeld waar het geen archiefrecht heeft, dan staat die gemeente niet meer in de keuzelijst van het gemeenteportaal, en zijn de zaken, berichten, documenten en kalenderlinks van die gemeente niet meer te openen. Een zaak waarvan het zaaktype bij geen gemeente hoort, valt onder geen enkel archiefrecht. Behandelaars, coördinatoren en gemeentebeheerders houden hun toegang via hun rol, met of zonder archiefrecht.

### Intrekken van een uitnodiging geldt alleen voor je eigen gemeente

**Voor wie:** Gemeentebeheerders, beheerders van Eventloket

Een uitnodiging kan aan meer dan één gemeente gekoppeld zijn. Trok je in de openstaande uitnodigingen van de behandelaars of gemeentebeheerders zo'n uitnodiging in, dan verviel hij voor alle gemeenten. Nu vervalt hij alleen voor de gemeente waarvan je de lijst bekijkt, bij één uitnodiging en bij meerdere tegelijk. De uitnodiging zelf verdwijnt pas als er geen gemeente meer aan hangt. In het beheerpaneel open je deze lijsten vanuit één gemeente, dus daar geldt hetzelfde.

### "Aangemaakt op" heet nu "Verstuurd op"

**Voor wie:** Iedereen die openstaande uitnodigingen beheert

In alle lijsten met openstaande uitnodigingen heet de datumkolom nu **Verstuurd op**, omdat opnieuw versturen die datum verschuift. De datum staat in de gewone datumnotatie van Eventloket.

### Bevestiging bij het intrekken van een archiefrecht van een archiefmedewerker

**Voor wie:** Gemeentebeheerders

Trek je het archiefrecht in van een archiefmedewerker, dan wordt die net als voorheen van de gemeente losgekoppeld. De bevestiging zegt dat nu ook: het account staat daarna niet meer in de lijsten van de gemeente en kan alleen met een nieuwe uitnodiging terugkomen. Moet die persoon in een andere functie blijven, gebruik dan eerst **Andere rol geven**.

### Acties bij archiefgebruikers staan in een menu

**Voor wie:** Gemeentebeheerders

In de lijst met archiefgebruikers staat naast **Bewerken** nu per regel één menuknop met drie puntjes (**Meer acties**). Daarin staat **Archiefrecht intrekken**, samen met de nieuwe acties **Archiefrecht geven** en **Andere rol geven** waar die van toepassing zijn. Bij een archiefmedewerker zonder archiefrecht in je gemeente heet het intrekken **Uit gemeente verwijderen**.

---

## ✨ Nieuw

### Eigen knoppen voor de routekaart

**Voor wie:** Organisatoren

Onder de routekaart staan nu knoppen waarmee je de route tekent:

- **Route tekenen** begint een lijn. Staat er al een route, dan heet de knop **Nog een route tekenen**.
- **Route afronden** rondt de lijn af zodra die twee punten heeft.
- **Laatste punt verwijderen** haalt tijdens het tekenen het laatste punt weg.
- **Stoppen met tekenen** stopt het tekenen. Zodra er een punt staat, heet de knop **Route verwijderen**. Heeft de lijn twee punten of meer, dan vraagt hij eerst om bevestiging.
- **Route aanpassen** en **Klaar met aanpassen** zetten het verslepen van punten aan en uit. Een route die je net hebt afgerond, kun je meteen aanpassen.
- Tijdens het aanpassen haalt **Laatste punt verwijderen** het laatste punt van de route weg. Een route houdt altijd minstens twee punten.
- **Route verwijderen** haalt de route weg, na een bevestiging. Staan er meer routes op de kaart, dan krijgt elke route een eigen regel onder de kaart met een eigen knop. Wijs je een regel aan, dan licht die route op de kaart op.

Onder de kaart staat een korte tekst die meeloopt met wat je doet: nog geen punt, één punt, aan het tekenen, afgerond of aan het aanpassen. Dubbelklikken op het eindpunt, of nog een keer klikken op het laatste punt, rondt een lijn nog steeds af. Tijdens het tekenen zoomt een dubbelklik niet meer in; inzoomen met de knoppen, het scrollwiel of twee vingers werkt gewoon. Een route die eindigt op een punt van een andere route, rond je nu ook gewoon af.

Hebben de routes op de kaart samen meer dan 500 punten, dan kun je ze op de kaart niet aanpassen. Onder de kaart staat dan dat er te veel punten zijn om aan te passen en dat je de route wel kunt verwijderen.

Bekend punt: wie met het toetsenbord werkt en tijdens het aanpassen op **Laatste punt verwijderen** drukt, raakt de focus kwijt en moet opnieuw naar de knoppen tabben. Dat lossen we in een volgende versie op.

### Tussenstops op een route

**Voor wie:** Organisatoren, behandelaars, gemeenten die doorkomstzaken krijgen

Gaat je evenement over een route, dan staat in de locatiestap nu de lijst **Tussenstops**: plekken waar het evenement onderweg stopt, zoals een rustpunt of een verzorgingspost. De lijst is niet verplicht en verschijnt alleen bij een route. Met **Tussenstop toevoegen** voeg je er een toe, tot maximaal 20. Per tussenstop vul je in:

- een naam;
- de plek, als precies één punt op een kaart;
- een omschrijving. Die is verplicht, en de hulptekst vraagt onder meer naar het aantal mensen, de tijden, muziek of geluid, wat er wordt neergezet, of de stop op de weg ligt of het verkeer hindert, en of er eten of drinken (zeker alcohol) wordt bereid of verkocht.

In welke gemeente een tussenstop ligt, bepaalt Eventloket zelf uit het punt; de organisator kiest dat niet. Ligt een punt op de grens, dan staan beide gemeenten erbij.

De tussenstops staan met hun gemeente in de samenvatting aan het einde van het formulier, in het inzendingsbewijs (PDF) en op de zaak, onder **Tussenstops**. Een doorkomstzaak toont onder **Tussenstops in deze gemeente** alleen de stops in de eigen gemeente, en geeft die stops (naam en omschrijving) mee in de toelichting van de doorkomstzaak in het zaaksysteem. Heeft een doorkomstzaak geen stops in zijn gemeente, dan wordt hij aangemaakt zoals voorheen. Een tussenstop maakt zelf geen doorkomstzaak aan: een stop in de start- of eindgemeente, of in een gemeente zonder zaaktype voor doorkomst, staat alleen in de aanvraag en het inzendingsbewijs.

De tussenstops gaan mee bij **Nieuwe aanvraag met deze gegevens** en bij de tweede aanvraag voor een route.

### Tweede aanvraag voor de andere gemeente van een route

**Voor wie:** Organisatoren, behandelaars

Start en eindigt een route in verschillende gemeenten, dan moeten beide gemeenten het evenement beoordelen, dus zijn er twee aanvragen nodig. Na het indienen van de eerste aanvraag staat bij die aanvraag de knop **Aanvraag voor de andere gemeente starten**. Die start een nieuwe aanvraag met de antwoorden al ingevuld en de andere gemeente al gekozen. De organisator vult alleen opnieuw in wat per gemeente verschilt: de locatiegegevens, de vragen van die gemeente, de risicoscan en de indieningstermijn. De bijlagen worden overgenomen; een bijlage die niet kon worden overgenomen, noemt het formulier, zodat de organisator die opnieuw kan uploaden.

De knop staat er alleen bij een aanvraag waarvan één van beide eindgemeenten nog geen aanvraag heeft, en hooguit één keer per aanvraag. Niet bij een vooraankondiging, niet bij een aanvraag die zelf al de tweede is, en niet bij een kaart met meer losse routes. Eventloket maakt de tweede aanvraag niet zelf aan: de andere gemeente moet haar eigen vragen en risicoscan krijgen.

Beide aanvragen blijven los open, elk bij hun eigen gemeente en behandelaar. Op de zaak staat de link naar de andere aanvraag, als **Vervolg op aanvraag** en **Vervolgaanvraag route**, voor wie die andere zaak mag openen (zie "Niet meer mogelijk of verdwenen"). In het inzendingsbewijs van de tweede aanvraag staat het zaaknummer van de eerste, bij **Vervolg op aanvraag**. In het zaaksysteem wordt geen relatie tussen de twee zaken gelegd. Elke gemeente langs de route krijgt één doorkomstzaak, welke van de twee aanvragen haar ook bereikt.

### Overgenomen bijlagen bij een nieuwe aanvraag met deze gegevens

**Voor wie:** Organisatoren

Met **Nieuwe aanvraag met deze gegevens** krijgt het nieuwe concept nu een eigen kopie van de bijlagen van de eerdere aanvraag, opgehaald uit het zaaksysteem. Dat zijn alleen de bijlagen die de organisator zelf via het formulier heeft geüpload en mag openen. Lukt het overnemen van een bijlage niet, dan maakt Eventloket het concept toch aan, en staat in het formulier de melding "Niet alle bijlagen zijn overgenomen" met de namen van die bestanden, zodat je ze opnieuw kunt uploaden.

### Overzicht van alle koppelingen

**Voor wie:** Beheerders van Eventloket

In het beheerpaneel staat een nieuw onderdeel **Koppelingen**. Daar zie je in één overzicht met welke systemen Eventloket gegevens uitwisselt: de naam, de categorie (ZGW, PDOK en Kadaster, overig), de standaard en versie die Eventloket verwacht, het bereik en het adres. Voor de ZGW-koppelingen zie je de hoofdverbinding en het aantal actieve gemeentekoppelingen.

Per koppeling is er een detailpagina met uitleg over wat er wordt uitgewisseld, links naar de documentatie en de adressen. Bij de ZGW-koppelingen staan ook de gemeentekoppelingen met hun eigen adres, release en status, met een link naar het ZGW-logboek voor die koppeling. De adressen van de chatmelding en de foutmeldingen worden niet getoond, omdat daar een sleutel in zit; daarvan zie je alleen of ze zijn ingesteld. Van de andere adressen toont Eventloket alleen het adres zelf, zonder inloggegevens en zonder het deel na het vraagteken. Mail en foutmeldingen staan er alleen ter informatie bij.

### Koppelingenlogboek

**Voor wie:** Beheerders van Eventloket

Elke aanvraag van Eventloket naar een koppeling buiten ZGW komt nu in het **Koppelingenlogboek**: het adres opzoeken, de gemeentegrenzen, de Objects API, de selectielijst en de chatmelding bij mislukte taken. Per aanvraag zie je het tijdstip, de koppeling, de methode, de host, het pad, de status, de duur en, als die bekend zijn, de gebruiker en de gemeente. De inhoud van een aanvraag of antwoord wordt niet bewaard. Je kunt filteren op koppeling, op **Alleen mislukte aanvragen**, op **Verbindingsfout** en op gemeente. De detailpagina van zo'n koppeling toont de tien laatste aanvragen.

In dit logboek telt elke aanvraag als mislukt die geen antwoord kreeg of een antwoord met een foutcode (400 of hoger, dus ook een 404). Regels worden 14 dagen bewaard; dat is in te stellen.

Ook het ZGW-logboek is vollediger:

- Een ZGW-aanvraag die helemaal geen antwoord kreeg, staat er nu in als **Geen verbinding**, ook in het ZGW-logboek in het gemeenteportaal. Kan Eventloket niet zeker zeggen bij welke gemeentekoppeling zo'n aanvraag hoort, dan komt hij bij de hoofdverbinding.
- Het beheer van abonnementen bij de Notificaties API en het ophalen van catalogusgegevens bij het aanmaken van doorkomstzaken komen nu ook in het ZGW-logboek.
- Geweigerde meldingen van het zaaksysteem aan Eventloket staan er nu ook in, naast de geaccepteerde.
- Een binnenkomende notificatie staat nu in het logboek van de koppeling die hem stuurde. Voorheen bepaalde Eventloket dat aan de hand van het adres in de notificatie, en kwam een notificatie over een object op een gedeeld of onbekend adres bij de hoofdverbinding terecht.

### Status en versie per koppeling

**Voor wie:** Beheerders van Eventloket

Het overzicht van de koppelingen laat ook zien wat de koppelingen zelf melden:

- **Waargenomen versie.** Bij de ZGW-API's leest Eventloket de versie die de API in zijn antwoorden meegeeft. Wijkt die in hoofd- of subversie af van de verwachte versie, bij de hoofdverbinding of bij een gemeentekoppeling, dan zie je een waarschuwing. Een verschil in alleen het laatste cijfer (bijvoorbeeld 1.0.0 en 1.0.1) geeft geen waarschuwing. Op de detailpagina zie je de versie per gemeentekoppeling, met de verwachte versie eronder.
- **Status over de laatste 24 uur:** het aantal aanvragen, het foutpercentage en de laatste geslaagde aanvraag (gezocht over de laatste 30 dagen). De status is **Geen verkeer**, **In orde**, **Deels mislukt**, **Mislukt** of **Niet gelogd** (voor mail, foutmeldingen en kaarttegels, die geen logboek hebben).
- **Verbinding testen** op de detailpagina. Bij een ZGW-API controleert dat de hoofdverbinding, zonder iets te wijzigen; de gemeentekoppelingen test de koppelingbeheerder van de gemeente zoals voorheen in het gemeenteportaal. Bij het adres opzoeken, de gemeentegrenzen, de kaarttegels, de Objects API en de selectielijst stuurt de test één onschuldige aanvraag. Chatmeldingen, mail en foutmeldingen worden niet getest, omdat een test dan een echt bericht zou sturen.

Let op: "mislukt" betekent op het statusscherm iets anders dan in de logboeken. Op het statusscherm telt een aanvraag als mislukt als er geen antwoord kwam, bij een serverfout (500 of hoger) of bij 401, 403 of 429. Andere 4xx-antwoorden, zoals 404 of 422, zijn een gewoon antwoord van het systeem en tellen daar niet mee; die staan apart op de detailpagina als **Overige 4xx-antwoorden (24 uur)**. Een 404 hoort in een paar stappen gewoon bij de werking, bijvoorbeeld bij het opzoeken van een abonnement. In het Koppelingenlogboek en het ZGW-logboek telt elke foutcode vanaf 400 als mislukt, en zie je dus meer mislukte aanvragen dan het statusscherm telt.

De status regels zijn:

- Geen aanvragen in de afgelopen 24 uur: **Geen verkeer**.
- Alle aanvragen mislukt: **Mislukt**.
- Minstens 5% mislukt, of minstens één aanvraag zonder verbinding: **Deels mislukt**. Het percentage is in te stellen.
- Anders **In orde**, ook als er een paar aanvragen onder die grens mislukten. Dat aantal staat dan wel op de detailpagina.

Eventloket stuurt bij een slechte status geen melding; de status is alleen te zien.

### Melding als een zaaksysteem geen notificaties meer stuurt

**Voor wie:** Beheerders van Eventloket

Eventloket hoort van het zaaksysteem via notificaties dat een zaak is veranderd. Stuurt een koppeling die niet meer, dan bleef dat tot nu toe onopgemerkt en liepen de zaken in Eventloket stil achter. De dagelijkse controle van de notificaties (elke ochtend om 07:00) kijkt nu per koppeling met een abonnement of er nog notificaties binnenkomen, en meldt het als dat niet zo is:

- **geen enkele notificatie ontvangen sinds de registratie**, als de registratie ouder is dan de drempel (standaard 7 dagen);
- **al langere tijd geen notificatie ontvangen**, als de laatste notificatie ouder is dan die drempel;
- **geen notificatie ontvangen na geslaagde schrijfacties van Eventloket**: Eventloket heeft iets in het zaaksysteem aangemaakt of gewijzigd en daarna kwam er binnen een aantal uren (standaard 6) geen notificatie. Een zaaksysteem meldt ook de wijzigingen die Eventloket zelf doet, dus zo valt een storing binnen uren op in plaats van na dagen.

Elke stille koppeling komt als eigen foutmelding binnen bij de foutmeldingen van de installatie, met de naam van de koppeling en de soort stilte. Een koppeling die opnieuw wordt geregistreerd, begint een nieuwe meetperiode. Een koppeling die haar notificaties via het abonnement van een andere koppeling krijgt, wordt overgeslagen. De drempels zijn in te stellen (zie "Wat moet je doen?").

Bij de eerste controle na de update kijkt Eventloket naar de laatst ontvangen notificatie in het ZGW-logboek, zodat een koppeling die gewoon notificaties stuurt niet meteen wordt gemeld.

### Openstaande uitnodigingen opnieuw versturen en intrekken

**Voor wie:** Gemeentebeheerders, beheerders van een organisatie of adviesdienst, beheerders van Eventloket

- Op de pagina **Archiefgebruikers** onder **Instellingen** staat een knop **Openstaande uitnodigingen**. Daar zie je de archiefuitnodigingen van je gemeente met naam, e-mailadres, archiefrecht en de datum van versturen.
- In alle lijsten met openstaande uitnodigingen (platformbeheerders, behandelaars, gemeentebeheerders, archiefgebruikers, adviesdiensten en organisaties) kun je een uitnodiging **Opnieuw versturen**. De uitnodiging is daarna weer de volledige termijn geldig, en de link in een eerdere mail blijft werken. Je kunt een uitnodiging ook **Intrekken**, los of meerdere tegelijk. Intrekken geldt alleen voor de gemeente waarvan je de lijst bekijkt (zie "Wat is er anders").
- Uitnodigingen voor coördinatoren stonden in geen enkele lijst. Ze staan nu bij de openstaande uitnodigingen op de pagina met behandelaars, met een kolom voor de rol.
- Een beheerder van een adviesdienst kan nu ook de openstaande uitnodigingen van zijn eigen adviesdienst opnieuw versturen en intrekken, zoals een beheerder van een organisatie dat al kon.
- Nodig je een e-mailadres uit dat al een openstaande uitnodiging heeft, dan verwijst de melding naar de openstaande uitnodigingen. Hoort die uitnodiging bij een andere rol of gemeente, dan zegt de melding dat een nieuwe uitnodiging pas kan als die is geaccepteerd, ingetrokken of verlopen.

### Archiefmedewerker zonder archiefrecht terugvinden

**Voor wie:** Gemeentebeheerders

Een archiefmedewerker die aan je gemeente gekoppeld is maar daar geen archiefrecht (meer) heeft, stond in geen enkele lijst, dus je kon zo iemand niet opnieuw een recht of een andere rol geven. Zo'n account staat nu in de lijst met archiefgebruikers, met "Geen archiefrecht in deze gemeente" bij de rol. Je hebt er drie acties voor:

- **Archiefrecht geven** geeft een archiefrecht in deze gemeente.
- **Andere rol geven** maakt er een behandelaar, coördinator of gemeentebeheerder van. Dat kan ook voor een archiefmedewerker die wel een archiefrecht heeft; het archiefrecht blijft dan staan. Hoort het account ook bij een andere gemeente, dan kan dit niet, omdat een rol in al zijn gemeenten geldt.
- **Uit gemeente verwijderen** koppelt het account los van je gemeente.

Het verwijderen van een archiefmedewerker uit een gemeente komt als eigen regel in de activiteitenlog.

---

## 🛠️ Verbeterd

- **Route verwijderen na slepen.** Had je een punt van een route versleept, dan haalde **Route verwijderen** de route niet meer weg, en bleef bij het inlezen van een GPX-bestand de oude route naast de nieuwe staan. Beide werken nu ook na het slepen, met de muis en met een vinger.
- **Vlakkenkaart: een weggegumd vlak komt niet meer terug.** Gumde je een vlak weg vlak nadat je het had getekend, dan kon het terugkomen, op de kaart en in het opgeslagen concept. Dat kwam doordat een tweede wijziging binnenkwam terwijl de eerste nog werd opgeslagen. Elke kaart slaat nu één wijziging tegelijk op en daarna altijd wat de kaart op dat moment toont. Dat geldt voor alle kaarten in het formulier. **Volgende** wacht tot elke kaart op de pagina klaar is met opslaan.
- **Puntenkaart: wijzigingen worden meteen bewaard.** Een punt zetten, verslepen of weghalen werd soms pas na tien seconden bewaard. Herlaadde je de pagina, sloot je het tabblad of ging je via de stappenlijst naar een andere stap, dan stond het punt weer op de oude plek. Nu wordt elke wijziging op een puntenkaart meteen bewaard, net als op de locatie- en routekaart.
- **Kaart start weer na het weghalen van de laatste vorm.** Had je de laatste route, het laatste vlak of het laatste punt weggehaald, dan startte de kaart niet meer na het opnieuw openen van de pagina of na het uit- en weer aanzetten van het kaartveld. Daarna getekende vormen werden niet bewaard. Nu opent zo'n kaart zoals bij een nieuw formulier.
- **Leesbare grondslag in het vernietigingsrapport.** De grondslag voor vernietiging stond in het rapport als categorie met een lange link naar de selectielijst. Nu staat er onder de categorie een leesbare verwijzing in plaats van die link, bijvoorbeeld "Resultaat 11.1 Verleend" en "Procestype 11 Verlenen vergunning (selectielijst 2020)". Het jaartal zegt welke versie van de selectielijst de grondslag was. Eventloket zoekt dit op zodra een zaak op een vernietigingslijst komt. Lukt dat niet, of gaat het om een rapport van voor deze versie, dan staat de link er zoals voorheen.
- **Leesbare datums en bewaartermijnen.** In het vernietigingsrapport en in de archiefschermen staat de archiefactiedatum nu als dag-maand-jaar (31-01-2024) en de bewaartermijn in woorden ("1 jaar en 6 maanden" in plaats van `P1Y6M`). De kolom **Bewaartermijn** in de lijst met zaken op een vernietigingslijst staat nu standaard aan; je kunt hem nog steeds verbergen. De momenten op de schermen van vernietigingslijsten en rapporten staan in de gewone notatie van Eventloket. Sorteren en zoeken werken zoals voorheen.
- **Vernietigingsrapport past op de pagina.** In de PDF van het rapport vielen de kolommen **Archiefactiedatum** en **Status** van de pagina af. Het rapport staat nu liggend op A4 en lange waarden lopen door op een volgende regel. Bij één zaak staat er nu "1 zaak totaal" in plaats van "1 zaken totaal".
- **Bevestigingsmail zonder PDF in plaats van geen mail.** Kon de PDF van de aanvraag niet uit het zaaksysteem worden gehaald omdat het document daar geen inhoud had, dan kreeg de organisator helemaal geen bevestigingsmail. Nu gaat de mail zonder PDF, zoals wanneer de zaak geen PDF heeft. Lukt het ophalen tijdelijk niet, dan probeert Eventloket het later opnieuw.
- **Bijlagen gaan mee bij een nieuwe poging.** Moest Eventloket het versturen van bijlagen naar het zaaksysteem opnieuw proberen, dan kon een bijlage worden overgeslagen als een ander document bij de zaak dezelfde bestandsnaam had, bijvoorbeeld een document dat de behandelaar zelf had geüpload. Dat gebeurt niet meer.
- **Afronden of intrekken lukt ook als het zaaksysteem het al deels had verwerkt.** Werd het afronden of intrekken van een zaak opnieuw geprobeerd, dan weigerde het zaaksysteem het resultaat een tweede keer en bleven de volgende stappen hangen. De zaak bleef dan op "wordt momenteel verwerkt" staan, zonder knop om af te ronden. Eventloket slaat nu een resultaat of eindstatus over die de zaak al heeft, en leest de zaak opnieuw in als een stap definitief mislukt.
- **Een gesloten zaak staat ook gesloten in Eventloket.** Gaf een zaaksysteem bij het ophalen van een zaak het resultaat niet volledig mee, dan zag Eventloket een gesloten zaak als open. Eventloket haalt het resultaat nu apart op als dat nodig is.
- **Puntenkaart met één punt zoomt niet meer tot het uiterste in.** Een kaart met één punt opende op het hoogste zoomniveau, waar de achtergrondkaart buiten de bebouwde kom bijna niets toont. Nu opent hij op wijkniveau. Dat geldt voor de puntenkaarten in de vergunningsstappen, de tussenstops en de puntlocaties op de zaak.
- **Opruimen van bestanden.** Bijlagen en de PDF van de aanvraag bleven na het versturen naar het zaaksysteem ook in Eventloket zelf staan. Die worden nu weggehaald zodra ze in het zaaksysteem staan. Verwijder je een concept, of verloopt het, dan gaan ook de bestanden die erin waren geüpload weg, tenzij een ander concept of een zaak ze nog gebruikt. ZIP-bestanden met documenten worden na een dag opgeruimd.
- Onderliggende onderdelen bijgewerkt.

---

## 🔒 Beveiliging

**Voor wie:** Iedereen, het meeste is niet zichtbaar

- Een geüpload bestand opent afgeschermd van de rest van Eventloket. Daarom opent alleen een PDF of afbeelding nog in de browser en wordt de rest gedownload (zie "Wat is er anders").
- Een bestand wordt alleen geaccepteerd als de inhoud past bij de extensie, bij het uploaden en nog een keer voordat het naar het zaaksysteem gaat (zie "Niet meer mogelijk of verdwenen").
- Een aantal onderdelen waarop Eventloket draait, is bijgewerkt naar een versie met beveiligingsoplossingen.

---

## 📱 Wat moet je doen?

### Voor organisatoren

**Meestal niets.** Heb je een concept met een puntenkaart in de vergunningsstappen, en kom je niet verder bij **Volgende**? Zet dan op die kaart weer een punt. Heb je bij overnachten door personeel of organisatie "Ja" geantwoord, dan vraagt het formulier nu ook om de locatie.

Heb je een bijlage als SVG, TIFF, BMP, HEIC, Markdown of XML? Lever die als PDF, PNG, JPEG of CSV aan. Zit zo'n bestand al in een concept, upload het dan opnieuw in een ander formaat voor je indient, anders gaat het niet mee.

Loopt je route van de ene gemeente naar de andere, dan start je na het indienen de tweede aanvraag met **Aanvraag voor de andere gemeente starten**.

### Voor gemeenten en archiefgebruikers

**Niets.** Wil je een uitnodiging opnieuw sturen of intrekken, kijk dan bij **Openstaande uitnodigingen** op de pagina met gebruikers. Mis je een archiefmedewerker, kijk dan in de lijst met archiefgebruikers; daar staan nu ook accounts zonder archiefrecht.

Na het afronden van een zaak krijg je een melding in de meldingenbel als het klaar is. Toont je zaaksysteem de toelichting van een doorkomstzaak, dan staan daar nu de tussenstops in je gemeente.

### Voor wie Eventloket installeert en beheert

- **Eén nieuwe migratie** voegt twee kolommen toe aan de abonnementen bij de Notificaties API, voor de controle op stille koppelingen. Beide mogen leeg zijn, dus de vorige versie werkt er gewoon mee.
- **Drempels voor de controle op stille koppelingen**, allebei optioneel: `ZGW_NOTIFICATIES_SILENCE_DAYS` (standaard 7) is het aantal dagen zonder notificatie waarna een koppeling als stil wordt gemeld, en `ZGW_NOTIFICATIES_SILENCE_AFTER_WRITE_HOURS` (standaard 6) het aantal uren na een geslaagde schrijfactie. Stuurt een zaaksysteem geen notificaties over wijzigingen die Eventloket zelf doet, zet die tweede waarde dan hoger. De controle hoort bij de bestaande dagelijkse taak `app:check-zgw-notificaties`, dus de scheduler moet draaien.
- **Zaken opnieuw inlezen uit het zaaksysteem** kan met het commando `zaak:resync-zgw`. Dat leest een zaak opnieuw uit zijn eigen ZGW-koppeling en zet status, resultaat en eigenschappen in Eventloket gelijk, zoals een notificatie dat doet. Handig als notificaties zijn gemist, of als een zaak op "wordt momenteel verwerkt" is blijven staan. Je kiest de zaken met `--public-id=<zaaknummer>` (vaker te geven), met `--connection=<naam>` of `--municipality=<id>` samen met `--open` of `--all`, of met `--stuck` voor zaken die langer dan een uur op "wordt momenteel verwerkt" staan. Draai eerst met `--dry-run` om alleen de verschillen te zien; `--limit` begrenst het aantal zaken. Standaard gaat er geen bericht naar de organisator; met `--notify-status-change` krijgt de organisator een bericht als de status is veranderd. Elke wijziging komt in de activiteitenlog van de zaak.
- **Achtergebleven bestanden opruimen** kan met het commando `zaak:prune-local-submission-files`. Zonder `--force` telt het alleen wat het zou weghalen. Het haalt een bestand alleen weg als het aantoonbaar in het zaaksysteem staat, of als geen concept en geen zaak ernaar verwijst en het ouder is dan een dag.
- **`INVITES_EXPIRATION_DAYS` en `APP_API_TOKEN_EXPIRE_IN_DAYS`** worden nu als getal gelezen. Was `INVITES_EXPIRATION_DAYS` gezet, dan mislukte het versturen en accepteren van een uitnodiging; dat werkt nu. Let op: laat je een variabele weg, dan geldt de standaardwaarde (14 en 365 dagen). Zet je hem wel maar laat je de waarde leeg (`INVITES_EXPIRATION_DAYS=`), dan wordt dat 0 dagen, en ruimt de dagelijkse opruimtaak alle openstaande uitnodigingen op en kan niemand een uitnodiging meer accepteren. Voor `APP_API_TOKEN_EXPIRE_IN_DAYS` geldt hetzelfde: een lege waarde wordt 0 dagen, en dan zijn API-tokens meteen verlopen. Geef dus een getal, of laat de regel helemaal weg.
