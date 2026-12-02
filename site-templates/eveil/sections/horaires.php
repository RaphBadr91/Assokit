<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Éveil — horaires très lisibles : lignes en cartes arrondies, jours en pastille, heures en gros avec horloge. */
$d = $b['data'];
?>
<section class="s-section s-sec-horaires<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
<?php
$cols = ['label' => 'Activité', 'jours' => 'Jours', 'heures' => 'Horaires', 'lieu' => 'Lieu'];
foreach ($cols as $c => $l) { $any = false; foreach ($d['items'] as $it) if (trim((string)($it[$c] ?? '')) !== '') { $any = true; break; } if (!$any) unset($cols[$c]); }
$first = array_key_first($cols);
?>
    <div class="s-table-wrap v-hours">
      <table class="s-table">
        <thead><tr><?php foreach ($cols as $l): ?><th scope="col"><?= $R->e($l) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
<?php foreach ($d['items'] as $it): ?>
          <tr><?php foreach ($cols as $c => $l): ?><?php if ($c === $first): ?><th scope="row" data-l="<?= $R->e($l) ?>"><?= $R->e($it[$c] ?? '') ?></th><?php else: ?><td data-l="<?= $R->e($l) ?>" class="v-col-<?= $R->e($c) ?>"><?php if ($c === 'jours' && trim((string)($it[$c] ?? '')) !== ''): ?><span class="v-pill"><?= $R->e($it[$c]) ?></span><?php elseif ($c === 'heures' && trim((string)($it[$c] ?? '')) !== ''): ?><span class="v-time"><?= $R->icon('clock') ?><span><?= $R->e($it[$c]) ?></span></span><?php else: ?><?= $R->e($it[$c] ?? '') ?><?php endif; ?></td><?php endif; ?><?php endforeach; ?></tr>
<?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
