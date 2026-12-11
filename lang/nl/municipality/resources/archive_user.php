<?php

return [
    'label' => 'Archiefgebruiker',
    'plural_label' => 'Archiefgebruikers',

    'columns' => [
        'name' => [
            'label' => 'Naam',
        ],
        'role' => [
            'label' => 'Rol',
            'without_right' => 'Geen archiefrecht in deze gemeente',
        ],
        'archive_role' => [
            'label' => 'Archiefrecht',
            'none' => 'Geen',
            'notification' => 'Archiefrecht gewijzigd',
        ],
    ],

    'actions' => [
        'invite' => [
            'form' => [
                'name' => [
                    'label' => 'Naam',
                ],
                'email' => [
                    'label' => 'E-mailadres',
                    'validation' => [
                        'already_invited' => 'Dit e-mailadres is al uitgenodigd. Onder Openstaande uitnodigingen kun je de uitnodiging opnieuw versturen of intrekken.',
                        'already_invited_elsewhere' => 'Dit e-mailadres heeft al een openstaande uitnodiging voor een andere rol of gemeente. Een nieuwe uitnodiging kan pas als die is geaccepteerd, ingetrokken of verlopen.',
                        'already_archive_user' => 'Dit account heeft al een archiefrecht in deze gemeente.',
                        'not_a_municipality_account' => 'Dit e-mailadres hoort bij een account dat niet bij een gemeente kan horen.',
                        'deleted_account' => 'Dit e-mailadres hoort bij een verwijderd account.',
                        'koppeling_beheerder' => 'Dit e-mailadres hoort bij een koppeling beheerder. Een koppeling beheerder kan geen archiefrecht krijgen. Nodig daarvoor een apart account uit, dat de rol Archiefmedewerker krijgt.',
                        'other_municipality' => 'Dit e-mailadres hoort bij een account van een andere gemeente. Met een archiefrecht zou dat account ook zijn eigen rol in deze gemeente krijgen. Voeg het account eerst toe aan deze gemeente, of nodig een apart account uit.',
                    ],
                ],
                'role' => [
                    'label' => 'Archiefrecht',
                ],
            ],
            'notification' => [
                'title' => 'Uitnodiging verstuurd',
            ],
        ],
        'group' => [
            'tooltip' => 'Meer acties',
        ],
        'grant' => [
            'label' => 'Archiefrecht geven',
            'submit' => 'Archiefrecht geven',
            'notification' => 'Archiefrecht gegeven',
        ],
        'change_role' => [
            'label' => 'Andere rol geven',
            'description' => 'Het account krijgt een andere rol in deze gemeente, bijvoorbeeld behandelaar, en staat daarna bij de behandelaars of beheerders. Een archiefrecht blijft behouden.',
            'submit' => 'Rol wijzigen',
            'other_municipality' => 'Dit account hoort ook bij een andere gemeente. Een rol geldt in alle gemeenten van het account, dus die kan hier niet worden gewijzigd.',
            'notification' => 'Rol gewijzigd',
        ],
        'revoke' => [
            'label' => 'Archiefrecht intrekken',
            'label_without_right' => 'Uit gemeente verwijderen',
            'description' => 'De gebruiker verliest het archiefrecht in deze gemeente. De eigen rol, zoals behandelaar, blijft behouden.',
            'description_archivist' => 'Een archiefmedewerker heeft geen andere rol in deze gemeente en wordt daarom van de gemeente losgekoppeld. Het account staat daarna niet meer in de lijsten van deze gemeente en kan alleen met een nieuwe uitnodiging terugkomen. Moet deze persoon in de gemeente blijven met een andere functie, gebruik dan eerst Andere rol geven.',
            'notification' => 'Archiefrecht ingetrokken',
            'notification_without_right' => 'Uit gemeente verwijderd',
        ],
    ],

    'widgets' => [
        'pending_invites' => [
            'heading' => 'Openstaande archiefuitnodigingen',
            'label' => 'archiefuitnodiging',
            'plural_label' => 'archiefuitnodigingen',
            'columns' => [
                'name' => [
                    'label' => 'Naam',
                ],
                'email' => [
                    'label' => 'E-mailadres',
                ],
                'archive_role' => [
                    'label' => 'Archiefrecht',
                ],
                'created_at' => [
                    'label' => 'Verstuurd op',
                ],
            ],
            'actions' => [
                'resend' => [
                    'label' => 'Opnieuw versturen',
                    'description' => 'De uitnodiging wordt opnieuw gemaild en is daarna weer de volledige termijn geldig.',
                    'notification' => 'Uitnodiging opnieuw verstuurd',
                ],
                'revoke' => [
                    'label' => 'Intrekken',
                    'description' => 'De uitnodiging vervalt voor deze gemeente. De link in de e-mail werkt daarna niet meer voor deze gemeente.',
                    'notification' => 'Uitnodiging ingetrokken',
                ],
            ],
        ],
    ],
];
