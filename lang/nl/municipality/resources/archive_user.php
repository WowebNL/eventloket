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
        'revoke' => [
            'label' => 'Archiefrecht intrekken',
            'description' => 'De gebruiker verliest het archiefrecht in deze gemeente. Een eigen rol, zoals behandelaar, blijft behouden. Een archiefmedewerker zonder andere rol wordt ook van de gemeente losgekoppeld.',
            'notification' => 'Archiefrecht ingetrokken',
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
