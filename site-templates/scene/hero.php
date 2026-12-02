<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/**
 * Scène — bandeau sombre et éditorial : halos de projecteur aux couleurs de la structure, très grand
 * titre, surtitre en petites capitales ; l'image (facultative) est présentée comme une affiche.
 */
$h = $V['hero'];
$has_img = !empty($h['image']);
?>
<section class="s-hero c-hero<?= $has_img ? ' s-hero--img' : '' ?>" aria-labelledby="s-hero-t">
  <span class="c-spot" aria-hidden="true"></span>
  <div class="s-wrap c-hero-grid">
    <div class="s-hero-in">
<?php if (($h['kicker'] ?? '') !== ''): ?>
      <p class="s-kicker c-kicker"><?= $R->e($h['kicker']) ?></p>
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
    <figure class="c-hero-fig"><?= $R->img($h['image'], 'c-hero-img', ['priority' => true]) ?></figure>
<?php endif; ?>
  </div>
</section>
