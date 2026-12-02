<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Élan — chiffres clés façon tableau d'affichage : bande sombre oblique, chiffres géants à chasse fixe. */
$d = $b['data'];
?>
<section class="s-section s-sec-chiffres e-board" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <dl class="s-stats e-stats">
<?php foreach ($d['items'] as $it): ?>
      <div class="s-stat"><dt><?= $R->e($it['label']) ?></dt><dd><?= $R->e($it['value']) ?></dd></div>
<?php endforeach; ?>
    </dl>
  </div>
</section>
