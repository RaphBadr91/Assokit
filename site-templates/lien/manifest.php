<?php
/**
 * Manifeste du modèle de site « Lien » (Solidarité & humanitaire).
 * Ne fait que renvoyer un tableau, validé par site-helpers.php (ak_site_templates).
 * bg / bg_alt / ink = valeurs des variables --s-bg / --s-bg-alt / --s-ink de assets/sites/lien.css.
 * Chaque palette : texte blanc ou encre lisible (≥ 4,5:1) sur la couleur principale ET sur l'accent.
 */
return [
    'id'           => 'lien',
    'name'         => 'Lien',
    'target'       => 'Solidarité & humanitaire',
    'tagline'      => 'Un site chaleureux pour la solidarité : formes douces, chiffres d’impact et appel au don bien visible.',
    'description'  => 'Pensé pour les associations caritatives, humanitaires et d’entraide : mission expliquée simplement, impact mis en chiffres, actions concrètes, témoignages mis en avant et boutons de don ou d’adhésion toujours à portée de main.',
    'bg'           => '#FFFCF7',
    'bg_alt'       => '#F7EFE5',
    'ink'          => '#2A211C',
    'dark'         => false,
    'default_font' => 'moderne',
    'palettes'     => [
        ['id' => 'terre', 'label' => 'Terre', 'primary' => '#A63D1C', 'accent' => '#2F6F5E'],
        ['id' => 'ocean', 'label' => 'Océan', 'primary' => '#0E6680', 'accent' => '#F2A541'],
        ['id' => 'coeur', 'label' => 'Cœur', 'primary' => '#BE185D', 'accent' => '#FCD34D'],
        ['id' => 'feuille', 'label' => 'Feuille', 'primary' => '#3F6212', 'accent' => '#EA580C'],
    ],
    'suggested_sections' => ['presentation', 'chiffres', 'activites', 'temoignages', 'don', 'adhesion', 'evenements', 'equipe', 'partenaires', 'faq', 'contact'],
    'thumb'        => '/assets/sites/thumbs/lien.svg',
    'css'          => '/assets/sites/lien.css',
];
