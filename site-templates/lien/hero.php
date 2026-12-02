<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/**
 * Lien — bandeau chaleureux : fond clair aux formes organiques, titre en encre, boutons bien visibles ;
 * l'image (facultative) est présentée dans une forme arrondie, accompagnée d'une pastille cœur.
 */
$h = $V['hero'];
$has_img = !empty($h['image']);
?>
<section class="s-hero l-hero<?= $has_img ? ' s-hero--img' : '' ?>" aria-labelledby="s-hero-t">
  <span class="l-shape l-shape--a" aria-hidden="true"></span>
  <span class="l-shape l-shape--b" aria-hidden="true"></span>
  <div class="s-wrap l-hero-grid">
    <div class="s-hero-in">
<?php if (($h['kicker'] ?? '') !== ''): ?>
      <p class="s-kicker l-kicker"><?= $R->icon('heart') ?><span><?= $R->e($h['kicker']) ?></span></p>
<?php endif; ?>
      <h1 id="s-hero-t" class="s-hero-title"><?= $R->e($h['title']) ?></h1>
<?php if (($h['subtitle'] ?? '') !== ''): ?>
      <p class="s-hero-sub"><?= $R->nl($h['subtitle']) ?></p>
<?php endif; ?>
<?php if (!empty($h['ctas'])): ?>
      <p class="s-hero-ctas">
<?php foreach ($h['ctas'] as $c): ?>
        <a class="s-btn s-btn--<?= $c['kind'] === 'secondary' ? 'secondary' : 'primary' ?>" href="<?= $R->e($c['href']) ?>"<?= preg_match('#^https?://#i', (string)$c['href']) ? ' rel="noopener noreferrer"' : '' ?>><?= $c['kind'] === 'secondary' ? '' : $R->icon(['don' => 'heart', 'adhesion' => 'users', 'contact' => 'mail', 'evenements' => 'calendar'][$c['type'] ?? ''] ?? 'arrow-right') ?><?= $R->e($c['label']) ?></a>
<?php endforeach; ?>
      </p>
<?php endif; ?>
    </div>
<?php if ($has_img): ?>
    <figure class="l-hero-fig">
      <?= $R->img($h['image'], 'l-hero-img', ['priority' => true]) ?>
      <span class="l-hero-badge" aria-hidden="true"><?= $R->icon('heart') ?></span>
    </figure>
<?php endif; ?>
  </div>
</section>
