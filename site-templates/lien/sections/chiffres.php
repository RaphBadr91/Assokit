<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Lien — chiffres d'impact : grand panneau doux, chiffres en couleur principale dans des pastilles organiques. */
$d = $b['data'];
?>
<section class="s-section s-sec-chiffres l-impact-sec<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <div class="l-impact">
      <header class="s-sec-head">
        <p class="l-eyebrow" aria-hidden="true"><?= $R->icon('star') ?></p>
        <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
        <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
      </header>
      <dl class="s-stats l-stats">
<?php foreach ($d['items'] as $it): ?>
        <div class="s-stat"><dt><?= $R->e($it['label']) ?></dt><dd><?= $R->e($it['value']) ?></dd></div>
<?php endforeach; ?>
      </dl>
    </div>
  </div>
</section>
