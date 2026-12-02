<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Horizon — équipe en annuaire : vignette ronde ou initiales, nom, fonction ; grille à filets fins. */
$d = $b['data'];
?>
<section class="s-section s-sec-equipe<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ul class="s-team h-team">
<?php foreach ($d['items'] as $m):
    $nm = trim((string)($m['name'] ?? ''));
    $ini = '';
    foreach (preg_split('/[\s\-]+/u', $nm !== '' ? $nm : (string)($m['role'] ?? '')) as $w) { if ($w !== '' && mb_strlen($ini, 'UTF-8') < 2) $ini .= mb_strtoupper(mb_substr($w, 0, 1, 'UTF-8'), 'UTF-8'); }
?>
      <li class="s-member">
<?php if (!empty($m['image'])): ?>
        <?= $R->img($m['image'], 's-member-img', ['decorative' => true]) ?>
<?php else: ?>
        <span class="s-member-ini" aria-hidden="true"><?= $R->e($ini) ?></span>
<?php endif; ?>
        <div class="s-member-body">
<?php if ($nm !== ''): ?>
          <h3 class="s-member-name"><?= $R->e($nm) ?></h3>
<?php endif; ?>
<?php if (($m['role'] ?? '') !== ''): ?>
          <p class="s-member-role"><?= $R->e($m['role']) ?></p>
<?php endif; ?>
<?php if (($m['text'] ?? '') !== ''): ?>
          <p class="s-member-text"><?= $R->e($m['text']) ?></p>
<?php endif; ?>
        </div>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
