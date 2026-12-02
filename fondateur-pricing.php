<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
require_once __DIR__ . '/superadmin-layout.php';
require_once __DIR__ . '/sa-permissions.php';
require_once __DIR__ . '/includes-pricing.php';
require_once __DIR__ . '/sa-plan-state-helpers.php';
@require_once __DIR__ . '/plan-helpers.php';
require_once __DIR__ . '/stripe-plan-change-helpers.php';
require_login();
$user = sa_require_super_admin();
// Tarifs, plans et Stripe : Fondateur uniquement (section Pilotage Fondateur)
sa_require_capability('can_manage_billing_config');

// ------------------------------------------------------------------------------------------------
// Option « Site internet Assokit » : prix HT (création + mensualité) et mise en vente, dans la table
// asso_options (migration 2026-11-12-site-internet.sql). Les prix sont figés sur chaque commande : un
// nouveau prix ne concerne que les nouvelles commandes, une fois « Configurer Stripe automatiquement »
// relancé (nouveaux prix Stripe, les anciens restent prélevés sur les abonnements en place).
// ------------------------------------------------------------------------------------------------
if (!function_exists('ak_stripe_config_get') && is_file(__DIR__ . '/stripe-config-helpers.php')) require_once __DIR__ . '/stripe-config-helpers.php';
$site_flash = $_SESSION['flash_fondateur_pricing'] ?? null;
unset($_SESSION['flash_fondateur_pricing']);
$site_row = ak_site_option_db($pdo);          // null : table asso_options absente (migration à passer)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'site_option') {
    if (!check_csrf($_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Requête invalide (jeton CSRF manquant ou expiré).'); }
    // « 60 », « 60,00 », « 60.5 », « 1 200,00 € » → centimes ; null si la saisie n'est pas un montant
    $eur_to_cents = static function ($v): ?int {
        $v = str_replace([' ', "\u{00A0}", "\u{202F}", '€'], '', trim(is_string($v) ? $v : ''));
        $v = str_replace(',', '.', $v);
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $v)) return null;
        return (int)round((float)$v * 100);
    };
    $new_setup = $eur_to_cents($_POST['setup_eur'] ?? '');
    $new_monthly = $eur_to_cents($_POST['monthly_eur'] ?? '');
    $new_sellable = !empty($_POST['is_sellable']) ? 1 : 0;
    $msg = null;
    if ($site_row === null) {
        $msg = ['type' => 'error', 'msg' => 'La table de l’option n’existe pas encore : passez la migration 2026-11-12-site-internet.sql, puis recommencez.'];
    } elseif ($new_setup === null || $new_setup > 1000000) {
        $msg = ['type' => 'error', 'msg' => 'Frais de création invalides : indiquez un montant HT en euros (par exemple 60,00), 10 000 € au plus.'];
    } elseif ($new_monthly === null || $new_monthly < 100 || $new_monthly > 100000) {
        $msg = ['type' => 'error', 'msg' => 'Mensualité invalide : indiquez un montant HT en euros entre 1,00 et 1 000,00 (par exemple 15,00).'];
    } else {
        try {
            $pdo->prepare("INSERT INTO asso_options (slug, label, setup_cents, monthly_cents, commitment_months, is_sellable, updated_at)
                           VALUES (?, 'Site internet Assokit', ?, ?, ?, ?, NOW())
                           ON DUPLICATE KEY UPDATE setup_cents = VALUES(setup_cents), monthly_cents = VALUES(monthly_cents),
                                                   is_sellable = VALUES(is_sellable), updated_at = NOW()")
                ->execute([AK_SITE_OPTION_SLUG, $new_setup, $new_monthly, (int)AK_SITE_MIN_MONTHS, $new_sellable]);
            $price_changed = $new_setup !== (int)$site_row['setup'] || $new_monthly !== (int)$site_row['monthly'];
            sa_log_action((int)$user['id'], 'site_option_update', null, null, [
                'avant' => ['setup_cents' => (int)$site_row['setup'], 'monthly_cents' => (int)$site_row['monthly'], 'is_sellable' => !empty($site_row['sellable']) ? 1 : 0],
                'apres' => ['setup_cents' => $new_setup, 'monthly_cents' => $new_monthly, 'is_sellable' => $new_sellable],
            ]);
            // Relevé public (uploads/offer-price.json, clé « site ») réécrit tout de suite : l'accueil suit
            try { ak_pricing_state($pdo); } catch (Throwable $e) {}
            $msg = ['type' => 'success', 'msg' => 'Option Site internet enregistrée : ' . ak_price_eur($new_setup) . "\u{00A0}HT de création, puis " . ak_price_eur($new_monthly) . "\u{00A0}HT/mois, "
                . ($new_sellable ? 'proposée à la vente.' : 'retirée de la vente (plus aucune page ne la présente, aucune nouvelle commande).')
                . ($price_changed ? ' Un nouveau prix ne concerne que les nouvelles commandes ; relancez « Configurer Stripe automatiquement » pour créer les prix Stripe correspondants.' : '')];
        } catch (Throwable $e) {
            error_log('[fondateur-pricing] option site : ' . get_class($e) . ' ' . $e->getMessage());
            $msg = ['type' => 'error', 'msg' => 'Enregistrement impossible. Réessayez ou contactez le support technique.'];
        }
    }
    $_SESSION['flash_fondateur_pricing'] = $msg;
    header('Location: /fondateur-pricing#option-site-internet', true, 303);
    exit;
}

