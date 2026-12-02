<?php if (!defined('AK_SITE_RENDER')) { http_response_code(404); exit; }
/** Affiché quand le site n'a encore aucune section remplie. */
?>
<section class="s-section s-empty" aria-label="Site en préparation">
  <div class="s-wrap s-narrow">
    <p class="s-empty-text">Ce site est en cours de rédaction. Revenez bientôt pour découvrir <?= $R->e($V['org_name']) ?>.</p>
  </div>
</section>
