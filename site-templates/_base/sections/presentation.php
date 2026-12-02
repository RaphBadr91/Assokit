<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Présentation / mission : texte, image facultative, points forts. */
$d = $b['data'];
?>
<section class="s-section s-sec-presentation<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
<?php
$has_img = !empty($d['image']);
$aside = !$has_img && !empty($d['points']);
$cols = !$has_img && !$aside && mb_strlen((string)$d['text'], 'UTF-8') > 700;
?>
    <div class="s-pres<?= $has_img ? ' s-pres--img' : ($aside ? ' s-pres--aside' : ($cols ? ' s-pres--cols' : '')) ?>">
      <div class="s-pres-text s-prose">
<?php foreach (preg_split('/\R{2,}/u', trim((string)$d['text'])) as $para): ?>
        <p><?= $R->nl($para) ?></p>
<?php endforeach; ?>
<?php if (!empty($d['points']) && !$aside): ?>
        <ul class="s-points">
<?php foreach ($d['points'] as $pt): ?>
          <li><?= $R->icon('check') ?><span><?= $R->e($pt) ?></span></li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
      </div>
<?php if ($has_img): ?>
      <figure class="s-pres-media"><?= $R->img($d['image'], 's-pres-img') ?></figure>
<?php elseif ($aside): ?>
      <div class="s-pres-aside">
        <ul class="s-points">
<?php foreach ($d['points'] as $pt): ?>
          <li><?= $R->icon('check') ?><span><?= $R->e($pt) ?></span></li>
<?php endforeach; ?>
        </ul>
      </div>
<?php endif; ?>
    </div>
  </div>
</section>
