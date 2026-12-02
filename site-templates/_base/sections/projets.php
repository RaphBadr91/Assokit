<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Projets (pages publiques Assokit) : cartes avec lien. */
$d = $b['data'];
?>
<section class="s-section s-sec-projets<?= $i % 2 ? ' s-alt' : '' ?>" id="<?= $R->e($b['anchor']) ?>" aria-labelledby="<?= $R->e($b['anchor']) ?>-t">
  <div class="s-wrap">
    <header class="s-sec-head">
      <h2 id="<?= $R->e($b['anchor']) ?>-t"><?= $R->e($b['title']) ?></h2>
<?php if (($b['intro'] ?? '') !== ''): ?>
      <p class="s-sec-intro"><?= $R->nl($b['intro']) ?></p>
<?php endif; ?>
    </header>
    <ul class="s-cards s-projects">
<?php foreach ($d['items'] as $p): ?>
      <li class="s-card">
        <div class="s-card-body">
          <h3 class="s-card-title"><?= $R->e($p['name']) ?></h3>
<?php if (($p['excerpt'] ?? '') !== ''): ?>
          <p><?= $R->e($p['excerpt']) ?></p>
<?php endif; ?>
          <p class="s-card-more"><a class="s-more" href="<?= $R->e($p['href']) ?>">Découvrir le projet<span class="s-sr"> : <?= $R->e($p['name']) ?></span><?= $R->icon('arrow-right') ?></a></p>
        </div>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
