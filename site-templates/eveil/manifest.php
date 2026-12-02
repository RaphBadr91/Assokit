<?php
/**
 * Manifeste du modèle de site « Éveil » (Éducation, jeunesse & loisirs).
 * Ne fait que renvoyer un tableau, validé par site-helpers.php (ak_site_templates).
 * bg / bg_alt / ink = valeurs des variables --s-bg / --s-bg-alt / --s-ink de assets/sites/eveil.css.
 * Chaque palette : texte blanc ou encre lisible (≥ 4,5:1) sur la couleur principale ET sur l'accent.
 */
return [
    'id'           => 'eveil',
    'name'         => 'Éveil',
    'target'       => 'Éducation, jeunesse & loisirs',
    'tagline'      => 'Un site ludique et clair pour la jeunesse : cartes colorées, vagues douces et horaires faciles à lire.',
    'description'  => 'Pensé pour les centres de loisirs, écoles de musique, associations de parents, accueils de jeunes et ateliers : activités en cartes colorées, horaires et lieux très lisibles, équipe d’animation, questions des familles.',
    'bg'           => '#FFFFFF',
    'bg_alt'       => '#F1F5FE',
    'ink'          => '#1C2541',
    'dark'         => false,
    'default_font' => 'arrondie',
    'palettes'     => [
        ['id' => 'ciel', 'label' => 'Ciel', 'primary' => '#2563EB', 'accent' => '#FFB020'],
        ['id' => 'prairie', 'label' => 'Prairie', 'primary' => '#0F7B5F', 'accent' => '#FF8A65'],
        ['id' => 'grenadine', 'label' => 'Grenadine', 'primary' => '#C2185B', 'accent' => '#4FC3F7'],
        ['id' => 'myrtille', 'label' => 'Myrtille', 'primary' => '#5B3CC4', 'accent' => '#FFD54F'],
    ],
    'suggested_sections' => ['presentation', 'activites', 'horaires', 'lieux', 'evenements', 'equipe', 'galerie', 'temoignages', 'adhesion', 'faq', 'contact'],
    'thumb'        => '/assets/sites/thumbs/eveil.svg',
    'css'          => '/assets/sites/eveil.css',
];
