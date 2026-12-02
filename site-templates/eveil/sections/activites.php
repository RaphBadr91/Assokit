<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Éveil — ateliers en cartes colorées (teintes alternées), pastille numérotée, coins très arrondis. */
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
    <ul class="s-cards v-cards">
<?php foreach ($d['items'] as $k => $it): ?>
      <li class="s-card v-c<?= (int)$k % 4 + 1 ?><?= !empty($it['image']) ? ' s-card--img' : '' ?>">
<?php if (!empty($it['image'])): ?>
        <div class="s-card-media"><?= $R->img($it['image'], 's-card-img', ['decorative' => true]) ?></div>
<?php endif; ?>
        <div class="s-card-body">
          <span class="v-bubble" aria-hidden="true"><?= $R->e((string)($k + 1)) ?></span>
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
