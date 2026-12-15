<?php

// Texts for finishing a zaak (behandelaar) and withdrawing an aanvraag
// (organisator): the message right after the start, the database
// notification once the chain is done or has failed, and the warnings when
// the start is refused.

return [
    'finish' => [
        'started' => [
            'title' => 'De afronding wordt verwerkt',
            'body' => 'U krijgt een melding als die klaar is.',
        ],
        'succeeded' => [
            'title' => 'Zaak :zaak is afgerond',
            'body' => 'Het resultaat en de eindstatus staan in het zaaksysteem en de organisator heeft het bericht gekregen.',
        ],
        'failed' => [
            'title' => 'Afronden van zaak :zaak is niet gelukt',
            'reopened' => 'De zaak is opnieuw ingelezen uit het zaaksysteem en staat weer open. U kunt hem opnieuw afronden.',
            'closed' => 'De zaak is in het zaaksysteem wel afgesloten, maar het bericht aan de organisator is mogelijk niet verstuurd. Controleer de berichten bij de zaak.',
            'half_closed' => 'De zaak heeft in het zaaksysteem een resultaat, maar is daar nog niet afgesloten. Neem contact op met een beheerder.',
            'unread' => 'De zaak kon niet opnieuw worden ingelezen uit het zaaksysteem. Neem contact op met een beheerder.',
        ],
        'refused' => [
            'in_progress' => [
                'title' => 'Deze zaak wordt al afgerond',
                'body' => 'De zaak wordt op dit moment al afgerond of ingetrokken. Er is niets opnieuw verstuurd.',
            ],
            'already_closed' => [
                'title' => 'Deze zaak is al afgerond',
                'body' => 'De zaak is inmiddels afgerond of ingetrokken. Er is niets opnieuw verstuurd.',
            ],
            'closed_in_zaaksysteem' => [
                'title' => 'Deze zaak is al afgehandeld in het zaaksysteem',
                'body' => 'Resultaat: :resultaat. Eventloket is bijgewerkt. Er is geen bericht aan de organisator verstuurd.',
                'body_not_updated' => 'Resultaat: :resultaat. Eventloket kon nog niet worden bijgewerkt. Er is geen bericht aan de organisator verstuurd.',
            ],
            'other_resultaat' => [
                'title' => 'Deze zaak heeft in het zaaksysteem al een ander resultaat',
                'body' => 'Resultaat in het zaaksysteem: :resultaat. Er is niets verstuurd. Neem contact op met een beheerder.',
            ],
            'unknown_resultaat' => 'onbekend',
        ],
    ],

    'withdraw' => [
        'started' => [
            'title' => 'Uw intrekking wordt verwerkt',
            'body' => 'U krijgt een melding als die klaar is. De behandelaar krijgt dan ook bericht.',
        ],
        'succeeded' => [
            'title' => 'Aanvraag :zaak is ingetrokken',
            'body' => 'De behandelaar is op de hoogte gebracht van het intrekken van deze aanvraag.',
        ],
        'failed' => [
            'title' => 'Intrekken van aanvraag :zaak is niet gelukt',
            'reopened' => 'De aanvraag staat weer open. U kunt hem opnieuw intrekken.',
            'closed' => 'De aanvraag is afgehandeld, maar de behandelaar heeft mogelijk geen bericht gekregen. Neem contact op met de gemeente.',
            'half_closed' => 'De aanvraag is nog niet helemaal afgehandeld. Neem contact op met de gemeente.',
            'unread' => 'De stand van de aanvraag kon niet worden opgehaald. Neem contact op met de gemeente.',
        ],
        'refused' => [
            'in_progress' => [
                'title' => 'Uw aanvraag wordt al ingetrokken',
                'body' => 'Er is niets opnieuw verstuurd.',
            ],
            'already_closed' => [
                'title' => 'Deze aanvraag is al afgehandeld',
                'body' => 'Er is niets opnieuw verstuurd.',
            ],
            'closed_in_zaaksysteem' => [
                'title' => 'Deze aanvraag is al afgehandeld',
                'body' => 'Resultaat: :resultaat. Er is niets verstuurd.',
                'body_not_updated' => 'Resultaat: :resultaat. Er is niets verstuurd.',
            ],
            'other_resultaat' => [
                'title' => 'Deze aanvraag is al afgehandeld',
                'body' => 'Resultaat: :resultaat. Er is niets verstuurd.',
            ],
            'unknown_resultaat' => 'onbekend',
        ],
    ],
];
