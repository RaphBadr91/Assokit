<?php
/**
 * site-templates/_base/icons.php — Jeu d'icônes des sites Assokit (dessins originaux, 24 × 24, en trait).
 * ------------------------------------------------------------------------------------------------
 * Ne fait que renvoyer un tableau : nom ⇒ contenu SVG (sans la balise <svg>), que le moteur de rendu
 * (AkSiteRender::icon) place dans <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">.
 * Contenu statique et de confiance (aucune donnée utilisateur). Le trait suit la couleur du texte
 * (currentColor) ; épaisseur et extrémités sont posées ici pour ne dépendre d'aucune feuille de style.
 */
return array_map(static fn(string $d): string => '<g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $d . '</g>', [
    'facebook'    => '<rect x="3" y="3" width="18" height="18" rx="5"/><path d="M15.5 7.8H14a2.2 2.2 0 0 0-2.2 2.2v11"/><path d="M9.3 13h5.4"/>',
    'instagram'   => '<rect x="3" y="3" width="18" height="18" rx="5.5"/><circle cx="12" cy="12" r="4"/><path d="M17.2 6.8h.01"/>',
    'linkedin'    => '<rect x="3" y="3" width="18" height="18" rx="4"/><path d="M8 10.6V17"/><path d="M8 7.3v.01"/><path d="M11.6 17v-6.4"/><path d="M11.6 13.4a2.6 2.6 0 0 1 5 1V17"/>',
    'youtube'     => '<rect x="2.5" y="5.5" width="19" height="13" rx="4"/><path d="M10.2 9.3v5.4l4.6-2.7z"/>',
    'tiktok'      => '<path d="M13.4 3.5v11.3a3.4 3.4 0 1 1-3.4-3.4"/><path d="M13.4 3.5c.4 2.7 2.2 4.3 5 4.5"/>',
    'x'           => '<path d="M4.8 4.5h3.7l10.7 15h-3.7z"/><path d="M18.8 4.5l-5.7 6.5"/><path d="M10.7 13.5l-5.5 6"/>',
    'globe'       => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3c2.5 2.6 3.7 5.6 3.7 9s-1.2 6.4-3.7 9c-2.5-2.6-3.7-5.6-3.7-9S9.5 5.6 12 3z"/>',
    'mail'        => '<rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M3.6 6.6L12 13l8.4-6.4"/>',
    'phone'       => '<path d="M6.6 3.5h2.6l1.4 4.2-2 1.4a11 11 0 0 0 6.3 6.3l1.4-2 4.2 1.4v2.6a2 2 0 0 1-2.2 2A16.5 16.5 0 0 1 4.6 5.7a2 2 0 0 1 2-2.2z"/>',
    'map-pin'     => '<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.4"/>',
    'calendar'    => '<rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17"/><path d="M8 3v4"/><path d="M16 3v4"/>',
    'clock'       => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3 2"/>',
    'arrow-right' => '<path d="M4.5 12h15"/><path d="M13.5 6l6 6-6 6"/>',
    'check'       => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    // Guillemets pleins (lisibles comme des guillemets, et non comme « 66 »)
    'quote'       => '<path fill="currentColor" stroke="none" d="M3 20v-6.2C3 9.1 5.4 5.6 9.9 4l1 2.3C8.4 7.4 7.2 9.1 7 11h3.6v9H3zm10.4 0v-6.2c0-4.7 2.4-8.2 6.9-9.8l1 2.3c-2.5 1.1-3.7 2.8-3.9 4.7H21v9h-7.6z"/>',
    'users'       => '<circle cx="9" cy="8.5" r="3.5"/><path d="M2.8 19.5a6.3 6.3 0 0 1 12.4 0"/><path d="M15.6 5.2a3.4 3.4 0 0 1 0 6.5"/><path d="M17.6 14a6.2 6.2 0 0 1 3.6 5.5"/>',
    'heart'       => '<path d="M12 20s-7.5-4.6-8.8-9.6A4.6 4.6 0 0 1 12 7.2a4.6 4.6 0 0 1 8.8 3.2C19.5 15.4 12 20 12 20z"/>',
    'star'        => '<path d="M12 3.5l2.6 5.4 5.9.8-4.3 4.1 1 5.8L12 16.8l-5.2 2.8 1-5.8-4.3-4.1 5.9-.8z"/>',
    'menu'        => '<path d="M4 7h16"/><path d="M4 12h16"/><path d="M4 17h16"/>',
    'chevron-down'=> '<path d="M6 9.5l6 6 6-6"/>',
    'plus'        => '<path d="M12 5v14"/><path d="M5 12h14"/>',
]);
