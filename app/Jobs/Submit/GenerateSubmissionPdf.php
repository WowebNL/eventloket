<?php

declare(strict_types=1);

namespace App\Jobs\Submit;

use App\EventForm\Reporting\SubmissionReport;
use App\EventForm\Schema\EventFormSchema;
use App\EventForm\State\FormState;
use App\Models\Zaak;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Rendert een PDF-inzendingsbewijs met alle belangrijkste antwoorden
 * uit de aanvraag en slaat 'm op bij
 * `storage/app/zaken/{zaak_uuid}/aanvraagformulier.pdf`.
 *
 * Op de `high`-queue omdat de organisator 'm snel moet kunnen
 * downloaden + in de bevestigingsmail als bijlage krijgt.
 */
final class GenerateSubmissionPdf implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Zaak $zaak) {}

    public function handle(): void
    {
        $state = FormState::fromSnapshot($this->zaak->form_state_snapshot ?? []);

        // Bouw het overzicht via SubmissionReport: walkt elke stap, pakt
        // alle ingevulde velden + hun labels, groepeert per stap. Lege
        // stappen vallen weg zodat de PDF niet vol staat met "—".
        $sections = app(SubmissionReport::class)->build($state, EventFormSchema::stepsForReport());

        // Afgeleide variabelen voor de meta-header (FormDerivedState
        // berekent ze on-the-fly uit de state).
        $evenementInGemeente = $state->get('evenementInGemeente');
        $gemeenteNaam = is_array($evenementInGemeente) ? ($evenementInGemeente['name'] ?? null) : null;
        $risicoClassificatie = $state->get('risicoClassificatie')
            ?? $this->zaak->reference_data->risico_classificatie;
        $indieningstermijnStatus = $state->get('indieningstermijnStatus');
        $naamEvenement = $state->get('watIsDeNaamVanHetEvenementVergunning') ?? $this->zaak->reference_data->naam_evenement;

        // De AVG-akkoord-checkbox staat op de aparte SamenvattingStep en
        // valt daarom buiten de SubmissionReport-walk; voor de PDF willen
        // we die wél tonen omdat behandelaars willen zien dát toestemming
        // is gegeven en wanneer.
        $akkoordGegeven = $state->get('akkoordVerwerkingGegevens') === true;

        $this->zaak->loadMissing(['zaaktype', 'organisation', 'organiserUser']);

        // Issue #10: when this aanvraag replaces a vooraankondiging, the
        // link is shown in the PDF header right below the zaaknummer. The
        // relation is written synchronously during submit, before this
        // job is dispatched, so it is available here.
        $vervangtVooraankondiging = $this->zaak->vervangtVooraankondiging()->first()?->public_id;

        // Issue #9: the same for the aanvraag this one continues, when the
        // route runs between two municipalities. Written synchronously during
        // submit as well, so it is available here.
        $vervolgtRouteAanvraag = $this->zaak->vervolgtRouteAanvraag()->first()?->public_id;

        // Een aanvraag op persoonlijke titel hangt aan een organisatie met
        // de placeholder-naam "Mijn omgeving". Er is dan geen organisator
        // om te tonen — de aanvrager staat al op de regel eronder — dus
        // blijft de regel helemaal weg uit de header.
        $organisation = $this->zaak->organisation;
        $organisatorNaam = ($organisation !== null && ! $organisation->isPersonal())
            ? $organisation->name
            : null;

        $pdf = Pdf::loadView('pdf.submission-report', [
            'zaak' => $this->zaak,
            'vervangtVooraankondiging' => $vervangtVooraankondiging,
            'vervolgtRouteAanvraag' => $vervolgtRouteAanvraag,
            'organisatorNaam' => $organisatorNaam,
            'state' => $state,
            'sections' => $sections,
            'gemeenteNaam' => $gemeenteNaam,
            'risicoClassificatie' => $risicoClassificatie,
            'indieningstermijnStatus' => $indieningstermijnStatus,
            'naamEvenement' => $naamEvenement,
            'akkoordGegeven' => $akkoordGegeven,
        ])->setPaper('a4');

        $path = sprintf('zaken/%s/aanvraagformulier.pdf', $this->zaak->id);
        Storage::disk('local')->put($path, $pdf->output());

        // Pas bevestigingsmail dispatchen nadat de PDF klaar staat, zodat
        // we 'm meteen als bijlage mee kunnen sturen.
        SendSubmissionConfirmationEmail::dispatch($this->zaak);

        // Upload de PDF nu pas naar OpenZaak — vóór deze job is er nog
        // niets om te uploaden. Losse dispatch zodat een ZGW-fout deze
        // PDF-write niet retried.
        UploadSubmissionPdfToZGW::dispatch($this->zaak);
    }
}
