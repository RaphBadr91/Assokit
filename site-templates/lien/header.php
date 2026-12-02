<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/**
 * Lien — en-tête : marque, menu et rappel permanent du premier bouton du bandeau (icône selon sa cible).
 * En-tête : marque (logo + nom court) et menu. Menu mobile en <details>, sans JavaScript.
 * Sur grand écran, au-delà de 6 entrées, les dernières passent dans « Plus » (<details>, sans JavaScript) :
 * le menu tient toujours sur une ligne. Nom long ou menu chargé : la marque et le menu passent sur deux
 * rangées (classe s-header--long).
 */
$nav = $V['nav'] ?? [];
$brand = (string)($V['brand_name'] ?? $V['org_name']);
$main = count($nav) > 6 ? array_slice($nav, 0, 5) : $nav;
$more = count($nav) > 6 ? array_slice($nav, 5) : [];
$w = $more ? 80 : 0;
foreach ($main as $n) $w += mb_strlen((string)$n['label'], 'UTF-8') * 9 + 24;
$long = $w > 640 || mb_strlen($brand, 'UTF-8') > 36;
$cta = (($V['page'] ?? 'home') === 'home' && !empty($V['hero']['ctas'][0])) ? $V['hero']['ctas'][0] : null;
// Le bouton rappelé occupe une partie de la ligne : le menu passe plus tôt sur une seconde rangée.
if ($cta && $w > 470) $long = true;
$cta_icons = ['don' => 'heart', 'adhesion' => 'users', 'contact' => 'mail', 'evenements' => 'calendar', 'activites' => 'arrow-right', 'lien' => 'arrow-right'];
?>
<header class="s-header<?= $long ? ' s-header--long' : '' ?>">
  <div class="s-wrap s-header-in">
    <a class="s-brand" href="<?= $R->e($V['home_href']) ?>">
      <?= $R->img($V['logo'] ?? null, 's-logo', ['lazy' => false, 'decorative' => true]) ?>
      <span class="s-brand-name"><?= $R->e($brand) ?></span>
    </a>
<?php if ($cta): ?>
    <a class="s-btn s-btn--primary l-head-cta" href="<?= $R->e($cta['href']) ?>"<?= preg_match('#^https?://#i', (string)$cta['href']) ? ' rel="noopener noreferrer"' : '' ?>><?= $R->icon($cta_icons[$cta['type'] ?? ''] ?? 'arrow-right') ?><?= $R->e($cta['label']) ?></a>
<?php endif; ?>
<?php if ($nav): ?>
    <nav class="s-nav" aria-label="Menu principal">
      <ul>
<?php foreach ($main as $n): ?>
        <li><a href="<?= $R->e($n['href']) ?>"><?= $R->e($n['label']) ?></a></li>
<?php endforeach; ?>
<?php if ($more): ?>
        <li class="s-nav-more">
          <details>
            <summary>Plus<?= $R->icon('chevron-down') ?></summary>
            <ul>
<?php foreach ($more as $n): ?>
              <li><a href="<?= $R->e($n['href']) ?>"><?= $R->e($n['label']) ?></a></li>
<?php endforeach; ?>
            </ul>
          </details>
        </li>
<?php endif; ?>
      </ul>
    </nav>
    <details class="s-menu">
      <summary><?= $R->icon('menu') ?><span>Menu</span></summary>
      <nav aria-label="Menu principal (mobile)">
        <ul>
<?php foreach ($nav as $n): ?>
          <li><a href="<?= $R->e($n['href']) ?>"><?= $R->e($n['label']) ?></a></li>
<?php endforeach; ?>
        </ul>
      </nav>
    </details>
<?php elseif (($V['page'] ?? 'home') === 'mentions'): ?>
    <a class="s-header-back" href="<?= $R->e($V['home_href']) ?>">Retour à l’accueil</a>
<?php endif; ?>
  </div>
</header>
