<?php
/**
 * cli-formule-annuelle.php — formule annuelle (12 mois payés 10, « 2 mois offerts ») : état, prix Stripe, ouverture.
 * Ligne de commande uniquement (annual-billing-helpers.php, docs/formule-annuelle.md).
 *
 *   /usr/local/bin/php cli-formule-annuelle.php                    état (rien n'est écrit)
 *   /usr/local/bin/php cli-formule-annuelle.php --preparer-prix    crée / vérifie chez Stripe le prix annuel de chaque
 *                                                                 formule vendue (10 × le prix mensuel HT lu en base)
 *   /usr/local/bin/php cli-formule-annuelle.php --activer          ouvre la vente à l'année (refusé si un prix manque)
 *   /usr/local/bin/php cli-formule-annuelle.php --desactiver       referme la vente à l'année (les abonnés annuels déjà
 *                                                                 en place restent annuels et gérés normalement)
 *   /usr/local/bin/php cli-formule-annuelle.php --passer-annuel=ORG [--confirmer]
 *                                                                 passe un abonné MENSUEL par carte à l'annuel, à sa
 *                                                                 demande : aperçu du montant, puis --confirmer
 *   /usr/local/bin/php cli-formule-annuelle.php --rappels [--simulation]
 *                                                                 rappels d'échéance des abonnements annuels (fait aussi
 *                                                                 chaque jour par cron_subscriptions.php) ; --simulation :
 *                                                                 liste sans rien envoyer
 *
 * Aucune clé n'est demandée ni affichée : les clés Stripe sont celles déjà enregistrées (Configuration Stripe).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/trial-helpers.php';
@require_once __DIR__ . '/stripe-config-helpers.php';
@require_once __DIR__ . '/stripe-helpers.php';
require_once __DIR__ . '/stripe-sync-helpers.php';
require_once __DIR__ . '/stripe-plan-change-helpers.php';
require_once __DIR__ . '/annual-billing-helpers.php';

$args = array_slice($argv, 1);
$has = fn(string $a) => in_array($a, $args, true);
$out = fn(string $s) => print($s . "\n");

if (!isset($pdo) || !($pdo instanceof PDO)) { fwrite(STDERR, "Base indisponible (config.php).\n"); exit(1); }

if (!ak_annual_schema_ready($pdo)) {
    $out('✕ Base pas prête : lancez d’abord');
    $out('    /usr/local/bin/php migrations/run.php 2026-12-18-formule-annuelle.sql');
    exit(1);
}
$stripe_ok = function_exists('ak_stripe_is_configured') && ak_stripe_is_configured($pdo);
$mode = $stripe_ok ? ak_stripe_get_mode($pdo) : '';

/** Formules vendues et leur prix annuel : [[plan, amount, problem|null]]. */
$check = function () use ($pdo, $stripe_ok): array {
    $rows = [];
    foreach (ak_stripe_paid_plans_safe($pdo) as $p) {
        if (!ak_annual_plan_eligible($p)) continue;
        $amount = ak_annual_amount_cents((int)$p['price_cents']);
        $pid = trim((string)($p['stripe_price_id_yearly'] ?? ''));
        $why = $pid === '' ? 'aucun prix annuel enregistré' : ($stripe_ok ? ak_stripe_price_problem_yearly($pdo, $pid, $amount) : 'Stripe non configuré');
        $rows[] = [$p, $amount, $why];
    }
    return $rows;
};
function ak_stripe_paid_plans_safe(PDO $pdo): array {
    if (!function_exists('ak_stripe_paid_plans') && is_file(__DIR__ . '/stripe-setup-helpers.php')) require_once __DIR__ . '/stripe-setup-helpers.php';
    return function_exists('ak_stripe_paid_plans') ? ak_stripe_paid_plans($pdo) : [];
}

if ($has('--preparer-prix')) {
    if (!$stripe_ok) { $out('✕ Stripe n’est pas configuré (Configuration Stripe) : rien n’a été créé.'); exit(1); }
    $out('Mode Stripe : ' . ($mode === 'live' ? 'RÉEL' : 'test'));
    foreach (ak_annual_setup_prices($pdo, true) as $st) {
        $out(($st['state'] === 'ok' ? '✓ ' : ($st['state'] === 'info' ? '· ' : '⚠ ')) . $st['label'] . ' : ' . $st['detail']);
        if ($st['fix'] !== '') $out('    → ' . $st['fix']);
    }
    exit(0);
}

