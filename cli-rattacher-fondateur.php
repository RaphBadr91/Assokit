<?php
/**
 * cli-rattacher-fondateur.php — rattache les clients actuels (formule Assokit à 49,99 € HT) à l'offre
 * fondateur : prix de l'offre lu en base (asso_plans, ligne « fondateur » : 20,99 € HT/mois, le prix de
 * Pro, depuis le 02/12/2026), fonctions actuelles gardées, prix et fonctions garantis 12 mois.
 * Ligne de commande uniquement.
 *
 *   /usr/local/bin/php cli-rattacher-fondateur.php                 liste les associations concernées (rien n'est écrit)
 *   /usr/local/bin/php cli-rattacher-fondateur.php --apply         rattache
 *   options : --email        envoie aussi à chaque association l'e-mail d'annonce (une seule fois) ;
 *             --stripe-prix  abonnement par carte trouvé : son prix passe à celui de l'offre fondateur
 *                            (sans prorata, à partir de la prochaine échéance). Sans cette option, il est
 *                            seulement signalé (Stripe n'est pas actif en production aujourd'hui) ;
 *             --avant=AAAA-MM-JJ  seulement après la transformation de la ligne assokit en Pro : ne rattache
 *                            que les abonnements commencés avant cette date (les clients de la première heure,
 *                            jamais un nouvel abonné Pro).
 *
 * Mise en service (migrations/2026-11-09-grille-tarifaire.sql puis 2026-12-02-pro-20-99.sql) :
 *   1) lancer la migration 2026-11-09 : la ligne fondateur est créée ; assokit n'est pas transformée tant qu'un client réel y est rattaché ;
 *   2) lancer ce script sans option (vérifier la liste), puis avec --apply --email ;
 *   3) relancer la migration 2026-11-09 : assokit devient Pro (20,99 € HT) ; puis lancer 2026-12-02-pro-20-99.sql.
 * Le script refuse de rattacher tant que l'offre fondateur est encore à 29,99 € HT en base (première
 * version de la migration 2026-11-09) : lancez d'abord 2026-12-02-pro-20-99.sql.
 *
 * 1. Rattachement (liste d'ak_fondateur_candidates, plan-helpers.php : formule courante assokit
 *    en cours, ou ancien libellé rattaché à assokit ; hors démos, hors essais, hors anciens clients résiliés) :
 *   - ligne d'abonnement existante : elle est seulement RATTACHÉE à fondateur (plan_id), sans rien
 *     changer d'autre : ni son statut (un impayé reste un impayé, une résiliation reste une
 *     résiliation), ni ses échéances ;
 *   - sans ligne d'abonnement (compte historique) : ak_org_set_plan(fondateur) ;
 *   - garantie price_locked_until = maintenant + 12 mois ;
 *   - ancien montant mensuel des comptes historiques (organizations.monthly_price_cents) : 4999 → prix de
 *     l'offre fondateur (sinon le renouvellement le signale « montant à confirmer ») ;
 *   - note datée dans asso_subscriptions.notes.
 *   Relancé, il ne refait rien : les associations rattachées ne sont plus dans la liste.
 *
 * 2. Associations DÉJÀ rattachées à 29,99 € HT (première version de l'offre fondateur : ancien montant
 *    2999, note « (29,99 € HT) », ou annonce « 49,99 € HT → 29,99 € HT » déjà reçue) : leur montant
 *    passe au prix actuel de l'offre (organizations.monthly_price_cents et subscriptions.price_ht, comme
 *    la migration 2026-12-02), une note datée est ajoutée, et avec --email elles reçoivent UNE fois
 *    l'annonce « votre abonnement baisse à 20,99 € HT » (carnet cron_envois, clé fondateur-prix-<centimes>).
 *    La garantie (price_locked_until) ne change pas. Relancé, il ne refait rien.
 *
 * 3. Autres associations sur Pro ou l'offre fondateur dont la DERNIÈRE facture (table invoices, hors option
 *    Site internet) est à 29,99 € HT, sans annonce déjà reçue (passées à 29,99 € depuis le cockpit ou l'appli
 *    du Fondateur, sans ce script) : la migration 2026-12-02 a déjà baissé leur montant ; elles sont LISTÉES,
 *    et avec --apply --email reçoivent UNE fois l'e-mail « votre abonnement passe de 29,99 € HT à 20,99 € HT »
 *    (carnet cron_envois, clé fondateur-prix-<centimes> ou pro-prix-<centimes>). Rien n'est modifié en base.
 *
 * Lancez-le toujours avec --email : l'e-mail d'annonce (« 49,99 € HT → 20,99 € HT, prix et
 * fonctions garantis jusqu'au … ») est la seule information écrite de l'offre fondateur
 * (cgu.php renvoie aux « conditions communiquées par e-mail »). Il n'est envoyé qu'aux
 * associations qui payaient bien 49,99 € HT, abonnement en cours, hors « Offert » ; les
 * autres sont signalées, à prévenir à la main. Jamais d'e-mail en double : chaque annonce est
 * inscrite dans le carnet cron_envois ; sans ce carnet, aucun e-mail n'est envoyé.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/plan-helpers.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/stripe-plan-change-helpers.php';
if (is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';

/** Prix de la première version de l'offre fondateur (novembre 2026), remplacé le 02/12/2026. */
const AKF_OLD_FOND_CENTS = 2999;

