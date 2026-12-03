# Eventloket versie 1.5.3: wat is er nieuw?

**Releasedatum:** 3 december 2026

---

Deze versie lost een probleem op met bijlagen bij een aanvraag en bevat een beveiligingsverbetering voor organisatoren bij gemeenten waar het tabblad Bestanden uit staat. Formulieren, schermen en werkwijzen voor organisatoren en gemeenten blijven gelijk.

---

## 🔄 Wat is er weg of anders

### Meldingen over nieuwe documenten

**Voor wie:** Organisatoren bij een gemeente waar het tabblad Bestanden uit staat

Staat bij jouw gemeente het tabblad Bestanden uit, dan zie je bij je aanvraag alleen de bestanden die je zelf met de aanvraag hebt meegestuurd. Voegde de gemeente een ander document aan de zaak toe, dan kreeg je tot nu toe toch een melding met de titel van dat document. Die melding krijg je niet meer. Meldingen over documenten die je wel kunt openen, zoals een besluit of een bijlage bij een bericht, blijven gewoon komen.

---

## 🐛 Opgeloste problemen

### Ontbrekende of dubbele bijlagen bij een aanvraag

**Voor wie:** Organisatoren, behandelaars bij gemeenten

Na het indienen van een aanvraag zet Eventloket de bijlagen uit het formulier bij de zaak. Werd daarbij één bijlage geweigerd, dan kwamen de bijlagen die daarna volgden niet bij de zaak terecht. Bij een nieuwe poging werden de bijlagen die al wel bij de zaak stonden er nog een keer aan toegevoegd. Een zaak kon daardoor bijlagen missen of dezelfde bijlage twee keer bevatten.

Nu wordt elke bijlage los verwerkt. Wordt er één geweigerd, dan komen de andere bijlagen gewoon bij de zaak. Bij een nieuwe poging slaat Eventloket de bijlagen over die al bij de zaak staan, zodat er niets dubbel komt.
