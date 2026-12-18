<?php
/**
 * ============================================================
 * ASSOKIT — Relances d'achat : voir, mettre en pause, reprendre (Fondateur, en SSH, depuis ~/public_html)
 * ============================================================
 *   /usr/local/bin/php cli-relances-achat.php                 état : e-mails partis sur 30 jours par type,
 *                                                             désinscriptions, pause, formule annuelle, accès limité
 *   /usr/local/bin/php cli-relances-achat.php --pause         plus AUCUN e-mail commercial (essai compris, e-mail du mois)
 *   /usr/local/bin/php cli-relances-achat.php --reprendre     les e-mails commerciaux repartent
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
if ($arg === '--pause' || $arg === '--reprendre') {
    $ok = ak_reglage_set($pdo, 'emails_commerciaux_pause', $arg === '--pause' ? '1' : null);
    echo $ok ? ($arg === '--pause' ? "E-mails commerciaux EN PAUSE. Pour reprendre : --reprendre\n" : "E-mails commerciaux repris.\n")
             : "Échec : réglage non enregistré (base injoignable ?).\n";
    exit($ok ? 0 : 1);
}
if ($arg !== '' && $arg !== '--etat') { fwrite(STDERR, "Options : (aucune) | --pause | --reprendre\n"); exit(2); }

echo "Relances d'achat — état au " . date('d/m/Y H:i') . "\n";
echo "  · E-mails commerciaux : " . (ak_reglage_get($pdo, 'emails_commerciaux_pause') === '1' ? 'EN PAUSE' : 'actifs') . "\n";
echo "  · Formule annuelle citée dans les e-mails : " . (ak_ra_annual_on($pdo) ? 'oui (vente ouverte)' : 'non (vente fermée)') . "\n";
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
    $m = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
    $x = $pdo->prepare("SELECT COUNT(*) FROM cron_envois WHERE job = 'mois-assokit' AND cle = ?");
    $x->execute(['mois:' . $m]);
    echo "\nE-mail du mois de " . ak_month_label_fr($m) . " : " . (int) $x->fetchColumn() . " association(s) examinée(s)"
       . " (premier jour ouvré : " . date('d/m/Y', strtotime(ak_ra_first_business_day(date('Y-m')))) . ").\n";
} catch (Throwable $e) {
    echo "  ! Lecture impossible (" . get_class($e) . ").\n";
}
