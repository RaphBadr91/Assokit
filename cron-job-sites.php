<?php
/**
 * ============================================================
 * ASSOKIT — cron-job-sites.php
 * Job : option « Site internet Assokit » (cron.php?job=sites, aussi dans « all »)
 * ============================================================
 * Cinq traitements, dans l'ordre :
 *  1) Échéances par virement : ligne « manual » active dont current_period_end (début de la période
 *     suivante) est atteint, sans résiliation qui tombe avant → facture « site-mensuel » de la période
 *     current_period_end → +1 mois −1 jour, e-mail, current_period_end avancé d'un mois. Pas de rafale :
 *     au plus UNE facture par ligne et par passage ; plusieurs périodes manquées → seule la période en
 *     cours est facturée (signalée dans « rattrapage »). Doublon filtré (plan_code + ligne + début de
 *     période : ak_site_issue_period_invoice). Numérotation indisponible → erreur, rien n'est émis.
 *  2) Impayés par virement : facture du site échue (15 jours après l'émission) et non réglée → ligne
 *     « overdue », tolérance de AK_SITE_GRACE_DAYS jours, e-mail de rappel (une fois par facture).
 *  3) Résiliations arrivées à échéance (cancel_effective_on atteinte) → « ended » / cancelled, site mis
 *     hors ligne (« ended »), e-mail. Carte : le webhook de Stripe le fait déjà ; ici seulement le
 *     lendemain, en secours.
 *  4) Retards dont la tolérance est dépassée (carte ou virement) → site mis hors ligne (« unpaid »),
 *     e-mail « Votre site a été mis hors ligne » (une fois par épisode).
 *  5) Commandes en attente depuis plus de 30 jours SANS facture émise → « abandoned » (le brouillon du site
 *     est conservé). Avec des factures émises : rien d'office, comptées « à relancer » pour le fondateur
 *     (K9 : il peut « Arrêter l'option »).
 * Mode spécimen (SIREN de la société vide, ak_invoice_is_test_mode) : aucune facture n'est émise
 * (« facture non émise (mode spécimen) » dans le détail du run), K7.
 * Les e-mails parlent de la mise hors ligne du SITE, jamais d'une suspension de l'accès à Assokit.
 * Associations de démonstration (slug demo-%), supprimées ou fermées : ignorées.
 * ============================================================
 */

