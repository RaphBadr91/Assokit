<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Scène — galerie en mosaïque (grandes et petites vignettes alternées), légendes discrètes. */
$d = $b['data'];
?>
<section class="s-section s-sec-galerie<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ul class="s-gallery c-mosaic">
<?php foreach ($d['items'] as $g): if (empty($g['image'])) continue; ?>
      <li>
        <figure>
<?php if (!empty($g['full_href'])): ?>
          <a href="<?= $R->e($g['full_href']) ?>"><?= $R->img($g['image'], 's-gallery-img', ['alt' => ($g['image']['alt'] ?? '') !== '' ? $g['image']['alt'] : (($g['caption'] ?? '') !== '' ? $g['caption'] : 'Agrandir la photo')]) ?></a>
<?php else: ?>
          <?= $R->img($g['image'], 's-gallery-img') ?>
<?php endif; ?>
<?php if (($g['caption'] ?? '') !== ''): ?>
          <figcaption><?= $R->e($g['caption']) ?></figcaption>
<?php endif; ?>
        </figure>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
