<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Contact : e-mail, téléphone, adresse et lien vers la carte (aucun service tiers chargé). */
$d = $b['data'];
?>
<section class="s-section s-sec-contact<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <address class="s-contact">
<?php if (($d['email'] ?? '') !== '' && ($d['mailto'] ?? '') !== ''): ?>
      <p class="s-contact-row"><?= $R->icon('mail', 's-ico s-contact-ico') ?><span><span class="s-contact-l">E-mail</span><a href="<?= $R->e($d['mailto']) ?>"><?= preg_replace('/([@.])/', '$1<wbr>', $R->e($d['email'])) /* coupures propres d'une adresse longue */ ?></a></span></p>
<?php endif; ?>
<?php if (($d['phone'] ?? '') !== ''): ?>
      <p class="s-contact-row"><?= $R->icon('phone', 's-ico s-contact-ico') ?><span><span class="s-contact-l">Téléphone</span><?php if (($d['tel'] ?? '') !== ''): ?><a href="<?= $R->e($d['tel']) ?>"><?= $R->e($d['phone']) ?></a><?php else: ?><?= $R->e($d['phone']) ?><?php endif; ?></span></p>
<?php endif; ?>
<?php if (($d['adresse'] ?? '') !== ''): ?>
      <p class="s-contact-row"><?= $R->icon('map-pin', 's-ico s-contact-ico') ?><span><span class="s-contact-l">Adresse</span><span><?= $R->nl($d['adresse']) ?></span><?php if (!empty($d['map_href'])): ?><a class="s-more" href="<?= $R->e($d['map_href']) ?>" rel="noopener noreferrer">Voir sur la carte<?= $R->icon('arrow-right') ?></a><?php endif; ?></span></p>
<?php endif; ?>
    </address>
  </div>
</section>
