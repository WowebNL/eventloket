<?php

declare(strict_types=1);

namespace App\EventForm\Submit;

use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\State\FormState;
use App\EventForm\Submit\Steps\CreateLocalZaak;
use App\EventForm\Submit\Steps\CreateZaakInZGW;
use App\EventForm\Submit\Steps\KoppelRouteGrensgemeenteAanvraag;
use App\EventForm\Submit\Steps\KoppelVooraankondiging;
use App\EventForm\Support\Tussenstops;
use App\Jobs\Submit\GenerateSubmissionPdf;
use App\Jobs\Submit\HashIdentifyingAttributes;
use App\Jobs\Submit\UploadFormBijlagenToZGW;
use App\Jobs\Zaak\AddEinddatumZGW;
use App\Jobs\Zaak\AddGeometryZGW;
use App\Jobs\Zaak\AddGlobaleLocatieZGW;
use App\Jobs\Zaak\AddZaakeigenschappenZGW;
use App\Jobs\Zaak\CreateDoorkomstZaken;
use App\Jobs\Zaak\SetInitialStatusZGW;
use App\Jobs\Zaak\UpdateInitiatorZGW;
use App\Models\Organisation;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Enige entry voor het afronden van een aanvraag. Vervangt OF's
 * submit-pipeline én de bestaande ProcessCreateZaak-keten in één
 * synchrone + async hybride.
 *
 * Synchroon (zodat de user direct een zaaknummer terug krijgt):
 *   1. Juiste zaaktype resolven (gemeente + aard)
 *   2. ZGW-zaak aanmaken bij OpenZaak
 *   3. Lokale `Zaak`-row aanmaken met reference_data + form_state_snapshot
 *   3b/3c. Write the zaak relations the form established: the replaced
 *      vooraankondiging, and the follow-up aanvraag for the other
 *      municipality of a route
 *   4. Het actieve concept verwijderen (andere concepten blijven staan)
 *   5. Audit-log-entry
 *
 * Async (queue, in dispatch-volgorde):
 *   - GenerateSubmissionPdf  (eerste in chain, hoge prioriteit; de organisator
 *     wacht op de bevestigingsmail met PDF-bijlage)
 *   - SetInitialStatusZGW  (statustype volgnummer 1 zetten)
 *   - AddZaakeigenschappenZGW
 *   - AddEinddatumZGW
 *   - UpdateInitiatorZGW
 *   - AddGeometryZGW
 *   - AddGlobaleLocatieZGW  (locaties_evenement als zaakobject "GlobaleLocatie")
 *   - CreateDoorkomstZaken  (alleen bij route-events)
 *   - HashIdentifyingAttributes  (last in the chain, so every earlier job can
 *     still read the original BSN/KvK on a retry; also dispatched by the chain's
 *     catch callback, so it still runs when a job before it fails for good)
 *   - UploadFormBijlagenToZGW  (los, geen plain BSN/KvK nodig)
 */
final class SubmitEventForm
{
    public function __construct(
        private readonly ResolveZaaktype $resolveZaaktype,
        private readonly CreateZaakInZGW $createZaakInZGW,
        private readonly CreateLocalZaak $createLocalZaak,
        private readonly KoppelVooraankondiging $koppelVooraankondiging,
        private readonly KoppelRouteGrensgemeenteAanvraag $koppelRouteGrensgemeenteAanvraag,
        private readonly DraftStore $draftStore,
    ) {}

