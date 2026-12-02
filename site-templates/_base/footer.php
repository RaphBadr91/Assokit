<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Pied de page : identité, adresse courte, réseaux sociaux, mentions légales, « Site créé avec Assokit ». */
$social = $V['social'] ?? [];
?>
<footer class="s-footer">
  <div class="s-wrap s-footer-in">
    <div class="s-footer-id">
      <p class="s-footer-name"><?= $R->e($V['org_name']) ?></p>
<?php if (($V['address_short'] ?? '') !== ''): ?>
      <p class="s-footer-addr"><?= $R->e($V['address_short']) ?></p>
<?php endif; ?>
    </div>
<?php if ($social): ?>
    <ul class="s-social">
<?php foreach ($social as $s): ?>
      <li><a href="<?= $R->e($s['href']) ?>" rel="noopener noreferrer" aria-label="<?= $R->e($s['label']) ?>" title="<?= $R->e($s['label']) ?>"><?= $R->icon((string)$s['icon']) ?: $R->icon('globe') ?></a></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
  </div>
  <div class="s-wrap s-footer-bottom">
    <p class="s-footer-copy">© <?= $R->e($V['year']) ?> <?= $R->e($V['legal_name'] ?: $V['org_name']) ?></p>
    <p class="s-footer-links">
      <a href="<?= $R->e($V['mentions_href']) ?>">Mentions légales</a>
      <span aria-hidden="true">·</span>
<?php if (($V['assokit_href'] ?? '') !== ''): ?>
      <a href="<?= $R->e($V['assokit_href']) ?>" rel="noopener noreferrer">Site créé avec Assokit</a>
<?php else: ?>
      <span>Site créé avec Assokit</span>
<?php endif; ?>
    </p>
  </div>
</footer>
