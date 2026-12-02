<?php
/**
 * Contenu d'exemple du modèle « Scène » : textes NEUTRES et INSTRUCTIFS, ajoutés au brouillon d'un site
 * par ak_site_add_suggested_sections() (sans rien écraser). Aucun chiffre, nom, date, témoignage ni
 * partenaire inventé : les sections chiffres, équipe, galerie, témoignages et partenaires restent vides
 * (donc non affichées) tant que l'association ne les remplit pas.
 */
return [
    'hero' => [
        'kicker' => 'Votre discipline · votre territoire',
        'subtitle' => 'Résumez votre projet artistique en une ou deux phrases : ce que vous créez, pour qui et où.',
    ],
    'sections' => [
        [
            'type' => 'presentation',
            'title' => 'Notre projet',
            'intro' => '',
            'visible' => true,
            'text' => 'Présentez ici votre projet artistique ou culturel : votre démarche, vos disciplines et ce qui vous anime.

Précisez où l’on peut vous voir et comment le public peut participer.',
            'image_id' => null,
            'points' => [],
        ],
        [
            'type' => 'evenements',
            'title' => 'Prochains événements',
            'intro' => '',
            'visible' => true,
            'limit' => 6,
        ],
        [
            'type' => 'galerie',
            'title' => 'En images',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'activites',
            'title' => 'Ce que nous proposons',
            'intro' => 'Présentez chacune de vos activités dans une carte.',
            'visible' => true,
            'items' => [
                [
                    'title' => 'Nom de l’activité (ex. : spectacles, ateliers)',
                    'text' => 'Décrivez-la en deux ou trois phrases et ajoutez une photo.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
                [
                    'title' => 'Deuxième activité',
                    'text' => 'Ajoutez ou retirez des cartes selon vos besoins.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
            ],
        ],
        [
            'type' => 'temoignages',
            'title' => 'Ils en parlent',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'equipe',
            'title' => 'L’équipe',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'partenaires',
            'title' => 'Nos partenaires',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'adhesion',
            'title' => 'Adhérer',
            'intro' => '',
            'visible' => true,
            'campaign_id' => null,
            'text' => '',
        ],
        [
            'type' => 'don',
            'title' => 'Faire un don',
            'intro' => '',
            'visible' => true,
            'campaign_id' => null,
            'text' => '',
        ],
        [
            'type' => 'faq',
            'title' => 'Questions fréquentes',
            'intro' => 'Répondez ici aux questions que l’on vous pose le plus souvent.',
            'visible' => true,
            'items' => [
                [
                    'q' => 'Écrivez ici une question fréquente',
                    'a' => 'Rédigez la réponse en quelques phrases claires. Ajoutez ou retirez des questions selon vos besoins.',
                ],
            ],
        ],
        [
            'type' => 'contact',
            'title' => 'Nous contacter',
            'intro' => '',
            'visible' => true,
            'email' => '',
            'phone' => '',
            'adresse' => '',
            'map' => true,
        ],
    ],
];
