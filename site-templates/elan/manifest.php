<?php
/**
 * Manifeste du modèle de site « Élan » (Sport & club).
 * Ne fait que renvoyer un tableau, validé par site-helpers.php (ak_site_templates).
 * bg / bg_alt / ink = valeurs des variables --s-bg / --s-bg-alt / --s-ink de assets/sites/elan.css.
 * Chaque palette : texte blanc ou encre lisible (≥ 4,5:1) sur la couleur principale ET sur l'accent.
 */
return [
    'id'           => 'elan',
    'name'         => 'Élan',
    'target'       => 'Sport & club',
    'tagline'      => 'Un site dynamique pour les clubs : titres forts, découpes obliques et chiffres façon tableau d’affichage.',
    'description'  => 'Pensé pour les clubs sportifs et les associations d’activité physique : planning des entraînements très lisible, disciplines en cartes contrastées, chiffres du club, prochains matchs et rendez-vous, adhésion en un clic.',
    'bg'           => '#FFFFFF',
    'bg_alt'       => '#EEF1F5',
    'ink'          => '#0B1220',
    'dark'         => false,
    'default_font' => 'moderne',
    'palettes'     => [
        ['id' => 'stade', 'label' => 'Stade', 'primary' => '#1D4ED8', 'accent' => '#FACC15'],
        ['id' => 'braise', 'label' => 'Braise', 'primary' => '#B91C1C', 'accent' => '#F59E0B'],
        ['id' => 'gazon', 'label' => 'Gazon', 'primary' => '#166534', 'accent' => '#A3E635'],
        ['id' => 'nuit', 'label' => 'Nuit', 'primary' => '#312E81', 'accent' => '#F97316'],
    ],
    'suggested_sections' => ['presentation', 'activites', 'chiffres', 'horaires', 'evenements', 'equipe', 'galerie', 'partenaires', 'adhesion', 'faq', 'contact'],
    'thumb'        => '/assets/sites/thumbs/elan.svg',
    'css'          => '/assets/sites/elan.css',
];
