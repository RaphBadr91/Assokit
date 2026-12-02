<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Lien — appel à l'adhésion très visible : bande pleine en couleur principale, formes douces, gros bouton d'accent. */
$d = $b['data'];
?>
<section class="s-section s-sec-adhesion l-band" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <span class="l-shape l-shape--c" aria-hidden="true"></span>
  <div class="s-wrap">
    <div class="s-cta-box l-cta">
      <span class="l-cta-ico" aria-hidden="true"><?= $R->icon('users') ?></span>
      <div class="s-cta-text">
        <header class="s-sec-head">
          <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
          <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
        </header>
        <h3 class="s-cta-title"><?= $R->e($d['campaign']['name']) ?></h3>
<?php if (($d['campaign']['text'] ?? '') !== ''): ?>
        <p><?= $R->nl($d['campaign']['text']) ?></p>
<?php endif; ?>
      </div>
      <p class="s-cta-action"><a class="s-btn s-btn--primary" href="<?= $R->e($d['campaign']['href']) ?>"><?= $R->icon('users') ?><?= $R->e($d['campaign']['button_label']) ?></a></p>
    </div>
  </div>
</section>
