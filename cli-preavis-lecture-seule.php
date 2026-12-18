<?php
/**
 * ============================================================
 * ASSOKIT — Préavis de l'accès limité (lecture seule de la formule Démarrage), CGU § 12
 * ============================================================
 * À lancer UNE FOIS par le Fondateur, en SSH, depuis ~/public_html :
 *
 *   /usr/local/bin/php cli-preavis-lecture-seule.php                    état et aide (rien n'est fait)
 *   /usr/local/bin/php cli-preavis-lecture-seule.php --simuler          liste des destinataires, sans rien envoyer ni écrire
 *   /usr/local/bin/php cli-preavis-lecture-seule.php --envoyer --apres-examen
 *                                                                       enregistre la date d'effet (aujourd'hui + 31 jours)
 *                                                                       et envoie le préavis. --apres-examen est obligatoire :
 *                                                                       il confirme que les apps iPhone et Android sont validées
 *                                                                       (le jour d'effet, l'accès limité se voit aussi dans l'app)
 *   … --envoyer --apres-examen --date=AAAA-MM-JJ                        autre date d'effet (au moins 31 jours plus tard)
 *   … --apercu=fichier.html                                             avec --simuler : écrit l'aperçu du premier e-mail
 *   /usr/local/bin/php cli-preavis-lecture-seule.php --annuler          efface la date : l'accès limité ne s'activera pas
 *
 * Ce que fait --envoyer :
 *   1. enregistre la date d'effet en base (table assokit_reglages, clé « demarrage_lecture_seule_effet » ; pas
 *      config.php) ;
 *   2. envoie l'e-mail de préavis aux administrateurs des associations concernées : sans formule (Démarrage :
 *      essai terminé, résiliée, impayé) ou en essai sans souscription ; jamais une association de démonstration,
 *      un compte d'examen Apple/Google ni une demande d'espace iPhone en attente. E-mail lié au contrat : il part aussi
 *      aux adresses désinscrites des offres, sans lien de désinscription, mais alors SANS prix ni bouton (version
 *      informative). Une seule fois par association et par date
 *      (carnet cron_envois, job « lecture-seule ») : relancer la commande reprend là où elle s'est arrêtée.
 * Ensuite, sans rien faire :
 *   - 7 jours avant la date, cron-trial-check.php (déjà planifié) envoie le rappel ;
 *   - à la date d'effet, à 0 h (heure de Paris), l'accès limité s'active (lecture-seule-date.php, lu par
 *     plan-helpers.php). define('AK_DEMARRAGE_READONLY_LIVE', false); dans config.php l'empêche en urgence.
 * Gardes :
 *   - --envoyer est refusé tant qu'une association de démonstration ou d'examen serait concernée (elle passerait en
 *     accès limité à la date d'effet) : changez d'abord sa formule (Sur-mesure) ;
 *   - une reprise (commande relancée après une interruption) est refusée s'il reste moins de 31 jours avant la date
 *     enregistrée et que des associations n'ont pas encore reçu le préavis : --annuler, puis un nouvel --envoyer.
 * Documentation : docs/RELANCES-ACHAT.md.
 * ============================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/config.php';
@require_once __DIR__ . '/resend-helper.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/relances-achat-helpers.php';   // marketing-helpers, includes-pricing, cron-lots, lecture-seule-date
require_once __DIR__ . '/lecture-seule-date.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
    else { fwrite(STDERR, "Option inconnue : $a\n"); exit(2); }
}
$out = function (string $l): void { echo $l . "\n"; };

// --- État ---
$stored = ak_lecture_seule_effet_ts($pdo);
// Au plus tôt dans 31 jours, à 0 h (heure de Paris, comme lecture-seule-date.php) : même envoyé en fin de journée,
// le préavis laisse ainsi plus de 30 jours pleins (CGU § 12).
try {
    $min_ts = (new DateTimeImmutable('today', new DateTimeZone('Europe/Paris')))->modify('+31 days')->getTimestamp();
} catch (Throwable $e) {
    $min_ts = strtotime(date('Y-m-d', strtotime('+31 days')) . ' 00:00:00');
}
$paris_date = function (int $ts): string {
    try { return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d'); }
    catch (Throwable $e) { return date('Y-m-d', $ts); }
};
$paris_ts = function (string $ymd): ?int {
    try { return (new DateTimeImmutable($ymd . ' 00:00:00', new DateTimeZone('Europe/Paris')))->getTimestamp(); }
    catch (Throwable $e) { $t = strtotime($ymd . ' 00:00:00'); return $t === false ? null : $t; }
};
$grille = null;
try { $grille = $pdo->query("SELECT grille_version FROM asso_plans WHERE slug = 'demarrage' LIMIT 1")->fetchColumn(); } catch (Throwable $e) {}
$grille_ok = $grille !== false && $grille !== null && (int)$grille >= 202611;

echo "Accès limité de la formule Démarrage (lecture seule)\n";
if (defined('AK_DEMARRAGE_READONLY_LIVE')) {
    echo "  · config.php définit AK_DEMARRAGE_READONLY_LIVE = " . (AK_DEMARRAGE_READONLY_LIVE ? 'true : l’accès limité est DÉJÀ en service.' : 'false : arrêt d’urgence, la date en base est ignorée.') . "\n";
}
echo "  · Date d'effet enregistrée : " . ($stored ? ak_ra_date_fr($stored) . ($stored <= time() ? ' (atteinte : accès limité en service)' : '') : 'aucune') . "\n";
echo "  · Grille appliquée à la ligne Démarrage : " . ($grille_ok ? 'oui' : 'NON (migrations/2026-11-09-grille-tarifaire.sql) : l’accès limité ne peut pas s’activer') . "\n";

if (!empty($opt['annuler'])) {
    if (!$stored) { echo "Aucune date enregistrée : rien à annuler.\n"; exit(0); }
    if ($stored <= time()) echo "  ! La date est déjà atteinte : l'effacer remet tout de suite les espaces Démarrage comme avant.\n";
    if (!ak_reglage_set($pdo, AK_LS_REGLAGE, null)) { echo "Échec : la date n'a pas pu être effacée.\n"; exit(1); }
    echo "Date effacée : l'accès limité ne s'activera pas. Les préavis déjà partis ne peuvent pas être repris : prévenez les associations si besoin.\n";
    exit(0);
}

$dry = !empty($opt['simuler']);
if (!$dry && empty($opt['envoyer'])) {
    echo "\nRien n'a été fait. Commandes :\n"
       . "  --simuler                  liste des destinataires, sans rien envoyer\n"
       . "  --envoyer --apres-examen [--date=AAAA-MM-JJ]\n"
       . "                             enregistre la date d'effet (défaut : " . ak_ra_date_fr($min_ts) . ") et envoie le préavis\n"
       . "  --annuler                  efface la date d'effet\n";
    exit(0);
}

// --- Date d'effet ---
if (isset($opt['date'])) {
    $d = (string)$opt['date'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || ($t = $paris_ts($d)) === null) { fwrite(STDERR, "Date invalide (AAAA-MM-JJ).\n"); exit(2); }
    $effet = $t;
} else {
    $effet = $stored && $stored > time() ? $stored : $min_ts;
}
if ($effet < $min_ts && !($stored && $effet === $stored)) {
    fwrite(STDERR, "La date d'effet doit être au moins 31 jours après aujourd'hui (au plus tôt le " . ak_ra_date_fr($min_ts) . ") : préavis de 30 jours pleins, CGU § 12.\n");
    exit(2);
}
if ($stored && $stored !== $effet && $stored > time()) {
    fwrite(STDERR, "Une autre date d'effet est déjà enregistrée (" . ak_ra_date_fr($stored) . "). Lancez d'abord --annuler, ou reprenez avec cette date (sans --date).\n");
    exit(2);
}
if (defined('AK_DEMARRAGE_READONLY_LIVE')) { fwrite(STDERR, "config.php définit déjà AK_DEMARRAGE_READONLY_LIVE : retirez cette ligne avant d'utiliser ce préavis.\n"); exit(2); }
if (!$grille_ok) { fwrite(STDERR, "La grille n'est pas appliquée à la ligne Démarrage : le préavis annoncerait un changement qui ne s'appliquerait pas.\n"); exit(2); }

// --- Garde : examen des apps ---
if (!$dry && empty($opt['apres-examen'])) {
    fwrite(STDERR, "Les apps iPhone et Android doivent être validées avant le préavis : le jour d'effet, l'accès limité se voit aussi dans l'app.\n"
                 . "Une fois les deux apps validées, ajoutez --apres-examen.\n");
    exit(2);
}

// --- Garde : aucune association de démonstration ou d'examen ne doit passer en accès limité ---
// (elles ne sont épargnées que parce qu'elles ne sont pas en Démarrage : on le vérifie ici, avant tout envoi)
$demos = [];
try {
    $oc = ak_db_columns($pdo, 'organizations');
    $ids = $pdo->query("SELECT id, name FROM organizations WHERE " . (isset($oc['deleted_at']) ? "deleted_at IS NULL" : "1") . " ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($ids as $oid => $oname) {
        $why = ak_marketing_demo_org_reason($pdo, (int)$oid);
        if ($why === null) continue;
        $k = ak_ra_preavis_kind($pdo, (int)$oid);
        if ($k !== null) $demos[] = '#' . $oid . ' ' . $oname . ' (' . $why . ', ' . ($k === 'essai' ? 'essai sans souscription' : 'Démarrage') . ')';
    }
} catch (Throwable $e) {
    $demos[] = 'liste des associations illisible (' . get_class($e) . ')';
}
if ($demos) {
    echo "\n! Associations de démonstration ou d'examen qui passeraient en accès limité :\n";
    foreach ($demos as $l) echo "    " . $l . "\n";
    if (!$dry) {
        fwrite(STDERR, "Rien n'est envoyé : passez d'abord ces associations en formule Sur-mesure (cockpit Fondateur), puis relancez.\n");
        exit(2);
    }
    echo "  (en simulation seulement : --envoyer sera refusé tant qu'elles sont dans cette liste)\n";
}

// --- Garde : reprise trop tardive ---
if (!$dry && $stored && $effet === $stored && $stored < $min_ts) {
    $reste = ak_ra_preavis_run($pdo, $effet, false, true, 0, function (string $l): void {});
    if ($reste['envoyees'] > 0) {
        fwrite(STDERR, "Reprise refusée : la date enregistrée (" . ak_ra_date_fr($stored) . ") est à moins de 31 jours, et " . $reste['envoyees']
                     . " association(s) n'ont pas encore reçu le préavis : elles n'auraient pas leurs 30 jours (CGU § 12).\n"
                     . "Lancez --annuler, puis --envoyer --apres-examen pour une nouvelle date (toutes les associations recevront le préavis avec cette date).\n");
        exit(2);
    }
}

echo "\nDate d'effet : " . ak_ra_date_fr($effet) . " à 0 h. Rappel automatique le " . ak_ra_date_fr($effet - 7 * 86400) . ".\n";
echo $dry ? "SIMULATION : rien n'est envoyé ni écrit.\n" : "Envoi du préavis…\n";

if (!$dry) {
    if (!ak_reglage_set($pdo, AK_LS_REGLAGE, $paris_date($effet))) { echo "Échec : la date n'a pas pu être enregistrée. Rien n'est envoyé.\n"; exit(1); }
    echo "  · Date enregistrée en base.\n";
}

// Aperçu du premier e-mail (simulation)
if ($dry && is_string($opt['apercu'] ?? null)) {
    $GLOBALS['ak_ra_preview_file'] = (string)$opt['apercu'];
}
$stats = ak_ra_preavis_run($pdo, $effet, false, $dry, 0, function (string $l) use ($pdo, $effet, $dry): void {
    echo $l . "\n";
    // Simulation : aperçu HTML du premier destinataire listé
    if ($dry && !empty($GLOBALS['ak_ra_preview_file']) && preg_match('/^  ~ Org #(\d+) .*\((demarrage|essai)\) → ([^,\s]+)/', $l, $m)) {
        try {
            $q = $pdo->prepare("SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at, u.first_name FROM organizations o
                                JOIN users u ON u.org_id = o.id AND LOWER(u.email) = ? WHERE o.id = ? LIMIT 1");
            $q->execute([$m[3], (int)$m[1]]);
            if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                $mail = ak_ra_preavis_mail($pdo, $m[2], $r, (string)$r['first_name'], $effet, false, ak_ra_is_opposed($pdo, $m[3]), $m[3]);
                @file_put_contents($GLOBALS['ak_ra_preview_file'], $mail['html']);
                echo "    (aperçu écrit : " . $GLOBALS['ak_ra_preview_file'] . ")\n";
            }
        } catch (Throwable $e) {}
        $GLOBALS['ak_ra_preview_file'] = '';
    }
});

echo "\n" . ($dry ? "Recevraient le préavis" : "Préavis envoyé") . " : " . $stats['envoyees'] . " association(s)"
   . " · sans destinataire autorisé (démo, examen…) : " . $stats['bloquees']
   . " · non concernées (formule payante, souscription en cours…) : " . $stats['non_concernees']
   . ($stats['echecs'] ? " · échecs (relancez la même commande) : " . $stats['echecs'] : "") . "\n";
if (!$dry) echo "L'accès limité s'activera seul le " . ak_ra_date_fr($effet) . ". Rappel automatique 7 jours avant (cron-trial-check.php).\n";
