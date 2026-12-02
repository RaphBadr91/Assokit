<?php
/**
 * cli-rattacher-fondateur.php — rattache les clients actuels (formule Assokit à 49,99 € HT) à l'offre
 * fondateur : prix de l'offre lu en base (asso_plans, ligne « fondateur » : 14,99 € HT/mois depuis la
 * grille du 04/12/2026, le prix d'Essentiel ; ce n'est plus le prix de Pro, 21,99 € HT), fonctions
 * actuelles gardées, prix et fonctions garantis 12 mois.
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
 * Mise en service (migrations/2026-11-09-grille-tarifaire.sql, 2026-12-04-grille-1499-2199.sql) :
 *   1) lancer la migration 2026-11-09 : la ligne fondateur est créée ; assokit n'est pas transformée tant qu'un client réel y est rattaché ;
 *   2) lancer ce script sans option (vérifier la liste), puis avec --apply --email ;
 *   3) relancer la migration 2026-11-09 : assokit devient Pro (21,99 € HT) ; puis 2026-11-11, 2026-12-02
 *      (sans effet) et 2026-12-04 (nécessaire : prix annoncé des essais de l'ancienne table subscriptions à 21,99).
 * Le script refuse de rattacher tant que l'offre fondateur est encore à un ancien prix en base (29,99 € HT :
 * première version de la migration 2026-11-09 ; 20,99 € HT : grille du 02/12/2026) : lancez d'abord
 * migrations/2026-12-04-grille-1499-2199.sql (elle la passe à 14,99 € HT).
 * Base où la formule historique s'appelle « pro » (et pas « assokit ») : lancez d'abord
 * migrations/2026-12-03-formule-historique-pro.sql (le script le signale), puis 2026-12-04, puis les étapes 2) et 3).
 *
 * 1. Rattachement (liste d'ak_fondateur_candidates, plan-helpers.php : formule courante assokit
 *    en cours, ou ancien libellé rattaché à assokit ; hors démos, hors essais, hors anciens clients résiliés) :
 *   - ligne d'abonnement existante : elle est seulement RATTACHÉE à fondateur (plan_id), sans rien
 *     changer d'autre : ni son statut (un impayé reste un impayé, une résiliation reste une
 *     résiliation), ni ses échéances ;
 *   - sans ligne d'abonnement (compte historique) : ak_org_set_plan(fondateur) ;
 *   - garantie price_locked_until = maintenant + 12 mois ;
 *   - ancien montant mensuel des comptes historiques (organizations.monthly_price_cents) : 4999 → prix de
 *     l'offre fondateur (sinon le renouvellement le signale « montant à confirmer ») ; ancienne table
 *     subscriptions : price_ht 49,99 → prix de l'offre (comme ak_org_set_plan) ;
 *   - note datée dans asso_subscriptions.notes.
 *   Association OFFERTE (abonnement « Offert », ou rien de payé : ancien montant 0 ou vide sans aucune facture
 *   de formule, sans abonnement par carte) : rattachée de même (fonctions actuelles gardées, garantie de
 *   12 mois), mais sa ligne passe en « Offert » (payment_mode free_grant : jamais facturée par le
 *   renouvellement, hors MRR), son ancien montant n'est pas touché, et elle ne reçoit AUCUN e-mail de prix.
 *   La liste (sans --apply) dit pour chacune : « payante … e-mail » ou « OFFERTE ».
 *   Relancé, il ne refait rien : les associations rattachées ne sont plus dans la liste.
 *
 * 2. Associations DÉJÀ rattachées à un ancien prix de l'offre (AKF_OLD_FOND_CENTS : 29,99 € HT, première
 *    version ; 20,99 € HT, grille du 02/12/2026 — ancien montant 2999 ou 2099, note « (29,99 € HT) » ou
 *    « (20,99 € HT) », ou annonce déjà reçue) : leur montant passe au prix actuel de l'offre
 *    (organizations.monthly_price_cents et subscriptions.price_ht, comme les migrations 2026-12-02 et
 *    2026-12-04), une note datée est ajoutée, et avec --email elles reçoivent UNE fois l'annonce « votre
 *    abonnement passe de 20,99 € HT à 14,99 € HT » (carnet cron_envois, clé fondateur-prix-<centimes>).
 *    La garantie (price_locked_until) ne change pas. Relancé, il ne refait rien.
 *
 * 3. Autres associations sur Pro ou l'offre fondateur dont la DERNIÈRE facture (table invoices, hors option
 *    Site internet) est à un ancien prix plus élevé que le prix actuel, sans annonce déjà reçue (passées à ce
 *    prix depuis le cockpit ou l'appli du Fondateur, sans ce script) : les migrations ont déjà baissé leur
 *    montant ; elles sont LISTÉES, et avec --apply --email reçoivent UNE fois l'e-mail « votre abonnement
 *    passe de 20,99 € HT à 14,99 € HT » (carnet cron_envois, clé fondateur-prix-<centimes> ou
 *    pro-prix-<centimes>). Rien n'est modifié en base. Une association Pro dont la dernière facture est
 *    MOINS chère que Pro aujourd'hui (20,99 € HT → 21,99 € HT : une hausse) est seulement signalée, sans
 *    e-mail automatique : toute hausse s'annonce 30 jours avant (CGU, article 4).
 *
 * 4. Associations sur une ancienne formule PAYANTE masquée hors grille (ex. « essentiel » à 29,99 € HT) :
 *    LISTÉES seulement (paiement, échéance, dernière facture), jamais modifiées : décision du Fondateur.
 *
 * Lancez-le toujours avec --email : l'e-mail d'annonce (« 49,99 € HT → 14,99 € HT, prix et
 * fonctions garantis jusqu'au … ») est la seule information écrite de l'offre fondateur
 * (cgu.php renvoie aux « conditions communiquées par e-mail »). Il n'est envoyé qu'aux
 * associations qui payaient bien 49,99 € HT, abonnement en cours, hors « Offert » ; les
 * associations offertes n'en reçoivent aucun ; les autres sont signalées, à prévenir à la main. Jamais d'e-mail en double : chaque annonce est
 * inscrite dans le carnet cron_envois ; sans ce carnet, aucun e-mail n'est envoyé.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/plan-helpers.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/stripe-plan-change-helpers.php';
if (is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';

/**
 * Anciens prix de l'offre fondateur, du plus ancien au plus récent : 29,99 € HT (première version, novembre
 * 2026), puis 20,99 € HT (grille du 02/12/2026, alors le prix de Pro). Remplacés par 14,99 € HT (grille du
 * 04/12/2026, migrations/2026-12-04-grille-1499-2199.sql). Le prix actuel est toujours LU EN BASE.
 */