if (!defined('CRON_EXECUTING')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @var PDO $pdo */
/** @var int $runId */

require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/company-helpers.php';
require_once __DIR__ . '/org-billing-helpers.php';
require_once __DIR__ . '/invoice-helpers.php';
require_once __DIR__ . '/includes-pricing.php';
require_once __DIR__ . '/stripe-sync-helpers.php';
require_once __DIR__ . '/site-billing-helpers.php';
if (!function_exists('ak_site_get') && is_file(__DIR__ . '/site-helpers.php')) require_once __DIR__ . '/site-helpers.php';

$stats = [
    'processed' => 0,
    'succeeded' => 0,
    'failed'    => 0,
    'emails'    => 0,
    'details'   => ['invoices_created' => 0, 'overdue' => 0, 'offline' => 0, 'ended' => 0, 'abandoned' => 0, 'a_relancer' => 0,
                    'errors' => [], 'ignorees' => [], 'rattrapage' => []],
];

if (!ak_site_billing_ready($pdo)) {
    $stats['details']['ignorees'][] = 'Option Site internet : tables absentes (migration 2026-11-12-site-internet.sql), rien à faire';
    return $stats;
}

$today = date('Y-m-d');
$testMode = ak_invoice_is_test_mode();
$invCols = ak_db_columns($pdo, 'invoices');
$invOk = isset($invCols['site_subscription_id']);
$oc = ak_db_columns($pdo, 'organizations');
$orgOk = "COALESCE(o.status, '') <> 'cancelled'"
    . (isset($oc['deleted_at']) ? " AND o.deleted_at IS NULL" : "")
    . (isset($oc['slug']) ? " AND COALESCE(o.slug, '') NOT LIKE 'demo-%'" : "");
$siteUrl = 'https://assokit.fr/mon-asso-plan-site';

// Numérotation unique des factures Assokit (cockpit, renouvellements, site) : sans séquence recalée, rien n'est émis
$seqError = null;
try {
    cron_invoice_sequence_sync($pdo);
} catch (Throwable $e) {
    $seqError = $e->getMessage();
    error_log('[CRON sites] sequence: ' . $seqError);
}

/** E-mail à l'administrateur principal de l'association (journalisé dans cron_email_log). */
$mail = function (int $orgId, string $type, array $vars, ?int $invoiceId = null) use ($pdo, $runId, &$stats): bool {
    $admin = cron_get_org_admin($pdo, $orgId);
    if (!$admin) {
        $stats['details']['errors'][] = 'Association #' . $orgId . ' — aucun administrateur pour l’e-mail ' . $type;
        return false;
    }
    $vars += ['first_name' => $admin['first_name'] ?: 'bonjour', 'asso_name' => aksb_org_name($pdo, $orgId), 'site_url' => 'https://assokit.fr/mon-asso-plan-site'];
    $email = cron_email_render($type, $vars);
    $ok = cron_send_email($pdo, $runId, $admin['email'], $type, $email['subject'], $email['html'],
        ['user_id' => (int)$admin['id'], 'invoice_id' => $invoiceId, 'org_id' => $orgId]);
    if ($ok) $stats['emails']++;
    return $ok;
};

/** Une seule fois par (association, clé) : carnet cron_envois (job « sites »). true si réservé maintenant. */
$once = function (int $orgId, string $key) use ($pdo): bool {
    try {
        $st = $pdo->prepare("INSERT IGNORE INTO cron_envois (job, org_id, cle) VALUES ('sites', ?, ?)");
        $st->execute([$orgId, mb_substr($key, 0, 60)]);
        return $st->rowCount() === 1;
    } catch (Throwable $e) {
        return true;
    }
};

// ============================================================
// 1) Échéances mensuelles par virement
// ============================================================
$rows = $pdo->query("
    SELECT s.*, o.name AS org_name
    FROM asso_site_subscriptions s JOIN organizations o ON o.id = s.org_id
    WHERE s.payment_mode = 'manual' AND s.status = 'active'
      AND s.current_period_end IS NOT NULL AND s.current_period_end <= CURDATE()
      AND (s.cancel_effective_on IS NULL OR s.cancel_effective_on > s.current_period_end)
      AND $orgOk
    ORDER BY s.current_period_end ASC
    LIMIT 500
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $row) {
    $stats['processed']++;
    $label = 'Site #' . $row['id'] . ' (' . $row['org_name'] . ')';
    try {
        if ($testMode) {
            $stats['details']['ignorees'][] = $label . ' — facture non émise (mode spécimen : SIREN de la société vide)';
            continue;
        }
        if ($seqError !== null) {
            $stats['failed']++;
            $stats['details']['errors'][] = $label . ' — numérotation des factures indisponible (' . $seqError . ') : aucune facture';
            continue;
        }
        if (!$invOk) {
            $stats['failed']++;
            $stats['details']['errors'][] = $label . ' — colonne invoices.site_subscription_id absente : aucune facture';
            continue;
        }
        // Période à facturer : celle qui commence à l'échéance, ou la période en cours si plusieurs sont manquées
        $periodStart = substr((string)$row['current_period_end'], 0, 10);
        $periodEnd = date('Y-m-d', strtotime(aksb_add_months($periodStart, 1) . ' -1 day'));
        $firstMissed = $periodStart;
        $missed = 0;
        while ($periodEnd < $today && $missed < 120) {
            $periodStart = date('Y-m-d', strtotime($periodEnd . ' +1 day'));
            $periodEnd = date('Y-m-d', strtotime(aksb_add_months($periodStart, 1) . ' -1 day'));
            $missed++;
        }
        // Résiliation qui prend effet dans la période : pas de nouvelle mensualité (traitement 3)
        if (!empty($row['cancel_effective_on']) && substr((string)$row['cancel_effective_on'], 0, 10) <= $periodStart) {
            $stats['details']['ignorees'][] = $label . ' — résiliation au ' . cron_format_date_fr($row['cancel_effective_on']) . ' : aucune nouvelle mensualité';
            continue;
        }
        $r = ak_site_issue_period_invoice($pdo, $row, 'site-mensuel', $periodStart, 0);
        if (!$r['ok']) {
            $stats['failed']++;
            $stats['details']['errors'][] = $label . ' — ' . $r['error'];
            continue;
        }
        aksb_update($pdo, (int)$row['id'], ['current_period_end' => date('Y-m-d', strtotime($periodEnd . ' +1 day'))]);
        if ($missed > 0) {
            $stats['details']['rattrapage'][] = $label . ' — ' . $missed . ' période(s) non facturée(s) du ' . cron_format_date_fr($firstMissed)
                . ' au ' . cron_format_date_fr(date('Y-m-d', strtotime($periodStart . ' -1 day'))) . ' : à facturer à la main si elles sont dues';
        }
        if (!$r['created']) {
            $stats['details']['ignorees'][] = $label . ' — période du ' . cron_format_date_fr($periodStart) . ' déjà facturée (' . $r['number'] . ') : échéance recalée';
            $stats['succeeded']++;
            continue;
        }
        $stats['details']['invoices_created']++;
        $q = $pdo->prepare("SELECT COALESCE(NULLIF(amount_ttc_cents, 0), amount_cents) AS ttc, COALESCE(due_date, DATE(due_at)) AS due FROM invoices WHERE id = ?");
        $q->execute([$r['id']]);
        $inv = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        aksb_log($pdo, (int)$row['site_id'], (int)$row['org_id'], null, 'invoices_issued', ['sub_id' => (int)$row['id'], 'invoice_ids' => [$r['id']], 'period_start' => $periodStart]);
        $ok = $mail((int)$row['org_id'], 'site_renouvellement', [
            'amount' => cron_format_euros((int)($inv['ttc'] ?? 0)), 'invoice_number' => $r['number'],
            'period_end' => cron_format_date_fr($periodEnd), 'due_date' => cron_format_date_fr($inv['due'] ?? null),
        ], $r['id']);
        $stats['succeeded']++;
        if (!$ok) $stats['details']['errors'][] = $label . ' — facture ' . $r['number'] . ' créée, e-mail KO';
    } catch (Throwable $e) {
        $stats['failed']++;
        $stats['details']['errors'][] = $label . ' — ' . $e->getMessage();
        error_log('[CRON sites] échéance ' . $label . ' : ' . $e->getMessage());
    }
}

// ============================================================
// 2) Impayés par virement : facture du site échue et non réglée → « overdue » + rappel
// ============================================================
if ($invOk) {
    $late = $pdo->query("
        SELECT s.id AS sub_id, s.org_id, s.site_id, s.status AS sub_status, s.grace_period_end, o.name AS org_name,
               i.id AS invoice_id, i.invoice_number, COALESCE(NULLIF(i.amount_ttc_cents, 0), i.amount_cents) AS ttc,
               COALESCE(i.due_date, DATE(i.due_at)) AS due
        FROM asso_site_subscriptions s
        JOIN organizations o ON o.id = s.org_id
        JOIN invoices i ON i.site_subscription_id = s.id
        WHERE s.payment_mode = 'manual' AND s.status IN ('active', 'overdue')
          AND i.status IN ('pending', 'overdue')
          AND COALESCE(i.due_date, DATE(i.due_at)) < CURDATE()
          " . (isset($invCols['is_test_mode']) ? "AND COALESCE(i.is_test_mode, 0) = 0" : "") . "
          AND $orgOk
        ORDER BY s.id, i.id
        LIMIT 500
    ")->fetchAll(PDO::FETCH_ASSOC);
    $seen = [];
    foreach ($late as $l) {
        $sid = (int)$l['sub_id'];
        $label = 'Site #' . $sid . ' (' . $l['org_name'] . ')';
        try {
            if (!isset($seen[$sid])) {
                $seen[$sid] = true;
                $stats['processed']++;
                if ($l['sub_status'] === 'active') {
                    $grace = date('Y-m-d', strtotime('+' . AK_SITE_GRACE_DAYS . ' days'));
                    aksb_update($pdo, $sid, ['status' => 'overdue', 'grace_period_end' => $grace]);
                    aksb_log($pdo, (int)$l['site_id'], (int)$l['org_id'], null, 'overdue', ['sub_id' => $sid, 'invoice_id' => (int)$l['invoice_id'], 'grace_period_end' => $grace]);
                    $l['grace_period_end'] = $grace;
                    $stats['details']['overdue']++;
                }
                $stats['succeeded']++;
            }
            if ($once((int)$l['org_id'], 'site_rappel:' . (int)$l['invoice_id'])) {
                $mail((int)$l['org_id'], 'site_rappel', [
                    'amount' => cron_format_euros((int)$l['ttc']), 'invoice_number' => (string)$l['invoice_number'],
                    'due_date' => cron_format_date_fr($l['due']), 'grace_end' => cron_format_date_fr($l['grace_period_end']),
                ], (int)$l['invoice_id']);
            }
        } catch (Throwable $e) {
            $stats['failed']++;
            $stats['details']['errors'][] = $label . ' — ' . $e->getMessage();
        }
    }
}

// ============================================================
// 3) Résiliations arrivées à échéance
// ============================================================
$ends = $pdo->query("
    SELECT s.*, o.name AS org_name
    FROM asso_site_subscriptions s JOIN organizations o ON o.id = s.org_id
    WHERE s.status IN ('active', 'overdue') AND s.cancel_effective_on IS NOT NULL
      AND ((s.payment_mode = 'manual' AND s.cancel_effective_on <= CURDATE())
        OR (s.payment_mode = 'stripe' AND s.cancel_effective_on < CURDATE()))
    ORDER BY s.cancel_effective_on ASC
    LIMIT 500
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($ends as $row) {
    $stats['processed']++;
    $label = 'Site #' . $row['id'] . ' (' . $row['org_name'] . ')';
    try {
        aksb_update($pdo, (int)$row['id'], ['status' => 'ended', 'end_reason' => 'cancelled', 'ended_at' => date('Y-m-d H:i:s')]);
        aksb_log($pdo, (int)$row['site_id'], (int)$row['org_id'], null, 'ended', ['sub_id' => (int)$row['id'], 'reason' => 'cancelled', 'by' => 'cron']);
        aksb_site_offline($pdo, (int)$row['org_id'], 'ended');
        if ($row['payment_mode'] === 'stripe') {
            $stats['details']['ignorees'][] = $label . ' — résiliation Stripe appliquée par la tâche (webhook non reçu) : vérifiez l’abonnement ' . $row['stripe_subscription_id'] . ' dans Stripe';
        }
        if ($once((int)$row['org_id'], 'site_fin:' . (int)$row['id'])) {
            $mail((int)$row['org_id'], 'site_resiliation', ['end_date' => cron_format_date_fr($row['cancel_effective_on'])]);
        }
        $stats['details']['ended']++;
        $stats['succeeded']++;
    } catch (Throwable $e) {
        $stats['failed']++;
        $stats['details']['errors'][] = $label . ' — ' . $e->getMessage();
    }
}

// ============================================================
// 4) Tolérance dépassée → site hors ligne (carte ou virement)
// ============================================================
$over = $pdo->query("
    SELECT s.*, o.name AS org_name
    FROM asso_site_subscriptions s JOIN organizations o ON o.id = s.org_id
    WHERE s.status = 'overdue' AND s.grace_period_end IS NOT NULL AND s.grace_period_end < CURDATE()
      AND $orgOk
    LIMIT 500
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($over as $row) {
    $stats['processed']++;
    $label = 'Site #' . $row['id'] . ' (' . $row['org_name'] . ')';
    try {
        $site = function_exists('ak_site_get') ? ak_site_get($pdo, (int)$row['org_id']) : null;
        $wasOnline = $site && ($site['status'] ?? '') === 'online';
        aksb_site_offline($pdo, (int)$row['org_id'], 'unpaid');
        if ($wasOnline) $stats['details']['offline']++;
        if ($once((int)$row['org_id'], 'site_horsligne:' . (int)$row['id'] . ':' . str_replace('-', '', (string)$row['grace_period_end']))) {
            $mail((int)$row['org_id'], 'site_hors_ligne', []);
            aksb_notify_founder($pdo, (int)$row['org_id'], '🌐 Site internet mis hors ligne (impayé)',
                '<p>Le site de « ' . aksb_h($row['org_name']) . ' » a été mis hors ligne : paiement de l’option en retard, tolérance dépassée depuis le ' . aksb_h(aksb_fr($row['grace_period_end'])) . '.</p>');
        }
        $stats['succeeded']++;
    } catch (Throwable $e) {
        $stats['failed']++;
        $stats['details']['errors'][] = $label . ' — ' . $e->getMessage();
    }
}

// ============================================================
// 5) Commandes en attente depuis plus de 30 jours
// ============================================================
$pend = $pdo->query("
    SELECT s.*, o.name AS org_name" . ($invOk ? ",
           (SELECT COUNT(*) FROM invoices i WHERE i.site_subscription_id = s.id AND i.status <> 'cancelled') AS n_inv" : ", 0 AS n_inv") . "
    FROM asso_site_subscriptions s JOIN organizations o ON o.id = s.org_id
    WHERE s.status = 'pending_payment' AND s.ordered_at < NOW() - INTERVAL 30 DAY
    LIMIT 500
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($pend as $row) {
    $stats['processed']++;
    $label = 'Site #' . $row['id'] . ' (' . $row['org_name'] . ')';
    if ((int)$row['n_inv'] > 0) {
        $stats['details']['a_relancer']++;
        $stats['details']['ignorees'][] = $label . ' — commande du ' . cron_format_date_fr($row['ordered_at']) . ' non réglée, factures émises : à relancer (ou « Arrêter l’option » dans Sites internet)';
        continue;
    }
    aksb_update($pdo, (int)$row['id'], ['status' => 'abandoned', 'end_reason' => 'abandoned', 'ended_at' => date('Y-m-d H:i:s')]);
    aksb_log($pdo, (int)$row['site_id'], (int)$row['org_id'], null, 'abandoned', ['sub_id' => (int)$row['id'], 'by' => 'cron', 'ordered_at' => $row['ordered_at']]);
    $stats['details']['abandoned']++;
    $stats['succeeded']++;
}

return $stats;
