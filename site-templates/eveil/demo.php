<?php
/**
 * Démonstration du modèle « Éveil » — utilisée UNIQUEMENT par la page de démonstration (site-demo.php),
 * sous le bandeau « Démonstration — contenu fictif ». Jamais écrite dans le site d'une association.
 * Tout est fictif : noms, chiffres, événements, témoignages et partenaires servent d'illustration.
 * Images : illustrations vectorielles originales embarquées (ids négatifs, /assets/sites/demo/).
 */
return [
    'org_name' => 'Votre association',
    'content' => [
        'v' => 2,
        'design' => [
            'template' => 'eveil',
            'palette' => 'ciel',
            'primary' => '#2563EB',
            'accent' => '#FFB020',
            'font' => 'arrondie',
            'logo_image_id' => null,
            'hide_logo' => false,
        ],
        'hero' => [
            'kicker' => 'Loisirs éducatifs · 3 à 17 ans',
            'title' => 'Apprendre, créer et grandir en s’amusant.',
            'subtitle' => 'Ateliers, sorties et accueils de loisirs encadrés par une équipe d’animation passionnée, les mercredis et pendant les vacances.',
            'image_id' => -1,
            'cta' => 'adhesion',
            'cta_label' => 'Inscrire mon enfant',
            'cta_url' => '',
            'cta2' => 'activites',
            'cta2_label' => 'Découvrir les ateliers',
        ],
        'sections' => [
            [
                'id' => 'presentation-1',
                'type' => 'presentation',
                'title' => 'Qui sommes-nous ?',
                'intro' => '',
                'visible' => true,
                'text' => 'Notre association propose aux enfants et aux jeunes des activités qui éveillent la curiosité, développent la créativité et apprennent à vivre ensemble.

Les familles sont nos partenaires : elles participent à la vie de l’association et sont toujours les bienvenues lors de nos fêtes et sorties.',
                'image_id' => -2,
                'points' => ['Équipe diplômée (BAFA, BAFD)', 'Petits groupes par âge', 'Goûter fourni', 'Tarifs selon le quotient familial'],
            ],
            [
                'id' => 'activites-1',
                'type' => 'activites',
                'title' => 'Nos ateliers',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'title' => 'Arts plastiques',
                        'text' => 'Peinture, modelage et bricolage pour exprimer sa créativité.',
                        'image_id' => -3,
                        'link' => '',
                        'link_label' => '',
                    ],
                    [
                        'title' => 'Musique et chant',
                        'text' => 'Éveil musical, percussions et chorale pour découvrir le rythme en groupe.',
                        'image_id' => -4,
                        'link' => '',
                        'link_label' => '',
                    ],
                    [
                        'title' => 'Sciences et nature',
                        'text' => 'Petites expériences, jardinage et sorties nature pour comprendre le monde.',
                        'image_id' => -5,
                        'link' => '',
                        'link_label' => '',
                    ],
                    [
                        'title' => 'Sports et jeux',
                        'text' => 'Jeux collectifs et initiation sportive pour bouger et coopérer.',
                        'image_id' => -6,
                        'link' => '',
                        'link_label' => '',
                    ],
                ],
            ],
            [
                'id' => 'horaires-1',
                'type' => 'horaires',
                'title' => 'Horaires d’accueil',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'label' => 'Accueil du mercredi (3-11 ans)',
                        'jours' => 'Mercredi',
                        'heures' => '8 h 00 – 18 h 00',
                        'lieu' => 'Maison des loisirs',
                    ],
                    [
                        'label' => 'Ateliers ados (12-17 ans)',
                        'jours' => 'Mercredi et samedi',
                        'heures' => '14 h 00 – 17 h 30',
                        'lieu' => 'Espace jeunes',
                    ],
                    [
                        'label' => 'Vacances scolaires',
                        'jours' => 'Du lundi au vendredi',
                        'heures' => '8 h 00 – 18 h 00',
                        'lieu' => 'Maison des loisirs',
                    ],
                    [
                        'label' => 'Accueil des familles',
                        'jours' => 'Lundi et jeudi',
                        'heures' => '16 h 30 – 18 h 30',
                        'lieu' => 'Bureau de l’association',
                    ],
                ],
            ],
            [
                'id' => 'lieux-1',
                'type' => 'lieux',
                'title' => 'Où nous trouver',
                'intro' => '',
                'visible' => true,
                'items' => [
                    ['nom' => 'Maison des loisirs', 'adresse' => '8 place de l’Exemple
00000 Votre-Ville'],
                    ['nom' => 'Espace jeunes', 'adresse' => '3 allée des Tilleuls
00000 Votre-Ville'],
                ],
            ],
            [
                'id' => 'evenements-1',
                'type' => 'evenements',
                'title' => 'À venir',
                'intro' => '',
                'visible' => true,
                'limit' => 4,
            ],
            [
                'id' => 'equipe-1',
                'type' => 'equipe',
                'title' => 'L’équipe d’animation',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'name' => 'Julie',
                        'role' => 'Directrice',
                        'text' => '',
                        'image_id' => null,
                    ],
                    [
                        'name' => 'Mehdi',
                        'role' => 'Animateur',
                        'text' => '',
                        'image_id' => null,
                    ],
                    [
                        'name' => 'Clara',
                        'role' => 'Animatrice',
                        'text' => '',
                        'image_id' => null,
                    ],
                    [
                        'name' => 'Lucas',
                        'role' => 'Animateur',
                        'text' => '',
                        'image_id' => null,
                    ],
                ],
            ],
            [
                'id' => 'galerie-1',
                'type' => 'galerie',
                'title' => 'En images',
                'intro' => '',
                'visible' => true,
                'items' => [
                    ['image_id' => -7, 'caption' => 'Le coin lecture'],
                    ['image_id' => -8, 'caption' => 'Jeux de construction'],
                    ['image_id' => -9, 'caption' => 'Atelier sciences : la fusée'],
                ],
            ],
            [
                'id' => 'temoignages-1',
                'type' => 'temoignages',
                'title' => 'Les familles en parlent',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'quote' => 'Ma fille rentre chaque mercredi avec mille choses à raconter. L’équipe est attentive et bienveillante.',
                        'author' => 'Une maman',
                        'role' => 'Parent d’une enfant de 7 ans',
                    ],
                    [
                        'quote' => 'Les ateliers ados lui ont permis de se faire des amis et de découvrir de nouvelles passions.',
                        'author' => 'Un papa',
                        'role' => 'Parent d’un adolescent',
                    ],
                ],
            ],
            [
                'id' => 'adhesion-1',
                'type' => 'adhesion',
                'title' => 'Inscriptions',
                'intro' => '',
                'visible' => true,
                'campaign_id' => null,
                'text' => 'L’adhésion familiale annuelle donne accès à toutes nos activités. Inscription en ligne, paiement sécurisé.',
            ],
            [
                'id' => 'faq-1',
                'type' => 'faq',
                'title' => 'Les questions des familles',
                'intro' => '',
                'visible' => true,
                'items' => [
                    [
                        'q' => 'Comment inscrire mon enfant ?',
                        'a' => 'Réglez l’adhésion familiale en ligne, puis complétez la fiche sanitaire remise lors du premier accueil.',
                    ],
                    [
                        'q' => 'Que doit apporter mon enfant ?',
                        'a' => 'Une tenue adaptée aux activités, une gourde et, selon la saison, une casquette ou des bottes.',
                    ],
                    [
                        'q' => 'Proposez-vous des aides ?',
                        'a' => 'Les tarifs dépendent du quotient familial et nous acceptons les aides des caisses et des comités d’entreprise.',
                    ],
                ],
            ],
            [
                'id' => 'contact-1',
                'type' => 'contact',
                'title' => 'Nous contacter',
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
        -1 => ['path' => '/assets/sites/demo/eveil-hero.svg', 'width' => 1600, 'height' => 900, 'alt' => 'Enfants jouant parmi des formes colorées, illustration'],
        -2 => ['path' => '/assets/sites/demo/eveil-a.svg', 'width' => 800, 'height' => 600, 'alt' => 'Groupe d’enfants avec leur animatrice, illustration'],
        -3 => ['path' => '/assets/sites/demo/eveil-c.svg', 'width' => 800, 'height' => 600, 'alt' => 'Palette de peinture et pinceau, illustration'],
        -4 => ['path' => '/assets/sites/demo/eveil-g.svg', 'width' => 800, 'height' => 600, 'alt' => 'Xylophone coloré, illustration'],
        -5 => ['path' => '/assets/sites/demo/eveil-h.svg', 'width' => 800, 'height' => 600, 'alt' => 'Arbre, soleil et promeneurs, illustration'],
        -6 => ['path' => '/assets/sites/demo/eveil-e.svg', 'width' => 800, 'height' => 600, 'alt' => 'Cerf-volant dans le ciel, illustration'],
        -7 => ['path' => '/assets/sites/demo/eveil-b.svg', 'width' => 800, 'height' => 600, 'alt' => 'Livre ouvert, illustration'],
        -8 => ['path' => '/assets/sites/demo/eveil-d.svg', 'width' => 800, 'height' => 600, 'alt' => 'Cubes de construction, illustration'],
        -9 => ['path' => '/assets/sites/demo/eveil-f.svg', 'width' => 800, 'height' => 600, 'alt' => 'Fusée et étoiles, illustration'],
    ],
    'events' => [
        ['title' => 'Après-midi portes ouvertes', 'days' => 7, 'time' => '14:00', 'location' => 'Maison des loisirs'],
        [
            'title' => 'Sortie à la ferme pédagogique',
            'days' => 17,
            'time' => '09:00',
            'location' => 'Départ devant la Maison des loisirs',
        ],
        ['title' => 'Spectacle de fin d’atelier', 'days' => 28, 'time' => '17:30', 'location' => 'Salle polyvalente'],
        [
            'title' => 'Réunion d’information des familles',
            'days' => 38,
            'time' => '18:30',
            'location' => 'Maison des loisirs',
        ],
    ],
    'campaigns' => [
        'adhesion' => ['name' => 'Adhésion familiale', 'description' => 'Accès à toutes les activités.'],
        'don' => ['name' => 'Soutenir nos projets', 'description' => 'Aidez-nous à financer les sorties.'],
    ],
];
