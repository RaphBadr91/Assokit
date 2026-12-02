<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/**
 * Mise en page commune : en-tête, contenu principal (bandeau + sections, ou mentions légales), pied.
 * Reçoit $V (vue, chaînes brutes) et $R (AkSiteRender). Aucune donnée n'est écrite sans $R->e/nl/img/icon.
 */
$R->partial('header');
?>
<main id="contenu" class="s-main" tabindex="-1">
<?php
if (($V['page'] ?? 'home') === 'mentions') {
    $R->mentions();
} else {
    $R->partial('hero');
    foreach ($V['blocks'] as $i => $b) $R->section($b, (int)$i);
    if (!empty($V['empty'])) $R->partial('empty');
}
?>
</main>
<?php $R->partial('footer'); ?>
