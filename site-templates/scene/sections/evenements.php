<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Scène — programme façon affiche : grand bloc de date, titre en grand, lieu et horaire ; lignes séparées de filets épais. */
$d = $b['data'];
?>
<section class="s-section s-sec-evenements c-program-sec<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ol class="s-events c-program">
<?php foreach ($d['items'] as $ev): ?>
      <li class="s-event">
        <p class="s-event-date" aria-hidden="true"><span class="s-event-day"><?= $R->e($ev['day']) ?></span><span class="s-event-month"><?= $R->e($ev['month']) ?></span></p>
        <div class="s-event-body">
          <h3 class="s-event-title"><a href="<?= $R->e($ev['href']) ?>"><?= $R->e($ev['title']) ?></a></h3>
          <p class="s-event-meta"><?= $R->icon('clock') ?><time datetime="<?= $R->e($ev['start']) ?>"><?= $R->e($ev['date_label']) ?></time></p>
<?php if (($ev['location'] ?? '') !== ''): ?>
          <p class="s-event-meta"><?= $R->icon('map-pin') ?><span><?= $R->e($ev['location']) ?></span></p>
<?php endif; ?>
        </div>
        <span class="c-program-arrow" aria-hidden="true"><?= $R->icon('arrow-right') ?></span>
      </li>
<?php endforeach; ?>
    </ol>
  </div>
</section>