$opts = getopt('', ['apply', 'email', 'stripe-prix', 'avant:', 'help']);
if (isset($opts['help'])) { echo "Usage : php cli-rattacher-fondateur.php [--apply] [--email] [--stripe-prix] [--avant=AAAA-MM-JJ]\n"; exit(0); }
$apply = isset($opts['apply']);
$want_email = isset($opts['email']);
$avant = isset($opts['avant']) ? (string)$opts['avant'] : '';
if ($avant !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $avant) || !strtotime($avant))) { fwrite(STDERR, "--avant attend une date AAAA-MM-JJ.\n"); exit(1); }

if (!function_exists('ak_fondateur_candidates') || !function_exists('ak_plan_by_slug')) {
    fwrite(STDERR, "plan-helpers.php n'a pas les fonctions de la grille 2026 : déployez-le d'abord.\n"); exit(1);
}
$fond = ak_plan_by_slug($pdo, 'fondateur');
$assokit = ak_plan_by_slug($pdo, 'assokit');
if (!$fond || !$assokit) {
    fwrite(STDERR, "Ligne « fondateur » ou « assokit » absente : lancez d'abord php migrations/run.php 2026-11-09-grille-tarifaire.sql\n"); exit(1);
}
$scols = ak_db_columns($pdo, 'asso_subscriptions');
if (!isset($scols['price_locked_until'])) { fwrite(STDERR, "Colonne asso_subscriptions.price_locked_until absente : lancez d'abord la migration 2026-11-09-grille-tarifaire.sql\n"); exit(1); }

// Montant cible : prix de l'offre fondateur LU EN BASE (jamais codé ici)
$fond_cents = (int)$fond['price_cents'];
if ($fond_cents <= 0) { fwrite(STDERR, "L’offre fondateur n’a pas de prix en base (asso_plans.price_cents) : rien n’est fait.\n"); exit(1); }
if ($fond_cents === AKF_OLD_FOND_CENTS) {
    fwrite(STDERR, "L’offre fondateur est encore à 29,99 € HT en base (première version de la grille) : le prix décidé est 20,99 € HT.\n"
        . "Lancez d'abord : php migrations/run.php 2026-12-02-pro-20-99.sql, puis relancez ce script.\n");
    exit(1);
}
$fond_eur = number_format($fond_cents / 100, 2, ',', ' ') . ' €';          // « 20,99 € » (texte des e-mails et des notes)
$old_eur  = number_format(AKF_OLD_FOND_CENTS / 100, 2, ',', ' ') . ' €';   // « 29,99 € »
$transformed = !empty($assokit['grille_version']);
if ((int)$assokit['price_cents'] !== $fond_cents && $transformed) {
    echo "⚠ L’offre fondateur (" . $fond_eur . " HT) n’est pas au prix de Pro (" . html_entity_decode(ak_format_price_cents((int)$assokit['price_cents'])) . " HT) : vérifiez Pilotage › Plans tarifaires.\n";
}

// Carnet des envois (cron_envois) : garantit un seul e-mail par association et par annonce. Sans lui, aucun e-mail.
$journal_ok = false;
try {
    $journal_ok = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cron_envois'")->fetchColumn() > 0;
} catch (Throwable $e) {}
if ($want_email && !$journal_ok) {
    echo "⚠ Table cron_envois absente : aucun e-mail ne sera envoyé (impossible de garantir un seul envoi). Lancez php migrations/run.php 2026-09-17-cron-envois.sql puis relancez avec --email.\n";
}
$send_email = $want_email && $journal_ok;
$sent_q = $journal_ok ? $pdo->prepare("SELECT 1 FROM cron_envois WHERE job = 'stripe' AND org_id = ? AND cle = ? LIMIT 1") : null;
$once_done = function (int $oid, string $key) use ($sent_q): bool {
    if (!$sent_q) return false;
    $sent_q->execute([$oid, $key]);
    $r = (bool)$sent_q->fetchColumn();
    $sent_q->closeCursor();
    return $r;
};
$key_prix = 'fondateur-prix-' . $fond_cents;   // annonce du prix actuel de l'offre fondateur
$vat = function_exists('ak_vat_note') ? ak_vat_note($pdo) : 'TVA non applicable (art. 293 B du CGI) : le prix HT est le prix payé.';

