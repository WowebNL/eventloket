<?php

return [

    'label' => 'Koppelingenlogregel',
    'plural_label' => 'Koppelingenlogboek',

    'columns' => [
        'created_at' => ['label' => 'Tijdstip'],
        'integration' => ['label' => 'Koppeling'],
        'method' => ['label' => 'Methode'],
        'host' => ['label' => 'Host'],
        'path' => ['label' => 'Pad', 'placeholder' => 'Niet bewaard'],
        'status_code' => ['label' => 'Status', 'connection_failed' => 'Geen verbinding'],
        'duration_ms' => ['label' => 'Duur'],
        'user' => ['label' => 'Gebruiker'],
        'municipality' => ['label' => 'Gemeente'],
    ],

    'filters' => [
        'integration' => ['label' => 'Koppeling'],
        'failed' => ['label' => 'Alleen mislukte aanvragen'],
        'connection_failed' => ['label' => 'Verbindingsfout'],
        'municipality' => ['label' => 'Gemeente'],
    ],

];
