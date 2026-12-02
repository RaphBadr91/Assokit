<?php
/**
 * fondateur-sites.php — Commandes de l'option « Site internet Assokit » (FONDATEUR)
 * --------------------------------------------------------------
 * Liste des commandes (asso_site_subscriptions) avec l'état du site (org_sites) : association, formule,
 * adresse, publication, facturation, mode de paiement, dates (commande, paiement, mise en ligne, fin
 * d'engagement, effet de la résiliation), vues. Filtres : à traiter, à relancer, en préparation, en ligne,
 * hors ligne, terminées ; ?org_id=N ouvre la fiche de gestion d'une association.
 *
 * Actions (POST + CSRF + redirection 303 + sa_log_action), toutes via les fonctions des lots C et D, jamais
 * par écriture directe dans les tables de l'option :
 *   - émettre les factures (ak_site_issue_manual_invoices) ; marquer payé (ak_site_mark_paid, date saisie) ;
 *   - préparer le site : incarner l'administrateur (/super-admin-impersonate), remplir /mon-asso-site (K23) ;
 *     le modèle du site (Élan, Scène, Lien, Éveil, Horizon : ak_site_template) est affiché dans la liste et la
 *     fiche, avec les liens « Démo du modèle » (page de démonstration publique) et « Aperçu » (brouillon) ;
 *   - mettre en ligne : seulement si ak_site_billing_allows_online, puis ak_site_founder_go_live ;
 *   - suspendre (ak_site_set_offline founder) ; rétablir (ak_site_set_online) ;
 *   - arrêter l'option (ak_site_billing_end founder, avec confirmation) ;
 *   - changer l'adresse (ak_site_change_slug) ; domaine personnel (ak_site_set_custom_domain) ;
 *   - note interne (journal du site, ak_site_log action « note »).
 * Avec Stripe activé, la commande par carte, le paiement, les renouvellements, les impayés et la fin de
 * l'engagement suivent les webhooks sans action ici ; le virement reste le repli (factures + « Marquer payé »).
 * Tables absentes (migration 2026-11-12-site-internet.sql pas passée) : page explicative, aucune action.
 * --------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
require_once __DIR__ . '/superadmin-layout.php';
require_once __DIR__ . '/sa-permissions.php';
require_once __DIR__ . '/sa-auth-helpers.php';
require_once __DIR__ . '/sa-plan-state-helpers.php';
if (!function_exists('ak_price_eur') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';
if (!function_exists('ak_site_get') && is_file(__DIR__ . '/site-helpers.php')) require_once __DIR__ . '/site-helpers.php';
if (!function_exists('ak_site_billing_get') && is_file(__DIR__ . '/site-billing-helpers.php')) require_once __DIR__ . '/site-billing-helpers.php';

require_login();
sa_leave_impersonation_first();   // incarnation en cours : page « Revenir à mon compte », pas un 403
$user = ak_platform_flags(current_user());

// Restriction : fondateur (ou super admin, puis capacité de facturation : Fondateur uniquement)
$has_access = !empty($user['is_founder']) || !empty($user['is_super_admin']);
if (!$has_access) {
    http_response_code(403);
    die('Accès réservé aux fondateurs.');
}
// Confirmation d'identité du cockpit (/super-admin-login), prolongée à chaque page
sa_auth_gate();
// Facturation et prix : Fondateur uniquement (même capacité que Tarifs & TVA)
sa_require_capability('can_manage_billing_config');

$actor = (int)($user['id'] ?? 0);
$H = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fr_date = static function ($v): string {
    $t = $v ? strtotime((string)$v) : false;
    return $t ? date('d/m/Y', $t) : '—';
};
$eur = static fn(int $cents): string => function_exists('ak_price_eur') ? ak_price_eur($cents) : number_format($cents / 100, 2, ',', "\u{202F}") . "\u{00A0}€";

// Tables de l'option prêtes ? (org_sites : lot C ; asso_site_subscriptions : lot D)
$tables_ok = function_exists('ak_site_tables_ready') && function_exists('ak_site_billing_ready')
    && ak_site_tables_ready($pdo) && ak_site_billing_ready($pdo);
$inv_cols = function_exists('ak_db_columns') ? ak_db_columns($pdo, 'invoices') : [];
$inv_ok = isset($inv_cols['site_subscription_id']);

$FILTERS = [
    'tous'        => 'Toutes',
    'a-traiter'   => 'À traiter',
    'a-relancer'  => 'À relancer',
    'preparation' => 'En préparation',
    'en-ligne'    => 'En ligne',
    'hors-ligne'  => 'Hors ligne',
    'terminees'   => 'Terminées',
];
$filter = (string)($_GET['filtre'] ?? 'tous');
if (!isset($FILTERS[$filter])) $filter = 'tous';
$org_filter = max(0, (int)($_GET['org_id'] ?? 0));

$self = '/fondateur-sites';
$back_url = static function (int $org_id, string $filter) use ($self): string {
    $q = [];
    if ($org_id > 0) $q['org_id'] = $org_id;
    if ($filter !== 'tous') $q['filtre'] = $filter;
    return $self . ($q ? '?' . http_build_query($q) : '');
};

$flash = $_SESSION['flash_fondateur_sites'] ?? null;
unset($_SESSION['flash_fondateur_sites']);

// =====================================================================
// Actions
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Requête invalide (jeton CSRF manquant ou expiré).'); }
    $action = (string)($_POST['action'] ?? '');
    $org_id = max(0, (int)($_POST['org_id'] ?? 0));
    $sub_id = max(0, (int)($_POST['sub_id'] ?? 0));
    $ret_filter = isset($FILTERS[(string)($_POST['filtre'] ?? '')]) ? (string)$_POST['filtre'] : 'tous';
    $res = ['ok' => false, 'error' => 'Action inconnue.'];
    $ok_msg = '';
    $details = [];

    // Revérification en base : l'association existe, la commande (si donnée) lui appartient
    $org_row = null;
    if ($tables_ok && $org_id > 0) {
        try {
            $q = $pdo->prepare("SELECT id, name FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $org_row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { $org_row = null; }
    }
    $sub_row = null;
    if ($org_row && $sub_id > 0) {
        try {
            $q = $pdo->prepare("SELECT * FROM asso_site_subscriptions WHERE id = ? AND org_id = ?");
            $q->execute([$sub_id, $org_id]);
            $sub_row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { $sub_row = null; }
    }
    $need_sub = in_array($action, ['issue_invoices', 'mark_paid', 'end_option'], true);
    $need = static fn(string $fn): bool => function_exists($fn);

    if (!$tables_ok) {
        $res = ['ok' => false, 'error' => 'L’option Site internet n’est pas installée (migration à passer).'];
    } elseif (!$org_row) {
        $res = ['ok' => false, 'error' => 'Association introuvable.'];
    } elseif ($need_sub && !$sub_row) {
        $res = ['ok' => false, 'error' => 'Commande introuvable pour cette association.'];
    } else {
        switch ($action) {
            case 'issue_invoices':
                if (!$need('ak_site_issue_manual_invoices')) { $res = ['ok' => false, 'error' => 'Fonction de facturation indisponible.']; break; }
                if (($sub_row['payment_mode'] ?? '') !== 'manual') { $res = ['ok' => false, 'error' => 'Commande payée par carte : les factures sont émises par Stripe.']; break; }
                $r = ak_site_issue_manual_invoices($pdo, $sub_id, $actor);
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $details = ['sub_id' => $sub_id, 'invoice_ids' => array_map('intval', (array)($r['invoice_ids'] ?? []))];
                $ok_msg = $details['invoice_ids'] ? 'Factures émises (' . count($details['invoice_ids']) . ').' : 'Factures à jour : rien de nouveau à émettre.';
                break;

            case 'mark_paid':
                if (!$need('ak_site_mark_paid')) { $res = ['ok' => false, 'error' => 'Fonction de facturation indisponible.']; break; }
                $paid_on = trim((string)($_POST['paid_on'] ?? ''));
                if ($paid_on !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paid_on) || !strtotime($paid_on) || $paid_on > date('Y-m-d'))) {
                    $res = ['ok' => false, 'error' => 'Date de paiement invalide (pas de date future).']; break;
                }
                $r = ak_site_mark_paid($pdo, $sub_id, $actor, $paid_on !== '' ? $paid_on : null);
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $details = ['sub_id' => $sub_id, 'paid_on' => $paid_on !== '' ? $paid_on : date('Y-m-d')];
                $ok_msg = 'Paiement enregistré au ' . $fr_date($details['paid_on']) . '.';
                break;

            case 'go_live':
                if (!$need('ak_site_founder_go_live') || !$need('ak_site_billing_allows_online')) { $res = ['ok' => false, 'error' => 'Fonctions du site indisponibles.']; break; }
                if (!ak_site_billing_allows_online($pdo, $org_id)) {
                    $res = ['ok' => false, 'error' => 'Mise en ligne refusée : l’option n’est pas réglée (commande en attente de paiement, impayé hors délai ou option arrêtée).'];
                    break;
                }
                $r = ak_site_founder_go_live($pdo, $org_id, $actor);
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $ok_msg = 'Site mis en ligne.';
                break;

            case 'suspend':
                if (!$need('ak_site_set_offline')) { $res = ['ok' => false, 'error' => 'Fonctions du site indisponibles.']; break; }
                $ok = ak_site_set_offline($pdo, $org_id, 'founder', $actor);
                $res = ['ok' => $ok, 'error' => $ok ? '' : 'Le site n’a pas pu être suspendu.'];
                $ok_msg = 'Site suspendu (hors ligne). La facturation de l’option n’est pas modifiée.';
                break;

            case 'restore':
                if (!$need('ak_site_set_online')) { $res = ['ok' => false, 'error' => 'Fonctions du site indisponibles.']; break; }
                $r = ak_site_set_online($pdo, $org_id, $actor);
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $ok_msg = 'Site rétabli en ligne.';
                break;

            case 'end_option':
                if (!$need('ak_site_billing_end')) { $res = ['ok' => false, 'error' => 'Fonction de facturation indisponible.']; break; }
                if (($_POST['confirm'] ?? '') !== '1') { $res = ['ok' => false, 'error' => 'Cochez la case de confirmation pour arrêter l’option.']; break; }
                $r = ak_site_billing_end($pdo, $sub_id, $actor, 'founder');
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $details = ['sub_id' => $sub_id, 'previous_status' => (string)($sub_row['status'] ?? '')];
                $ok_msg = 'Option arrêtée : abonnement stoppé, factures ouvertes annulées, site hors ligne.';
                break;

            case 'change_slug':
                if (!$need('ak_site_change_slug')) { $res = ['ok' => false, 'error' => 'Fonctions du site indisponibles.']; break; }
                $slug = mb_strtolower(trim((string)($_POST['slug'] ?? '')));
                $r = ak_site_change_slug($pdo, $org_id, $slug, $actor);
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $details = ['slug' => $slug];
                $ok_msg = 'Adresse du site modifiée.';
                break;

            case 'custom_domain':
                if (!$need('ak_site_set_custom_domain')) { $res = ['ok' => false, 'error' => 'Fonctions du site indisponibles.']; break; }
                $domain = mb_strtolower(trim((string)($_POST['domain'] ?? '')));
                $active = ($_POST['domain_active'] ?? '') === '1';
                $r = ak_site_set_custom_domain($pdo, $org_id, $domain !== '' ? $domain : null, $domain !== '' && $active, $actor);
                $res = ['ok' => !empty($r['ok']), 'error' => (string)($r['error'] ?? '')];
                $details = ['domain' => $domain, 'active' => $domain !== '' && $active];
                $ok_msg = $domain === '' ? 'Domaine personnel retiré.' : ($active ? 'Domaine personnel enregistré et activé.' : 'Domaine personnel enregistré (pas encore actif).');
                break;

            case 'note':
                if (!$need('ak_site_log')) { $res = ['ok' => false, 'error' => 'Journal du site indisponible.']; break; }
                $note = trim((string)($_POST['note'] ?? ''));
                if ($note === '') { $res = ['ok' => false, 'error' => 'La note est vide.']; break; }
                $note = mb_substr($note, 0, 2000);
                $site = function_exists('ak_site_get') ? ak_site_get($pdo, $org_id) : null;
                ak_site_log($pdo, $site ? (int)$site['id'] : null, $org_id, $actor, 'note', ['text' => $note]);
                $res = ['ok' => true, 'error' => ''];
                $ok_msg = 'Note ajoutée au journal du site.';
                break;
        }
    }

    if (!empty($res['ok'])) {
        sa_log_action($actor, 'site_' . preg_replace('/[^a-z_]/', '', $action), $org_id ?: null, null, $details);
        $_SESSION['flash_fondateur_sites'] = ['type' => 'success', 'msg' => $ok_msg !== '' ? $ok_msg : 'C’est fait.'];
    } else {
        $_SESSION['flash_fondateur_sites'] = ['type' => 'error', 'msg' => $res['error'] !== '' ? $res['error'] : 'L’action a échoué.'];
    }
    header('Location: ' . $back_url($org_row ? $org_id : 0, $ret_filter), true, 303);
    exit;
}

// =====================================================================
// Données
// =====================================================================
$rows = [];
$summary = ['count' => 0, 'mrr_cents' => 0, 'overdue' => 0, 'pending' => 0, 'to_prepare' => 0];
$counts = array_fill_keys(array_keys($FILTERS), 0);
$plan_labels = [];
if ($tables_ok) {
    try { if (function_exists('ak_site_mrr_summary')) $summary = array_merge($summary, ak_site_mrr_summary($pdo)); } catch (Throwable $e) {}
    $oc = function_exists('ak_db_columns') ? ak_db_columns($pdo, 'organizations') : [];
    try {
        $inv_sql = $inv_ok
            ? "(SELECT COUNT(*) FROM invoices i WHERE i.site_subscription_id = s.id) AS n_inv,
               (SELECT COUNT(*) FROM invoices i WHERE i.site_subscription_id = s.id AND i.status IN ('pending', 'overdue', 'draft')) AS n_inv_open"
            : "0 AS n_inv, 0 AS n_inv_open";
        $rows = $pdo->query("SELECT s.*, o.name AS org_name,
                   " . (isset($oc['slug']) ? "o.slug" : "''") . " AS org_slug,
                   " . (isset($oc['status']) ? "o.status" : "''") . " AS org_status,
                   " . (isset($oc['deleted_at']) ? "o.deleted_at" : "NULL") . " AS org_deleted_at,
                   st.id AS site_row_id, st.slug AS site_slug, st.status AS site_status, st.offline_reason AS site_offline_reason,
                   st.first_online_at AS site_first_online_at, st.custom_domain AS site_custom_domain,
                   st.custom_domain_active AS site_custom_domain_active, st.view_count AS site_view_count, st.theme AS site_theme,
                   $inv_sql
            FROM asso_site_subscriptions s
            JOIN organizations o ON o.id = s.org_id
            LEFT JOIN org_sites st ON st.org_id = s.org_id
            ORDER BY (s.status IN ('pending_payment', 'active', 'overdue')) DESC, s.ordered_at DESC, s.id DESC
            LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[fondateur-sites] liste : ' . $e->getMessage());
        $rows = [];
    }
    // Formule réelle de chaque association (même vérité que la fiche et l'appli)
    try {
        $ids = array_values(array_unique(array_map(fn($r) => (int)$r['org_id'], $rows)));
        if ($ids && function_exists('sa_org_plan_states')) {
            foreach (sa_org_plan_states($pdo, $ids) as $oid => $ps) $plan_labels[(int)$oid] = (string)($ps['plan_label'] ?? '');
        }
    } catch (Throwable $e) {}
}

/** Filtres auxquels appartient une commande (une ligne peut en avoir plusieurs). */
$classify = static function (array $r): array {
    $b = (string)$r['status'];
    $site = $r['site_status'] !== null ? (string)$r['site_status'] : null;
    $live = in_array($b, ['pending_payment', 'active', 'overdue'], true);
    $manual = ($r['payment_mode'] ?? '') === 'manual';
    $keys = [];
    if (in_array($b, ['ended', 'abandoned'], true)) $keys[] = 'terminees';
    else $keys[] = 'tous';
    if (($b === 'pending_payment' && $manual && (int)$r['n_inv'] === 0)
        || (in_array($b, ['active', 'overdue'], true) && ($site === null || $site === 'draft'))) $keys[] = 'a-traiter';
    if (($b === 'pending_payment' && $manual && (int)$r['n_inv'] > 0) || ($b === 'overdue' && $manual)) $keys[] = 'a-relancer';
    if ($live && ($site === null || $site === 'draft')) $keys[] = 'preparation';
    if ($live && $site === 'online') $keys[] = 'en-ligne';
    if ($site === 'offline') $keys[] = 'hors-ligne';
    return $keys;
};
foreach ($rows as &$r) {
    $r['_f'] = $classify($r);
    foreach ($r['_f'] as $k) $counts[$k]++;
}
unset($r);
$list = array_values(array_filter($rows, function ($r) use ($filter, $org_filter) {
    if ($org_filter > 0) return (int)$r['org_id'] === $org_filter;
    return in_array($filter, $r['_f'], true);
}));