    public function execute(FormState $state, OrganiserUser $user, Organisation $organisation, ?Draft $draft = null): Zaak
    {
        // 0. Determine the municipality of every intermediate stop on the
        //    route from its point, so the snapshot of the zaak carries the
        //    outcome and the PDF, the zaak view and the doorkomst deelzaken
        //    all read the same answer. Overwrites whatever the state held.
        Tussenstops::storeDetermined($state);

        // 1. Zaaktype bepalen op basis van gemeente + aard.
        $zaaktype = $this->resolveZaaktype->forState($state);

        // 2-3. ZGW-zaak + lokale Zaak binnen één transactie. Als stap 3
        //      faalt rollen we de lokale state terug; de ZGW-zaak blijft
        //      dan wel bestaan bij OpenZaak — dat accepteren we omdat een
        //      halve ZGW-delete riskanter is dan een harmless weeszaak
        //      die behandelaars handmatig kunnen opruimen.
        $zaak = DB::transaction(function () use ($state, $zaaktype, $user, $organisation) {
            $ozZaak = $this->createZaakInZGW->execute($state, $zaaktype);

            return $this->createLocalZaak->execute(
                state: $state,
                ozZaak: $ozZaak,
                zaaktype: $zaaktype,
                user: $user,
                organisation: $organisation,
            );
        });

        // 3b. Vooraankondiging linked in the form? Write the typed
        //     zaak-relation (issue #10), with server-side re-checks on
        //     ownership and aard inside the step itself.
        $this->koppelVooraankondiging->execute($state, $zaak, $organisation);

        // 3c. Started from an earlier aanvraag because the route runs between
        //     two municipalities? Write the typed zaak-relation (issue #9),
        //     again with every condition re-checked inside the step. It runs
        //     before the async chain, so CreateDoorkomstZaken already sees the
        //     relation and counts both aanvragen as one event.
        $this->koppelRouteGrensgemeenteAanvraag->execute($state, $zaak, $organisation);

        // 4. Het ingediende concept verwijderen; andere concepten van de
        //    gebruiker (parallelle aanvragen) blijven staan.
        if ($draft !== null) {
            $this->draftStore->delete($draft);
        }

        // 5. Audit-log voor compliance — equivalent van OF's
        //    FORM_SUBMIT_SUCCESS_EVENT.
        Log::channel(config('logging.default'))->info('event_form_submitted', [
            'zaak_id' => $zaak->id,
            'public_id' => $zaak->public_id,
            'zgw_zaak_url' => $zaak->zgw_zaak_url,
            'zaaktype_id' => $zaaktype->id,
            'zaaktype_name' => $zaaktype->name,
            'organiser_user_id' => $user->id,
            'organisation_id' => $organisation->id,
        ]);

        // 6. Async keten dispatchen. Volgorde komt overeen met wat
        //    ProcessCreateZaak deed; PDF/email/hash zijn nieuwe
        //    nevenacties die OF ook had.
        $this->dispatchAsyncChain($zaak);

        return $zaak;
    }

    private function dispatchAsyncChain(Zaak $zaak): void
    {
        $zaakId = $zaak->id;

        Bus::chain([
            // The PDF goes first so the confirmation mail is sent as soon as
            // possible. It only reads form_state_snapshot and local relations, so
            // it does not depend on the ZGW jobs that follow.
            // HashIdentifyingAttributes stays last: hash only once every job that
            // needs the plain BSN/KvK is done.
            (new GenerateSubmissionPdf($zaak))->onQueue('high'),
            new SetInitialStatusZGW($zaak),
            new AddZaakeigenschappenZGW($zaak),
            new AddEinddatumZGW($zaak),
            new UpdateInitiatorZGW($zaak),
            new AddGeometryZGW($zaak),
            new AddGlobaleLocatieZGW($zaak),
            new CreateDoorkomstZaken($zaak),
            new HashIdentifyingAttributes($zaak),
        ])->catch(static function () use ($zaakId): void {
            // A chain stops at the first job that fails for good, and that
            // would leave the hashing at the end of it undone, keeping the
            // plain identifiers in the stored snapshot. This callback only runs
            // once that job has used up its retries, so the jobs that need the
            // plain values have had every regular attempt by then. The hash job
            // is idempotent, so running it here as well as at the end of a
            // chain that is resumed later changes nothing.
            //
            // Only the id is captured, so the serialized callback carries no
            // snapshot data.
            $zaak = Zaak::find($zaakId);

            if ($zaak !== null) {
                HashIdentifyingAttributes::dispatch($zaak);
            }
        })->dispatch();

        // Upload alle FileUpload-bijlagen die de organisator heeft
        // toegevoegd als zaakinformatieobject naar OpenZaak. Staat bewust
        // los van de chain: bijlagen hebben geen plain BSN/KvK nodig en
        // mogen onafhankelijk falen/retrien.
        UploadFormBijlagenToZGW::dispatch($zaak);
    }
}
