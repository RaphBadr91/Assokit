<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Témoignages saisis par l'association (jamais inventés) : figure + blockquote + figcaption. */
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
    <div class="s-quotes">
<?php foreach ($d['items'] as $q): ?>
      <figure class="s-quote">
        <?= $R->icon('quote', 's-ico s-quote-ico') ?>
        <blockquote><p><?= $R->nl($q['quote']) ?></p></blockquote>
        <figcaption><span class="s-quote-author"><?= $R->e($q['author']) ?></span><?php if (($q['role'] ?? '') !== ''): ?><span class="s-quote-role"><?= $R->e($q['role']) ?></span><?php endif; ?></figcaption>
      </figure>
<?php endforeach; ?>
    </div>
  </div>
</section>