if ($has('--activer')) {
    if (!$stripe_ok) { $out('✕ Stripe n’est pas configuré : la vente à l’année reste fermée.'); exit(1); }
    if (defined('AK_ANNUAL_LIVE')) { $out('✕ AK_ANNUAL_LIVE est défini dans config.php : c’est lui qui décide. Retirez-le, ou mettez-le à true.'); exit(1); }
    $rows = $check();
    if (!$rows) { $out('✕ Aucune formule vendue en ligne : rien à ouvrir.'); exit(1); }
    $bad = array_filter($rows, fn($r) => $r[2] !== null);
    if ($bad) {
        foreach ($bad as $r) $out('✕ ' . ak_plan_label($r[0]['slug'], $r[0]['name'] ?? null) . ' : ' . $r[2]);
        $out('La vente à l’année reste fermée. Lancez d’abord : /usr/local/bin/php cli-formule-annuelle.php --preparer-prix');
        exit(1);
    }
    ak_stripe_config_set($pdo, 'annual_billing_live', '1');
    $out('✓ Vente à l’année OUVERTE (mode Stripe ' . ($mode === 'live' ? 'RÉEL' : 'test') . ') :');
    foreach ($rows as $r) $out('    ' . ak_plan_label($r[0]['slug'], $r[0]['name'] ?? null) . ' : ' . ak_annual_eur($r[1]) . ' HT/an (12 mois payés ' . AK_ANNUAL_PAID_MONTHS . ')');
    $out('Rappel : les conditions générales (cgu.php § 4 et § 8) doivent décrire l’annuel (docs/formule-annuelle.md).');
    exit(0);
}

if ($has('--desactiver')) {
    ak_stripe_config_set($pdo, 'annual_billing_live', '0');
    $out('✓ Vente à l’année FERMÉE : plus aucune nouvelle souscription annuelle. Les abonnés annuels en place restent annuels.');
    exit(0);
}

// --passer-annuel=ORG [--confirmer] : passage d'un abonné MENSUEL par carte à l'annuel, à sa demande (« écrivez-nous »
// de Mon abonnement). Stripe facture tout de suite l'année, moins la part non utilisée du mois en cours
// (proration_behavior=always_invoice). payment_behavior=pending_if_incomplete : si la carte est refusée ou demande
// une confirmation, RIEN ne change (le passage attend le paiement, 23 h au plus). Mandat SEPA : refusé ici (paiement
// confirmé en plusieurs jours), passage à faire dans le tableau de bord Stripe (docs/formule-annuelle.md).
$pa = null;
foreach ($args as $a) if (preg_match('/^--passer-annuel=(\d+)$/', $a, $m)) $pa = (int)$m[1];
if ($pa !== null) {
    if (!$stripe_ok) { $out('✕ Stripe n’est pas configuré.'); exit(1); }
    $live = ak_org_live_stripe_subscription($pdo, $pa);
    if (!$live || ($live['status'] ?? '') !== 'active' || !empty($live['cancel_at_period_end'])) { $out('✕ Association #' . $pa . ' : aucun abonnement par carte actif (ou résiliation programmée).'); exit(1); }
    if (ak_annual_row_cycle($pdo, $live) === 'yearly') { $out('· Association #' . $pa . ' : déjà à l’année.'); exit(0); }
    $plan = ak_stripe_plan_row($pdo, (int)$live['plan_id']);
    if (!$plan || !ak_annual_plan_eligible($plan) || trim((string)($plan['stripe_price_id_yearly'] ?? '')) === '') { $out('✕ Formule « ' . ($plan['slug'] ?? '?') . ' » : pas de prix annuel (offre fondateur, Sur-mesure, ou --preparer-prix à lancer).'); exit(1); }
    $amount = ak_annual_amount_cents((int)$plan['price_cents']);
    if ($why = ak_stripe_price_problem_yearly($pdo, (string)$plan['stripe_price_id_yearly'], $amount)) { $out('✕ Prix annuel : ' . $why); exit(1); }
    $sid = (string)$live['stripe_subscription_id'];
    $err = null;
    $sub = ak_stripe_fetch_subscription($pdo, $sid, $err);
    if (!is_array($sub)) { $out('✕ Abonnement ' . $sid . ' illisible chez Stripe : ' . ($err ?? 'introuvable')); exit(1); }
    if (ak_annual_sub_cycle($pdo, $sub) === 'yearly') { $out('· Déjà annuel chez Stripe : la prochaine synchronisation le notera.'); exit(0); }
    $pm = $sub['default_payment_method'] ?? null;
    $pm_type = is_array($pm) ? (string)($pm['type'] ?? '') : (function_exists('ak_stripe_pm_type') ? ak_stripe_pm_type($pdo, $pm) : '');
    if ($pm_type !== 'card') { $out('✕ Moyen de paiement « ' . ($pm_type ?: 'inconnu') . ' » : passage à faire dans le tableau de bord Stripe (docs/formule-annuelle.md, « Passer un abonné à l’annuel »).'); exit(1); }
    $items = ak_stripe_sub_items($pdo, $sub);
    if (empty($items['plan_item_id'])) { $out('✕ Élément de la formule introuvable sur l’abonnement.'); exit(1); }
    if (!empty($items['addon_item'])) { $out('✕ L’abonnement porte une option mensuelle : passage impossible en une fois, contactez le support Stripe ou retirez l’option.'); exit(1); }
    $label = ak_plan_label($plan['slug'], $plan['name'] ?? null);
    // Aperçu chez Stripe : montant exact facturé aujourd'hui (année moins la part non utilisée du mois)
    $prev = ak_stripe_api_call($pdo, 'GET', '/invoices/upcoming', [
        'customer' => ak_stripe_obj_id($sub['customer'] ?? ''), 'subscription' => $sid,
        'subscription_items' => [['id' => $items['plan_item_id'], 'price' => (string)$plan['stripe_price_id_yearly']]],
        'subscription_proration_behavior' => 'always_invoice',
    ]);
    $due = !empty($prev['ok']) && isset($prev['data']['amount_due']) ? (int)$prev['data']['amount_due'] : null;
    $out('Association #' . $pa . ' — ' . ak_stripe_org_name($pdo, $pa) . ' : ' . $label . ', ' . ak_annual_eur((int)$plan['price_cents']) . ' HT/mois → ' . ak_annual_eur($amount) . ' HT/an');
    $out('  Montant facturé aujourd’hui : ' . ($due !== null ? ak_annual_eur($due) . ' (année moins la part non utilisée du mois en cours, TVA comprise s’il y en a)' : 'calculé par Stripe au passage (aperçu indisponible)'));
    if (!$has('--confirmer')) { $out('  Rien n’a été fait. Pour confirmer : /usr/local/bin/php cli-formule-annuelle.php --passer-annuel=' . $pa . ' --confirmer'); exit(0); }
    // Mise à jour « en attente » (pending_if_incomplete) : Stripe n'y accepte que items, proration_behavior,
    // proration_date, billing_cycle_anchor, trial_end, add_invoice_items et expand. Les métadonnées sont donc posées
    // par un second appel, une fois le passage effectif (le prix annuel suffit d'ailleurs à reconnaître l'annuel).
    // Clé d'idempotence horodatée (10 min) : une erreur n'est pas rejouée pendant 24 h après une correction.
    $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), [
        'items[0][id]' => $items['plan_item_id'], 'items[0][price]' => (string)$plan['stripe_price_id_yearly'],
        'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete',
        'expand' => ['latest_invoice'],
    ], 'ak-annuel-' . $sid . '-' . $plan['stripe_price_id_yearly'] . '-' . (int)floor(time() / 600));
    if (empty($r['ok'])) { $out('✕ Refus de Stripe : ' . ($r['error'] ?? '?') . '. Rien n’a changé.'); exit(1); }
    if (!empty($r['data']['pending_update'])) {
        $url = (string)($r['data']['latest_invoice']['hosted_invoice_url'] ?? '');
        $out('⏳ Paiement à confirmer par l’association (carte refusée ou authentification demandée) : l’abonnement reste MENSUEL tant que la facture n’est pas payée (23 h au plus).');
        if ($url !== '') $out('   Lien de paiement à lui transmettre : ' . $url);
        exit(0);
    }
    // Passage effectif : métadonnées (repère, sans effet sur la facturation). Un échec ici ne change rien au passage.
    $rm = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), [
        'metadata[billing_cycle]' => 'yearly', 'metadata[plan_slug]' => (string)$plan['slug'],
    ], 'ak-annuel-meta-' . $sid . '-' . (int)floor(time() / 600));
    if (!empty($rm['ok']) && is_array($rm['data'] ?? null)) $r['data']['metadata'] = $rm['data']['metadata'] ?? ($r['data']['metadata'] ?? []);
    try { ak_stripe_sync_subscription($pdo, $sid, $r['data']); } catch (Throwable $e) { $out('  (synchronisation : ' . $e->getMessage() . ' ; le webhook la refera)'); }
    $out('✓ Passé à l’année. Prochaine échéance : ' . (ak_stripe_sub_period_end($r['data']) ? date('d/m/Y', ak_stripe_sub_period_end($r['data'])) : 'dans un an') . '. La facture est dans « Mes factures » de l’association.');
    exit(0);
}