const AKF_OLD_FOND_CENTS = [2999, 2099];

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
    // Formule historique enregistrée sous le slug « pro » (production) : la migration du 03/12/2026 la renomme
    $hint = ($fond && !$assokit && ak_plan_by_slug($pdo, 'pro'))
        ? "la formule historique est enregistrée sous le slug « pro » : lancez d'abord php migrations/run.php 2026-12-03-formule-historique-pro.sql"
        : "lancez d'abord php migrations/run.php 2026-11-09-grille-tarifaire.sql";
    fwrite(STDERR, "Ligne « fondateur » ou « assokit » absente : {$hint}\n"); exit(1);
}
$scols = ak_db_columns($pdo, 'asso_subscriptions');
if (!isset($scols['price_locked_until'])) { fwrite(STDERR, "Colonne asso_subscriptions.price_locked_until absente : lancez d'abord la migration 2026-11-09-grille-tarifaire.sql\n"); exit(1); }

// Montant cible : prix de l'offre fondateur LU EN BASE (jamais codé ici)
$fond_cents = (int)$fond['price_cents'];
if ($fond_cents <= 0) { fwrite(STDERR, "L’offre fondateur n’a pas de prix en base (asso_plans.price_cents) : rien n’est fait.\n"); exit(1); }
$akf_eur = fn(int $c): string => number_format($c / 100, 2, ',', ' ') . ' €';   // 1499 → « 14,99 € » (texte des e-mails et des notes)
if (in_array($fond_cents, AKF_OLD_FOND_CENTS, true)) {
    fwrite(STDERR, "L’offre fondateur est encore à " . $akf_eur($fond_cents) . " HT en base (ancienne grille) : le prix décidé est 14,99 € HT (grille du 04/12/2026).\n"
        . "Lancez d'abord : php migrations/run.php 2026-12-04-grille-1499-2199.sql, puis relancez ce script.\n");
    exit(1);
}
$fond_eur = $akf_eur($fond_cents);
// Anciens prix de l'offre plus élevés que le prix actuel : ceux dont la baisse s'annonce (parties 2 et 3)
$old_fond = array_values(array_filter(AKF_OLD_FOND_CENTS, fn($c) => $c > $fond_cents));
$old_eur  = $old_fond ? implode(' ou ', array_map($akf_eur, $old_fond)) : '';   // « 29,99 € ou 20,99 € »
$transformed = !empty($assokit['grille_version']);
// L'offre fondateur n'est plus au prix de Pro (grille du 04/12/2026) : seul un prix PLUS ÉLEVÉ que Pro est incohérent
if ($transformed && (int)$assokit['price_cents'] > 0 && $fond_cents > (int)$assokit['price_cents']) {
    echo "⚠ L’offre fondateur (" . $fond_eur . " HT) coûte plus que Pro (" . html_entity_decode(ak_format_price_cents((int)$assokit['price_cents'])) . " HT) : vérifiez Pilotage › Plans tarifaires.\n";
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
$todo = []; $todo3 = [];   // parties 2 et 3 : associations à traiter (vides si la partie ne s'applique pas)

// Dernière facture de FORMULE d'une association (table invoices) : hors option Site internet (plan_code « site-… »,
// site_subscription_id) et hors facture annulée. Sert à reconnaître ce qu'une association paie vraiment (parties 1, 3 et 4).
$icols = ak_db_columns($pdo, 'invoices');
$last_inv = isset($icols['org_id'], $icols['amount_ht_cents'])
    ? $pdo->prepare("SELECT amount_ht_cents" . (isset($icols['invoice_number']) ? ", invoice_number" : ", '' AS invoice_number") . " FROM invoices WHERE org_id = ?"
        . (isset($icols['plan_code']) ? " AND COALESCE(plan_code, '') NOT LIKE 'site-%'" : '')
        . (isset($icols['site_subscription_id']) ? " AND site_subscription_id IS NULL" : '')
        . (isset($icols['status']) ? " AND COALESCE(status, '') NOT IN ('cancelled', 'canceled', 'void', 'rejected')" : '')
        . " ORDER BY " . (isset($icols['issued_at']) ? "COALESCE(issued_at, created_at)" : "id") . " DESC, id DESC LIMIT 1")
    : null;
$last_invoice = function (int $oid) use ($last_inv): ?array {
    if (!$last_inv) return null;
    $last_inv->execute([$oid]);
    $inv = $last_inv->fetch(PDO::FETCH_ASSOC) ?: null;
    $last_inv->closeCursor();
    return $inv;
};
$free_ok = isset($scols['payment_mode']) && ak_db_accepts($pdo, 'asso_subscriptions', 'payment_mode', 'free_grant');
$has_legacy_price = isset(ak_db_columns($pdo, 'subscriptions')['price_ht'], ak_db_columns($pdo, 'subscriptions')['org_id']);
$offered_n = 0;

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
    if ($live) $stripe_seen++;
    // Ce que l'association paie aujourd'hui, lu AVANT le rattachement :
    //   - ancien montant mensuel payant (organizations.monthly_price_cents > 0) ;
    //   - sinon le montant de sa dernière facture de formule (abonnement facturé sur la ligne d'abonnement) ;
    //   - sinon, montant inconnu (NULL) et ligne d'abonnement : le prix de la formule historique (règle d'avant) ;
    //   - sinon 0 : rien n'est payé.
    // « Offerte » : abonnement « Offert » (free_grant), ou rien de payé, sans abonnement par carte. Une association
    // offerte est rattachée comme les autres (fonctions actuelles gardées, garantie de 12 mois), mais sans
    // facturation (abonnement passé en « Offert ») et SANS e-mail de prix : elle ne paie rien, ni avant ni après.
    $sub_mode = ''; $sub_status = (string)($c['subscription_status'] ?? '');
    if (!empty($c['subscription_id']) && isset($scols['payment_mode'])) {
        $pm = $pdo->prepare("SELECT COALESCE(payment_mode, '') FROM asso_subscriptions WHERE id = ?");
        $pm->execute([(int)$c['subscription_id']]);
        $sub_mode = (string)$pm->fetchColumn();
    }
    $monthly = $c['monthly_price_cents'];
    $inv = $last_invoice($oid);
    $inv_cents = $inv ? (int)$inv['amount_ht_cents'] : 0;
    if ($monthly !== null && (int)$monthly > 0) $old_cents = (int)$monthly;
    elseif ($inv_cents > 0) $old_cents = $inv_cents;
    elseif ($monthly === null && !empty($c['subscription_id'])) $old_cents = (int)$assokit['price_cents'];
    else $old_cents = 0;
    $offered = !$live && ($sub_mode === 'free_grant' || $old_cents === 0);
    $mail_ok = !$offered && $old_cents === 4999 && $sub_mode !== 'free_grant'
        && ($sub_status === '' || in_array($sub_status, ['active', 'overdue', 'past_due', 'pending_payment'], true));
    $line = sprintf("  - n° %d « %s » (%s)%s%s%s", $oid, $c['name'], $c['source'],
        $monthly !== null ? ', ancien montant ' . ak_format_price_cents((int)$monthly) : '',
        $inv ? ', dernière facture ' . ak_format_price_cents($inv_cents) : ', aucune facture',
        $live ? ', abonnement par carte ' . $live['stripe_subscription_id'] : '');
    $what = $offered
        ? 'OFFERTE : rattachée sans facturation (abonnement « Offert »), aucun e-mail de prix'
        : ($mail_ok ? 'payante : ' . $fond_eur . ' HT/mois, e-mail « 49,99 € HT → ' . $fond_eur . ' HT »'
                    : 'payante : ' . $fond_eur . ' HT/mois, PAS d’e-mail automatique (' . ($old_cents !== 4999 ? 'paie ' . html_entity_decode(ak_format_price_cents($old_cents)) : 'abonnement « ' . ($sub_mode === 'free_grant' ? 'Offert' : $sub_status) . ' »') . ')');
    echo html_entity_decode($line) . "\n      → " . $what . "\n";
    if ($offered) $offered_n++;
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
            $note = $offered
                ? '|fondateur:' . date('Y-m-d') . ' rattaché à l’offre fondateur, OFFERT (aucune facturation, aucun e-mail de prix), fonctions garanties jusqu’au ' . date('d/m/Y', strtotime($until)) . '|'
                : '|fondateur:' . date('Y-m-d') . ' rattaché à l’offre fondateur (' . $fond_eur . ' HT), garanti jusqu’au ' . date('d/m/Y', strtotime($until)) . '|';
            $pdo->prepare("UPDATE asso_subscriptions SET notes = CONCAT(COALESCE(notes, ''), ?) WHERE id = ?")->execute([$note, $sid]);
        }
        if ($offered) {
            // Association offerte : la ligne passe en « Offert » (le renouvellement ne la facture jamais,
            // le MRR ne la compte pas) ; son ancien montant (0 ou vide) n'est pas touché.
            if ($free_ok) {
                $pdo->prepare("UPDATE asso_subscriptions SET payment_mode = 'free_grant' WHERE id = ? AND COALESCE(payment_mode, '') <> 'stripe'")->execute([$sid]);
            } else {
                echo "      ⚠ colonne asso_subscriptions.payment_mode absente ou sans la valeur « free_grant » : vérifiez dans le cockpit qu’elle n’est pas facturée.\n";
            }
        } else {
            $pdo->prepare("UPDATE organizations SET monthly_price_cents = ? WHERE id = ? AND COALESCE(monthly_price_cents, 0) > 0")->execute([$fond_cents, $oid]);
            // Ancienne table subscriptions (fiche du cockpit, page Abonnement) : 49,99 € HT → prix de l'offre, comme ak_org_set_plan
            if ($has_legacy_price) {
                $pdo->prepare("UPDATE subscriptions SET price_ht = ? WHERE org_id = ? AND price_ht = 49.99")->execute([round($fond_cents / 100, 2), $oid]);
            }
        }
        echo $offered ? "      ✓ rattachée, offerte (abonnement « Offert », aucune facturation), fonctions garanties jusqu’au " . date('d/m/Y', strtotime($until)) . "\n"
                      : "      ✓ rattachée, garantie jusqu’au " . date('d/m/Y', strtotime($until)) . "\n";
        if ($live) $stripe_follow($live);
        if ($offered) {
            if ($want_email) echo "      – aucun e-mail de prix : association offerte\n";
        } elseif ($want_email && !$mail_ok) {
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
// 2. Associations déjà rattachées à un ancien prix (29,99 € ou 20,99 € HT) : passage au prix actuel de l'offre
// ============================================================
echo "\n2. Associations déjà rattachées à l’offre fondateur à un ancien prix (" . ($old_eur !== '' ? $old_eur . ' HT ; ' : '') . "prix actuel : " . $fond_eur . " HT)\n";
$ocols = ak_db_columns($pdo, 'organizations');
$has_monthly = isset($ocols['monthly_price_cents']);
$legacy_cols = ak_db_columns($pdo, 'subscriptions');
$has_price_ht = isset($legacy_cols['price_ht'], $legacy_cols['org_id']);
$already = [];
$p2_orgs = [];
if (!$old_fond) {
    echo "Le prix actuel n’est inférieur à aucun ancien prix de l’offre : aucune baisse à annoncer.\n";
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
    // Anciens montants de l'ancienne table subscriptions (euros, comparés en centimes : 29,99 et 20,99)
    $old_ht_in = implode(',', array_map(fn($c) => number_format($c / 100, 2, '.', ''), $old_fond));
    $legacy_q = $has_price_ht ? $pdo->prepare("SELECT ROUND(price_ht * 100) FROM subscriptions WHERE org_id = ? AND price_ht IN ($old_ht_in)") : null;
    $todo = [];
    foreach ($rows as $r) {
        $oid = (int)$r['org_id'];
        if (isset($done_orgs[$oid])) continue;   // rattachée à l'instant, au prix actuel
        $notes = (string)($r['notes'] ?? '');
        // Ancien prix payé, reconnu par l'un de ces indices (le plus récent, donc le plus bas, l'emporte) :
        //   - annonce d'un ancien prix reçue (clé fondateur-prix-<ancien prix>), ou première annonce
        //     (« 49,99 € HT → 29,99 € HT », clé fondateur-annonce) sans annonce plus récente ;
        //   - ancien montant mensuel, note « (20,99 € HT) », ancienne table subscriptions.
        $seen = [];
        $told_old = false;
        foreach ($old_fond as $c) {
            if ($once_done($oid, 'fondateur-prix-' . $c)) { $seen[] = $c; $told_old = true; }
        }
        if (!$told_old && $once_done($oid, 'fondateur-annonce') && !$once_done($oid, $key_prix)) {
            $seen[] = AKF_OLD_FOND_CENTS[0];   // annonce de la première version (29,99 € HT)
            $told_old = true;
        }
        $monthly_old = $r['monthly_price_cents'] !== null && in_array((int)$r['monthly_price_cents'], $old_fond, true);
        if ($monthly_old) $seen[] = (int)$r['monthly_price_cents'];
        $note_old = false;
        foreach ($old_fond as $c) {
            if (strpos($notes, '(' . $akf_eur($c) . ' HT)') !== false) { $seen[] = $c; $note_old = true; }
        }
        $legacy_old = false;
        if ($legacy_q) {
            $legacy_q->execute([$oid]);
            foreach ($legacy_q->fetchAll(PDO::FETCH_COLUMN) as $c) { $seen[] = (int)$c; $legacy_old = true; }
        }
        if (!$told_old && !$monthly_old && !$note_old && !$legacy_old) continue;   // jamais rattachée à un ancien prix
        $p2_orgs[$oid] = true;
        $noted = strpos($notes, '|' . $key_prix . ':') !== false;
        $mailed = $once_done($oid, $key_prix);
        if (!$monthly_old && !$legacy_old && $noted && ($mailed || !$send_email)) { $already[] = $oid; continue; }
        $todo[] = $r + ['told_old' => $told_old, 'monthly_old' => $monthly_old, 'legacy_old' => $legacy_old, 'noted' => $noted,
                        'old_cents' => min($seen)];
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
        $r_old_eur = $akf_eur((int)$r['old_cents']);   // ancien prix de CETTE association
        echo html_entity_decode(sprintf("  - n° %d « %s », ancien prix %s HT%s%s%s", $oid, $r['name'], $r_old_eur,
            $r['monthly_old'] ? ', montant ' . ak_format_price_cents((int)$r['monthly_price_cents']) . ' → ' . ak_format_price_cents($fond_cents) : '',
            $r['told_old'] ? ', annonce à ' . $r_old_eur . ' HT reçue' : '',
            $live ? ', abonnement par carte ' . $live['stripe_subscription_id'] : '')) . "\n";
        if (!$apply) continue;
        try {
            if ($r['monthly_old']) {
                $pdo->prepare("UPDATE organizations SET monthly_price_cents = ? WHERE id = ? AND monthly_price_cents IN (" . implode(',', $old_fond) . ")")
                    ->execute([$fond_cents, $oid]);
            }
            if ($r['legacy_old']) {
                $pdo->prepare("UPDATE subscriptions SET price_ht = ? WHERE org_id = ? AND price_ht IN ($old_ht_in)")
                    ->execute([round($fond_cents / 100, 2), $oid]);
            }
            if (isset($scols['notes']) && !$r['noted']) {
                $note = '|' . $key_prix . ':' . date('Y-m-d') . ' offre fondateur ' . $r_old_eur . ' HT → ' . $fond_eur . ' HT|';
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
                ak_stripe_once($pdo, $oid, $key_prix, function () use ($pdo, $oid, $until_fr, $vat, $fond_eur, $r_old_eur, $told_old, &$sent) {
                    $first = $told_old
                        ? 'Bonne nouvelle : le prix de votre offre fondateur baisse encore. Votre abonnement passe de ' . ak_stripe_h($r_old_eur) . ' HT à ' . ak_stripe_h($fond_eur) . ' HT par mois dès votre prochaine échéance. '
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
// 3. Autres associations facturées à un ancien prix sur Pro ou l'offre fondateur : baisse à annoncer
// ============================================================
// Associations passées à un ancien prix sans ce script (création ou changement de formule depuis le cockpit
// ou l'appli du Fondateur, paiement par virement) : les migrations 2026-12-02 et 2026-12-04 ont déjà baissé
// leur montant, mais rien ne les a prévenues. Reconnues par leur DERNIÈRE facture de formule (table invoices,
// hors option Site internet, hors facture annulée) à un ancien prix (29,99 € ou 20,99 € HT) PLUS ÉLEVÉ que le
// prix actuel de leur formule. Rien n'est modifié en base ; avec --apply --email, chacune reçoit UNE fois
// l'e-mail « votre abonnement baisse » (carnet cron_envois : clé fondateur-prix-<centimes> pour l'offre
// fondateur, pro-prix-<centimes> pour Pro). Une dernière facture MOINS chère que le prix actuel (Pro :
// 20,99 € HT → 21,99 € HT) est une hausse : signalée seulement, à annoncer 30 jours avant (CGU, article 4).
$pro_cents = (int)$assokit['price_cents'];
$pro_eur = $akf_eur($pro_cents);
echo "\n3. Autres associations facturées à un ancien prix (" . implode(' ou ', array_map($akf_eur, AKF_OLD_FOND_CENTS)) . " HT) sur Pro ou l’offre fondateur\n";
$p3_plans = [];
$p3_plans[(int)$fond['id']] = ['label' => 'offre fondateur', 'cents' => $fond_cents, 'eur' => $fond_eur, 'key' => $key_prix];
if ($transformed && $pro_cents > 0) $p3_plans[(int)$assokit['id']] = ['label' => 'Pro', 'cents' => $pro_cents, 'eur' => $pro_eur, 'key' => 'pro-prix-' . $pro_cents];
if (!isset($icols['org_id'], $icols['amount_ht_cents'])) {
    echo "Table invoices absente ou incomplète : rien à vérifier.\n";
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
    // Dernière facture de formule ($last_invoice : hors option Site internet et hors facture annulée)
    $todo3 = []; $done3 = 0; $hausse3 = [];
    foreach ($rows3 as $r) {
        $oid = (int)$r['org_id'];
        if (isset($done_orgs[$oid]) || isset($p2_orgs[$oid])) continue;   // déjà traitée en partie 1 ou 2
        $inv = $last_invoice($oid);
        $inv_c = $inv ? (int)$inv['amount_ht_cents'] : 0;
        if (!in_array($inv_c, AKF_OLD_FOND_CENTS, true)) continue;
        $plan = $p3_plans[(int)$r['plan_id']];
        if ($inv_c === (int)$plan['cents']) continue;   // facturée au prix actuel : rien à annoncer
        if ($inv_c < (int)$plan['cents']) {             // hausse (Pro 20,99 → 21,99 € HT) : jamais d'e-mail automatique
            $hausse3[] = "  - n° {$oid} « {$r['name']} » ({$plan['label']}, dernière facture à " . $akf_eur($inv_c) . " HT, prix actuel {$plan['eur']} HT)";
            continue;
        }
        if ($once_done($oid, $plan['key'])) { $done3++; continue; }
        $todo3[] = $r + ['plan' => $plan, 'invoice_number' => (string)($inv['invoice_number'] ?? ''), 'old_eur' => $akf_eur($inv_c)];
    }
    if (!$todo3) {
        echo "Aucune baisse à annoncer" . ($done3 ? " ({$done3} association(s) déjà prévenue(s))" : '') . ".\n";
    } else {
        echo count($todo3) . " association(s) dont la dernière facture est à un ancien prix plus élevé"
           . ($send_email && $apply ? " : e-mail « votre abonnement baisse » (une seule fois) :" : " (à prévenir : relancez avec --apply --email, ou écrivez-leur à la main) :") . "\n";
    }
    if ($hausse3) {
        echo "⚠ " . count($hausse3) . " association(s) dont la dernière facture est MOINS chère que le prix actuel de leur formule (hausse) :"
           . " aucun e-mail automatique ; une hausse s’annonce par e-mail au moins 30 jours avant (CGU, article 4) :\n" . implode("\n", $hausse3) . "\n";
    }
    foreach ($todo3 as $r) {
        $oid = (int)$r['org_id'];
        $plan = $r['plan'];
        $old_eur = $r['old_eur'];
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

// ============================================================
// 4. Anciennes formules payantes masquées, hors grille (ex. « essentiel » à 29,99 € HT) : LISTE seulement
// ============================================================
// Rien n'est modifié : ces associations gardent leur formule, leurs fonctions et leur prix tant que le Fondateur
// ne décide pas (docs/stripe-mise-en-service.md, « Formule historique enregistrée sous le slug pro »).
echo "\n4. Associations sur une ancienne formule payante masquée, hors grille (liste seulement, rien n’est modifié)\n";
try {
    $grid_slugs = ['assokit', 'fondateur', 'ak-essentiel', 'ak-equipe', 'sur-mesure', 'pro-essai', 'demarrage'];
    $pcols = ak_db_columns($pdo, 'asso_plans');
    $order = ak_sub_order('s2');
    $q4 = $pdo->query("
        SELECT o.id AS org_id, o.name, p.slug, p.name AS plan_name, p.price_cents, s.status"
             . (isset($scols['payment_mode']) ? ", COALESCE(s.payment_mode, '') AS payment_mode" : ", '' AS payment_mode")
             . (isset($scols['current_period_end']) ? ", s.current_period_end" : ", NULL AS current_period_end") . "
        FROM organizations o
        JOIN asso_subscriptions s ON s.id = (SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
                                             WHERE s2.org_id = o.id ORDER BY $order LIMIT 1)
        JOIN asso_plans p ON p.id = s.plan_id
        WHERE o.deleted_at IS NULL AND COALESCE(o.slug, '') NOT LIKE 'demo%'
          AND s.status IN ('active', 'overdue', 'past_due', 'pending_payment')
          AND COALESCE(p.price_cents, 0) > 0
          AND COALESCE(p.slug, '') NOT IN ('" . implode("','", $grid_slugs) . "') AND COALESCE(p.slug, '') NOT LIKE 'sur-mesure%'"
          . (isset($pcols['is_visible']) ? " AND COALESCE(p.is_visible, 0) = 0" : '')
          . (isset($pcols['is_custom_quote']) ? " AND COALESCE(p.is_custom_quote, 0) = 0" : '') . "
        ORDER BY o.id");
    $rows4 = $q4 ? $q4->fetchAll(PDO::FETCH_ASSOC) : [];
    // Prix de Pro : lu en base une fois la ligne assokit transformée, sinon celui de la grille de référence
    $pro_ref_cents = $transformed ? $pro_cents
        : (function_exists('ak_grid_reference') ? (int)(ak_grid_reference()['assokit']['price'] ?? 0) : 0);
    if (!$rows4) echo "Aucune.\n";
    foreach ($rows4 as $r) {
        $inv = $last_invoice((int)$r['org_id']);
        $pm = (string)$r['payment_mode'];
        echo html_entity_decode(sprintf("  - n° %d « %s » : formule masquée « %s » (slug %s, %s HT/mois), abonnement « %s », paiement %s%s%s",
            (int)$r['org_id'], $r['name'], $r['plan_name'], $r['slug'], ak_format_price_cents((int)$r['price_cents']), $r['status'],
            $pm === 'free_grant' ? '« Offert » (jamais facturée)' : ($pm !== '' ? $pm : 'non renseigné'),
            !empty($r['current_period_end']) ? ', échéance ' . date('d/m/Y', strtotime((string)$r['current_period_end'])) : ', sans échéance',
            $inv ? ', dernière facture ' . ak_format_price_cents((int)$inv['amount_ht_cents']) : ', aucune facture')) . "\n";
        if ($pm !== 'free_grant' && $pro_ref_cents > 0 && (int)$r['price_cents'] > $pro_ref_cents) {
            echo "      ⚠ cette formule coûte plus que Pro (" . $akf_eur($pro_ref_cents) . " HT) : à régler à la main (docs/stripe-mise-en-service.md).\n";
        }
    }
} catch (Throwable $e) {
    echo "Lecture impossible : " . $e->getMessage() . "\n";
}

if (!$apply) {
    // Rien à rattacher (partie 1), à passer au prix actuel (partie 2) ni à prévenir (partie 3) : ne pas inviter à relancer.
    if (!$cands && !$todo && !$todo3) {
        echo "\nRien à appliquer : aucune association à rattacher ni à prévenir (relancer avec --apply --email ne changerait rien).\n";
        exit(0);
    }
    echo "\nRelancez avec --apply" . ($want_email ? '' : ' --email') . " pour appliquer" . ($stripe_seen ? " ({$stripe_seen} abonnement(s) par carte : signalés, non modifiés sans --stripe-prix)" : '') . ".\n";
    exit(0);
}
echo "\n{$ok} association(s) traitée(s)" . ($offered_n ? " (dont {$offered_n} offerte(s), sans facturation)" : '') . ", {$fail} échec(s)." . (!$transformed && $fail === 0 && $cands ? " Relancez maintenant la migration 2026-11-09 : assokit deviendra Pro." : '') . "\n";
exit($fail ? 1 : 0);
