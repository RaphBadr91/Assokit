<?php
/**
 * Contenu d'exemple du modèle « Lien » : textes NEUTRES et INSTRUCTIFS, ajoutés au brouillon d'un site
 * par ak_site_add_suggested_sections() (sans rien écraser). Aucun chiffre, nom, date, témoignage ni
 * partenaire inventé : les sections chiffres, équipe, galerie, témoignages et partenaires restent vides
 * (donc non affichées) tant que l'association ne les remplit pas.
 */
return [
    'hero' => [
        'kicker' => 'Votre cause · votre territoire',
        'subtitle' => 'Résumez votre mission en une ou deux phrases : qui vous aidez, comment, et comment chacun peut agir avec vous.',
    ],
    'sections' => [
        [
            'type' => 'presentation',
            'title' => 'Notre mission',
            'intro' => '',
            'visible' => true,
            'text' => 'Expliquez ici votre mission simplement : la situation à laquelle vous répondez, les personnes que vous accompagnez et votre façon d’agir.

Dites aussi comment on peut vous aider : don, bénévolat, adhésion ou partenariat.',
            'image_id' => null,
            'points' => [],
        ],
        [
            'type' => 'chiffres',
            'title' => 'Chiffres clés',
            'intro' => '',
            'visible' => true,
            'items' => [],
        ],
        [
            'type' => 'activites',
            'title' => 'Nos actions',
            'intro' => 'Présentez chacune de vos actions dans une carte.',
            'visible' => true,
            'items' => [
                [
                    'title' => 'Nom de l’action',
                    'text' => 'Décrivez-la en deux ou trois phrases : pour qui, où et avec quels moyens.',
                    'image_id' => null,
                    'link' => '',
                    'link_label' => '',
                ],
                [
                    'title' => 'Deuxième action',
                    'text' => 'Ajoutez une photo pour montrer votre action sur le terrain.',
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
            'type' => 'don',
            'title' => 'Faire un don',
            'intro' => '',
            'visible' => true,
            'campaign_id' => null,
            'text' => '',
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
            'type' => 'partenaires',
            'title' => 'Nos partenaires',
            'intro' => '',
            'visible' => true,
            'items' => [],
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
