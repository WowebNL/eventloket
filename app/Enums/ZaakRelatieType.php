<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Types a row in `zaak_relaties`. Every type fixes its own reading
 * direction as a sentence: `zaak_id` (subject) performs the type (verb)
 * on `gerelateerde_zaak_id` (object). A new type must document that
 * direction (or explicit symmetry), its write location and its read
 * location in the UI before it is introduced — otherwise this generic
 * table grows the exact wild growth it is meant to prevent.
 */
enum ZaakRelatieType: string
{
    /**
     * The definitive aanvraag (`zaak_id`) replaces the vooraankondiging
     * (`gerelateerde_zaak_id`). Written on submit of an aanvraag that
     * was linked to a vooraankondiging; read on both zaak screens and
     * by the calendar filter that hides the replaced vooraankondiging.
     */
    case VervangtVooraankondiging = 'vervangt_vooraankondiging';

    /**
     * The aanvraag the organiser submitted second (`zaak_id`) continues
     * the one they submitted first (`gerelateerde_zaak_id`), for the same
     * route event. A route whose start and end municipality differ needs
     * a permit from both, so the second one is a full aanvraag of its own
     * instead of a doorkomst deelzaak: both stay open, each with its own
     * municipality and its own handler. Which of the two boundary
     * municipalities came first is the organiser's choice and does not
     * change the direction: first submitted is always the object.
     *
     * Written on submit of the second aanvraag, which the organiser
     * starts from the first one; read on both zaak screens, by the
     * action that offers the second aanvraag (offered at most once per
     * aanvraag, and never on an aanvraag that is itself a follow-up) and
     * by the doorkomst job, which counts the two as one event when it
     * decides which municipalities already have a deelzaak.
     */
    case VervolgtRouteAanvraag = 'vervolgt_route_aanvraag';
}
