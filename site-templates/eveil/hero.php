<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/**
 * Éveil — bandeau ludique : fond en couleur principale semé de formes (ronds, étoile, gribouillis),
 * image facultative en carte inclinée, vague douce en bas (SVG en ligne, sans ressource externe).
 */
$h = $V['hero'];
$has_img = !empty($h['image']);
?>
<section class="s-hero v-hero<?= $has_img ? ' s-hero--img' : '' ?>" aria-labelledby="s-hero-t">
  <span class="v-dot v-dot--a" aria-hidden="true"></span>
  <span class="v-dot v-dot--b" aria-hidden="true"></span>
  <span class="v-dot v-dot--c" aria-hidden="true"></span>
  <span class="v-star" aria-hidden="true"><?= $R->icon('star', 's-ico') ?></span>
  <div class="s-wrap v-hero-grid">
    <div class="s-hero-in">
<?php if (($h['kicker'] ?? '') !== ''): ?>
      <p class="s-kicker v-kicker"><?= $R->e($h['kicker']) ?></p>
<?php endif; ?>
      <h1 id="s-hero-t" class="s-hero-title"><?= $R->e($h['title']) ?></h1>
<?php if (($h['subtitle'] ?? '') !== ''): ?>
      <p class="s-hero-sub"><?= $R->nl($h['subtitle']) ?></p>
<?php endif; ?>
<?php if (!empty($h['ctas'])): ?>
      <p class="s-hero-ctas">
<?php foreach ($h['ctas'] as $c): ?>
        <a class="s-btn s-btn--<?= $c['kind'] === 'secondary' ? 'secondary' : 'primary' ?>" href="<?= $R->e($c['href']) ?>"<?= preg_match('#^https?://#i', (string)$c['href']) ? ' rel="noopener noreferrer"' : '' ?>><?= $R->e($c['label']) ?></a>
<?php endforeach; ?>
      </p>
<?php endif; ?>
    </div>
<?php if ($has_img): ?>
    <figure class="v-hero-fig"><?= $R->img($h['image'], 'v-hero-img', ['priority' => true]) ?></figure>
<?php endif; ?>
  </div>
  <svg class="v-wave" viewBox="0 0 1440 80" preserveAspectRatio="none" aria-hidden="true" focusable="false"><path d="M0 46C160 82 320 82 480 56S800 6 960 22s320 62 480 40V80H0z"/></svg>
</section>
