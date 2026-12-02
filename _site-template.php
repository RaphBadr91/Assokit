<?php
/**
 * _site-template.php — Squelette HTML du site public d'une association (inclus par site.php et
 * site-demo.php uniquement ; refusé au web par .htaccess, règle « _….php »).
 * ------------------------------------------------------------------------------------------------
 * Reçoit : $V (vue de ak_site_view_model, site-render.php) et $R (AkSiteRender).
 * Émet la tête (SEO, Open Graph, feuilles de style, jetons de couleur validés, JSON-LD), le corps
 * (classes du modèle et de la police, bandeau d'aperçu ou de démonstration, lien d'évitement), puis
 * délègue la page au gabarit du modèle : $R->partial('layout') (repli intégré si aucun gabarit).
 * Aucun script exécutable : seul le bloc de données JSON-LD (application/ld+json) est émis.
 * ------------------------------------------------------------------------------------------------
 */
if (!isset($V, $R) || !is_array($V) || !($R instanceof AkSiteRender)
    || basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === '_site-template.php') {
    http_response_code(404);
    exit;
}
$seo = $V['seo'];
$og = $seo['og'];
$body_class = 's-body t-' . $V['template'] . ' f-' . $V['font'] . ' s-page-' . $V['page']
            . ($V['is_preview'] ? ' s-is-preview' : '') . ($V['is_demo'] ? ' s-is-demo' : '')
            . (in_array($V['hero']['size'] ?? '', ['long', 'xlong'], true) ? ' s-hero-' . $V['hero']['size'] : '');
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $R->e($seo['title']) ?></title>
<meta name="description" content="<?= $R->e($seo['description']) ?>">
<?php if ($seo['robots'] !== ''): ?>
<meta name="robots" content="<?= $R->e($seo['robots']) ?>">
<?php endif; ?>
<?php if ($seo['canonical'] !== ''): ?>
<link rel="canonical" href="<?= $R->e($seo['canonical']) ?>">
<?php endif; ?>
<meta property="og:type" content="<?= $R->e($og['type']) ?>">
<meta property="og:locale" content="<?= $R->e($og['locale']) ?>">
<meta property="og:site_name" content="<?= $R->e($og['site_name']) ?>">
<meta property="og:title" content="<?= $R->e($og['title']) ?>">
<meta property="og:description" content="<?= $R->e($og['description']) ?>">
<?php if ($og['url'] !== ''): ?>
<meta property="og:url" content="<?= $R->e($og['url']) ?>">
<?php endif; ?>
<?php if ($og['image'] !== ''): ?>
<meta property="og:image" content="<?= $R->e($og['image']) ?>">
<?php endif; ?>
<meta name="twitter:card" content="<?= $R->e($seo['twitter_card']) ?>">
<meta name="theme-color" content="<?= $R->e($V['tokens']['primary']) ?>">
<?php foreach (ak_site_css_links($V['template']) as $href): ?>
<link rel="stylesheet" href="<?= $R->e($href) ?>">
<?php endforeach; ?>
<style><?= ak_site_tokens_css($V['tokens']) ?></style>
<?php if ($seo['jsonld'] !== ''): ?>
<script type="application/ld+json"><?= $seo['jsonld'] /* JSON encodé avec JSON_HEX_TAG|AMP|APOS|QUOT */ ?></script>
<?php endif; ?>
</head>
<body class="<?= $R->e($body_class) ?>">
<?php if ($V['is_demo']): ?>
<div class="s-demo" role="note">Démonstration du modèle « <?= $R->e($V['template_name']) ?> » — contenu fictif d’illustration</div>
<?php elseif ($V['is_preview']): ?>
<div class="s-preview" role="status">Aperçu — non publié. Seuls les responsables de la structure voient cette version<?= !empty($V['preview_template']) ? ' (modèle « ' . $R->e($V['template_name']) . ' » à l’essai, rien n’est enregistré)' : '' ?>.</div>
<?php endif; ?>
<a class="s-skip" href="#contenu">Aller au contenu</a>
<?php
if ($R->has_partial('layout')) {
    $R->partial('layout');
} else {
    $R->fallback();
}
?>
</body>
</html>
