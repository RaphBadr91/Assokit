<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Partenaires : logo ou nom, lien facultatif. */
$d = $b['data'];
?>
<section class="s-section s-sec-partenaires<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ul class="s-partners">
<?php foreach ($d['items'] as $p): ?>
      <li class="s-partner">
<?php if (!empty($p['href'])): ?>
        <a href="<?= $R->e($p['href']) ?>" rel="noopener noreferrer"><?php if (!empty($p['image'])): ?><?= $R->img($p['image'], 's-partner-img', ['alt' => (string)($p['name'] ?? '')]) ?><?php else: ?><span class="s-partner-name"><?= $R->e($p['name'] ?? '') ?></span><?php endif; ?></a>
<?php elseif (!empty($p['image'])): ?>
        <?= $R->img($p['image'], 's-partner-img', ['alt' => (string)($p['name'] ?? '')]) ?>
<?php else: ?>
        <span class="s-partner-name"><?= $R->e($p['name'] ?? '') ?></span>
<?php endif; ?>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