// Grille 2026 : formules vendues (visibles), puis formules techniques jamais vendues (offre fondateur,
// essai, Démarrage, lignes Sur-mesure propres à un client), avec le nombre d'abonnés de chacune
$all_plans = $pdo->query("SELECT * FROM asso_plans ORDER BY is_visible DESC, display_order ASC, price_cents ASC, id ASC")->fetchAll();
$plans = array_values(array_filter($all_plans, fn($p) => !empty($p['is_visible'])));
$hidden_plans = array_values(array_filter($all_plans, fn($p) => empty($p['is_visible'])));
$plan_subs = [];
try {
    $plan_subs = $pdo->query("SELECT s.plan_id, COUNT(*) FROM organizations o
        JOIN asso_subscriptions s ON s.id = (SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id WHERE s2.org_id = o.id ORDER BY " . ak_sub_order('s2') . " LIMIT 1)
        WHERE o.deleted_at IS NULL AND COALESCE(o.slug, '') NOT LIKE 'demo%' AND s.status IN ('active', 'trial', 'overdue')
        GROUP BY s.plan_id")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) {}
$orgs  = $pdo->query("SELECT id, name, legal_form, vat_subject, siret, plan FROM organizations ORDER BY name LIMIT 200")->fetchAll();
$sim_org_id = (int)($_GET['org'] ?? 0);
$sim_cycle  = 'monthly';   // abonnement mensuel uniquement : la formule annuelle (-15 %) n'est plus vendue
$sim_org    = null;
foreach ($orgs as $o) { if ((int)$o['id'] === $sim_org_id) { $sim_org = $o; break; } }
// Plan réel de l'organisation simulée (même vérité que la fiche association : un essai est à 0 €)
$sim_state = $sim_org ? ak_org_plan_state($pdo, (int)$sim_org['id']) : null;
// TVA réellement appliquée : celle de la plateforme (ak_vat_applicable_rate, réglage Stripe), la même
// pour toutes les structures, sur la page de paiement, dans Stripe et sur « Mon abonnement ». Le prix
// d'un plan (asso_plans.price_cents) est HT. Paiement sur facture : TVA de la société émettrice
// (ak_manual_invoice_vat_rate, cron-job-renouvellements.php).
$vat_rate = ak_vat_rate_for_display($pdo);
$invoice_vat_rate = ak_manual_invoice_vat_rate($pdo);
$vat_mismatch = $vat_rate !== null && (($vat_rate > 0) !== ($invoice_vat_rate !== null));
// Option Site internet : prix affichés (base, sinon repli), prix Stripe enregistrés, commandes en cours
$site_opt = ak_site_option_price($pdo);
$site_stripe = [
    'monthly' => function_exists('ak_stripe_config_get') ? (string)ak_stripe_config_get($pdo, 'site_monthly_price_id', '') : '',
    'setup'   => function_exists('ak_stripe_config_get') ? (string)ak_stripe_config_get($pdo, 'site_setup_price_id', '') : '',
];
$site_summary = null;
if ($site_row !== null) {
    if (!function_exists('ak_site_mrr_summary') && is_file(__DIR__ . '/site-billing-helpers.php')) {
        try { require_once __DIR__ . '/site-billing-helpers.php'; } catch (Throwable $e) {}
    }
    if (function_exists('ak_site_mrr_summary')) {
        try { $site_summary = ak_site_mrr_summary($pdo); } catch (Throwable $e) { $site_summary = null; }
    }
}
$sim_pay_mode = '';
if ($sim_org) {
    try {
        $pm = $pdo->prepare("SELECT s.payment_mode FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.plan_id WHERE s.org_id = ? ORDER BY " . ak_sub_order('s') . " LIMIT 1");
        $pm->execute([(int)$sim_org['id']]);
        $sim_pay_mode = (string)$pm->fetchColumn();
    } catch (Throwable $e) {}
}

sa_render_head('Tarifs & TVA');
sa_render_sidebar('fondateur-pricing');
?>
<main class="sa-main">
  <div class="sa-page">
    <div class="sa-pg-head">
      <div>
        <h1>💶 Tarifs &amp; facturation</h1>
        <p>Formules Essentiel, Pro, Équipe et Sur-mesure : prix HT (TVA de la plateforme en sus si elle s’applique), abonnement mensuel sans engagement. Option Site internet : frais de création, puis mensualité, 12 mois minimum.</p>
      </div>
      <div style="display:flex;gap:8px;">
        <a href="/fondateur-plans" class="sa-btn sa-btn-ghost">⚙️ Modifier les plans</a>
        <a href="/fondateur-stripe-config" class="sa-btn sa-btn-violet">💳 Stripe</a>
      </div>
    </div>

    <section class="sa-card">
      <h2>🧮 Simulateur de facturation</h2>
      <form method="GET" class="ap-sim-form">
        <div>
          <label>Organisation</label>
          <select name="org" onchange="this.form.submit()">
            <option value="0">— Aucune —</option>
            <?php foreach ($orgs as $o): ?>
            <option value="<?= (int)$o['id'] ?>" <?= $sim_org_id===(int)$o['id']?'selected':'' ?>>
              <?= htmlspecialchars($o['name']) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
      </form>
      <?php if ($sim_org): ?>
      <div class="ap-sim-info">
        <strong><?= htmlspecialchars($sim_org['name']) ?></strong> ·
        Plan actuel : <strong><?= h($sim_state['plan_label']) ?></strong> (<?= h($sim_state['badge']) ?><?= ($sim_state['is_trial'] || $sim_state['trial_expired']) ? ' · 0 €' : '' ?>) ·
        <?php if ($sim_pay_mode === 'stripe'): ?>
          <span class="ap-tag ap-tag-co">Carte bancaire (Stripe)</span>
        <?php elseif ($sim_pay_mode === 'free_grant'): ?>
          <span class="ap-tag ap-tag-asso">Offert</span>
        <?php else: ?>
          <span class="ap-tag ap-tag-asso">Paiement sur facture</span>
        <?php endif; ?>
        <?php if (!($sim_state['is_trial'] || $sim_state['trial_expired']) && (int)$sim_state['price_cents'] > 0 && $sim_pay_mode !== 'free_grant'): ?>
          · facturé <strong><?= h(ak_price_split((int)$sim_state['price_cents'], $sim_pay_mode === 'stripe' ? $vat_rate : ($invoice_vat_rate ?? 0.0))['label']) ?></strong>
        <?php endif; ?>
      </div>
      <?php else: ?>
      <div class="ap-sim-info ap-muted">Sélectionne une orga pour voir son plan et le montant facturé.</div>
      <?php endif; ?>
      <?php if ($vat_mismatch): ?>
      <div class="ap-sim-info" style="border:1px solid #92400E;">⚠️ TVA incohérente : Stripe <?= $vat_rate > 0 ? 'ajoute ' . h(rtrim(rtrim(number_format($vat_rate, 2, ',', ''), '0'), ',')) . ' % de TVA' : 'ne facture pas de TVA' ?>, alors que la société est déclarée <?= $invoice_vat_rate !== null ? 'assujettie' : 'non assujettie' ?> (factures sur facture <?= $invoice_vat_rate !== null ? 'avec TVA' : 'sans TVA' ?>). Alignez <a href="/fondateur-stripe-config" style="color:#FCD34D;">Stripe › TVA</a> et les paramètres de la société.</div>
      <?php endif; ?>
    </section>

    <section class="ap-plans-grid">
      <?php foreach ($plans as $plan):
        $is_featured = !empty($plan['is_featured']);
        $is_quote = (!empty($plan['is_custom_quote']) || $plan['slug'] === 'sur-mesure') && (int)$plan['price_cents'] === 0;
        $badge = $is_featured && function_exists('ak_plan_badge') ? ak_plan_badge($pdo, (string)$plan['slug']) : null;
        $summary = function_exists('ak_plan_public_summary') ? ak_plan_public_summary($plan) : [];
        $n_subs = (int)($plan_subs[$plan['id']] ?? 0);
      ?>
      <article class="ap-plan <?= $is_featured ? 'is-featured' : '' ?>">
        <header>
          <h3><?= h(ak_plan_label((string)$plan['slug'], $plan['name'] ?? null)) ?><?php if ($badge): ?> <span class="ap-tag ap-tag-badge"><?= h($badge) ?></span><?php endif; ?></h3>
          <?php if (!empty($plan['tagline'])): ?><div class="ap-plan-tag"><?= h($plan['tagline']) ?></div><?php endif; ?>
        </header>
        <div class="ap-plan-prices">
          <?php if ($is_quote): ?>
            <div class="ap-plan-amt"><?= h(defined('AK_PRICE_MASK') ? AK_PRICE_MASK : "****,**\u{00A0}€\u{00A0}HT/mois") ?></div>
            <div class="ap-plan-detail">Sur devis — nous contacter</div>
          <?php elseif ((int)$plan['price_cents'] <= 0): ?>
            <div class="ap-plan-amt">0 €</div>
          <?php else: $p = ak_price_split((int)$plan['price_cents'], $vat_rate); ?>
            <div class="ap-plan-amt-billed"><?= h($p['ht']) ?> <span class="ap-plan-unit">HT<?= pricing_label_period($sim_cycle) ?></span></div>
            <div class="ap-plan-detail">
              <?php if ($p['has_vat']): ?>+ TVA <?= h($p['rate_label']) ?> (<?= h($p['vat']) ?>) = <?= h($p['ttc']) ?> TTC
              <?php elseif ($p['vat_known']): ?><?= h(ak_pc_vat_note(0.0)) ?>
              <?php else: ?>TVA de la plateforme indisponible<?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
        <div class="ap-plan-limits">
          <ul>
            <?php foreach ($summary as $line): ?><li>✓ <?= h($line) ?></li><?php endforeach; ?>
            <li class="ap-muted-li">🧾 <?= $n_subs ?> association<?= $n_subs > 1 ? 's' : '' ?> sur cette formule (hors démos)</li>
            <?php if (!$is_quote && (int)$plan['price_cents'] > 0): ?>
              <li class="ap-muted-li">💳 Prix Stripe : <?= !empty($plan['stripe_price_id_monthly']) ? '<code>' . h($plan['stripe_price_id_monthly']) . '</code>' : 'pas encore créé (« Configurer Stripe automatiquement »)' ?></li>
            <?php endif; ?>
          </ul>
        </div>
      </article>
      <?php endforeach; ?>
    </section>

    <section class="sa-card" id="option-site-internet">
      <h2>🌐 Option Site internet</h2>
      <?php if ($site_flash): ?>
      <div class="ap-sim-info" style="margin:0 0 14px;border:1px solid <?= $site_flash['type'] === 'success' ? '#065F46' : '#92400E' ?>;"><?= $site_flash['type'] === 'success' ? '✅' : '⚠️' ?> <?= h($site_flash['msg']) ?></div>
      <?php endif; ?>
      <?php $sp_setup = $site_opt['setup']; $sp_month = $site_opt['monthly']; ?>
      <div class="ap-site-grid">
        <div>
          <div class="ap-plan-amt-billed"><?= h($sp_setup['ht']) ?> <span class="ap-plan-unit">HT de création</span></div>
          <div class="ap-plan-detail"><?php if ($sp_setup['has_vat']): ?>+ TVA <?= h($sp_setup['rate_label']) ?> (<?= h($sp_setup['vat']) ?>) = <?= h($sp_setup['ttc']) ?> TTC<?php elseif ($sp_setup['vat_known']): ?>TVA non applicable<?php else: ?>TVA de la plateforme indisponible<?php endif; ?></div>
          <div class="ap-plan-amt-billed" style="margin-top:12px;"><?= h($sp_month['ht']) ?> <span class="ap-plan-unit">HT/mois</span></div>
          <div class="ap-plan-detail"><?php if ($sp_month['has_vat']): ?>+ TVA <?= h($sp_month['rate_label']) ?> (<?= h($sp_month['vat']) ?>) = <?= h($sp_month['ttc']) ?> TTC<?php elseif ($sp_month['vat_known']): ?>TVA non applicable<?php else: ?>TVA de la plateforme indisponible<?php endif; ?></div>
          <div class="ap-plan-detail" style="margin-top:8px;">Engagement minimum de <?= (int)$site_opt['min_months'] ?> mois à compter de la première mensualité, puis mensuel, résiliable (CGU, article 4 bis).</div>
        </div>
        <div class="ap-plan-limits">
          <ul>
            <li>✓ État : <?php if ($site_row === null): ?><span class="ap-tag ap-tag-asso">Migration à passer</span><?php elseif ($site_opt['sellable']): ?><span class="ap-tag ap-tag-badge">Proposée à la vente</span><?php else: ?><span class="ap-tag ap-tag-asso">Pas proposée à la vente</span><?php endif; ?></li>
            <li class="ap-muted-li">💳 Prix Stripe mensuel : <?= $site_stripe['monthly'] !== '' ? '<code>' . h($site_stripe['monthly']) . '</code>' : 'pas encore créé (« Configurer Stripe automatiquement »)' ?></li>
            <li class="ap-muted-li">💳 Prix Stripe de création : <?= $site_stripe['setup'] !== '' ? '<code>' . h($site_stripe['setup']) . '</code>' : 'pas encore créé (« Configurer Stripe automatiquement »)' ?></li>
            <?php if ($site_summary): ?>
            <li class="ap-muted-li">🧾 <?= (int)$site_summary['count'] ?> site<?= (int)$site_summary['count'] > 1 ? 's' : '' ?> facturé<?= (int)$site_summary['count'] > 1 ? 's' : '' ?> (<?= h(ak_price_eur((int)$site_summary['mrr_cents'])) ?> HT/mois) · <?= (int)$site_summary['pending'] ?> commande<?= (int)$site_summary['pending'] > 1 ? 's' : '' ?> en attente de paiement · <?= (int)$site_summary['overdue'] ?> en retard · <?= (int)$site_summary['to_prepare'] ?> à préparer (hors démos)</li>
            <?php endif; ?>
          </ul>
        </div>
      </div>
      <?php if ($site_row === null): ?>
      <p class="ap-foot">Lecture seule : la table de l’option n’existe pas encore (migration à passer : <code>php migrations/run.php 2026-11-12-site-internet.sql</code>). Les montants ci-dessus sont les valeurs de repli ; l’option n’est proposée nulle part tant que la migration n’est pas passée.</p>
      <?php else: ?>
      <form method="post" action="/fondateur-pricing#option-site-internet" class="ap-site-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrf_token') ? csrf_token() : ($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="site_option">
        <div>
          <label for="ap-site-setup">Frais de création (€ HT)</label>
          <input type="text" id="ap-site-setup" name="setup_eur" inputmode="decimal" required value="<?= h(number_format((int)$site_opt['setup_cents'] / 100, 2, ',', '')) ?>">
        </div>
        <div>
          <label for="ap-site-monthly">Mensualité (€ HT)</label>
          <input type="text" id="ap-site-monthly" name="monthly_eur" inputmode="decimal" required value="<?= h(number_format((int)$site_opt['monthly_cents'] / 100, 2, ',', '')) ?>">
        </div>
        <label class="ap-site-check"><input type="checkbox" name="is_sellable" value="1"<?= $site_opt['sellable'] ? ' checked' : '' ?>> Proposée à la vente (Tarifs, CGU, accueil, Mon abonnement)</label>
        <button type="submit" class="sa-btn sa-btn-violet">Enregistrer</button>
      </form>
      <p class="ap-foot">Un nouveau prix ne concerne que les nouvelles commandes (les commandes passées gardent leur prix) ; relancez <a href="/fondateur-stripe-config" style="color:#FCD34D;">« Configurer Stripe automatiquement »</a> pour créer les prix Stripe correspondants. Sans ces prix, ou tant que les paiements Stripe ne sont pas activés, l’option se commande par virement.</p>
      <p class="ap-foot">Suspension manuelle d’une association : son site n’est plus public, mais la facturation de l’option n’est pas modifiée d’office ; arrêtez-la vous-même<?= is_file(__DIR__ . '/fondateur-sites.php') ? ' depuis <a href="/fondateur-sites" style="color:#FCD34D;">Sites internet</a>' : '' ?> si besoin.</p>
      <?php endif; ?>
    </section>

    <?php if ($hidden_plans): ?>
    <section class="sa-card">
      <h2>🔒 Formules techniques (jamais vendues, jamais sur la page Tarifs)</h2>
      <table class="ap-rules">
        <thead><tr><th>Formule</th><th>Rôle</th><th>Prix</th><th>Volumes</th><th>Associations</th></tr></thead>
        <tbody>
        <?php foreach ($hidden_plans as $hp):
            $role = $hp['slug'] === 'fondateur' ? 'Clients de la première heure : fonctions actuelles, prix garanti 12 mois (cli-rattacher-fondateur.php). Payée sur facture ; prix Stripe à part (jamais vendue en ligne).'
                : ($hp['slug'] === 'pro-essai' || !empty($hp['is_trial']) ? 'Essai gratuit de 14 jours (fonctions Pro)'
                : ($hp['slug'] === 'demarrage' ? 'Accès limité : fin d’essai non convertie, résiliation, impayé'
                : (!empty($hp['is_custom_quote']) ? 'Sur-mesure propre à un client' : 'Ancienne formule, masquée'))); ?>
          <tr>
            <td><strong><?= h(ak_plan_label((string)$hp['slug'], $hp['name'] ?? null)) ?></strong> <code><?= h($hp['slug']) ?></code></td>
            <td><?= h($role) ?></td>
            <td style="white-space:nowrap;"><?= (int)$hp['price_cents'] > 0 ? h(ak_pc_price_label((int)$hp['price_cents'], $vat_rate)) : '—' ?></td>
            <td><?= h(implode(' · ', function_exists('ak_plan_public_summary') ? ak_plan_public_summary($hp) : [])) ?></td>
            <td><?= (int)($plan_subs[$hp['id']] ?? 0) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="ap-foot">Changement de formule par les associations : montée immédiate au prorata, baisse à la fin du mois payé (stripe-change-plan). Sans Stripe : baisse programmée, montée sur demande au support.</p>
    </section>
    <?php endif; ?>

    <section class="sa-card">
      <h2>📋 Règles d'application TVA</h2>
      <table class="ap-rules">
        <thead><tr><th>Paiement</th><th>Montant facturé</th><th>TVA</th></tr></thead>
        <tbody>
          <tr><td><strong>Carte bancaire (Stripe)</strong></td><td>Prix HT du plan + TVA = TTC, pour toutes les structures</td><td><span class="ap-tag ap-tag-co"><?= $vat_rate === null ? '—' : ($vat_rate > 0 ? h(rtrim(rtrim(number_format($vat_rate, 2, ',', ''), '0'), ',')) . ' %' : 'non applicable') ?></span> <a href="/fondateur-stripe-config" style="color:#FCD34D;font-size:12px;">Stripe › TVA</a></td></tr>
          <tr><td><strong>Paiement sur facture</strong></td><td>Prix HT du plan + TVA = TTC (renouvellement mensuel automatique)</td><td><span class="ap-tag ap-tag-asso"><?= $invoice_vat_rate !== null ? h(rtrim(rtrim(number_format($invoice_vat_rate, 2, ',', ''), '0'), ',')) . ' %' : 'non applicable (art. 293 B du CGI)' ?></span> société <?= $invoice_vat_rate !== null ? 'assujettie' : 'non assujettie' ?></td></tr>
        </tbody>
      </table>
      <p class="ap-foot">Le prix d’un plan est saisi HT (<a href="/fondateur-plans" style="color:#FCD34D;">Modifier les plans</a>). Le client voit le même montant sur la page Tarifs, la page de paiement et « Mon abonnement ».</p>
    </section>
  </div>
</main>
<style>
.sa-page { max-width: 1200px; margin: 0 auto; padding: 24px 22px; color: #fff; }
.sa-pg-head { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; flex-wrap: wrap; gap: 14px; }
.sa-pg-head h1 { font-size: 24px; margin: 0 0 4px; color: #fff; }
.sa-pg-head p { color: #64748B; margin: 0; font-size: 14px; }
.sa-card { background: #1E293B; border: 1px solid #334155; border-radius: 14px; padding: 20px 22px; margin-bottom: 18px; }
.sa-card h2 { font-size: 14px; margin: 0 0 14px; color: #FCD34D; text-transform: uppercase; letter-spacing: 0.04em; font-weight: 700; padding-bottom: 8px; border-bottom: 1px solid #334155; }
.ap-sim-form { display: grid; grid-template-columns: minmax(0, 560px); gap: 12px; }
.ap-sim-form label { display: block; font-size: 11px; color: #64748B; text-transform: uppercase; letter-spacing: 0.04em; font-weight: 700; margin-bottom: 4px; }
.ap-sim-form select { width: 100%; padding: 9px 12px; border: 1px solid #475569; background: #0F172A; color: #fff; border-radius: 8px; font-size: 14px; font-family: inherit; }
.ap-sim-info { margin-top: 14px; padding: 10px 14px; background: #0F172A; border-radius: 8px; font-size: 13px; color: #E2E8F0; }
.ap-muted { color: #64748B; }
.ap-tag { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; }
.ap-tag-co { background: #1E40AF; color: #DBEAFE; }
.ap-tag-asso { background: #92400E; color: #FEF3C7; }
.ap-tag-badge { background: #065F46; color: #D1FAE5; vertical-align: middle; margin-left: 6px; }
.ap-muted-li { color: #94A3B8 !important; font-size: 12px !important; }
.ap-plan-limits code, .ap-rules code { font-size: 11px; background: #0F172A; padding: 1px 5px; border-radius: 4px; color: #FCD34D; overflow-wrap: anywhere; }
.ap-plans-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; margin-bottom: 18px; }
.ap-plan { background: #1E293B; border: 1px solid #334155; border-radius: 14px; padding: 20px 22px; }
.ap-plan.is-featured { border: 2px solid #FCD34D; box-shadow: 0 8px 24px rgba(252,211,77,0.15); }
.ap-plan h3 { margin: 0 0 4px; font-size: 18px; color: #fff; }
.ap-plan-tag { font-size: 11px; color: #64748B; text-transform: uppercase; letter-spacing: 0.04em; font-weight: 700; }
.ap-plan-prices { margin: 16px 0; padding: 14px 0; border-top: 1px solid #334155; border-bottom: 1px solid #334155; }
.ap-plan-amt { font-size: 24px; font-weight: 800; color: #64748B; }
.ap-plan-amt-billed { font-size: 28px; font-weight: 800; color: #fff; line-height: 1.1; }
.ap-plan-unit { font-size: 13px; color: #64748B; font-weight: 600; margin-left: 4px; }
.ap-plan-detail { font-size: 12px; color: #64748B; margin-top: 4px; }
.ap-plan-eq { font-size: 12px; color: #34D399; font-weight: 600; margin-top: 4px; }
.ap-plan-limits ul { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 4px; }
.ap-plan-limits li { font-size: 13px; color: #CBD5E1; }
.ap-rules { width: 100%; border-collapse: collapse; }
.ap-rules th { text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.04em; color: #64748B; border-bottom: 1px solid #334155; }
.ap-rules td { padding: 10px; font-size: 13px; border-bottom: 1px solid #334155; color: #E2E8F0; }
.ap-rules code { font-size: 11.5px; background: #0F172A; padding: 2px 6px; border-radius: 4px; color: #FCD34D; }
.ap-foot { margin: 14px 0 0; font-size: 12px; color: #64748B; }
.ap-site-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); gap: 18px; }
.ap-site-form { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; margin-top: 16px; padding-top: 14px; border-top: 1px solid #334155; }
.ap-site-form label { display: block; font-size: 11px; color: #64748B; text-transform: uppercase; letter-spacing: 0.04em; font-weight: 700; margin-bottom: 4px; }
.ap-site-form input[type="text"] { width: 140px; padding: 9px 12px; border: 1px solid #475569; background: #0F172A; color: #fff; border-radius: 8px; font-size: 14px; font-family: inherit; }
.ap-site-form .ap-site-check { display: flex; align-items: center; gap: 8px; text-transform: none; letter-spacing: 0; font-size: 13px; color: #E2E8F0; font-weight: 600; margin: 0 0 8px; }
@media (max-width: 720px) { .ap-sim-form { grid-template-columns: 1fr; } .ap-site-grid { grid-template-columns: minmax(0, 1fr); } }
</style>
