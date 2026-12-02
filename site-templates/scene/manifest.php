<?php
/**
 * Manifeste du modèle de site « Scène » (Culture & événements).
 * Ne fait que renvoyer un tableau, validé par site-helpers.php (ak_site_templates).
 * bg / bg_alt / ink = valeurs des variables --s-bg / --s-bg-alt / --s-ink de assets/sites/scene.css.
 * Chaque palette : texte blanc ou encre lisible (≥ 4,5:1) sur la couleur principale ET sur l'accent.
 */
return [
    'id'           => 'scene',
    'name'         => 'Scène',
    'target'       => 'Culture & événements',
    'tagline'      => 'Un site éditorial pour la culture : grands titres, programme façon affiche et galerie en mosaïque.',
    'description'  => 'Pensé pour les compagnies, festivals, lieux culturels et associations d’événements : bandeau sombre et élégant, programme où la date se lit de loin, mosaïque de photos, paroles de spectateurs et soutien en ligne.',
    'bg'           => '#FBF8F3',
    'bg_alt'       => '#F2ECE3',
    'ink'          => '#1A1614',
    'dark'         => false,
    'default_font' => 'classique',
    'palettes'     => [
        ['id' => 'velours', 'label' => 'Velours', 'primary' => '#8B1E3F', 'accent' => '#D4A72C'],
        ['id' => 'encre', 'label' => 'Encre', 'primary' => '#1E3A5F', 'accent' => '#E76F51'],
        ['id' => 'atelier', 'label' => 'Atelier', 'primary' => '#3F5E2E', 'accent' => '#D9A66B'],
        ['id' => 'neon', 'label' => 'Néon', 'primary' => '#6D28D9', 'accent' => '#F472B6'],
    ],
    'suggested_sections' => ['presentation', 'evenements', 'galerie', 'activites', 'temoignages', 'equipe', 'partenaires', 'adhesion', 'don', 'faq', 'contact'],
    'thumb'        => '/assets/sites/thumbs/scene.svg',
    'css'          => '/assets/sites/scene.css',
];
