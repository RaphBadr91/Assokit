<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Questions fréquentes : <details>/<summary> natifs, utilisables au clavier sans JavaScript. */
$d = $b['data'];
?>
<section class="s-section s-sec-faq<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <div class="s-faq">
<?php foreach ($d['items'] as $f): ?>
      <details class="s-faq-item">
        <summary><span><?= $R->e($f['q']) ?></span><?= $R->icon('plus', 's-ico s-faq-ico') ?></summary>
        <div class="s-faq-a"><p><?= $R->nl($f['a']) ?></p></div>
      </details>
<?php endforeach; ?>
    </div>
  </div>
</section>