$fond_label = ak_plan_label('fondateur', $fond['name'] ?? null);
$fond_price = ak_pc_price_label($fond_cents, 0.0);
echo "Offre fondateur : « {$fond_label} », " . html_entity_decode($fond_price) . " (formule n° " . (int)$fond['id'] . ").\n";

$stripe_q = $pdo->prepare("SELECT id, stripe_subscription_id, status FROM asso_subscriptions
                           WHERE org_id = ? AND COALESCE(stripe_subscription_id, '') <> '' AND status IN ('active', 'overdue')"
                           . (isset($scols['payment_mode']) ? " AND COALESCE(payment_mode, 'stripe') = 'stripe'" : "") . " ORDER BY id DESC LIMIT 1");
/** Abonnement par carte : prix de l'offre fondateur (--stripe-prix), sinon seulement signalé. */
$stripe_follow = function (array $live) use ($pdo, $opts, $fond) {
    if (isset($opts['stripe-prix'])) {
        if (!ak_stripe_is_configured($pdo)) {
            echo "      ⚠ Stripe n’est pas configuré : prix de l’abonnement par carte non modifié.\n";
        } else {
            $r = ak_pc_stripe_set_price($pdo, (string)$live['stripe_subscription_id'], $fond, 'none');
            echo $r['ok'] ? "      ✓ abonnement par carte : prix de l’offre fondateur à partir de la prochaine échéance\n"
                          : "      ⚠ abonnement par carte NON modifié : " . $r['error'] . "\n";
        }
    } else {
        echo "      ⚠ abonnement par carte " . $live['stripe_subscription_id'] . " : non modifié (relancez avec --stripe-prix une fois Stripe configuré, ou changez le prix dans Stripe)\n";
    }
};
$ok = 0; $fail = 0; $stripe_seen = 0; $done_orgs = [];

// ============================================================
// 1. Rattachement des clients à 49,99 € HT
// ============================================================
echo "\n1. Rattachement à l’offre fondateur\n";
$cands = [];
if ($transformed && $avant === '') {
    echo "La ligne assokit est déjà devenue Pro (grille_version renseignée) : ses abonnés peuvent être de nouveaux clients Pro.\n"
       . "Rattachement non fait : relancez avec --avant=AAAA-MM-JJ (date de mise en service de la grille) pour ne rattacher que les abonnements plus anciens.\n";
} else {
    $cands = ak_fondateur_candidates($pdo);
    // Après la transformation : seulement les abonnements commencés avant --avant
    if ($avant !== '') {
        $start = $pdo->prepare("SELECT COALESCE(started_at, created_at) FROM asso_subscriptions WHERE id = ?");
        $ocreated = $pdo->prepare("SELECT created_at FROM organizations WHERE id = ?");
        $cands = array_values(array_filter($cands, function ($c) use ($start, $ocreated, $avant) {
            if (!empty($c['subscription_id'])) { $start->execute([(int)$c['subscription_id']]); $d = (string)$start->fetchColumn(); }
            else { $ocreated->execute([(int)$c['org_id']]); $d = (string)$ocreated->fetchColumn(); }
            return $d !== '' && substr($d, 0, 10) < $avant;
        }));
    }
    echo $transformed ? "Ligne assokit déjà transformée en Pro : filtre --avant={$avant}.\n" : "Ligne assokit pas encore transformée (" . html_entity_decode(ak_format_price_cents((int)$assokit['price_cents'])) . " HT).\n";
    if (!$cands) echo "Aucune association à rattacher.\n";
    else echo count($cands) . " association(s) " . ($apply ? "à rattacher :" : "concernée(s) (rien n'est écrit sans --apply) :") . "\n";
}

