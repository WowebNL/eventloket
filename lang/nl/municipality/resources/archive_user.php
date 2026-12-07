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
                        'already_invited' => 'Dit e-mailadres is al uitgenodigd.',
                        'already_archive_user' => 'Dit account heeft al een archiefrecht in deze gemeente.',
                        'not_a_municipality_account' => 'Dit e-mailadres hoort bij een account dat niet bij een gemeente kan horen.',
                        'deleted_account' => 'Dit e-mailadres hoort bij een verwijderd account.',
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
];
