<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Lien — témoignages mis en avant : le premier en grand sur fond de couleur, les suivants en bulles. */
$d = $b['data'];
?>
<section class="s-section s-sec-temoignages<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <div class="s-quotes l-quotes">
<?php foreach ($d['items'] as $k => $q): ?>
      <figure class="s-quote<?= $k === 0 ? ' l-quote--lead' : '' ?>">
        <span class="l-quote-mark" aria-hidden="true"><?= $R->icon('quote') ?></span>
        <blockquote><p><?= $R->nl($q['quote']) ?></p></blockquote>
        <figcaption><span class="s-quote-author"><?= $R->e($q['author']) ?></span><?php if (($q['role'] ?? '') !== ''): ?><span class="s-quote-role"><?= $R->e($q['role']) ?></span><?php endif; ?></figcaption>
      </figure>
<?php endforeach; ?>
    </div>
  </div>
</section>