if ($has('--rappels')) {
    foreach (ak_annual_renewal_notices($pdo, $has('--simulation')) as $line) $out($line);
    exit(0);
}

// État (lecture seule)
$out('Formule annuelle — état au ' . date('d/m/Y H:i'));
$out('  Base prête : oui');
$out('  Stripe : ' . ($stripe_ok ? 'configuré, mode ' . ($mode === 'live' ? 'RÉEL' : 'test') : 'non configuré'));
$out('  Vente à l’année : ' . (ak_annual_enabled($pdo) ? 'OUVERTE' : 'fermée') . (defined('AK_ANNUAL_LIVE') ? ' (constante AK_ANNUAL_LIVE de config.php)' : ''));
foreach ($check() as [$p, $amount, $why]) {
    $out('  ' . ak_plan_label($p['slug'], $p['name'] ?? null) . ' : ' . ak_annual_eur((int)$p['price_cents']) . ' HT/mois → ' . ak_annual_eur($amount) . ' HT/an'
        . ' — prix Stripe annuel ' . ($why === null ? 'OK (' . $p['stripe_price_id_yearly'] . ')' : 'à préparer : ' . $why));
}
try {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM asso_subscriptions WHERE billing_cycle = 'yearly' AND status IN ('active', 'overdue')")->fetchColumn();
    $out('  Abonnements annuels en cours : ' . $n);
} catch (Throwable $e) {}