// Fiche de gestion (?org_id=N) : site, commande vivante (ou la dernière), factures, journal
$panel = null;
if ($tables_ok && $org_filter > 0) {
    try {
        $q = $pdo->prepare("SELECT * FROM organizations WHERE id = ?");
        $q->execute([$org_filter]);
        $porg = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { $porg = null; }
    if ($porg) {
        $psite = function_exists('ak_site_get') ? ak_site_get($pdo, $org_filter) : null;
        $pbill = function_exists('ak_site_billing_get') ? ak_site_billing_get($pdo, $org_filter) : null;
        $pinv = [];
        if ($inv_ok && $pbill) {
            try {
                $q = $pdo->prepare("SELECT id, invoice_number, plan_code, amount_ht_cents, amount_ttc_cents, status, issued_at, due_at, paid_at, period_start, period_end
                                    FROM invoices WHERE site_subscription_id = ? ORDER BY id ASC");
                $q->execute([(int)$pbill['id']]);
                $pinv = $q->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {}
        }
        $plog = [];
        try {
            $q = $pdo->prepare("SELECT l.action, l.details_json, l.created_at, u.first_name, u.last_name, u.email
                                FROM org_site_log l LEFT JOIN users u ON u.id = l.actor_user_id
                                WHERE l.org_id = ? ORDER BY l.id DESC LIMIT 40");
            $q->execute([$org_filter]);
            $plog = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
        $padmin = null;
        try {
            $q = $pdo->prepare("SELECT id, email, first_name, last_name FROM users WHERE org_id = ? AND role = 'admin' AND is_active = 1 AND deleted_at IS NULL ORDER BY id ASC LIMIT 1");
            $q->execute([$org_filter]);
            $padmin = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {}
        $plegal = [];
        try { if ($psite && function_exists('ak_site_legal_missing')) $plegal = ak_site_legal_missing($pdo, $org_filter); } catch (Throwable $e) {}
        $panel = [
            'org' => $porg, 'site' => $psite, 'bill' => $pbill, 'invoices' => $pinv, 'log' => $plog, 'admin' => $padmin,
            'legal_missing' => $plegal,
            'allows_online' => function_exists('ak_site_billing_allows_online') && ak_site_billing_allows_online($pdo, $org_filter),
            'plan_label' => $plan_labels[$org_filter] ?? '',
        ];
        if ($panel['plan_label'] === '' && function_exists('sa_org_plan_states')) {
            try { $panel['plan_label'] = (string)(sa_org_plan_states($pdo, [$org_filter])[$org_filter]['plan_label'] ?? ''); } catch (Throwable $e) {}
        }
    }
}

$bill_badge = static function (?array $row): string {
    $st = function_exists('ak_site_billing_status') ? ak_site_billing_status($row) : (string)($row['status'] ?? 'none');
    if (($row['status'] ?? '') === 'abandoned') $st = 'abandoned';
    return ['active' => 'sa-badge-green', 'cancel_scheduled' => 'sa-badge-amber', 'pending_payment' => 'sa-badge-violet',
            'overdue' => 'sa-badge-red', 'ended' => 'sa-badge-gray', 'abandoned' => 'sa-badge-gray'][$st] ?? 'sa-badge-gray';
};
$bill_label = static function (?array $row): string {
    if (($row['status'] ?? '') === 'abandoned') return 'Commande abandonnée';
    return function_exists('ak_site_billing_status_label') ? ak_site_billing_status_label($row) : (string)($row['status'] ?? '');
};
$site_label = static function (?string $status, ?string $reason): string {
    if ($status === null) return 'Pas encore créé';
    if (function_exists('ak_site_status_label')) return ak_site_status_label(['status' => $status, 'offline_reason' => $reason]);
    return ['online' => 'En ligne', 'offline' => 'Hors ligne'][$status] ?? 'En préparation';
};
$site_badge = static fn(?string $status): string => ['online' => 'sa-badge-green', 'offline' => 'sa-badge-red'][$status ?? ''] ?? 'sa-badge-violet';
$site_url = static function (array $site): string {
    return function_exists('ak_site_public_url') ? ak_site_public_url($site) : '';
};
$short_url = static fn(string $u): string => preg_replace('#^https?://#', '', rtrim($u, '/'));
// Modèle du site (registre des 5 modèles ; identifiant inconnu ⇒ Horizon)
$tpl_name = static function ($theme): string {
    return function_exists('ak_site_template') ? (string)(ak_site_template(is_string($theme) ? $theme : null)['name'] ?? '') : '';
};
$log_labels = [
    'ordered' => 'Commande', 'terms_accepted' => 'Conditions acceptées', 'invoices_issued' => 'Factures émises',
    'paid_marked' => 'Paiement enregistré', 'stripe_paid' => 'Paiement par carte', 'go_live' => 'Mise en ligne',
    'published' => 'Publication par l’association', 'offline' => 'Mise hors ligne', 'online' => 'Remise en ligne',
    'cancel_requested' => 'Résiliation demandée', 'cancel_undone' => 'Résiliation annulée', 'ended' => 'Option arrêtée',
    'abandoned' => 'Commande abandonnée', 'slug_changed' => 'Adresse modifiée', 'domain_set' => 'Domaine personnel',
    'note' => 'Note',
];
if (!function_exists('ak_company') && is_file(__DIR__ . '/company-helpers.php')) require_once __DIR__ . '/company-helpers.php';
if (!function_exists('ak_invoice_is_test_mode') && is_file(__DIR__ . '/invoice-helpers.php')) require_once __DIR__ . '/invoice-helpers.php';
$spec_mode = false;
try { $spec_mode = function_exists('ak_invoice_is_test_mode') && ak_invoice_is_test_mode(); } catch (Throwable $e) {}
$csrf_value = function_exists('csrf_token') ? csrf_token() : ($_SESSION['csrf_token'] ?? '');
$csrf_field = '<input type="hidden" name="csrf_token" value="' . $H($csrf_value) . '">';

sa_render_head('Sites internet');
sa_render_sidebar('fondateur-sites');
?>
<style>
.fs-kpis { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; margin-bottom:20px; }
.fs-filters { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; }
.fs-filter { display:inline-flex; align-items:center; gap:6px; padding:7px 13px; border-radius:999px; font-size:12.5px; text-decoration:none;
             background:var(--sa-bg-2); border:1px solid var(--sa-border); color:var(--sa-ink-2, #D4D4D8); }
.fs-filter.on { background:var(--sa-violet); border-color:var(--sa-violet); color:#fff; }
.fs-filter .n { font-size:11px; opacity:.8; }
.fs-wrap { overflow-x:auto; }
.fs-wrap .sa-table td, .fs-wrap .sa-table th { white-space:nowrap; }
.fs-wrap .sa-table td.fs-wrapcell { white-space:normal; min-width:180px; }
.fs-muted { color:var(--sa-ink-3); font-size:12px; }
.fs-panel { display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:16px; margin-top:20px; }
.fs-dl { display:grid; grid-template-columns:auto 1fr; gap:6px 14px; font-size:13px; }
.fs-dl > div:nth-child(odd) { color:var(--sa-ink-3); }
.fs-actions { display:flex; flex-direction:column; gap:12px; }
.fs-actions form { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0; }
.fs-actions input[type=text], .fs-actions input[type=date], .fs-actions textarea {
    background:var(--sa-bg-3, #18181B); border:1px solid var(--sa-border-strong, #3F3F46); color:var(--sa-ink, #FAFAFA);
    border-radius:8px; padding:7px 10px; font-size:13px; font-family:inherit; min-width:0; }
.fs-actions textarea { width:100%; min-height:64px; }
.fs-hint { font-size:12px; color:var(--sa-ink-3); line-height:1.5; margin:0; }
.fs-sep { border:0; border-top:1px solid var(--sa-border); margin:4px 0; }
.fs-log { list-style:none; margin:0; padding:0; font-size:12.5px; max-height:420px; overflow:auto; }
.fs-log li { padding:8px 0; border-bottom:1px solid var(--sa-border); }
.fs-log li:last-child { border-bottom:0; }
.fs-inv { width:100%; border-collapse:collapse; font-size:12.5px; margin-top:8px; }
.fs-inv td, .fs-inv th { text-align:left; padding:6px 4px; border-bottom:1px solid var(--sa-border); }
@media (max-width: 640px) { .fs-panel { grid-template-columns:1fr; } }
</style>

<main class="sa-main">
  <div class="sa-page">
    <div class="sa-page-head">
      <div>
        <h1 class="sa-page-title">🌐 Sites internet</h1>
        <div class="sa-page-sub">Option « Site internet Assokit » : commandes, préparation, mise en ligne, suspension, fin de l’option. Avec Stripe activé, le paiement par carte, les renouvellements et les impayés se mettent à jour seuls ; le virement reste le repli.</div>
      </div>
      <div class="sa-page-actions">
        <a href="/fondateur-pricing#option-site-internet" class="sa-btn sa-btn-ghost">💶 Prix de l’option</a>
        <a href="/fondateur-domains" class="sa-btn sa-btn-ghost">🌐 Domaines</a>
      </div>
    </div>

    <?php if ($flash): ?>
      <div class="sa-alert <?= ($flash['type'] ?? '') === 'success' ? 'sa-alert-success' : 'sa-alert-error' ?>"><?= ($flash['type'] ?? '') === 'success' ? '✅' : '⚠️' ?> <?= $H($flash['msg'] ?? '') ?></div>
    <?php endif; ?>

    <?php if (!$tables_ok): ?>
      <section class="sa-card">
        <div class="sa-card-title">L’option Site internet n’est pas encore installée</div>
        <p class="fs-hint" style="font-size:13.5px;margin-top:8px;">Les tables de l’option (sites, commandes, journal) n’existent pas encore sur cette base. Passez la migration
          <code>php migrations/run.php 2026-11-12-site-internet.sql</code>, puis relancez « Configurer Stripe automatiquement » dans
          <a href="/fondateur-stripe-config" style="color:#C4B5FD;">Config Stripe</a> pour créer le produit et les deux prix de l’option.</p>
        <p class="fs-hint" style="font-size:13.5px;margin-top:8px;">Tant que la migration n’est pas passée, l’option n’est proposée nulle part (ni dans l’espace des associations, ni sur les pages publiques).</p>
      </section>
    <?php else: ?>

    <section class="fs-kpis">
      <div class="sa-kpi">
        <div class="sa-kpi-label">MRR de l’option (HT)</div>
        <div class="sa-kpi-value"><?= $H(number_format((int)$summary['mrr_cents'] / 100, 2, ',', ' ')) ?> €</div>
        <div class="sa-kpi-trend"><?= (int)$summary['count'] ?> abonnement<?= (int)$summary['count'] > 1 ? 's' : '' ?> actif<?= (int)$summary['count'] > 1 ? 's' : '' ?> · hors démos</div>
      </div>
      <div class="sa-kpi">
        <div class="sa-kpi-label">À traiter</div>
        <div class="sa-kpi-value"><?= (int)$counts['a-traiter'] ?></div>
        <div class="sa-kpi-trend"><?= (int)$summary['to_prepare'] ?> site<?= (int)$summary['to_prepare'] > 1 ? 's' : '' ?> payé<?= (int)$summary['to_prepare'] > 1 ? 's' : '' ?> à préparer</div>
      </div>
      <div class="sa-kpi">
        <div class="sa-kpi-label">En attente de paiement</div>
        <div class="sa-kpi-value"><?= (int)$summary['pending'] ?></div>
        <div class="sa-kpi-trend"><?= (int)$counts['a-relancer'] ?> à relancer (virement)</div>
      </div>
      <div class="sa-kpi">
        <div class="sa-kpi-label">Paiements en retard</div>
        <div class="sa-kpi-value"><?= (int)$summary['overdue'] ?></div>
        <div class="sa-kpi-trend">hors MRR tant qu’ils ne sont pas réglés</div>
      </div>
      <div class="sa-kpi">
        <div class="sa-kpi-label">Sites en ligne</div>
        <div class="sa-kpi-value"><?= (int)$counts['en-ligne'] ?></div>
        <div class="sa-kpi-trend"><?= (int)$counts['hors-ligne'] ?> hors ligne</div>
      </div>
    </section>

    <nav class="fs-filters" aria-label="Filtres">
      <?php foreach ($FILTERS as $k => $lbl): ?>
        <a href="<?= $H($back_url(0, $k)) ?>" class="fs-filter<?= $org_filter === 0 && $filter === $k ? ' on' : '' ?>"><?= $H($lbl) ?> <span class="n"><?= (int)$counts[$k] ?></span></a>
      <?php endforeach; ?>
      <?php if ($org_filter > 0): ?>
        <a href="<?= $H($self) ?>" class="fs-filter on">Association n° <?= (int)$org_filter ?> ✕</a>
      <?php endif; ?>
    </nav>

    <div class="sa-table-wrap fs-wrap">
      <table class="sa-table">
        <thead><tr>
          <th>Association</th><th>Formule</th><th>Adresse</th><th>Site</th><th>Option</th><th>Mode</th>
          <th>Commandé le</th><th>Payé le</th><th>En ligne le</th><th>Fin d’engagement</th><th>Résiliation</th><th style="text-align:right;">Vues</th><th></th>
        </tr></thead>
        <tbody>
        <?php if (!$list): ?>
          <tr><td colspan="13" class="fs-muted"><?= $org_filter > 0 ? 'Aucune commande pour cette association.' : 'Aucune commande dans ce filtre.' ?></td></tr>
        <?php endif; ?>
        <?php foreach ($list as $r):
            $oid = (int)$r['org_id'];
            $site_arr = $r['site_slug'] !== null ? ['slug' => $r['site_slug'], 'custom_domain' => $r['site_custom_domain'], 'custom_domain_active' => $r['site_custom_domain_active'], 'status' => $r['site_status']] : null;
            $u = $site_arr ? $site_url($site_arr) : '';
            $is_demo = strpos((string)$r['org_slug'], 'demo-') === 0;
            $paid = $r['setup_paid_at'] ?: $r['started_at'];
        ?>
          <tr>
            <td class="fs-wrapcell"><a href="/super-admin/associations?id=<?= $oid ?>" class="sa-main-col" style="color:inherit;"><?= $H($r['org_name']) ?></a>
              <?php if ($is_demo): ?> <span class="sa-badge sa-badge-gray">démo</span><?php endif; ?>
              <?php if (!empty($r['org_deleted_at']) || ($r['org_status'] ?? '') === 'cancelled'): ?> <span class="sa-badge sa-badge-red">fermée</span><?php elseif (($r['org_status'] ?? '') === 'suspended'): ?> <span class="sa-badge sa-badge-amber" title="Site non public ; facturation de l’option inchangée">suspendue</span><?php endif; ?>
            </td>
            <td><?= $H($plan_labels[$oid] ?? '—') ?></td>
            <td><?= $u !== '' ? $H($short_url($u)) : '—' ?></td>
            <td><span class="sa-badge <?= $site_badge($r['site_status']) ?>"><?= $H($site_label($r['site_status'], $r['site_offline_reason'])) ?></span>
              <?php if ($r['site_row_id'] !== null && $tpl_name($r['site_theme'] ?? null) !== ''): ?><div class="fs-muted">Modèle : <?= $H($tpl_name($r['site_theme'] ?? null)) ?></div><?php endif; ?></td>
            <td class="fs-wrapcell"><span class="sa-badge <?= $bill_badge($r) ?>"><?= $H($bill_label($r)) ?></span></td>
            <td><?= ($r['payment_mode'] ?? '') === 'stripe' ? 'Carte' : 'Virement' ?><?= ($r['payment_mode'] ?? '') === 'manual' && (int)$r['n_inv_open'] > 0 ? ' <span class="fs-muted">· ' . (int)$r['n_inv_open'] . ' fact. ouverte' . ((int)$r['n_inv_open'] > 1 ? 's' : '') . '</span>' : '' ?></td>
            <td><?= $H($fr_date($r['ordered_at'])) ?></td>
            <td><?= $H($fr_date($paid)) ?></td>
            <td><?= $H($fr_date($r['site_first_online_at'])) ?></td>
            <td><?= $H($fr_date($r['commitment_end_at'])) ?></td>
            <td><?= !empty($r['cancel_effective_on']) ? $H($fr_date($r['cancel_effective_on'])) : '—' ?></td>
            <td style="text-align:right;"><?= $r['site_view_count'] !== null ? (int)$r['site_view_count'] : '—' ?></td>
            <td><a href="<?= $H($back_url($oid, 'tous')) ?>#gestion" class="sa-btn sa-btn-ghost sa-btn-sm">Gérer →</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($org_filter > 0 && !$panel): ?>
      <div class="sa-alert sa-alert-error" style="margin-top:16px;">⚠️ Association introuvable.</div>
    <?php elseif ($panel):
        $po = $panel['org']; $ps = $panel['site']; $pb = $panel['bill'];
        $oid = (int)$po['id'];
        $p_url = $ps ? $site_url($ps) : '';
        $p_status = $ps ? (string)$ps['status'] : null;
        $p_live = $pb && in_array((string)$pb['status'], ['pending_payment', 'active', 'overdue'], true);
        $p_manual = $pb && ($pb['payment_mode'] ?? '') === 'manual';
        $p_never_online = $ps && empty($ps['first_online_at']);
        $p_open_inv = count(array_filter($panel['invoices'], fn($iv) => in_array((string)$iv['status'], ['pending', 'overdue', 'draft'], true)));
        $p_mark_paid = $pb && in_array((string)$pb['status'], ['pending_payment', 'overdue'], true) || $p_open_inv > 0;
        $p_org_state = !empty($po['deleted_at']) || ($po['status'] ?? '') === 'cancelled' ? 'closed' : (($po['status'] ?? '') === 'suspended' ? 'suspended' : '');
        $imp_url = '/super-admin-impersonate?' . http_build_query(['q' => $panel['admin']['email'] ?? (string)$po['name'], 'role' => 'admin']);
    ?>
    <div id="gestion" class="fs-panel">
      <!-- Site -->
      <section class="sa-card">
        <div class="sa-card-title">🌐 <?= $H($po['name']) ?></div>
        <div class="sa-card-sub">Formule <?= $H($panel['plan_label'] !== '' ? $panel['plan_label'] : '—') ?> · <a href="/super-admin/associations?id=<?= $oid ?>" style="color:#C4B5FD;">fiche de l’association</a></div>
        <?php if ($p_org_state === 'suspended'): ?>
          <div class="sa-alert sa-alert-info" style="font-size:12.5px;">L’association est suspendue : son site n’est plus public, mais la facturation de l’option n’est pas modifiée d’office. Arrêtez l’option ci-dessous si elle ne doit plus être facturée.</div>
        <?php elseif ($p_org_state === 'closed'): ?>
          <div class="sa-alert sa-alert-error" style="font-size:12.5px;">L’association est fermée : l’option est arrêtée et le site hors ligne.</div>
        <?php endif; ?>
        <div class="fs-dl">
          <div>Site</div>
          <div><span class="sa-badge <?= $site_badge($p_status) ?>"><?= $H($ps ? $site_label($p_status, $ps['offline_reason'] ?? null) : 'Pas encore créé') ?></span></div>
          <?php if ($ps): ?>
            <div>Adresse</div>
            <div style="word-break:break-all;"><?php if ($p_status === 'online' && $p_url !== ''): ?><a href="<?= $H($p_url) ?>" target="_blank" rel="noopener" style="color:#C4B5FD;"><?= $H($short_url($p_url)) ?></a><?php else: ?><?= $H($short_url($p_url)) ?><?php endif; ?></div>
            <?php if (!empty($ps['previous_slug'])): ?><div>Ancienne adresse</div><div><?= $H($ps['previous_slug']) ?> <span class="fs-muted">(redirigée)</span></div><?php endif; ?>
            <?php if ($tpl_name($ps['theme'] ?? null) !== ''): $ptpl = ak_site_template($ps['theme'] ?? null); ?>
              <div>Modèle</div><div><?= $H($ptpl['name']) ?> <span class="fs-muted">(<?= $H($ptpl['target']) ?>)</span></div>
            <?php endif; ?>
            <div>Domaine personnel</div>
            <div><?= !empty($ps['custom_domain']) ? $H($ps['custom_domain']) . (!empty($ps['custom_domain_active']) ? ' <span class="sa-badge sa-badge-green">actif</span>' : ' <span class="sa-badge sa-badge-gray">inactif</span>') : '—' ?></div>
            <div>Première mise en ligne</div><div><?= $H($fr_date($ps['first_online_at'] ?? null)) ?></div>
            <div>Dernière publication</div><div><?= $H($fr_date($ps['published_at'] ?? null)) ?></div>
            <div>Brouillon modifié le</div><div><?= $H($fr_date($ps['draft_updated_at'] ?? null)) ?></div>
            <div>Vues</div><div><?= (int)($ps['view_count'] ?? 0) ?></div>
          <?php endif; ?>
        </div>
        <?php if ($ps && $p_never_online && $panel['legal_missing']): ?>
          <p class="fs-hint" style="margin-top:12px;color:#FCD34D;">⚠️ Mentions légales à compléter avant la mise en ligne : <?= $H(implode(' ; ', array_map('strval', $panel['legal_missing']))) ?>.</p>
        <?php endif; ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;">
          <?php if ($ps && function_exists('ak_site_preview_url')): ?>
            <a href="<?= $H(ak_site_preview_url($ps)) ?>" target="_blank" rel="noopener" class="sa-btn sa-btn-ghost sa-btn-sm">👁️ Aperçu</a>
          <?php endif; ?>
          <?php if ($ps && function_exists('ak_site_demo_url')): ?>
            <a href="<?= $H(ak_site_demo_url((string)($ps['theme'] ?? ''))) ?>" target="_blank" rel="noopener" class="sa-btn sa-btn-ghost sa-btn-sm">🎨 Démo du modèle</a>
          <?php endif; ?>
          <a href="<?= $H($imp_url) ?>" class="sa-btn sa-btn-ghost sa-btn-sm" title="Incarnez l’administrateur, puis remplissez le brouillon dans « Site internet » (/mon-asso-site)">✏️ Préparer le site (incarner l’administrateur)</a>
        </div>
        <p class="fs-hint" style="margin-top:8px;">Préparation : incarnez l’administrateur<?= $panel['admin'] ? ' (' . $H($panel['admin']['email']) . ')' : '' ?>, remplissez le brouillon dans « Site internet », revenez à votre compte, puis « Mettre en ligne » ici.</p>
      </section>

      <!-- Facturation -->
      <section class="sa-card">
        <div class="sa-card-title">🧾 Option et facturation</div>
        <?php if (!$pb): ?>
          <p class="fs-hint">Aucune commande pour cette association.</p>
        <?php else: ?>
        <div class="fs-dl" style="margin-top:8px;">
          <div>État</div><div><span class="sa-badge <?= $bill_badge($pb) ?>"><?= $H($bill_label($pb)) ?></span></div>
          <div>Mode</div><div><?= $p_manual ? 'Virement (factures émises par Assokit)' : 'Carte (abonnement Stripe, mis à jour par les webhooks)' ?></div>
          <div>Prix figés</div><div><?= $H($eur((int)$pb['setup_fee_cents'])) ?> HT de création, puis <?= $H($eur((int)$pb['monthly_cents'])) ?> HT/mois · <?= (int)$pb['commitment_months'] ?> mois d’engagement</div>
          <div>Commandé le</div><div><?= $H($fr_date($pb['ordered_at'])) ?> · CGU <?= $H($pb['terms_version'] ?? '') ?></div>
          <div>Création payée le</div><div><?= $H($fr_date($pb['setup_paid_at'] ?? null)) ?></div>
          <div>Début</div><div><?= $H($fr_date($pb['started_at'] ?? null)) ?></div>
          <div>Fin d’engagement</div><div><?= $H($fr_date($pb['commitment_end_at'] ?? null)) ?></div>
          <div>Période en cours jusqu’au</div><div><?= $H($fr_date($pb['current_period_end'] ?? null)) ?> <span class="fs-muted">(exclu)</span></div>
          <?php if (!empty($pb['grace_period_end'])): ?><div>À régulariser avant le</div><div><?= $H($fr_date($pb['grace_period_end'])) ?></div><?php endif; ?>
          <?php if (!empty($pb['cancel_effective_on'])): ?><div>Résiliation</div><div style="color:#FCD34D;">effet le <?= $H($fr_date($pb['cancel_effective_on'])) ?></div><?php endif; ?>
          <?php if (!empty($pb['ended_at'])): ?><div>Arrêtée le</div><div><?= $H($fr_date($pb['ended_at'])) ?><?= !empty($pb['end_reason']) ? ' (' . $H($pb['end_reason']) . ')' : '' ?></div><?php endif; ?>
          <?php if (!empty($pb['stripe_subscription_id'])): ?><div>Abonnement Stripe</div><div><code><?= $H($pb['stripe_subscription_id']) ?></code></div><?php endif; ?>
        </div>
        <?php if ($panel['invoices']): ?>
          <table class="fs-inv">
            <thead><tr><th>Facture</th><th>Objet</th><th>TTC</th><th>État</th><th>Échéance</th></tr></thead>
            <tbody>
            <?php foreach ($panel['invoices'] as $iv): ?>
              <tr>
                <td><a href="/super-admin-facture-edit.php?id=<?= (int)$iv['id'] ?>" style="color:#C4B5FD;"><?= $H($iv['invoice_number'] ?: ('n° ' . (int)$iv['id'])) ?></a></td>
                <td><?= ($iv['plan_code'] ?? '') === 'site-creation' ? 'Création' : 'Mensualité' . (!empty($iv['period_start']) ? ' du ' . $H($fr_date($iv['period_start'])) : '') ?></td>
                <td><?= $H($eur((int)($iv['amount_ttc_cents'] ?? 0))) ?></td>
                <td><?= $H(['paid' => 'Payée', 'pending' => 'À payer', 'overdue' => 'En retard', 'cancelled' => 'Annulée', 'draft' => 'Brouillon', 'refunded' => 'Remboursée'][$iv['status']] ?? $iv['status']) ?></td>
                <td><?= $H($fr_date($iv['due_at'] ?? null)) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php elseif ($p_manual): ?>
          <p class="fs-hint" style="margin-top:10px;">Aucune facture émise pour cette commande<?= $spec_mode ? ' : mode spécimen (SIREN de la société vide), aucune facture n’est émise ; « Marquer payé » reste possible et est journalisé' : '' ?>.</p>
        <?php endif; ?>
        <?php endif; ?>
      </section>

      <!-- Actions -->
      <section class="sa-card">
        <div class="sa-card-title">⚙️ Actions</div>
        <div class="fs-actions" style="margin-top:10px;">
          <?php if ($pb && $p_manual && $p_live): ?>
            <?php if ($pb['status'] === 'pending_payment'): ?>
            <form method="post" action="<?= $H($self) ?>">
              <?= $csrf_field ?><input type="hidden" name="action" value="issue_invoices"><input type="hidden" name="org_id" value="<?= $oid ?>"><input type="hidden" name="sub_id" value="<?= (int)$pb['id'] ?>">
              <button type="submit" class="sa-btn sa-btn-ghost sa-btn-sm">🧾 Émettre les factures</button>
              <span class="fs-hint">création et première mensualité (sans doublon)</span>
            </form>
            <?php endif; ?>
            <?php if ($p_mark_paid): ?>
            <form method="post" action="<?= $H($self) ?>">
              <?= $csrf_field ?><input type="hidden" name="action" value="mark_paid"><input type="hidden" name="org_id" value="<?= $oid ?>"><input type="hidden" name="sub_id" value="<?= (int)$pb['id'] ?>">
              <label class="fs-hint" for="fs-paid-on">Virement reçu le</label>
              <input type="date" id="fs-paid-on" name="paid_on" value="<?= $H(date('Y-m-d')) ?>" max="<?= $H(date('Y-m-d')) ?>">
              <button type="submit" class="sa-btn sa-btn-violet sa-btn-sm">✅ Marquer payé</button>
            </form>
            <?php else: ?>
            <p class="fs-hint">Aucune facture du site à régler : les mensualités suivantes sont émises par la tâche planifiée des sites.</p>
            <?php endif; ?>
            <hr class="fs-sep">
          <?php elseif ($pb && !$p_manual && $p_live): ?>
            <p class="fs-hint">Paiement par carte : la commande, les mensualités, les impayés et la résiliation à la fin de l’engagement suivent Stripe automatiquement.</p>
            <hr class="fs-sep">
          <?php endif; ?>

          <?php if ($ps && $p_status !== 'online' && $p_never_online): ?>
            <form method="post" action="<?= $H($self) ?>">
              <?= $csrf_field ?><input type="hidden" name="action" value="go_live"><input type="hidden" name="org_id" value="<?= $oid ?>">
              <button type="submit" class="sa-btn sa-btn-violet sa-btn-sm"<?= $panel['allows_online'] ? '' : ' title="L’option n’est pas réglée : la mise en ligne sera refusée"' ?>>🚀 Mettre en ligne</button>
              <span class="fs-hint"><?= $panel['allows_online'] ? 'option réglée : le brouillon devient la version publique' : 'possible une fois l’option réglée' ?></span>
            </form>
          <?php endif; ?>
          <?php if ($ps && $p_status === 'online'): ?>
            <form method="post" action="<?= $H($self) ?>" onsubmit="return confirm('Suspendre ce site ? Il ne sera plus visible. La facturation de l’option n’est pas modifiée.');">
              <?= $csrf_field ?><input type="hidden" name="action" value="suspend"><input type="hidden" name="org_id" value="<?= $oid ?>">
              <button type="submit" class="sa-btn sa-btn-danger sa-btn-sm">⏸️ Suspendre le site</button>
              <span class="fs-hint">hors ligne ; la facturation continue</span>
            </form>
          <?php endif; ?>
          <?php if ($ps && $p_status === 'offline' && !$p_never_online): ?>
            <?php if ($panel['allows_online']): ?>
            <form method="post" action="<?= $H($self) ?>">
              <?= $csrf_field ?><input type="hidden" name="action" value="restore"><input type="hidden" name="org_id" value="<?= $oid ?>">
              <button type="submit" class="sa-btn sa-btn-ghost sa-btn-sm">▶️ Rétablir en ligne</button>
            </form>
            <?php else: ?>
            <p class="fs-hint">Site hors ligne : il pourra être rétabli une fois l’option de nouveau active (nouvelle commande ou impayé réglé).</p>
            <?php endif; ?>
          <?php endif; ?>

          <?php if ($ps): ?>
            <hr class="fs-sep">
            <form method="post" action="<?= $H($self) ?>">
              <?= $csrf_field ?><input type="hidden" name="action" value="change_slug"><input type="hidden" name="org_id" value="<?= $oid ?>">
              <label class="fs-hint" for="fs-slug">Adresse</label>
              <input type="text" id="fs-slug" name="slug" value="<?= $H($ps['slug']) ?>" maxlength="40" pattern="[a-z0-9-]{3,40}" required style="width:180px;">
              <button type="submit" class="sa-btn sa-btn-ghost sa-btn-sm">Changer l’adresse</button>
            </form>
            <?php if (!$p_never_online): ?><p class="fs-hint">Site déjà en ligne : l’ancienne adresse redirige vers la nouvelle.</p><?php endif; ?>
            <form method="post" action="<?= $H($self) ?>">
              <?= $csrf_field ?><input type="hidden" name="action" value="custom_domain"><input type="hidden" name="org_id" value="<?= $oid ?>">
              <label class="fs-hint" for="fs-domain">Domaine personnel</label>
              <input type="text" id="fs-domain" name="domain" value="<?= $H($ps['custom_domain'] ?? '') ?>" maxlength="191" placeholder="www.exemple.fr" style="width:200px;">
              <label class="fs-hint"><input type="checkbox" name="domain_active" value="1"<?= !empty($ps['custom_domain_active']) ? ' checked' : '' ?>> actif</label>
              <button type="submit" class="sa-btn sa-btn-ghost sa-btn-sm">Enregistrer</button>
            </form>
            <p class="fs-hint">Avant d’activer : dans cPanel, ajoutez le domaine en <strong>alias</strong> du site Assokit, <strong>puis</strong> générez son certificat SSL ; l’association fait pointer son DNS vers le serveur. Champ vide : domaine retiré.</p>
          <?php endif; ?>

          <?php if ($pb && $p_live): ?>
            <hr class="fs-sep">
            <form method="post" action="<?= $H($self) ?>" onsubmit="return confirm('Arrêter l’option Site internet maintenant ? L’abonnement est stoppé, les factures ouvertes sont annulées et le site passe hors ligne.');">
              <?= $csrf_field ?><input type="hidden" name="action" value="end_option"><input type="hidden" name="org_id" value="<?= $oid ?>"><input type="hidden" name="sub_id" value="<?= (int)$pb['id'] ?>">
              <label class="fs-hint"><input type="checkbox" name="confirm" value="1" required> Je confirme l’arrêt immédiat de l’option</label>
              <button type="submit" class="sa-btn sa-btn-danger sa-btn-sm">⛔ Arrêter l’option</button>
            </form>
            <p class="fs-hint">Une résiliation demandée par l’association prend effet à la fin de l’engagement, sans action ici ; l’arrêt immédiat est réservé aux cas particuliers.</p>
          <?php endif; ?>
        </div>
      </section>

      <!-- Journal et notes -->
      <section class="sa-card">
        <div class="sa-card-title">📝 Journal et notes</div>
        <div class="fs-actions" style="margin:10px 0 12px;">
          <form method="post" action="<?= $H($self) ?>" style="flex-direction:column;align-items:stretch;">
            <?= $csrf_field ?><input type="hidden" name="action" value="note"><input type="hidden" name="org_id" value="<?= $oid ?>">
            <textarea name="note" maxlength="2000" placeholder="Note interne (jamais visible par l’association)" required></textarea>
            <div><button type="submit" class="sa-btn sa-btn-ghost sa-btn-sm">Ajouter la note</button></div>
          </form>
        </div>
        <?php if (!$panel['log']): ?>
          <p class="fs-hint">Aucun événement pour l’instant.</p>
        <?php else: ?>
          <ul class="fs-log">
            <?php foreach ($panel['log'] as $lg):
                $d = json_decode((string)($lg['details_json'] ?? ''), true);
                $who = trim(($lg['first_name'] ?? '') . ' ' . ($lg['last_name'] ?? '')) ?: (string)($lg['email'] ?? '');
                $extra = '';
                if (is_array($d)) {
                    if (($lg['action'] ?? '') === 'note') $extra = (string)($d['text'] ?? '');
                    else {
                        $bits = [];
                        foreach (['reason', 'slug', 'domain', 'status', 'note'] as $k) if (isset($d[$k]) && is_scalar($d[$k]) && (string)$d[$k] !== '') $bits[] = $k . ' : ' . $d[$k];
                        $extra = implode(' · ', $bits);
                    }
                }
            ?>
              <li>
                <strong><?= $H($log_labels[$lg['action']] ?? $lg['action']) ?></strong>
                <span class="fs-muted"> · <?= $H(date('d/m/Y H:i', strtotime((string)$lg['created_at']))) ?><?= $who !== '' ? ' · ' . $H($who) : '' ?></span>
                <?php if ($extra !== ''): ?><div style="margin-top:3px;white-space:pre-wrap;<?= ($lg['action'] ?? '') === 'note' ? '' : 'color:var(--sa-ink-3);' ?>"><?= $H($extra) ?></div><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    </div>
    <?php endif; ?>

    <?php endif; ?>
  </div>
</main>
<?php sa_render_foot(); ?>
