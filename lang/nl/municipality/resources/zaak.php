<?php

return [
    'label' => 'Zaak',
    'plural_label' => 'Zaken',

    'columns' => [
        'naam_evenement' => [
            'label' => 'Naam evenement',
        ],
        'public_id' => [
            'label' => 'Identificatie',
        ],
        'status' => [
            'label' => 'Status',
        ],
        'registratiedatum' => [
            'label' => 'Registratiedatum',
        ],
        'zaaktype' => [
            'label' => 'Zaaktype',
        ],
        'risico_classificatie' => [
            'label' => 'Risicoclassificatie',
        ],
        'organisator' => [
            'label' => 'Organisator',
        ],
        'organisation' => [
            'label' => 'Organisatie',
        ],
        'naam_organisatie' => [
            'label' => 'Naam organisatie',
        ],
        'adres_evenement' => [
            'label' => 'Adres van het evenement',
        ],
        'kvk_nummer_organisatie' => [
            'label' => 'KVK-nummer van de organisatie',
        ],
        'uiterlijkeEinddatumAfdoening' => [
            'label' => 'Uiterlijke einddatum afdoening',
        ],
        'resultaat' => [
            'label' => 'Resultaat',
        ],
        'besluit' => [
            'label' => 'Besluit',
        ],
    ],
    'header_actions' => [
        'claim_zaak' => [
            'label' => 'Zaak oppakken',
            'confirmation' => [
                'title' => 'Zaak oppakken',
                'description' => 'U wordt behandelaar van deze zaak. Weet u het zeker?',
            ],
            'notification' => [
                'claimed' => 'U bent nu behandelaar van deze zaak',
                'already_assigned' => 'Deze zaak is inmiddels al aan een behandelaar toegewezen',
            ],
        ],
        'release_zaak' => [
            'label' => 'Zaak vrijgeven',
            'confirmation' => [
                'title' => 'Zaak vrijgeven',
                'description' => 'U wordt verwijderd als behandelaar en de zaak komt terug in de werkvoorraad. De coördinatoren worden geïnformeerd.',
            ],
            'notification' => [
                'released' => 'Zaak vrijgegeven',
            ],
        ],
        'assign_reviewer' => [
            'label' => 'Behandelaar toewijzen',
            'label_change' => 'Behandelaar wijzigen',
            'form' => [
                'reviewer' => [
                    'label' => 'Behandelaar',
                    'placeholder' => 'Geen behandelaar (verwijder toewijzing)',
                ],
            ],
            'notification' => [
                'assigned' => 'Behandelaar toegewezen',
                'unassigned' => 'Behandelaar verwijderd',
            ],
        ],
        'finish_zaak' => [
            'label' => 'Zaak afronden',
            // Shown when a document selected as a mail attachment cannot be
            // downloaded. The zaak is deliberately not finished: an incomplete
            // set of attachments is invisible to both the handler and the
            // recipient, so the handler decides what happens instead.
            'unretrievable_attachments' => [
                'title' => 'Zaak niet afgerond',
                'intro' => 'Deze bestanden konden zojuist niet worden opgehaald, dus de e-mail zou onvolledig bij de organisator aankomen:',
                'outro' => 'Er is niets verstuurd en de zaak is niet afgerond. Probeer het later opnieuw of kies andere bijlagen.',
            ],
            // Shown when the zaak was finished or withdrawn from another tab or
            // request after this page was loaded. Nothing is started twice.
            'refused' => [
                'in_progress' => [
                    'title' => 'Deze zaak wordt al afgerond',
                    'body' => 'De zaak wordt op dit moment al afgerond of ingetrokken. Er is niets opnieuw verstuurd.',
                ],
                'already_closed' => [
                    'title' => 'Deze zaak is al afgerond',
                    'body' => 'De zaak is inmiddels afgerond of ingetrokken. Er is niets opnieuw verstuurd.',
                ],
            ],
            'steps' => [
                'result' => [
                    'label' => 'Resultaat',
                    'schema' => [
                        'result_type' => [
                            'label' => 'Resultaattype',
                        ],
                        'result_has_besluit' => [
                            'label' => 'Bevat besluit',
                            'helper_text' => 'Geeft aan of het geselecteerde resultaattype een besluit vereist.',
                        ],
                        'result_toelichting' => [
                            'label' => 'Toelichting op het resultaat',
                            'helper_text' => 'De toelichting wordt opgeslagen bij het resultaat en gedeeld met de betrokkenen.',
                        ],
                        'besluit_type' => [
                            'label' => 'Type besluit',
                        ],
                        'datum_besluit' => [
                            'label' => 'De beslisdatum (AWB) van het besluit',
                        ],
                        'besluit_documenten' => [
                            'label' => 'Document(en) die geregistreerd worden bij het besluit',
                            'helper_text' => 'Wanneer de optie lijst leeg is heb je waarschijnlijk nog geen document met het type besluit toegevoegd aan de zaak. Voeg eerst een document toe met het juiste type voordat je de zaak afrondt.',
                        ],
                        'besluit_toelichting' => [
                            'label' => 'Toelichting bij het besluit',
                            'helper_text' => 'De toelichting wordt opgeslagen bij het besluit en gedeeld met de betrokkenen.',
                        ],
                        'ingangsdatum' => [
                            'label' => 'Ingangsdatum van de werkingsperiode van het besluit',
                        ],
                        'vervaldatum' => [
                            'label' => 'Datum waarop de werkingsperiode van het besluit eindigt',
                        ],
                        'message_title' => [
                            'label' => 'Titel van het bericht',
                        ],
                        'message_content' => [
                            'label' => 'Inhoud van het bericht',
                        ],
                        'message_documenten' => [
                            'label' => 'Document(en) die toegevoegd worden bij het bericht',
                            'helper_text' => 'Voeg minimaal het besluit toe aan het bericht.',
                        ],
                        'submit' => [
                            'label' => 'Zaak afronden',
                        ],
                    ],
                ],
            ],
        ],
    ],
    'infolist' => [
        'sections' => [
            'information' => [
                'label' => 'Informatie',
                'description' => 'Informatie over de zaak',
            ],
            'actions' => [
                'label' => 'Acties',
                'description' => 'Voer wijzigingen uit binnen de zaak',
                'reviewer_user' => [
                    'label' => 'Behandelaar',
                    'placeholder' => 'Niet toegewezen',
                ],
                'handled_status_set_by' => [
                    'label' => 'Door :user',
                ],
                'actions' => [
                    'edit_risico_classificatie' => [
                        'label' => 'Wijzigen',
                        'fields' => [
                            'risico_classificatie' => [
                                'label' => 'Risicoclassificatie',
                            ],
                            'risico_classificatie_toelichting' => [
                                'label' => 'Toelichting risicoclassificatie',
                                'helper_text' => 'Beargumenteer waarom je de risico classificatie wijzigt.',
                            ],
                        ],
                    ],
                    'edit_status' => [
                        'label' => 'Wijzigen',
                    ],
                    'edit_intern_zaaknummer' => [
                        'label' => 'Wijzigen',
                        'placeholder' => 'Niet ingesteld',
                        'fields' => [
                            'intern_zaaknummer' => [
                                'label' => 'Intern zaaknummer',
                            ],
                        ],
                        'notifications' => [
                            'saved_locally' => [
                                'title' => 'Intern zaaknummer is opgeslagen in Eventloket',
                                'body' => 'Het zaaksysteem kent geen eigenschap voor het interne zaaknummer, dus daar is niets weggeschreven.',
                            ],
                        ],
                    ],
                    'delete_intern_zaaknummer' => [
                        'label' => 'Verwijderen',
                    ],
                ],
            ],
        ],
        'tabs' => [
            'decisions' => [
                'label' => 'Besluiten',
            ],
            'documents' => [
                'label' => 'Bestanden',
            ],
            'messages' => [
                'label' => 'Organisatievragen',
            ],
            'advice_requests' => [
                'label' => 'Adviesvragen',
            ],
            'locations' => [
                'label' => 'Locaties',
                'information' => [
                    'label' => 'Informatie',
                    'address' => [
                        'label' => 'Adres',
                    ],
                    'location_name' => [
                        'label' => 'Locatienaam',
                    ],
                    'locaties_evenement' => [
                        'label' => 'Locaties evenement',
                    ],
                ],
                'map' => [
                    'label' => 'Kaart',
                ],
            ],
            'related_cases' => [
                'label' => 'Gerelateerde zaken',
            ],
        ],
    ],
];
