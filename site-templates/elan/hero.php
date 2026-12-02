<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/**
 * Élan — bandeau sportif : découpe oblique en bas, bandes obliques d'accent, surtitre en étiquette,
 * titre en capitales très grasses, boutons francs. Image facultative sous voile sombre.
 */
$h = $V['hero'];
$has_img = !empty($h['image']);
?>
<section class="s-hero e-hero<?= $has_img ? ' s-hero--img' : '' ?>" aria-labelledby="s-hero-t">
<?php if ($has_img): ?>
  <div class="s-hero-media"><?= $R->img($h['image'], 's-hero-img', ['priority' => true]) ?></div>
<?php endif; ?>
  <span class="e-stripes" aria-hidden="true"><span></span><span></span></span>
  <div class="s-wrap s-hero-in">
<?php if (($h['kicker'] ?? '') !== ''): ?>
    <p class="s-kicker e-tag"><?= $R->e($h['kicker']) ?></p>
<?php endif; ?>
    <h1 id="s-hero-t" class="s-hero-title"><?= $R->e($h['title']) ?></h1>
<?php if (($h['subtitle'] ?? '') !== ''): ?>
    <p class="s-hero-sub"><?= $R->nl($h['subtitle']) ?></p>
<?php endif; ?>
<?php if (!empty($h['ctas'])): ?>
    <p class="s-hero-ctas">
<?php foreach ($h['ctas'] as $c): ?>
      <a class="s-btn s-btn--<?= $c['kind'] === 'secondary' ? 'secondary' : 'primary' ?>" href="<?= $R->e($c['href']) ?>"<?= preg_match('#^https?://#i', (string)$c['href']) ? ' rel="noopener noreferrer"' : '' ?>><?= $R->e($c['label']) ?><?= $c['kind'] === 'secondary' ? '' : $R->icon('arrow-right') ?></a>
<?php endforeach; ?>
    </p>
<?php endif; ?>
  </div>
</section>
