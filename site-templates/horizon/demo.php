<?php
/**
 * Démonstration du modèle « Horizon » — utilisée UNIQUEMENT par la page de démonstration (site-demo.php),
 * sous le bandeau « Démonstration — contenu fictif ». Jamais écrite dans le site d'une association.
 * Tout est fictif : noms, chiffres, événements, témoignages et partenaires servent d'illustration.
 * Images : illustrations vectorielles originales embarquées (ids négatifs, /assets/sites/demo/).
 */
return [
    'org_name' => 'Votre association',
    'content' => [
        'v' => 2,
        'design' => [
            'template' => 'horizon',
            'palette' => 'sarcelle',
            'primary' => '#0F766E',
            'accent' => '#B45309',
            'font' => 'moderne',
            'logo_image_id' => null,
            'hide_logo' => false,
        ],
        'hero' => [
            'kicker' => 'Fédération régionale',
            'title' => 'Fédérer, accompagner, représenter.',
            'subtitle' => 'Nous réunissons les structures du territoire pour mutualiser les ressources, partager les bonnes pratiques et porter une voix commune auprès des institutions.',
            'image_id' => -1,
            'cta' => 'contact',
            'cta_label' => 'Nous contacter',
            'cta_url' => '',
            'cta2' => 'activites',
            'cta2_label' => 'Nos services',
        ],
        'sections' => [
            [
                'id' => 'presentation-1',
                'type' => 'presentation',
                'title' => 'Qui sommes-nous ?',
                'intro' => '',
                'visible' => true,
                'text' => 'Créée par et pour ses membres, notre fédération accompagne les structures dans leur développement et défend leurs intérêts auprès des pouvoirs publics.

Notre équipe met à leur disposition une expertise, des formations et des outils concrets pour gagner du temps et sécuriser leurs projets.',
                'image_id' => -2,
                'points' => ['Accompagnement sur mesure', 'Formations certifiantes', 'Veille juridique', 'Réseau de professionnels'],
            ],
            [
                'id' => 'activites-1',
                'type' => 'activites',
                'title' => 'Nos services',
                'intro' => 'Des réponses concrètes aux besoins des structures adhérentes.',
                'visible' => true,
                'items' => [
                    [
                        'title' => 'Accompagnement',
                        'text' => 'Diagnostic, conseil et suivi des projets par un interlocuteur dédié.',
                        'image_id' => -3,
                        'link' => '',
                        'link_label' => '',
                    ],
                    [
                        'title' => 'Formation',
                        'text' => 'Un catalogue de sessions pour les dirigeants, salariés et bénévoles.',
                        'image_id' => -4,
                        'link' => '',
                        'link_label' => '',
                    ],
                    [
                        'title' => 'Ressources',
                        'text' => 'Modèles de documents, guides pratiques et veille réglementaire.',
                        'image_id' => -5,
                        'link' => '',
                        'link_label' => '',
                    ],
                    [
                        'title' => 'Représentation',
                        'text' => 'Une voix collective auprès des collectivités et des institutions.',
                        'image_id' => -6,
                        'link' => '',
                        'link_label' => '',
                    ],
                ],
            ],
            [
                'id' => 'chiffres-1',
                'type' => 'chiffres',
                'title' => 'Repères',
                'intro' => '',
                'visible' => true,
                'items' => [
                    ['value' => '120', 'label' => 'structures adhérentes'],
                    ['value' => '18', 'label' => 'formations par an'],
                    ['value' => '4', 'label' => 'départements couverts'],
                    ['value' => '95 %', 'label' => 'de membres satisfaits'],
                ],
            ],
            [
                'id' => 'equipe-1',
                'type' => 'equipe',
                'title' => 'Conseil d’administration',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'name' => 'Hélène',
                        'role' => 'Présidente',
                        'text' => '',
                        'image_id' => null,
                    ],
                    [
                        'name' => 'Olivier',
                        'role' => 'Vice-président',
                        'text' => '',
                        'image_id' => null,
                    ],
                    [
                        'name' => 'Fatou',
                        'role' => 'Trésorière',
                        'text' => '',
                        'image_id' => null,
                    ],
                    [
                        'name' => 'Bruno',
                        'role' => 'Secrétaire général',
                        'text' => '',
                        'image_id' => null,
                    ],
                ],
            ],
            [
                'id' => 'evenements-1',
                'type' => 'evenements',
                'title' => 'Agenda',
                'intro' => '',
                'visible' => true,
                'limit' => 4,
            ],
            [
                'id' => 'partenaires-1',
                'type' => 'partenaires',
                'title' => 'Partenaires',
                'intro' => '',
                'visible' => true,
                'items' => [
                    ['name' => 'Région', 'image_id' => null, 'url' => ''],
                    ['name' => 'Département', 'image_id' => null, 'url' => ''],
                    ['name' => 'Chambre consulaire', 'image_id' => null, 'url' => ''],
                    ['name' => 'Réseau national', 'image_id' => null, 'url' => ''],
                    ['name' => 'Fondation partenaire', 'image_id' => null, 'url' => ''],
                    ['name' => 'Organisme de formation', 'image_id' => null, 'url' => ''],
                ],
            ],
            [
                'id' => 'adhesion-1',
                'type' => 'adhesion',
                'title' => 'Adhérer au réseau',
                'intro' => '',
                'visible' => true,
                'campaign_id' => null,
                'text' => 'Rejoignez un réseau de structures engagées et bénéficiez de l’ensemble de nos services.',
            ],
            [
                'id' => 'faq-1',
                'type' => 'faq',
                'title' => 'Questions fréquentes',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'q' => 'Qui peut adhérer ?',
                        'a' => 'Toute structure dont le siège est situé sur le territoire et qui partage les valeurs de notre charte.',
                    ],
                    [
                        'q' => 'Quel est le montant de la cotisation ?',
                        'a' => 'La cotisation dépend de la taille de la structure. Le détail est présenté sur la page d’adhésion en ligne.',
                    ],
                    [
                        'q' => 'Comment s’inscrire à une formation ?',
                        'a' => 'Les sessions sont annoncées dans l’agenda. Contactez-nous pour réserver une place.',
                    ],
                ],
            ],
            [
                'id' => 'contact-1',
                'type' => 'contact',
                'title' => 'Contact',
                'intro' => '',
                'visible' => true,
                'email' => 'contact@example.org',
                'phone' => '01 23 45 67 89',
                'adresse' => '12 rue de l’Exemple
00000 Votre-Ville',
                'map' => true,
            ],
        ],
        'reseaux' => [
            'facebook' => 'https://www.facebook.com/',
            'instagram' => 'https://www.instagram.com/',
            'youtube' => 'https://www.youtube.com/',
        ],
        'legal' => ['directeur_publication' => '', 'email_contact' => ''],
        'seo' => ['title' => '', 'description' => ''],
    ],
    'images' => [
        -1 => ['path' => '/assets/sites/demo/horizon-hero.svg', 'width' => 1600, 'height' => 900, 'alt' => 'Horizon et lignes architecturales, illustration'],
        -2 => ['path' => '/assets/sites/demo/horizon-c.svg', 'width' => 800, 'height' => 600, 'alt' => 'Graphique de progression, illustration'],
        -3 => ['path' => '/assets/sites/demo/horizon-b.svg', 'width' => 800, 'height' => 600, 'alt' => 'Réunion de travail vue de dessus, illustration'],
        -4 => ['path' => '/assets/sites/demo/horizon-f.svg', 'width' => 800, 'height' => 600, 'alt' => 'Session de formation devant un écran, illustration'],
        -5 => ['path' => '/assets/sites/demo/horizon-d.svg', 'width' => 800, 'height' => 600, 'alt' => 'Documents validés, illustration'],
        -6 => ['path' => '/assets/sites/demo/horizon-e.svg', 'width' => 800, 'height' => 600, 'alt' => 'Réseau de structures reliées, illustration'],
    ],
    'events' => [
        [
            'title' => 'Matinale d’information des adhérents',
            'days' => 10,
            'time' => '09:00',
            'location' => 'Siège de la fédération',
        ],
        [
            'title' => 'Formation : piloter son budget',
            'days' => 19,
            'time' => '09:30',
            'location' => 'Centre de formation',
        ],
        [
            'title' => 'Rencontre avec les élus du territoire',
            'days' => 33,
            'time' => '18:00',
            'location' => 'Hôtel de ville',
        ],
        [
            'title' => 'Assemblée générale annuelle',
            'days' => 48,
            'time' => '14:00',
            'location' => 'Siège de la fédération',
        ],
    ],
    'campaigns' => [
        'adhesion' => ['name' => 'Cotisation annuelle', 'description' => 'Adhésion au réseau.'],
        'don' => ['name' => 'Soutenir le réseau', 'description' => 'Soutenez nos actions.'],
    ],
];
