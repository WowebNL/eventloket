<?php

namespace App\Filament\Organiser\Resources\Zaken\Pages;

use App\Actions\FinishZaak;
use App\Enums\FinishZaakRefusal;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\Filament\Organiser\Pages\EventFormDraftsPage;
use App\Filament\Organiser\Resources\Zaken\ZaakResource;
use App\Jobs\Zaak\AddFinalStatusZGW;
use App\Jobs\Zaak\AddResultaatZGW;
use App\Models\Users\MunicipalityUser;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use App\Notifications\Result;
use App\ValueObjects\FinishZaakObject;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Bus;

class ViewZaak extends ViewRecord
{
    protected static string $resource = ZaakResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // "Repeat aanvraag" — start a new aanvraag prefilled with the
            // data of this zaak. Lands on the concepts overview, which puts
            // the prefill in a new concept (existing concepts are never
            // overwritten). PrefillLoader falls back silently to empty
            // values for fields that have since left the schema.
            // On a vooraankondiging the dedicated convert action below
            // replaces this one.
            Action::make('prefil_new_request')
                ->label('Nieuwe aanvraag met deze gegevens')
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->tooltip('Start een nieuwe aanvraag waarbij de ingevulde gegevens uit deze zaak vooraf zijn ingevuld. U kunt alles aanpassen voordat u opnieuw indient.')
                ->visible(fn (Zaak $record): bool => $record->form_state_snapshot !== null && ! $record->isVooraankondiging())
                ->action(function (Zaak $record) {
                    $this->redirect(EventFormDraftsPage::getUrl([
                        'tenant' => Filament::getTenant(),
                        'prefill_from_zaak' => $record->id,
                    ]));
                }),
            // Convert a vooraankondiging into the definitive aanvraag
            // (issue #10). Same prefill path; EventFormDraftsPage detects
            // that the source is a vooraankondiging, flips the form to the
            // regular aanvraag flow and presets the link fields so the
            // zaaknummer is carried over into a locked field. Disappears
            // once a definitive aanvraag is linked — a vooraankondiging
            // is converted at most once.
            Action::make('convert_vooraankondiging')
                ->label('Definitieve aanvraag indienen')
                ->icon('heroicon-o-arrow-right-circle')
                ->tooltip('Start de definitieve aanvraag voor dit evenement. De gegevens uit uw vooraankondiging zijn vooraf ingevuld en het zaaknummer van de vooraankondiging wordt automatisch meegenomen.')
                ->visible(fn (Zaak $record): bool => $record->form_state_snapshot !== null && $record->isVooraankondiging() && $record->opgevolgdDoor()->doesntExist())
                ->action(function (Zaak $record) {
                    $this->redirect(EventFormDraftsPage::getUrl([
                        'tenant' => Filament::getTenant(),
                        'prefill_from_zaak' => $record->id,
                    ]));
                }),
            // Start the second aanvraag for the other municipality of the route
            // (issue #9). A route that starts in one municipality and ends in
            // another needs a permit from both, and that second permit is a
            // full aanvraag rather than a doorkomst deelzaak, so it is the
            // organiser who starts it: only they can answer that
            // municipality's own questions and run its risicoscan. Which of
            // the two this aanvraag covers does not matter; the offer points
            // at the other one either way. Same prefill path as the two
            // actions above, with an explicit marker so the generic repeat
            // action above keeps doing what its own tooltip promises. The
            // marker only switches the conversion on -- whether it is allowed
            // stays RouteGrensgemeenteAanvraag's answer, on both ends.
            Action::make('start_route_grensgemeente_aanvraag')
                ->label('Aanvraag voor de andere gemeente starten')
                ->icon('heroicon-o-map-pin')
                // Filament renders a tooltip as a plain-text attribute value
                // and escapes it itself, so the municipality name goes in
                // unescaped here while the HTML blocks in the form run it
                // through e(). Same value, different kind of sink.
                ->tooltip(function (Zaak $record): string {
                    $grensGemeente = RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($record);

                    if ($grensGemeente === null) {
                        return 'Start de tweede aanvraag voor de andere gemeente op uw route, met de gegevens van deze aanvraag alvast ingevuld.';
                    }

                    return sprintf(
                        'Uw route %s in de gemeente %s, en die gemeente moet uw evenement ook beoordelen. Start hier de tweede aanvraag voor die gemeente, met de gegevens van deze aanvraag alvast ingevuld. U vult alleen opnieuw in wat per gemeente verschilt.',
                        $grensGemeente['kant'] === RouteGrensgemeenteAanvraag::KANT_EIND ? 'eindigt' : 'start',
                        $grensGemeente['name'],
                    );
                })
                ->visible(fn (Zaak $record): bool => RouteGrensgemeenteAanvraag::isOfferedFor($record))
                ->action(function (Zaak $record) {
                    $this->redirect(EventFormDraftsPage::getUrl([
                        'tenant' => Filament::getTenant(),
                        'prefill_from_zaak' => $record->id,
                        'conversie' => EventFormDraftsPage::CONVERSIE_ROUTE_GRENSGEMEENTE,
                    ]));
                }),
            Action::make('withdraw')
                ->tooltip(__('Wanneer u een aanvraag intrekt, wordt deze niet verder in behandeling genomen. De behandelaar ontvangt hiervan een melding. Het is niet mogelijk om het intrekken ongedaan te maken.'))
                ->label('Aanvraag intrekken')
                ->color('danger')
                ->requiresConfirmation()
                // The button is hidden as soon as the zaak is marked as being
                // processed, like the finish button: the live read of the
                // zaaksysteem only shows the resultaat once the queued chain
                // has written it.
                ->visible(fn (Zaak $record): bool => $record->organiserCanWithdraw() && ! $record->isClosed() && ($record->openzaak && ! $record->openzaak->resultaat) && $record->intrekkenResultaatType !== null)
                ->action(function (Zaak $record, Action $action) {
                    // A second tab or a second request could otherwise start
                    // another chain for the same zaak before this one marked it.
                    $refusal = FinishZaak::start($record, function () use ($record) {
                        /** @var OrganiserUser $user */
                        $user = auth()->user();
                        $finishZaakObject = new FinishZaakObject(
                            zaak: $record,
                            user: $user,
                            resultaattype: $record->intrekkenResultaatType['url'],
                            besluittype: null,
                            datum_besluit: null,
                            ingangsdatum: now()->format('Y-m-d'),
                            vervaldatum: null,
                            result_toelichting: __('Ingetrokken door organisator via de applicatie.'),
                            message_title: __('Aanvraag :id ingetrokken', ['id' => $record->public_id]),
                            message_content: __('De aanvraag met referentie :id is ingetrokken door de organisator.', ['id' => $record->public_id]),
                        );

                        Bus::chain([
                            new AddResultaatZGW($finishZaakObject),
                            new AddFinalStatusZGW($finishZaakObject),
                            function () use ($record, $finishZaakObject) {
                                foreach ($record->organisation->users as $recipient) {
                                    /** @var MunicipalityUser $recipient */
                                    $recipient->notify(new Result(
                                        zaak: $record,
                                        tenant: $record->organisation,
                                        title: $finishZaakObject->message_title,
                                        message: $finishZaakObject->message_content,
                                    ));
                                }

                                if ($record->handled_status_set_by_user_id) {
                                    /** @var MunicipalityUser $recipient */
                                    $recipient = $record->handledStatusSetByUser;
                                    $recipient->notify(new Result(
                                        zaak: $record,
                                        tenant: $record->municipality,
                                        title: $finishZaakObject->message_title,
                                        message: $finishZaakObject->message_content,
                                    ));
                                } else {
                                    foreach ($record->municipality->allReviewerUsers as $recipient) {
                                        /** @var MunicipalityUser $recipient */
                                        $recipient->notify(new Result(
                                            zaak: $record,
                                            tenant: $record->municipality,
                                            title: $finishZaakObject->message_title,
                                            message: $finishZaakObject->message_content,
                                        ));
                                    }
                                }
                            },
                        ])->dispatch();

                        /** @disregard */
                        $record->reference_data = new ZaakReferenceData(...array_merge($record->reference_data->toArray(), ['resultaat' => __('wordt momenteel verwerkt...')])); // @phpstan-ignore assign.propertyReadOnly

                        $record->save();
                        $record->clearZgwCache();
                    });

                    if ($refusal !== null) {
                        Notification::make()
                            ->warning()
                            ->title(match ($refusal) {
                                FinishZaakRefusal::InProgress => __('Uw aanvraag wordt al ingetrokken'),
                                FinishZaakRefusal::AlreadyClosed => __('Deze aanvraag is al afgehandeld'),
                            })
                            ->body(__('Er is niets opnieuw verstuurd.'))
                            ->send();

                        $action->cancel();
                    }

                    Notification::make()
                        ->success()
                        ->title('De aanvraag is ingetrokken')
                        ->body('De behandelaar is op de hoogte gebracht van het intrekken van deze aanvraag.')
                        ->send();

                }),
        ];
    }
}
