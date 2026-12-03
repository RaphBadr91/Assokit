<?php
/**
 * stripe-create-site-payment.php
 * --------------------------------------------------------------
 * Point d'entrée JSON appelé par mon-asso-plan-site.php : crée l'abonnement Stripe de l'option
 * « Site internet Assokit » et renvoie le client_secret du premier paiement (Payment Element,
 * stripe.confirmPayment).
 *
 * Abonnement DISTINCT de celui de la formule, sur le MÊME client Stripe (ak_stripe_ensure_customer) :
 *   - items[0]            = prix mensuel du site (15,00 € HT, lu en base et vérifié chez Stripe) ;
 *   - add_invoice_items[0] = prix unique de création (60,00 € HT) : la première facture fait 75,00 € HT ;
 *   - payment_behavior=default_incomplete, save_default_payment_method=on_subscription ;
 *   - metadata ak_kind=site, org_id, user_id, site_sub_id, commitment_months, terms_version ;
 *   - JAMAIS de trial_end (l'option est payée à la commande, même pendant un essai souscrit) ;
 *   - TVA de la plateforme (default_tax_rates) comme la formule.
 * La ligne asso_site_subscriptions (pending_payment, payment_mode stripe) est créée AVANT par la page
 * (ak_site_order_create : conditions acceptées, adresse du site) ; elle passe « active » au premier
 * paiement (page de retour ou webhook : ak_site_apply_stripe_subscription).
 *
 * Contrôles, dans l'ordre de stripe-create-payment-intent.php : appli / compte d'examen (403), requête
 * AJAX, session, administrateur, CSRF, Stripe configuré, paiement par carte possible (K6), commande en
 * attente de l'association de la SESSION (jamais un identifiant reçu), prix Stripe vérifiés.
 * Verrou par association ; tentative déjà ouverte reprise (même client_secret), autre tentative supprimée ;
 * abonnement du site déjà payé → 409. Réponse : {ok: true, clientSecret, mode: 'payment'}.
 * --------------------------------------------------------------
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app-context.php';
@require_once __DIR__ . '/stripe-config-helpers.php';
@require_once __DIR__ . '/stripe-helpers.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/stripe-sync-helpers.php';
require_once __DIR__ . '/site-billing-helpers.php';

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

$out = function (int $code, array $body) {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
};

// Aucun achat ne peut naître d'une requête de l'appli ni du compte d'examen (Apple 3.1.1)
if (ak_billing_hidden()) $out(403, ['ok' => false, 'error' => 'Paiement indisponible ici. Rendez-vous sur assokit.fr.']);

if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') $out(403, ['ok' => false, 'error' => 'Requête non autorisée']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') $out(405, ['ok' => false, 'error' => 'Méthode non autorisée']);

ak_session_guard();
if (empty($_SESSION['user_id'])) $out(401, ['ok' => false, 'error' => 'Non authentifié']);
$user_id = (int)$_SESSION['user_id'];

try {
    $st = $pdo->prepare("SELECT u.*, o.id AS org_id, o.name AS org_name, o.stripe_customer_id, o.billing_email FROM users u
                         LEFT JOIN organizations o ON o.id = u.org_id AND o.deleted_at IS NULL AND COALESCE(o.status, '') <> 'cancelled'
                         WHERE u.id = :id AND COALESCE(u.is_active, 1) = 1 AND u.deleted_at IS NULL LIMIT 1");
    $st->execute([':id' => $user_id]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $out(500, ['ok' => false, 'error' => 'Erreur BDD']);
}
if (!$user || empty($user['org_id'])) $out(403, ['ok' => false, 'error' => 'Organisation introuvable']);
$org_id = (int)$user['org_id'];
// Associations de démo (identifiants publics) : aucune commande ne naît de leur espace
require_once __DIR__ . '/demo-guard.php';
ak_demo_block_billing_action($org_id, '/dashboard', true);

require_once __DIR__ . '/finance-permissions.php';
if (!user_can_view_finances($user)) $out(403, ['ok' => false, 'error' => 'La commande de l’option Site internet est réservée aux administrateurs de l’association.']);

$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];
$csrf = (string)($body['csrf_token'] ?? ($_POST['csrf_token'] ?? ''));
$csrf_ok = function_exists('check_csrf') ? check_csrf($csrf)
    : ($csrf !== '' && hash_equals((string)($_SESSION['csrf_token'] ?? ''), $csrf));
if (!$csrf_ok) $out(419, ['ok' => false, 'error' => 'Session expirée : rechargez la page puis réessayez. Aucun montant n’a été prélevé.']);

if (!ak_stripe_is_configured($pdo)) $out(503, ['ok' => false, 'error' => 'Le paiement par carte n’est pas encore activé. Contactez-nous.']);

// Paiement par carte possible pour cette association (K6) : sinon, la commande passe par virement
if (ak_site_payment_method($pdo, $org_id) !== 'stripe') {
    $out(409, ['ok' => false, 'error' => 'Le paiement par carte n’est pas disponible pour votre association : la page se met à jour pour une commande par virement. Aucun montant n’a été prélevé.', 'redirect' => '/mon-asso-plan-site']);
}

// Commande en attente de paiement par carte, de l'association de la session (jamais un identifiant reçu)
$row = function_exists('aksb_live_row') ? aksb_live_row($pdo, $org_id) : null;
if (!$row || $row['status'] !== 'pending_payment' || $row['payment_mode'] !== 'stripe') {
    if ($row && in_array($row['status'], ['active', 'overdue'], true)) {
        $out(409, ['ok' => false, 'error' => 'Votre option Site internet est déjà réglée.', 'redirect' => '/mon-asso-plan-site']);
    }
    $out(404, ['ok' => false, 'error' => 'Aucune commande de l’option Site internet en attente de paiement. Rechargez la page.', 'redirect' => '/mon-asso-plan-site']);
}
$site_sub_id = (int)$row['id'];

// Prix Stripe : exactement les montants FIGÉS de la commande (affichés et acceptés)
$unavailable = 'Le paiement en ligne est momentanément indisponible. Aucun montant n’a été prélevé. Réessayez dans quelques minutes ou contactez-nous.';
$ids = ak_site_stripe_price_ids($pdo);
if (!$ids) $out(503, ['ok' => false, 'error' => $unavailable]);
$why_m = ak_stripe_price_problem($pdo, $ids['monthly'], (int)$row['monthly_cents']);
$why_s = $why_m ? null : ak_stripe_price_problem_one_time($pdo, $ids['setup'], (int)$row['setup_fee_cents']);
if ($why_m || $why_s) {
    $why = $why_m ?: $why_s;
    error_log('[stripe-create-site-payment] org #' . $org_id . ' prix Stripe du site : ' . $why);
    ak_stripe_once($pdo, 0, 'site_prix:' . $ids['monthly'] . ':' . $ids['setup'] . ':' . date('Ymd'), function () use ($pdo, $why) {
        ak_stripe_notify_founder($pdo, '⚠️ Paiement de l’option Site internet bloqué : prix Stripe à mettre à jour',
            '<p>Une association a voulu payer l’option Site internet, mais un prix Stripe ne correspond pas au montant de sa commande : ' . ak_stripe_h($why) . '</p>'
            . '<p>Le paiement a été refusé (aucun montant prélevé). Relancez « Configurer Stripe automatiquement » dans Configuration Stripe.</p>', null);
    });
    $out(503, ['ok' => false, 'error' => $unavailable]);
}

// TVA de la plateforme ajoutée au prix HT, comme pour la formule
$vat_rate = function_exists('ak_vat_applicable_rate') ? ak_vat_applicable_rate($pdo) : 0.0;
$tax_rate_id = null;
if ($vat_rate > 0) {
    $tax_err = null;
    $tax_rate_id = ak_stripe_vat_tax_rate($pdo, $vat_rate, $tax_err);
    if (!$tax_rate_id) {
        error_log('[stripe-create-site-payment] org #' . $org_id . ' TVA Stripe indisponible : ' . $tax_err);
        $out(502, ['ok' => false, 'error' => 'Le paiement est momentanément indisponible : la TVA n’a pas pu être préparée chez notre prestataire de paiement. Aucun montant n’a été prélevé.']);
    }
}
$pm_types = ak_stripe_payment_method_types($pdo);

if (!ak_stripe_lock($pdo, 'site_create_' . $org_id, 20)) {
    $out(409, ['ok' => false, 'error' => 'Un paiement est déjà en cours de préparation pour votre association. Patientez quelques secondes puis réessayez. Aucun montant n’a été prélevé.']);
}
register_shutdown_function(function () use ($pdo, $org_id) { ak_stripe_unlock($pdo, 'site_create_' . $org_id); });

try {
    // 1. Même client Stripe que la formule
    [$customer_id, $cus_err] = ak_stripe_ensure_customer($pdo, $org_id, $user);
    if (!$customer_id) {
        error_log('[stripe-create-site-payment] org #' . $org_id . ' ' . $cus_err);
        $out(502, ['ok' => false, 'error' => $unavailable]);
    }

    // 2. Abonnements du client : seuls ceux du site comptent (la formule n'est jamais touchée)
    $existing = ak_stripe_api_call($pdo, 'GET', '/subscriptions', [
        'customer' => $customer_id, 'status' => 'all', 'limit' => 20,
        'expand' => ['data.latest_invoice.payment_intent'],
    ]);
    if (empty($existing['ok'])) {
        error_log('[stripe-create-site-payment] org #' . $org_id . ' abonnements illisibles : ' . ($existing['error'] ?? '?'));
        $out(502, ['ok' => false, 'error' => $unavailable]);
    }
    $wanted_tax = $tax_rate_id ? [$tax_rate_id] : [];
    $site_subs = array_values(array_filter($existing['data']['data'] ?? [], fn($s) => ak_stripe_is_site_sub($pdo, $s)));
    $seen = implode(',', array_map(fn($s) => ($s['id'] ?? '') . ':' . ($s['status'] ?? ''), $site_subs));
    $reuse = null; $reuse_secret = '';
    foreach ($site_subs as $es) {
        $es_status = (string)($es['status'] ?? '');
        $es_pi = $es['latest_invoice']['payment_intent'] ?? null;
        $es_pi_status = is_array($es_pi) ? (string)($es_pi['status'] ?? '') : '';
        if (in_array($es_status, ['active', 'trialing', 'past_due', 'unpaid'], true)) {
            try { ak_stripe_sync_subscription($pdo, (string)$es['id'], $es); } catch (Throwable $e) { error_log('[stripe-create-site-payment] sync : ' . $e->getMessage()); }
            $out(409, ['ok' => false, 'error' => 'Votre option Site internet est déjà réglée.', 'redirect' => '/mon-asso-plan-site']);
        }
        if ($es_status !== 'incomplete') continue;
        if ($es_pi_status === 'processing') {
            $out(409, ['ok' => false, 'error' => 'Un prélèvement SEPA est déjà en cours de vérification par votre banque pour cette commande (quelques jours ouvrés) : inutile de payer une seconde fois.', 'redirect' => '/mon-asso-plan-site']);
        }
        $es_items = [];
        foreach (($es['items']['data'] ?? []) as $it) $es_items[] = (string)(is_array($it['price'] ?? null) ? ($it['price']['id'] ?? '') : ($it['price'] ?? ''));
        $es_tax = array_map(fn($t) => is_array($t) ? (string)($t['id'] ?? '') : (string)$t, $es['default_tax_rates'] ?? []);
        sort($es_tax);
        $secret = is_array($es_pi) ? (string)($es_pi['client_secret'] ?? '') : '';
        $same = $es_items === [$ids['monthly']] && $es_tax === $wanted_tax
            && (int)($es['metadata']['site_sub_id'] ?? 0) === $site_sub_id
            && in_array($es_pi_status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true) && $secret !== '';
        if (!$reuse && $same) {
            $reuse = $es; $reuse_secret = $secret;
        } else {
            ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode((string)$es['id']));
        }
    }
    if ($reuse) {
        if ((string)($row['stripe_subscription_id'] ?? '') !== (string)$reuse['id']) {
            aksb_update($pdo, $site_sub_id, ['stripe_subscription_id' => (string)$reuse['id'], 'stripe_price_id_monthly' => $ids['monthly'], 'stripe_price_id_setup' => $ids['setup']]);
        }
        $out(200, ['ok' => true, 'clientSecret' => $reuse_secret, 'mode' => 'payment', 'subscriptionId' => (string)$reuse['id']]);
    }

    // 3. Création : mensualité + frais de création sur la première facture, paiement tout de suite
    $terms = (string)($row['terms_version'] ?? '');
    $sub_data = [
        'customer' => $customer_id,
        'items[0][price]' => $ids['monthly'],
        'add_invoice_items[0][price]' => $ids['setup'],
        'payment_behavior' => 'default_incomplete',
        'payment_settings[save_default_payment_method]' => 'on_subscription',
        'expand' => ['latest_invoice.payment_intent'],
        'description' => 'Option Site internet Assokit — ' . ($user['org_name'] ?: ('association n°' . $org_id)),
        'metadata[ak_kind]' => 'site',
        'metadata[org_id]' => (string)$org_id,
        'metadata[user_id]' => (string)$user_id,
        'metadata[site_sub_id]' => (string)$site_sub_id,
        'metadata[commitment_months]' => (string)(int)$row['commitment_months'],
        'metadata[terms_version]' => $terms,
    ];
    foreach ($pm_types as $i => $t) $sub_data['payment_settings[payment_method_types][' . $i . ']'] = $t;
    if ($tax_rate_id) {
        $sub_data['default_tax_rates[0]'] = $tax_rate_id;
        $sub_data['add_invoice_items[0][tax_rates][0]'] = $tax_rate_id;
        $sub_data['metadata[vat_rate]'] = (string)$vat_rate;
    }
    $idem_data = $sub_data;
    unset($idem_data['metadata[user_id]'], $idem_data['description']);
    $idem = 'ak-site-' . ak_stripe_get_mode($pdo) . '-' . $org_id . '-' . substr(sha1(json_encode($idem_data) . '|' . $seen), 0, 16) . '-' . (int)floor(time() / 1800);
    $resp = ak_stripe_api_call($pdo, 'POST', '/subscriptions', $sub_data, $idem);
    if (empty($resp['ok'])) {
        error_log('[stripe-create-site-payment] org #' . $org_id . ' abonnement : ' . ($resp['error'] ?? '?'));
        $out(502, ['ok' => false, 'error' => $unavailable]);
    }
    $subscription = $resp['data'];
    $client_secret = (string)($subscription['latest_invoice']['payment_intent']['client_secret'] ?? '');
    if ($client_secret === '' || empty($subscription['id'])) {
        error_log('[stripe-create-site-payment] org #' . $org_id . ' abonnement ' . ($subscription['id'] ?? '?') . ' sans client_secret');
        $out(502, ['ok' => false, 'error' => $unavailable]);
    }

    // 4. Abonnement et prix notés sur la commande (la ligne reste « en attente » jusqu'au paiement)
    $upd = ['stripe_subscription_id' => (string)$subscription['id'], 'stripe_price_id_monthly' => $ids['monthly'], 'stripe_price_id_setup' => $ids['setup']];
    if (array_key_exists('livemode', $subscription)) $upd['stripe_livemode'] = !empty($subscription['livemode']) ? 1 : 0;
    aksb_update($pdo, $site_sub_id, $upd);

    $out(200, ['ok' => true, 'clientSecret' => $client_secret, 'mode' => 'payment', 'subscriptionId' => (string)$subscription['id']]);
} catch (Throwable $e) {
    error_log('[stripe-create-site-payment] FATAL org #' . $org_id . ' : ' . get_class($e) . ' ' . $e->getMessage());
    $out(500, ['ok' => false, 'error' => 'Erreur serveur, réessayez dans un instant. Aucun montant n’a été prélevé.']);
}
