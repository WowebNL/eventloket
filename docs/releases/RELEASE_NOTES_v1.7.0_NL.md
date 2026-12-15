# Eventloket versie 1.7.0: wat is er nieuw?

**Releasedatum:** nog in te vullen

---

In deze versie krijgt de routekaart in het aanvraagformulier eigen knoppen onder de kaart, zodat een route tekenen, afronden, aanpassen en verwijderen een stuk makkelijker gaat. De vlakken- en puntenkaarten bewaren je wijzigingen nu betrouwbaar. Voor beheerders van Eventloket is er een nieuw overzicht van alle koppelingen, met een logboek en de status en versie per koppeling. In de archiefmodule zijn het vernietigingsrapport en de archiefschermen beter leesbaar. In alle lijsten met openstaande uitnodigingen kun je een uitnodiging nu opnieuw versturen. Een paar dingen zijn verdwenen of anders; die staan hieronder als eerste.

---

## 🔄 Wat is er weg of anders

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

### Openstaande uitnodigingen opnieuw versturen en intrekken

**Voor wie:** Gemeentebeheerders, beheerders van een organisatie of adviesdienst, beheerders van Eventloket

- Op de pagina **Archiefgebruikers** onder **Instellingen** staat een knop **Openstaande uitnodigingen**. Daar zie je de archiefuitnodigingen van je gemeente met naam, e-mailadres, archiefrecht en de datum van versturen.
- In alle lijsten met openstaande uitnodigingen (platformbeheerders, behandelaars, gemeentebeheerders, archiefgebruikers, adviesdiensten en organisaties) kun je een uitnodiging **Opnieuw versturen**. De uitnodiging is daarna weer de volledige termijn geldig, en de link in een eerdere mail blijft werken. Je kunt een uitnodiging ook **Intrekken**, los of meerdere tegelijk. Intrekken geldt alleen voor de gemeente waarvan je de lijst bekijkt (zie "Wat is er weg of anders").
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
- Onderliggende onderdelen bijgewerkt.

---

## 📱 Wat moet je doen?

### Voor organisatoren

**Meestal niets.** Heb je een concept met een puntenkaart in de vergunningsstappen, en kom je niet verder bij **Volgende**? Zet dan op die kaart weer een punt. Heb je bij overnachten door personeel of organisatie "Ja" geantwoord, dan vraagt het formulier nu ook om de locatie.

### Voor gemeenten en archiefgebruikers

**Niets.** Wil je een uitnodiging opnieuw sturen of intrekken, kijk dan bij **Openstaande uitnodigingen** op de pagina met gebruikers. Mis je een archiefmedewerker, kijk dan in de lijst met archiefgebruikers; daar staan nu ook accounts zonder archiefrecht.
