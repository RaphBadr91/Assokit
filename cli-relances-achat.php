<?php
/**
 * ============================================================
 * ASSOKIT — Relances d'achat : voir, mettre en pause, reprendre (Fondateur, en SSH, depuis ~/public_html)
 * ============================================================
 *   /usr/local/bin/php cli-relances-achat.php                 état : e-mails partis sur 30 jours par type,
 *                                                             désinscriptions, pause, formule annuelle, accès limité
 *   /usr/local/bin/php cli-relances-achat.php --pause         plus AUCUN e-mail commercial (essai compris, e-mail du mois)
 *   /usr/local/bin/php cli-relances-achat.php --reprendre     les e-mails commerciaux repartent
 *   /usr/local/bin/php cli-relances-achat.php --simuler-inactivite [--apercus=DOSSIER]
 *                                                             qui recevrait aujourd'hui l'e-mail d'inactivité (essai : J-7
 *                                                             « reconnexion » ou e-mail séparé ; Démarrage : forme
 *                                                             « reconnexion » de l'e-mail du mois), et pourquoi les autres
 *                                                             non. N'envoie rien, n'écrit rien en base.
 *   /usr/local/bin/php cli-relances-achat.php --inactivite-off  coupe les seuls e-mails d'inactivité (le J-7 reprend ses
 *                                                             formes d'avant, l'e-mail du mois reste le récapitulatif)
 *   /usr/local/bin/php cli-relances-achat.php --inactivite-on   les remet en service (état par défaut)
 * La pause ne touche pas les e-mails liés au compte ou au contrat (factures, sécurité, prélèvement à venir,
 * préavis et rappel de l'accès limité, échéance annuelle). Pendant la pause, les e-mails d'essai qui auraient dû
 * partir sont considérés comme traités (ils ne repartent pas à la reprise) ; l'e-mail du mois attend la reprise
 * (dans sa fenêtre du 1er jour ouvré + 6 jours). Réglage en base (assokit_reglages, « emails_commerciaux_pause »).
 * Documentation : docs/RELANCES-ACHAT.md.
 * ============================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/relances-achat-helpers.php';
require_once __DIR__ . '/lecture-seule-date.php';

$arg = $argv[1] ?? '';
if ($arg === '--inactivite-off' || $arg === '--inactivite-on') {
    $ok = ak_reglage_set($pdo, 'inactivite_off', $arg === '--inactivite-off' ? '1' : null);
    echo $ok ? ($arg === '--inactivite-off' ? "E-mails d'inactivité COUPÉS. Pour les remettre : --inactivite-on\n" : "E-mails d'inactivité en service.\n")
             : "Échec : réglage non enregistré (base injoignable ?).\n";
    exit($ok ? 0 : 1);
}
if ($arg === '--simuler-inactivite') {
    $apercus = '';
    foreach (array_slice($argv, 2) as $a) if (strncmp($a, '--apercus=', 10) === 0) $apercus = rtrim(substr($a, 10), '/');
    if ($apercus !== '' && !is_dir($apercus) && !@mkdir($apercus, 0775, true)) { fwrite(STDERR, "Dossier d'aperçus impossible à créer.\n"); exit(2); }
    define('AK_TRIAL_CHECK_LIB', true);
    require_once __DIR__ . '/cron-trial-check.php';   // fonctions seulement (ak_trial_email_build), sans lancer le cron
    echo "Inactivité — SIMULATION du " . date('d/m/Y H:i') . " (rien n'est envoyé ni écrit)\n";
    echo "  · E-mails d'inactivité : " . (ak_ra_inactivite_on($pdo) ? 'en service' : 'COUPÉS (--inactivite-on pour les remettre)') . "\n";
    $slug = fn($s) => preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $s));
    // Essais en cours (mêmes exclusions que les rappels de cron-trial-check.php)
    $oc = ak_db_columns($pdo, 'organizations');
    $rows = $pdo->query("SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at, " . (isset($oc['created_at']) ? "o.created_at" : "NULL AS created_at") . "
                         FROM organizations o
                         WHERE o.deleted_at IS NULL AND o.status NOT IN ('suspended', 'cancelled') AND o.trial_ends_at >= NOW()
                           AND EXISTS (SELECT 1 FROM subscriptions s WHERE s.org_id = o.id AND s.status = 'trial')
                           AND " . ak_org_not_payment_pending_sql($pdo) . "
                           AND " . (isset($oc['stripe_trial_sub_id']) ? "COALESCE(o.stripe_trial_sub_id, '') = ''" : "1") . "
                           AND NOT EXISTS (SELECT 1 FROM asso_subscriptions a JOIN asso_plans p ON p.id = a.plan_id
                                           WHERE a.org_id = o.id AND " . ak_paid_sub_sql($pdo, 'a', 'p') . ")
                         ORDER BY o.trial_ends_at")->fetchAll(PDO::FETCH_ASSOC);
    echo "\nEssais en cours : " . count($rows) . "\n";
    foreach ($rows as $row) {
        $oid = (int) $row['org_id'];
        $jours = ak_ra_inactive_days($pdo, $oid, null, $vu, $src);
        $left = ak_ra_days_until(strtotime((string) $row['trial_ends_at']));
        $tag = "  Org #" . $oid . " " . $row['org_name'] . " (J-" . $left . ", " . ($vu ? "dernière connexion " . date('d/m/Y', strtotime($vu)) . " [" . $src . "], " : "") . $jours . " j sans connexion)";
        $kind = null;
        if ($left === 7) {
            $kind = ak_ra_j7_reconnexion($pdo, $oid) ? 'j7' : null;
            echo $tag . " : J-7 " . ($kind ? "sous la forme « reconnexion »" : "sous sa forme habituelle") . "\n";
        } else {
            $why = ak_ra_inactif_essai_motif($pdo, $row);
            if ($why === null) $kind = 'inactif';
            echo $tag . " : " . ($why === null ? "e-mail d'inactivité AUJOURD'HUI" : "pas d'e-mail d'inactivité (" . $why . ")") . "\n";
        }
        if (!$kind) continue;
        $dest = ak_marketing_recipients($pdo, $oid);   // la garde du socle : démo, examen, désinscrit, non-admin…
        if (!$dest) { echo "      → rien en réalité : aucun destinataire autorisé (démonstration, examen, désinscription…)\n"; continue; }
        foreach ($dest as $a) {
            $m = ak_trial_email_build($pdo, $kind, $row + ['reconnexion' => $kind === 'j7'], $a['first_name']);
            echo "      → " . $a['email'] . " : « " . $m['subject'] . " »\n";
            if ($apercus !== '') @file_put_contents($apercus . '/essai-inactif-' . $oid . '-' . $slug($a['email']) . '.html', $m['html']);
        }
    }
    // Démarrage : forme « reconnexion » de l'e-mail du mois (cron-mois-assokit.php, une fois branché), mêmes conditions
    // que le vrai cron : slugs de démonstration exclus, option Site internet en cours = cliente, mois écoulé AVEC chiffres
    // = récapitulatif du mois (pas la forme « reconnexion »), garde du socle (destinataires autorisés)
    $mois = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
    $rows = $pdo->query("SELECT o.id AS org_id, o.name AS org_name FROM organizations o
                         WHERE " . (isset($oc['deleted_at']) ? "o.deleted_at IS NULL" : "1") . " AND COALESCE(o.status, '') <> 'cancelled'
                           AND " . (isset($oc['suspended_reason']) ? "TRIM(COALESCE(o.suspended_reason, '')) = ''" : "1") . "
                           AND " . (isset($oc['slug']) ? "(o.slug IS NULL OR (o.slug <> 'demo' AND o.slug NOT LIKE 'demo-%' AND o.slug NOT LIKE 'df-suivie-%' AND o.slug NOT LIKE 'focus-point-%'))" : "1") . "
                         ORDER BY o.id")->fetchAll(PDO::FETCH_ASSOC);
    $facts = $rows ? ak_orgs_month_facts($pdo, array_column($rows, 'org_id'), $mois) : [];
    $n = 0;
    echo "\nDémarrage (forme « reconnexion » de l'e-mail du mois, si cron-mois-assokit.php passait maintenant ; mois résumé : " . ak_month_label_fr($mois) . ") :\n";
    foreach ($rows as $row) {
        $oid = (int) $row['org_id'];
        $p = ak_ra_org_plan($pdo, $oid);
        if (ak_ra_month_segment($p) !== 'demarrage') continue;
        $n++;
        $jours = ak_ra_inactive_days($pdo, $oid, null, $vu, $src);
        $tag = "  Org #" . $oid . " " . $row['org_name'] . " (" . $jours . " j sans connexion" . ($vu ? ", dernière " . date('d/m/Y', strtotime($vu)) . " [" . $src . "]" : "") . ") : ";
        if (($why = ak_ra_site_option_motif($pdo, $oid)) !== null) { echo $tag . "rien (" . $why . ")\n"; continue; }
        if (ak_facts_sentences($facts[$oid] ?? [], '', (string) $row['org_name'])) {
            echo $tag . "pas de « reconnexion » : le mois écoulé a des chiffres, c'est le récapitulatif du mois qui est prévu (s'il passe ses propres règles)\n";
            continue;
        }
        $why = ak_ra_inactif_demarrage_motif($pdo, $oid, $p);
        if ($why !== null) { echo $tag . "rien (" . $why . ")\n"; continue; }
        $dest = ak_marketing_recipients($pdo, $oid);
        if (!$dest) { echo $tag . "rien (aucun destinataire autorisé : démonstration, examen, désinscription…)\n"; continue; }
        echo $tag . "e-mail « reconnexion »\n";
        foreach ($dest as $a) {
            $m = ak_ra_inactif_demarrage_mail($pdo, ['org_id' => $oid, 'org_name' => $row['org_name'], 'first_name' => $a['first_name'], 'month' => $mois, 'facts' => $facts[$oid] ?? []]);
            echo "      → " . $a['email'] . " : « " . $m['subject'] . " »\n";
            if ($apercus !== '') @file_put_contents($apercus . '/demarrage-inactif-' . $oid . '-' . $slug($a['email']) . '.html', $m['html']);
        }
    }
    if (!$n) echo "  (aucune association en Démarrage)\n";
    exit(0);
}
if ($arg === '--pause' || $arg === '--reprendre') {
    $ok = ak_reglage_set($pdo, 'emails_commerciaux_pause', $arg === '--pause' ? '1' : null);
    echo $ok ? ($arg === '--pause' ? "E-mails commerciaux EN PAUSE. Pour reprendre : --reprendre\n" : "E-mails commerciaux repris.\n")
             : "Échec : réglage non enregistré (base injoignable ?).\n";
    exit($ok ? 0 : 1);
}
if ($arg !== '' && $arg !== '--etat') { fwrite(STDERR, "Options : (aucune) | --pause | --reprendre | --simuler-inactivite [--apercus=DOSSIER] | --inactivite-off | --inactivite-on\n"); exit(2); }

echo "Relances d'achat — état au " . date('d/m/Y H:i') . "\n";
echo "  · E-mails commerciaux : " . (ak_reglage_get($pdo, 'emails_commerciaux_pause') === '1' ? 'EN PAUSE' : 'actifs') . "\n";
echo "  · Formule annuelle citée dans les e-mails : " . (ak_ra_annual_on($pdo) ? 'oui (vente ouverte)' : 'non (vente fermée)') . "\n";
echo "  · E-mails d'inactivité (7 jours sans connexion) : " . (ak_ra_inactivite_on($pdo) ? 'en service' : 'COUPÉS (--inactivite-on)') . "\n";
// Horloges : la fenêtre de l'e-mail du mois et l'accès limité se calculent à l'heure de Paris ; le plafond mensuel et
// les délais comparent l'heure de PHP et celle de MariaDB. Les deux doivent être sur Europe/Paris.
$tz = date_default_timezone_get();
$db_now = null;
try { $db_now = (string) $pdo->query("SELECT NOW()")->fetchColumn(); } catch (Throwable $e) {}
$ecart = $db_now ? (int) round((strtotime($db_now) - time()) / 60) : null;
echo "  · Horloges : PHP " . $tz . " (" . date('H:i') . "), MariaDB " . ($db_now ? date('H:i', strtotime($db_now)) : 'illisible')
   . (($tz !== 'Europe/Paris' || ($ecart !== null && abs($ecart) > 5)) ? "  ! À vérifier : PHP et MariaDB doivent être à l'heure de Paris (docs/RELANCES-ACHAT.md, § 5)" : " : OK") . "\n";
$ts = ak_ra_readonly_effect_ts($pdo);
echo "  · Accès limité de Démarrage : " . ($ts === null ? 'pas annoncé' : ($ts === 0 || $ts <= time() ? 'en service' : 'annoncé pour le ' . ak_ra_date_fr($ts))) . "\n";
if (!ak_db_columns($pdo, 'marketing_envois')) { echo "  ! Migration 2026-12-18-emails-assokit-opposition.sql pas encore passée.\n"; exit(0); }
try {
    $n = (int) $pdo->query("SELECT COUNT(*) FROM marketing_optouts WHERE categorie = 'offres'")->fetchColumn();
    echo "  · Adresses désinscrites des offres et récapitulatifs : " . $n . "\n";
    echo "\nE-mails commerciaux partis ces 30 derniers jours (un par administrateur) :\n";
    $rows = $pdo->query("SELECT kind, COUNT(*) AS n, COUNT(DISTINCT org_id) AS a, MAX(sent_at) AS d FROM marketing_envois
                         WHERE sent_at >= NOW() - INTERVAL 30 DAY GROUP BY kind ORDER BY kind")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) echo "  (aucun)\n";
    foreach ($rows as $r) printf("  %-18s %5d e-mail(s), %5d association(s), dernier le %s\n", $r['kind'], $r['n'], $r['a'], date('d/m/Y H:i', strtotime($r['d'])));
    // E-mails d'inactivité (essai-inactif, essai-j7-inactif = J-7 « reconnexion », demarrage-inactif)
    $in = $pdo->query("SELECT SUM(kind = 'essai-inactif') AS e, SUM(kind = 'essai-j7-inactif') AS j, SUM(kind = 'demarrage-inactif') AS d,
                              COUNT(DISTINCT org_id) AS a
                       FROM marketing_envois WHERE sent_at >= NOW() - INTERVAL 30 DAY
                         AND kind IN ('essai-inactif', 'essai-j7-inactif', 'demarrage-inactif')")->fetch(PDO::FETCH_ASSOC) ?: [];
    $tot = (int) ($in['e'] ?? 0) + (int) ($in['j'] ?? 0) + (int) ($in['d'] ?? 0);
    echo "\nE-mails d'inactivité (7 jours sans connexion) partis ces 30 derniers jours : " . $tot . " e-mail(s), " . (int) ($in['a'] ?? 0) . " association(s)"
       . " — essai : " . (int) ($in['e'] ?? 0) . ", J-7 « reconnexion » : " . (int) ($in['j'] ?? 0) . ", Démarrage : " . (int) ($in['d'] ?? 0) . ".\n";
    $m = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
    $x = $pdo->prepare("SELECT COUNT(*) FROM cron_envois WHERE job = 'mois-assokit' AND cle = ?");
    $x->execute(['mois:' . $m]);
    echo "\nE-mail du mois de " . ak_month_label_fr($m) . " : " . (int) $x->fetchColumn() . " association(s) examinée(s)"
       . " (premier jour ouvré : " . date('d/m/Y', strtotime(ak_ra_first_business_day(date('Y-m')))) . ").\n";
} catch (Throwable $e) {
    echo "  ! Lecture impossible (" . get_class($e) . ").\n";
}
