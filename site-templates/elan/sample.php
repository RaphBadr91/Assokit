<?php
/**
 * Contenu d'exemple du modèle « Élan » : textes NEUTRES et INSTRUCTIFS, ajoutés au brouillon d'un site
 * par ak_site_add_suggested_sections() (sans rien écraser). Aucun chiffre, nom, date, témoignage ni
 * partenaire inventé : les sections chiffres, équipe, galerie, témoignages et partenaires restent vides
 * (donc non affichées) tant que l'association ne les remplit pas.
 */
return [
    'hero' => [
        'kicker' => 'Votre sport · votre ville',
        'subtitle' => 'Résumez votre club en une ou deux phrases : la discipline, les publics accueillis et ce qui vous rend unique.',
    ],
    'sections' => [
        [
            'type' => 'presentation',
            'title' => 'Le club',
            'intro' => '',
            'visible' => true,
            'text' => 'Présentez ici votre club en quelques phrases : son histoire, ses valeurs et l’esprit dans lequel vous pratiquez.

Dites aussi à qui il s’adresse (enfants, adultes, loisir, compétition) et comment faire un premier essai.',
            'image_id' => null,
            'points' => [],
        ],
        [
            'type' => 'activites',
            'title' => 'Nos disciplines',
            'intro' => 'Présentez chaque discipline ou groupe dans une carte.',
            'visible' => true,
            'items' => [
                [
                    'title' => 'Nom de la discipline ou du groupe',
                    'text' => 'Décrivez en deux ou trois phrases le public, le niveau et le déroulement des séances.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
                [
                    'title' => 'Deuxième discipline ou groupe',
                    'text' => 'Ajoutez une photo pour rendre la carte plus vivante.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
            ],
        ],
        [
            'type' => 'chiffres',
            'title' => 'Chiffres clés',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'horaires',
            'title' => 'Planning des entraînements',
            'intro' => 'Une ligne par créneau : le groupe, les jours, les heures et le lieu.',
            'visible' => true,
            'items' => [
                [
                    'label' => 'Nom du groupe',
                    'jours' => 'Jour(s)',
                    'heures' => 'Heure de début – heure de fin',
                    'lieu' => 'Lieu',
                ],
            ],
        ],
        [
            'type' => 'evenements',
            'title' => 'Prochains événements',
            'intro' => '',
            'visible' => true,
            'limit' => 6,
        ],
        [
            'type' => 'equipe',
            'title' => 'L’équipe',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'galerie',
            'title' => 'En images',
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
