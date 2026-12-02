<?php
/**
 * Contenu d'exemple du modèle « Éveil » : textes NEUTRES et INSTRUCTIFS, ajoutés au brouillon d'un site
 * par ak_site_add_suggested_sections() (sans rien écraser). Aucun chiffre, nom, date, témoignage ni
 * partenaire inventé : les sections chiffres, équipe, galerie, témoignages et partenaires restent vides
 * (donc non affichées) tant que l'association ne les remplit pas.
 */
return [
    'hero' => [
        'kicker' => 'Votre public · votre ville',
        'subtitle' => 'Résumez votre structure en une ou deux phrases : les âges accueillis, les activités proposées et l’esprit de votre équipe.',
    ],
    'sections' => [
        [
            'type' => 'presentation',
            'title' => 'Qui sommes-nous ?',
            'intro' => '',
            'visible' => true,
            'text' => 'Présentez ici votre structure : son projet éducatif, les âges accueillis et la façon dont vous travaillez avec les familles.

Précisez ce qui rassure les parents : encadrement, sécurité, petits groupes.',
            'image_id' => null,
            'points' => [],
        ],
        [
            'type' => 'activites',
            'title' => 'Nos ateliers',
            'intro' => 'Présentez chaque atelier ou activité dans une carte.',
            'visible' => true,
            'items' => [
                [
                    'title' => 'Nom de l’atelier',
                    'text' => 'Décrivez-le en deux ou trois phrases : âge, déroulement et ce que les enfants y apprennent.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
                [
                    'title' => 'Deuxième atelier',
                    'text' => 'Ajoutez une photo pour donner envie.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
            ],
        ],
        [
            'type' => 'horaires',
            'title' => 'Horaires d’accueil',
            'intro' => 'Une ligne par accueil ou atelier : les jours, les heures et le lieu.',
            'visible' => true,
            'items' => [
                [
                    'label' => 'Nom de l’accueil ou de l’atelier',
                    'jours' => 'Jour(s)',
                    'heures' => 'Heure de début – heure de fin',
                    'lieu' => 'Lieu',
                ],
            ],
        ],
        [
            'type' => 'lieux',
            'title' => 'Où nous trouver',
            'intro' => '',
            'visible' => true,
            'items' => [],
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
            'type' => 'temoignages',
            'title' => 'Ils en parlent',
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
