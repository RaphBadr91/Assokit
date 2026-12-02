<?php
/**
 * Manifeste du modèle de site « Horizon » (Professionnel, fédération, TPE).
 * Ne fait que renvoyer un tableau, validé par site-helpers.php (ak_site_templates).
 * bg / bg_alt / ink = valeurs des variables --s-bg / --s-bg-alt / --s-ink de assets/sites/horizon.css.
 * Chaque palette : texte blanc ou encre lisible (≥ 4,5:1) sur la couleur principale ET sur l'accent.
 */
return [
    'id'           => 'horizon',
    'name'         => 'Horizon',
    'target'       => 'Professionnel, fédération, TPE',
    'tagline'      => 'Un site sobre et institutionnel : grille nette, filets fins et informations essentielles en premier.',
    'description'  => 'Pensé pour les fédérations, réseaux, structures professionnelles et TPE : présentation claire, services en cartes, chiffres clés, équipe, partenaires et contact. Le modèle par défaut, fidèle au site Assokit d’origine.',
    'bg'           => '#FFFFFF',
    'bg_alt'       => '#F7F7F5',
    'ink'          => '#1F2933',
    'dark'         => false,
    'default_font' => 'moderne',
    'palettes'     => [
        ['id' => 'sarcelle', 'label' => 'Sarcelle', 'primary' => '#0F766E', 'accent' => '#B45309'],
        ['id' => 'marine', 'label' => 'Marine', 'primary' => '#1E3A8A', 'accent' => '#C2410C'],
        ['id' => 'ardoise', 'label' => 'Ardoise', 'primary' => '#334155', 'accent' => '#0369A1'],
        ['id' => 'bordeaux', 'label' => 'Bordeaux', 'primary' => '#7F1D1D', 'accent' => '#A16207'],
    ],
    'suggested_sections' => ['presentation', 'activites', 'chiffres', 'equipe', 'evenements', 'partenaires', 'adhesion', 'faq', 'contact'],
    'thumb'        => '/assets/sites/thumbs/horizon.svg',
    'css'          => '/assets/sites/horizon.css',
];
