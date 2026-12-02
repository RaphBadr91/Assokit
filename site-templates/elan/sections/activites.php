<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Élan — disciplines en cartes contrastées : numéro de dossard, image découpée en biais, titre en capitales. */
$d = $b['data'];
?>
<section class="s-section s-sec-activites<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ul class="s-cards e-cards">
<?php foreach ($d['items'] as $k => $it): ?>
      <li class="s-card<?= !empty($it['image']) ? ' s-card--img' : '' ?>">
        <span class="e-num" aria-hidden="true"><?= $R->e(str_pad((string)($k + 1), 2, '0', STR_PAD_LEFT)) ?></span>
<?php if (!empty($it['image'])): ?>
        <div class="s-card-media"><?= $R->img($it['image'], 's-card-img', ['decorative' => true]) ?></div>
<?php endif; ?>
        <div class="s-card-body">
<?php if (($it['title'] ?? '') !== ''): ?>
          <h3 class="s-card-title"><?= $R->e($it['title']) ?></h3>
<?php endif; ?>
<?php if (($it['text'] ?? '') !== ''): ?>
          <p><?= $R->nl($it['text']) ?></p>
<?php endif; ?>
<?php if (!empty($it['href'])): ?>
          <p class="s-card-more"><a class="s-more" href="<?= $R->e($it['href']) ?>" rel="noopener noreferrer"><?= $R->e(($it['link_label'] ?? '') !== '' ? $it['link_label'] : 'En savoir plus') ?><?= $R->icon('arrow-right') ?></a></p>
<?php endif; ?>
        </div>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
