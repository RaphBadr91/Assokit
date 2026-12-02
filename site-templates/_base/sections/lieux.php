<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Lieux : nom, adresse, lien « Voir sur la carte » (aucun service tiers chargé). */
$d = $b['data'];
?>
<section class="s-section s-sec-lieux<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ul class="s-places">
<?php foreach ($d['items'] as $it): ?>
      <li class="s-place">
        <?= $R->icon('map-pin', 's-ico s-place-ico') ?>
        <div>
<?php if (($it['nom'] ?? '') !== ''): ?>
          <h3 class="s-place-name"><?= $R->e($it['nom']) ?></h3>
<?php endif; ?>
<?php if (($it['adresse'] ?? '') !== ''): ?>
          <p class="s-place-addr"><?= $R->nl($it['adresse']) ?></p>
<?php endif; ?>
<?php if (!empty($it['map_href'])): ?>
          <p><a class="s-more" href="<?= $R->e($it['map_href']) ?>" rel="noopener noreferrer">Voir sur la carte<?= $R->icon('arrow-right') ?></a></p>
<?php endif; ?>
        </div>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