foreach ($cands as $c) {
    $oid = (int)$c['org_id'];
    $done_orgs[$oid] = true;
    $stripe_q->execute([$oid]);
    $live = $stripe_q->fetch(PDO::FETCH_ASSOC) ?: null;
    $line = sprintf("  - n° %d « %s » (%s)%s%s", $oid, $c['name'], $c['source'],
        $c['monthly_price_cents'] !== null ? ', ancien montant ' . ak_format_price_cents((int)$c['monthly_price_cents']) : '',
        $live ? ', abonnement par carte ' . $live['stripe_subscription_id'] : '');
    echo html_entity_decode($line) . "\n";
    if ($live) $stripe_seen++;
    // E-mail « 49,99 € HT → 20,99 € HT » : seulement si c'est vrai (ancien montant de 49,99 €,
    // abonnement en cours, pas « Offert »). Lu AVANT le rattachement.
    $sub_mode = ''; $sub_status = (string)($c['subscription_status'] ?? '');
    if (!empty($c['subscription_id']) && isset($scols['payment_mode'])) {
        $pm = $pdo->prepare("SELECT COALESCE(payment_mode, '') FROM asso_subscriptions WHERE id = ?");
        $pm->execute([(int)$c['subscription_id']]);
        $sub_mode = (string)$pm->fetchColumn();
    }
    $old_cents = ($c['monthly_price_cents'] !== null && (int)$c['monthly_price_cents'] > 0)
        ? (int)$c['monthly_price_cents'] : (!empty($c['subscription_id']) ? (int)$assokit['price_cents'] : 0);
    $mail_ok = $old_cents === 4999 && $sub_mode !== 'free_grant'
        && ($sub_status === '' || in_array($sub_status, ['active', 'overdue', 'past_due', 'pending_payment'], true));
    if (!$apply) continue;
    try {
        if (!empty($c['subscription_id'])) {
            // Rattachement seul : la ligne garde son statut, ses échéances et sa date de résiliation.
            if (function_exists('ak_org_review_guard')) ak_org_review_guard($pdo, $oid);
            $sets = (isset($scols['previous_plan_id']) ? 'previous_plan_id = plan_id, ' : '') . 'plan_id = ?'
                  . (isset($scols['updated_at']) ? ', updated_at = NOW()' : '');
            $u = $pdo->prepare("UPDATE asso_subscriptions SET $sets WHERE id = ? AND plan_id = ?");
            $u->execute([(int)$fond['id'], (int)$c['subscription_id'], (int)$assokit['id']]);
            if ($u->rowCount() !== 1) throw new RuntimeException('la ligne d’abonnement a changé entre-temps');
            if (ak_db_accepts($pdo, 'organizations', 'plan', 'fondateur')) {
                $pdo->prepare("UPDATE organizations SET plan = 'fondateur' WHERE id = ?")->execute([$oid]);
            }
        } else {
            ak_org_set_plan($pdo, $oid, (int)$fond['id']);
        }
        $row = $pdo->prepare("SELECT s.id FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.plan_id WHERE s.org_id = ? ORDER BY " . ak_sub_order('s') . " LIMIT 1");
        $row->execute([$oid]);
        $sid = (int)$row->fetchColumn();
        if ($sid <= 0) throw new RuntimeException('ligne d’abonnement introuvable après le rattachement');
        $until = date('Y-m-d 23:59:59', strtotime('+12 months'));
        $pdo->prepare("UPDATE asso_subscriptions SET price_locked_until = ? WHERE id = ? AND plan_id = ?")->execute([$until, $sid, (int)$fond['id']]);
        if (isset($scols['notes'])) {
            $note = '|fondateur:' . date('Y-m-d') . ' rattaché à l’offre fondateur (' . $fond_eur . ' HT), garanti jusqu’au ' . date('d/m/Y', strtotime($until)) . '|';
            $pdo->prepare("UPDATE asso_subscriptions SET notes = CONCAT(COALESCE(notes, ''), ?) WHERE id = ?")->execute([$note, $sid]);
        }
        $pdo->prepare("UPDATE organizations SET monthly_price_cents = ? WHERE id = ? AND COALESCE(monthly_price_cents, 0) > 0")->execute([$fond_cents, $oid]);
        echo "      ✓ rattachée, garantie jusqu’au " . date('d/m/Y', strtotime($until)) . "\n";
        if ($live) $stripe_follow($live);
        if ($want_email && !$mail_ok) {
            echo "      ⚠ e-mail d’annonce NON envoyé : " . ($sub_mode === 'free_grant' ? 'abonnement « Offert »'
                 : ($old_cents !== 4999 ? 'ancien montant ' . html_entity_decode(ak_format_price_cents($old_cents)) . ' (pas 49,99 €)' : 'abonnement « ' . $sub_status . ' »'))
                 . " : prévenez cette association à la main.\n";
        } elseif ($send_email) {
            $until_fr = date('d/m/Y', strtotime($until));
            $sent = null;
            ak_stripe_once($pdo, $oid, 'fondateur-annonce', function () use ($pdo, $oid, $until_fr, $vat, $fond_eur, &$sent) {
                return $sent = ak_stripe_notify_org($pdo, $oid, 'Bonne nouvelle : votre abonnement Assokit baisse',
                    '<p>Bonjour,</p><p>Bonne nouvelle : votre abonnement passe de 49,99 € HT à ' . ak_stripe_h($fond_eur) . ' HT par mois dès votre prochaine échéance. '
                    . 'Prix et fonctions garantis jusqu’au ' . ak_stripe_h($until_fr) . '. Avant cette date, nous vous écrirons au moins 30 jours à l’avance, '
                    . 'et vous pourrez résilier sans frais. Vous n’avez rien à faire.</p>'
                    . '<p>' . ak_stripe_h($vat) . '</p>',
                    'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            });
            // Annonce faite au prix actuel : la partie 2 ne lui enverra jamais d'annonce de baisse
            if ($sent === true) ak_stripe_once($pdo, $oid, $key_prix, fn() => true);
            echo $sent === null ? "      – e-mail d’annonce déjà envoyé\n" : ($sent ? "      ✓ e-mail d’annonce envoyé\n" : "      ⚠ e-mail d’annonce NON envoyé (configuration des e-mails) : il sera retenté au prochain lancement avec --email\n");
        }
        $ok++;
    } catch (Throwable $e) {
        $fail++;
        echo "      ✕ non rattachée : " . $e->getMessage() . "\n";
    }
}

// ============================================================
// 2. Associations déjà rattachées à 29,99 € HT : passage au prix actuel de l'offre
// ============================================================
echo "\n2. Associations déjà rattachées à l’offre fondateur à " . $old_eur . " HT (prix actuel : " . $fond_eur . " HT)\n";
$ocols = ak_db_columns($pdo, 'organizations');
$has_monthly = isset($ocols['monthly_price_cents']);
$legacy_cols = ak_db_columns($pdo, 'subscriptions');
$has_price_ht = isset($legacy_cols['price_ht'], $legacy_cols['org_id']);
$already = [];
$p2_orgs = [];
if ($fond_cents >= AKF_OLD_FOND_CENTS) {
    echo "Le prix actuel n’est pas inférieur à " . $old_eur . " HT : aucune baisse à annoncer.\n";
} else {
    $order = ak_sub_order('s2');
    $fq = $pdo->query("
        SELECT o.id AS org_id, o.name, " . ($has_monthly ? "o.monthly_price_cents" : "NULL AS monthly_price_cents") . ",
               s.id AS sub_id, s.status, s.price_locked_until"
             . (isset($scols['notes']) ? ", s.notes" : ", NULL AS notes")
             . (isset($scols['payment_mode']) ? ", COALESCE(s.payment_mode, '') AS payment_mode" : ", '' AS payment_mode") . "
        FROM organizations o
        JOIN asso_subscriptions s ON s.id = (SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
                                             WHERE s2.org_id = o.id ORDER BY $order LIMIT 1)
        WHERE s.plan_id = " . (int)$fond['id'] . " AND o.deleted_at IS NULL AND COALESCE(o.slug, '') NOT LIKE 'demo%'
        ORDER BY o.id");
    $rows = $fq ? $fq->fetchAll(PDO::FETCH_ASSOC) : [];
    $legacy_2999 = $has_price_ht ? $pdo->prepare("SELECT COUNT(*) FROM subscriptions WHERE org_id = ? AND price_ht = 29.99") : null;
    $todo = [];
    foreach ($rows as $r) {
        $oid = (int)$r['org_id'];
        if (isset($done_orgs[$oid])) continue;   // rattachée à l'instant, au prix actuel
        $notes = (string)($r['notes'] ?? '');
        $told_old = $once_done($oid, 'fondateur-annonce') && !$once_done($oid, $key_prix);   // annonce « … → 29,99 € HT » reçue
        $monthly_old = $r['monthly_price_cents'] !== null && (int)$r['monthly_price_cents'] === AKF_OLD_FOND_CENTS;
        $note_old = strpos($notes, '(' . $old_eur . ' HT)') !== false;
        $legacy_old = false;
        if ($legacy_2999) { $legacy_2999->execute([$oid]); $legacy_old = (int)$legacy_2999->fetchColumn() > 0; }
        if (!$told_old && !$monthly_old && !$note_old && !$legacy_old) continue;   // jamais rattachée à 29,99 €
        $p2_orgs[$oid] = true;
        $noted = strpos($notes, '|' . $key_prix . ':') !== false;
        $mailed = $once_done($oid, $key_prix);
        if (!$monthly_old && !$legacy_old && $noted && ($mailed || !$send_email)) { $already[] = $oid; continue; }
        $todo[] = $r + ['told_old' => $told_old, 'monthly_old' => $monthly_old, 'legacy_old' => $legacy_old, 'noted' => $noted];
    }
    if (!$todo) {
        echo "Aucune association à passer à " . $fond_eur . " HT" . ($already ? ' (' . count($already) . ' déjà à jour)' : '') . ".\n";
    } else {
        echo count($todo) . " association(s) " . ($apply ? "à passer à " . $fond_eur . " HT :" : "concernée(s) (rien n'est écrit sans --apply) :") . "\n";
    }
    foreach ($todo as $r) {
        $oid = (int)$r['org_id'];
        $stripe_q->execute([$oid]);
        $live = $stripe_q->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($live) $stripe_seen++;
        echo html_entity_decode(sprintf("  - n° %d « %s »%s%s%s", $oid, $r['name'],
            $r['monthly_old'] ? ', montant ' . ak_format_price_cents(AKF_OLD_FOND_CENTS) . ' → ' . ak_format_price_cents($fond_cents) : '',
            $r['told_old'] ? ', annonce à ' . $old_eur . ' HT reçue' : '',
            $live ? ', abonnement par carte ' . $live['stripe_subscription_id'] : '')) . "\n";
        if (!$apply) continue;
        try {
            if ($r['monthly_old']) {
                $pdo->prepare("UPDATE organizations SET monthly_price_cents = ? WHERE id = ? AND monthly_price_cents = ?")
                    ->execute([$fond_cents, $oid, AKF_OLD_FOND_CENTS]);
            }
            if ($r['legacy_old']) {
                $pdo->prepare("UPDATE subscriptions SET price_ht = ? WHERE org_id = ? AND price_ht = 29.99")
                    ->execute([round($fond_cents / 100, 2), $oid]);
            }
            if (isset($scols['notes']) && !$r['noted']) {
                $note = '|' . $key_prix . ':' . date('Y-m-d') . ' offre fondateur ' . $old_eur . ' HT → ' . $fond_eur . ' HT|';
                $pdo->prepare("UPDATE asso_subscriptions SET notes = CONCAT(COALESCE(notes, ''), ?) WHERE id = ?")->execute([$note, (int)$r['sub_id']]);
            }
            echo "      ✓ " . $fond_eur . " HT par mois à partir de la prochaine échéance (garantie inchangée)\n";
            if ($live) $stripe_follow($live);
            $sst = (string)($r['status'] ?? '');
            $mail_ok = (string)$r['payment_mode'] !== 'free_grant' && in_array($sst, ['active', 'overdue', 'past_due', 'pending_payment'], true);
            if ($want_email && !$mail_ok) {
                echo "      ⚠ e-mail NON envoyé : " . ((string)$r['payment_mode'] === 'free_grant' ? 'abonnement « Offert »' : 'abonnement « ' . $sst . ' »') . " : prévenez cette association à la main si besoin.\n";
            } elseif ($send_email) {
                $until_t = !empty($r['price_locked_until']) ? strtotime((string)$r['price_locked_until']) : false;
                $until_fr = $until_t ? date('d/m/Y', $until_t) : '';
                $told_old = (bool)$r['told_old'];
                $sent = null;
                ak_stripe_once($pdo, $oid, $key_prix, function () use ($pdo, $oid, $until_fr, $vat, $fond_eur, $old_eur, $told_old, &$sent) {
                    $first = $told_old
                        ? 'Bonne nouvelle : le prix de votre offre fondateur baisse encore. Votre abonnement passe de ' . ak_stripe_h($old_eur) . ' HT à ' . ak_stripe_h($fond_eur) . ' HT par mois dès votre prochaine échéance. '
                        : 'Bonne nouvelle : votre abonnement Assokit (offre fondateur) baisse à ' . ak_stripe_h($fond_eur) . ' HT par mois dès votre prochaine échéance. ';
                    return $sent = ak_stripe_notify_org($pdo, $oid, 'Bonne nouvelle : votre abonnement Assokit baisse à ' . $fond_eur . ' HT',
                        '<p>Bonjour,</p><p>' . $first
                        . ($until_fr !== '' ? 'Vos fonctions actuelles sont gardées, et ce prix est garanti jusqu’au ' . ak_stripe_h($until_fr) . '. Avant cette date, nous vous écrirons au moins 30 jours à l’avance, et vous pourrez résilier sans frais. '
                                            : 'Vos fonctions actuelles sont gardées. ')
                        . 'Vous n’avez rien à faire.</p>'
                        . '<p>' . ak_stripe_h($vat) . '</p>',
                        'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
                });
                echo $sent === null ? "      – e-mail « baisse à " . $fond_eur . " HT » déjà envoyé\n"
                   : ($sent ? "      ✓ e-mail « baisse à " . $fond_eur . " HT » envoyé\n" : "      ⚠ e-mail NON envoyé (configuration des e-mails) : il sera retenté au prochain lancement avec --apply --email\n");
            }
            $ok++;
        } catch (Throwable $e) {
            $fail++;
            echo "      ✕ non modifiée : " . $e->getMessage() . "\n";
        }
    }
}

// ============================================================
// 3. Autres associations facturées 29,99 € HT sur Pro ou l'offre fondateur : baisse à annoncer
// ============================================================
// Associations passées à 29,99 € HT sans ce script (création ou changement de formule depuis le cockpit
// ou l'appli du Fondateur, paiement par virement) : la migration 2026-12-02 a déjà baissé leur montant,
// mais rien ne les a prévenues. Reconnues par leur DERNIÈRE facture de formule (table invoices, hors
// option Site internet, hors facture annulée) à 29,99 € HT. Rien n'est modifié en base ; avec --apply
// --email, chacune reçoit UNE fois l'e-mail « votre abonnement baisse à 20,99 € HT » (carnet cron_envois :
// clé fondateur-prix-<centimes> pour l'offre fondateur, pro-prix-<centimes> pour Pro).
$pro_cents = (int)$assokit['price_cents'];
$pro_eur = number_format($pro_cents / 100, 2, ',', ' ') . ' €';
echo "\n3. Autres associations facturées " . $old_eur . " HT sur Pro ou l’offre fondateur (baisse à annoncer)\n";
$icols = ak_db_columns($pdo, 'invoices');
$p3_plans = [];
if ($fond_cents < AKF_OLD_FOND_CENTS) $p3_plans[(int)$fond['id']] = ['label' => 'offre fondateur', 'cents' => $fond_cents, 'eur' => $fond_eur, 'key' => $key_prix];
if ($transformed && $pro_cents > 0 && $pro_cents < AKF_OLD_FOND_CENTS) $p3_plans[(int)$assokit['id']] = ['label' => 'Pro', 'cents' => $pro_cents, 'eur' => $pro_eur, 'key' => 'pro-prix-' . $pro_cents];
if (!isset($icols['org_id'], $icols['amount_ht_cents'])) {
    echo "Table invoices absente ou incomplète : rien à vérifier.\n";
} elseif (!$p3_plans) {
    echo "Ni Pro ni l’offre fondateur ne sont sous " . $old_eur . " HT en base : aucune baisse à annoncer.\n";
} else {
    $order = ak_sub_order('s2');
    $ids = implode(',', array_map('intval', array_keys($p3_plans)));
    $q3 = $pdo->query("
        SELECT o.id AS org_id, o.name, s.id AS sub_id, s.plan_id, s.status"
             . (isset($scols['payment_mode']) ? ", COALESCE(s.payment_mode, '') AS payment_mode" : ", '' AS payment_mode") . "
        FROM organizations o
        JOIN asso_subscriptions s ON s.id = (SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
                                             WHERE s2.org_id = o.id ORDER BY $order LIMIT 1)
        WHERE s.plan_id IN ($ids) AND o.deleted_at IS NULL AND COALESCE(o.slug, '') NOT LIKE 'demo%'
        ORDER BY o.id");
    $rows3 = $q3 ? $q3->fetchAll(PDO::FETCH_ASSOC) : [];
    // Dernière facture de formule : hors option Site internet (plan_code « site-… », site_subscription_id) et hors annulée
    $last_inv = $pdo->prepare("SELECT amount_ht_cents" . (isset($icols['invoice_number']) ? ", invoice_number" : ", '' AS invoice_number") . " FROM invoices WHERE org_id = ?"
        . (isset($icols['plan_code']) ? " AND COALESCE(plan_code, '') NOT LIKE 'site-%'" : '')
        . (isset($icols['site_subscription_id']) ? " AND site_subscription_id IS NULL" : '')
        . (isset($icols['status']) ? " AND COALESCE(status, '') NOT IN ('cancelled', 'canceled', 'void', 'rejected')" : '')
        . " ORDER BY " . (isset($icols['issued_at']) ? "COALESCE(issued_at, created_at)" : "id") . " DESC, id DESC LIMIT 1");
    $todo3 = []; $done3 = 0;
    foreach ($rows3 as $r) {
        $oid = (int)$r['org_id'];
        if (isset($done_orgs[$oid]) || isset($p2_orgs[$oid])) continue;   // déjà traitée en partie 1 ou 2
        $last_inv->execute([$oid]);
        $inv = $last_inv->fetch(PDO::FETCH_ASSOC) ?: null;
        $last_inv->closeCursor();
        if (!$inv || (int)$inv['amount_ht_cents'] !== AKF_OLD_FOND_CENTS) continue;
        $plan = $p3_plans[(int)$r['plan_id']];
        if ($once_done($oid, $plan['key'])) { $done3++; continue; }
        $todo3[] = $r + ['plan' => $plan, 'invoice_number' => (string)($inv['invoice_number'] ?? '')];
    }
    if (!$todo3) {
        echo "Aucune association à prévenir" . ($done3 ? " ({$done3} déjà prévenue(s))" : '') . ".\n";
    } else {
        echo count($todo3) . " association(s) dont la dernière facture est à " . $old_eur . " HT"
           . ($send_email && $apply ? " : e-mail « votre abonnement baisse » (une seule fois) :" : " (à prévenir : relancez avec --apply --email, ou écrivez-leur à la main) :") . "\n";
    }
    foreach ($todo3 as $r) {
        $oid = (int)$r['org_id'];
        $plan = $r['plan'];
        echo "  - n° {$oid} « {$r['name']} » ({$plan['label']}, dernière facture " . ($r['invoice_number'] !== '' ? $r['invoice_number'] . ' ' : '')
           . "à {$old_eur} HT, prochaine à {$plan['eur']} HT)\n";
        if (!$apply || !$want_email) continue;
        $sst = (string)($r['status'] ?? '');
        $mail_ok = (string)$r['payment_mode'] !== 'free_grant' && in_array($sst, ['active', 'overdue', 'past_due', 'pending_payment'], true);
        if (!$mail_ok) {
            echo "      ⚠ e-mail NON envoyé : " . ((string)$r['payment_mode'] === 'free_grant' ? 'abonnement « Offert »' : 'abonnement « ' . $sst . ' »') . " : prévenez cette association à la main si besoin.\n";
            continue;
        }
        if (!$send_email) continue;   // carnet cron_envois absent : déjà signalé plus haut
        $sent = null;
        $new_eur = $plan['eur'];
        ak_stripe_once($pdo, $oid, $plan['key'], function () use ($pdo, $oid, $vat, $new_eur, $old_eur, &$sent) {
            return $sent = ak_stripe_notify_org($pdo, $oid, 'Bonne nouvelle : votre abonnement Assokit baisse à ' . $new_eur . ' HT',
                '<p>Bonjour,</p><p>Bonne nouvelle : votre abonnement Assokit passe de ' . ak_stripe_h($old_eur) . ' HT à ' . ak_stripe_h($new_eur)
                . ' HT par mois dès votre prochaine échéance. Vos fonctions ne changent pas. Vous n’avez rien à faire.</p>'
                . '<p>' . ak_stripe_h($vat) . '</p>',
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
        });
        echo $sent === null ? "      – e-mail « baisse à {$new_eur} HT » déjà envoyé\n"
           : ($sent ? "      ✓ e-mail « baisse à {$new_eur} HT » envoyé\n" : "      ⚠ e-mail NON envoyé (configuration des e-mails) : il sera retenté au prochain lancement avec --apply --email\n");
    }
}

if (!$apply) {
    echo "\nRelancez avec --apply" . ($want_email ? '' : ' --email') . " pour appliquer" . ($stripe_seen ? " ({$stripe_seen} abonnement(s) par carte : signalés, non modifiés sans --stripe-prix)" : '') . ".\n";
    exit(0);
}
echo "\n{$ok} association(s) traitée(s), {$fail} échec(s)." . (!$transformed && $fail === 0 && $cands ? " Relancez maintenant la migration 2026-11-09 : assokit deviendra Pro." : '') . "\n";
exit($fail ? 1 : 0);
