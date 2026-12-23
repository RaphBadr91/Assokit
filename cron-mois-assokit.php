<?php
/**
 * ============================================================
 * ASSOKIT — CRON « Votre mois de … avec Assokit » (e-mail mensuel aux associations)
 * ============================================================
 * À LANCER TOUTES LES 15 MINUTES (cPanel) :
 *   3,18,33,48 * * * *  /usr/local/bin/php /home/pura7044/public_html/cron-mois-assokit.php
 * Le script ne fait rien en dehors de sa fenêtre : du 1er jour ouvré du mois (jours fériés exclus) aux 6 jours
 * suivants, entre 8 h et 19 h. Il travaille par lots (cron-lots.php) et reprend où il s'est arrêté : chaque
 * association n'est examinée qu'une fois par mois (carnet cron_envois, job « mois-assokit », clé « mois:AAAA-MM »,
 * AAAA-MM = le mois résumé, c'est-à-dire le mois écoulé).
 *
 * Qui reçoit quoi (administrateurs actifs seulement, garde commune ak_marketing_send : jamais une démo, un compte
 * d'examen Apple/Google, une adresse désinscrite, une demande d'espace iPhone en attente) — SEULEMENT si au moins un
 * chiffre réel du mois écoulé est supérieur à zéro (ak_orgs_month_facts : lecture seule, brouillons exclus) :
 *   (a) Démarrage (essai terminé, résiliée, impayé) : ses chiffres, « vos données sont là », Pro (prix lu en base,
 *       HT, sans engagement, annulable) et l'année si la vente est ouverte. Jamais à une association qui paie encore
 *       l'option « Site internet » (asso_site_subscriptions en attente, active ou en retard : ak_ra_site_option_motif).
 *       Arrêt après 6 e-mails Démarrage
 *       (récapitulatif ou « reconnexion ») sans reconnexion réelle (connexion ou page vue d'un membre, hors
 *       incarnation par le Fondateur).
 *       Mois SANS chiffre (avant : rien) et AUCUN administrateur actif connecté depuis 7 jours (site, app, journal) :
 *       forme « reconnexion » (« Votre espace Assokit vous attend — <Nom> », bouton « Me reconnecter » ;
 *       relances-achat-helpers.php, ak_ra_inactif_demarrage_motif / ak_ra_inactif_demarrage_mail). Jamais dans les 7 jours
 *       d'un autre e-mail d'Assokit (essai, mois, préavis) ni d'un rappel du préavis à venir, jamais moins de 10 jours
 *       après la fin de l'essai, jamais à une association cliente ; carnet cron_envois (job « inactivite », clé
 *       « demarrage:AAAA-MM »). Coupée par cli-relances-achat.php --inactivite-off (l'e-mail du mois reste alors le
 *       récapitulatif, comme avant).
 *   (b) Essentiel : Pro seulement si une jauge réelle (membres, e-mails du mois, crédits IA du mois) atteint 80 %,
 *       sinon les chiffres seuls.
 *   (c) Pro, Équipe, offre fondateur : les chiffres, sans vente ; pour un abonnement mensuel par carte ou SEPA, une
 *       ligne sobre sur le paiement à l'année (si la vente est ouverte) : « répondez à cet e-mail ».
 *   Jamais : essai en cours (séquence d'essai), souscription pendant l'essai, premier paiement en vérification,
 *   Sur-mesure, association qui a reçu un e-mail d'essai dans les 7 derniers jours.
 * Au plus UN e-mail commercial par mois et par association (plafond tenu par ak_marketing_send, tous e-mails
 * commerciaux confondus). Objet : « Votre mois de <mois> avec Assokit — <Nom> ». Signature « L'équipe Assokit ».
 *
 * Options (ligne de commande) :
 *   --simuler            n'envoie rien et n'écrit rien : liste qui recevrait quoi
 *   --apercus=DOSSIER    avec --simuler : écrit l'aperçu HTML de chaque e-mail dans DOSSIER
 *   --mois=AAAA-MM       mois à résumer (défaut : le mois écoulé)
 *   --maintenant         ignore la fenêtre (1er jour ouvré, 8 h–19 h) : pour un envoi en retard, à la main
 *   --org=N              une seule association
 * Textes : relances-achat-helpers.php (ak_ra_month_mail). Documentation : docs/RELANCES-ACHAT.md.
 * ============================================================
 */
require_once __DIR__ . '/config.php';
@require_once __DIR__ . '/resend-helper.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/relances-achat-helpers.php';   // charge marketing-helpers, includes-pricing, cron-lots

// php-cgi (/usr/bin/php sur O2Switch) : PHP_SAPI vaut « cgi-fcgi », sans REQUEST_METHOD ; c'est aussi la ligne de commande
$is_cli = (PHP_SAPI === 'cli') || !isset($_SERVER['REQUEST_METHOD']);
$has_key = is_string($_GET['key'] ?? null) && defined('CRON_SECRET') && (string)CRON_SECRET !== '' && hash_equals((string)CRON_SECRET, $_GET['key']);
if (!$is_cli && !$has_key) { http_response_code(403); die('Forbidden'); }

$opt = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$dry = !empty($opt['simuler']);
$apercus = $dry && is_string($opt['apercus'] ?? null) ? rtrim((string)$opt['apercus'], '/') : '';
if ($apercus !== '' && !is_dir($apercus) && !@mkdir($apercus, 0775, true)) { fwrite(STDERR, "Dossier d'aperçus impossible à créer.\n"); exit(2); }
$mois = is_string($opt['mois'] ?? null) ? (string)$opt['mois'] : date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
if (!ak_mkt_month_ok($mois) || $mois >= date('Y-m')) { fwrite(STDERR, "Mois invalide : $mois (AAAA-MM, mois écoulé).\n"); exit(2); }
$only = isset($opt['org']) ? max(0, (int)$opt['org']) : 0;

echo "[" . date('Y-m-d H:i:s') . "] CRON mois-assokit — mois résumé : " . ak_month_label_fr($mois) . ($dry ? " (SIMULATION : rien n'est envoyé ni écrit)" : "") . "\n";

// Fenêtre : du 1er jour ouvré du mois aux 6 jours suivants, de 8 h à 19 h, HEURE DE PARIS (calculée explicitement :
// le fuseau par défaut du PHP du serveur n'est pas réglé dans le dépôt, et n'est pas modifié ici)
try { $paris = new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')); } catch (Throwable $e) { $paris = new DateTimeImmutable('now'); }
$premier = ak_ra_first_business_day($paris->format('Y-m'));
$dans_fenetre = $paris->format('Y-m-d') >= $premier && $paris->format('Y-m-d') <= date('Y-m-d', strtotime($premier . ' +6 days'))
             && (int)$paris->format('G') >= 8 && (int)$paris->format('G') < 19;
if (empty($opt['maintenant']) && !$dans_fenetre) {
    echo "Hors fenêtre (1er jour ouvré du mois : " . date('d/m/Y', strtotime($premier)) . ", 8 h–19 h) : rien à faire.\n";
    exit(0);
}

if (!$dry && ak_reglage_get($pdo, 'emails_commerciaux_pause') === '1') {
    echo "E-mails commerciaux en pause (cli-relances-achat.php --reprendre) : rien n'est fait, le mois sera traité à la reprise s'il est encore dans sa fenêtre.\n";
    exit(0);
}
if (!$dry && !ak_db_columns($pdo, 'cron_envois')) { echo "Table cron_envois absente : rien n'est envoyé (jamais deux fois le même e-mail).\n"; exit(0); }
if (!$dry && !ak_db_columns($pdo, 'marketing_envois')) { echo "Migration 2026-12-18-emails-assokit-opposition.sql pas encore passée : rien n'est envoyé.\n"; exit(0); }

if (!$dry && !ak_lot_demarrer($pdo, 'mois-assokit')) exit(0);
$place = $dry ? 100000 : max(1, ak_lot_place());
$encore = fn(): bool => $dry ? true : ak_lot_encore();

$oc = ak_db_columns($pdo, 'organizations');
$cle = 'mois:' . $mois;
$sql = "SELECT o.id AS org_id, o.name AS org_name FROM organizations o
        WHERE " . (isset($oc['deleted_at']) ? "o.deleted_at IS NULL" : "1") . "
          AND COALESCE(o.status, '') <> 'cancelled'
          AND " . (isset($oc['suspended_reason']) ? "TRIM(COALESCE(o.suspended_reason, '')) = ''" : "1") . "
          AND " . (isset($oc['slug']) ? "(o.slug IS NULL OR (o.slug <> 'demo' AND o.slug NOT LIKE 'demo-%' AND o.slug NOT LIKE 'df-suivie-%' AND o.slug NOT LIKE 'focus-point-%'))" : "1")
     . (!$dry ? " AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'mois-assokit' AND e.org_id = o.id AND e.cle = " . $pdo->quote($cle) . ")" : "")
     . ($only > 0 ? " AND o.id = " . (int)$only : "") . "
        ORDER BY o.id LIMIT " . (int)$place;
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
echo "→ " . count($rows) . " association(s) à examiner\n";

// Chiffres du mois pour tout le lot (une requête par indicateur)
$facts = ak_orgs_month_facts($pdo, array_column($rows, 'org_id'), $mois);
$stats = ['envoyes' => 0, 'associations' => 0, 'sans_chiffre' => 0, 'hors_public' => 0, 'arretees' => 0, 'recentes' => 0, 'bloques' => 0, 'echecs' => 0,
          'reconnexion' => 0, 'inactives_sans_envoi' => 0];
$inactivite_on = ak_ra_inactivite_on($pdo);
$reply = ak_ra_reply_to();

foreach ($rows as $row) {
    if (!$encore()) break;
    if (!$dry) ak_lot_fait();
    $oid = (int)$row['org_id'];
    $name = (string)$row['org_name'];
    $tag = "  Org #" . $oid . " " . $name;
    if (!$dry && !ak_envoi_reserver($pdo, 'mois-assokit', $oid, $cle)) continue;   // déjà examinée (passage parallèle)

    $p = ak_ra_org_plan($pdo, $oid);
    $seg = ak_ra_month_segment($p);
    if ($seg === null) { $stats['hors_public']++; if ($dry) echo $tag . " : pas d'e-mail du mois (" . ($p['slug'] !== '' ? $p['slug'] : 'sans formule') . ")\n"; continue; }
    // Démarrage qui paie encore l'option « Site internet » (abonnement distinct, souvent Stripe, engagement 12 mois) :
    // cliente, donc ni récapitulatif vendeur ni « reconnexion »
    if ($seg === 'demarrage' && ($why_site = ak_ra_site_option_motif($pdo, $oid)) !== null) {
        $stats['hors_public']++; if ($dry) echo $tag . " [$seg] : pas d'e-mail du mois (" . $why_site . ")\n"; continue;
    }

    // Phrases simples tirées des chiffres réels (l'e-mail dit déjà « en novembre » : pas d'entrée en matière)
    $lignes = ak_facts_sentences($facts[$oid] ?? [], '', $name);

    // Démarrage sans chiffre du mois et sans aucune connexion d'un administrateur depuis 7 jours : l'e-mail du mois prend la
    // forme « reconnexion » (avant : rien), ou rien si ses règles le refusent (7 jours depuis un autre e-mail, client, plafond…)
    if (!$lignes && $seg === 'demarrage' && $inactivite_on && ($jours = ak_ra_inactive_days($pdo, $oid, null, $vu, $vu_src)) >= AK_RA_INACTIF_JOURS) {
        $why = ak_ra_inactif_demarrage_motif($pdo, $oid, $p);
        $vu_txt = "aucune connexion depuis " . $jours . " jours" . ($vu ? " (dernière : " . date('d/m/Y', strtotime($vu)) . ", " . $vu_src . ")" : "");
        if ($why !== null) { $stats['inactives_sans_envoi']++; echo $tag . " [$seg, $vu_txt] : pas d'e-mail « reconnexion » (" . $why . ")\n"; continue; }
        $dest = ak_marketing_recipients($pdo, $oid);
        if (!$dest) { $stats['bloques']++; echo $tag . " [$seg] : aucun destinataire autorisé (démonstration, examen, désinscription…)\n"; continue; }
        $cle_inact = 'demarrage:' . date('Y-m');
        if (!$dry && !ak_envoi_reserver($pdo, 'inactivite', $oid, $cle_inact)) continue;   // déjà parti ce mois-ci (passage parallèle)
        $ctx = ['org_id' => $oid, 'org_name' => $name, 'month' => $mois, 'facts' => $facts[$oid] ?? []];
        $parti = false;
        $echec = false;
        foreach ($dest as $a) {
            $m = ak_ra_inactif_demarrage_mail($pdo, $ctx + ['first_name' => $a['first_name']]);
            if ($dry) {
                echo $tag . " [$seg, $vu_txt] → " . $a['email'] . " : « " . $m['subject'] . " » (" . $m['kind'] . ")\n";
                if ($apercus !== '') @file_put_contents($apercus . '/reconnexion-' . $oid . '-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($a['email'])) . '.html', $m['html']);
                $parti = true;
                continue;
            }
            $r = ak_marketing_send($pdo, $oid, $a['email'], $m['subject'], $m['html'],
                ['kind' => $m['kind'], 'calendrier' => 'mensuel', 'org_name' => $name, 'reply_to' => $reply]);
            if ($r['status'] === 'sent') { $parti = true; $stats['envoyes']++; }
            elseif ($r['status'] === 'failed') { $echec = true; $stats['echecs']++; error_log('[cron-mois-assokit] org #' . $oid . ' : ' . $r['reason']); }
            else echo $tag . " : « reconnexion » non envoyé à un administrateur (" . $r['reason'] . ")\n";
        }
        if ($parti) { $stats['associations']++; $stats['reconnexion']++; if (!$dry) echo $tag . " [$seg] : e-mail « reconnexion » envoyé\n"; }
        elseif (!$dry) {
            ak_envoi_rendre($pdo, 'inactivite', $oid, $cle_inact);
            if ($echec) { ak_envoi_rendre($pdo, 'mois-assokit', $oid, $cle); echo $tag . " : aucun e-mail parti (panne), repris au prochain passage\n"; }
        }
        continue;
    }

    if (!$lignes) { $stats['sans_chiffre']++; if ($dry) echo $tag . " [$seg] : aucun chiffre du mois, rien n'est envoyé\n"; continue; }

    // Un e-mail d'essai dans les 7 derniers jours : pas d'e-mail du mois en plus
    $last = ak_marketing_last_sent_at($pdo, $oid);
    if ($last && strtotime($last) > time() - 7 * 86400) { $stats['recentes']++; echo $tag . " [$seg] : e-mail d'Assokit reçu le " . date('d/m', strtotime($last)) . ", pas d'e-mail du mois\n"; continue; }

    // Démarrage : arrêt après 6 e-mails du mois sans reconnexion réelle
    if ($seg === 'demarrage') {
        $act = ak_ra_last_real_activity($pdo, $oid);
        if (ak_ra_demarrage_sends_since($pdo, $oid, $act) >= 6) { $stats['arretees']++; echo $tag . " [$seg] : 6 e-mails sans reconnexion, arrêt\n"; continue; }
    }

    $signal = $seg === 'essentiel' ? ak_ra_usage_signal($pdo, $oid, $p['plan'], $mois) : null;
    $dest = ak_marketing_recipients($pdo, $oid);
    if (!$dest) { $stats['bloques']++; echo $tag . " [$seg] : aucun destinataire autorisé (démonstration, examen, désinscription…)\n"; continue; }

    $ctx = ['org_id' => $oid, 'org_name' => $name, 'month' => $mois, 'sentences' => $lignes, 'signal' => $signal,
            'plan_slug' => $p['slug'], 'plan_name' => (string)($p['state']['plan_label'] ?? ''), 'cycle' => $p['cycle'], 'stripe' => $p['stripe'],
            'price_id' => (string)($p['price_id'] ?? '')];
    $parti = false;
    $echec = false;
    foreach ($dest as $a) {
        $m = ak_ra_month_mail($pdo, $seg, $ctx + ['first_name' => $a['first_name']]);
        if ($dry) {
            $plafond = ak_marketing_sent_count($pdo, $oid, date('Y-m'), 'mensuel') > 0 ? " (bloqué : un e-mail commercial est déjà parti ce mois-ci)" : "";
            echo $tag . " [$seg" . ($signal ? ", jauge " . $signal['key'] . " " . $signal['pct'] . " %" : "") . "] → " . $a['email'] . " : « " . $m['subject'] . " » (" . $m['kind'] . ")" . $plafond . "\n";
            if ($apercus !== '') @file_put_contents($apercus . '/mois-' . $oid . '-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($a['email'])) . '.html', $m['html']);
            $parti = true;
            continue;
        }
        $r = ak_marketing_send($pdo, $oid, $a['email'], $m['subject'], $m['html'],
            ['kind' => $m['kind'], 'calendrier' => 'mensuel', 'org_name' => $name, 'reply_to' => $reply]);
        if ($r['status'] === 'sent') { $parti = true; $stats['envoyes']++; }
        elseif ($r['status'] === 'failed') { $echec = true; $stats['echecs']++; error_log('[cron-mois-assokit] org #' . $oid . ' : ' . $r['reason']); }
        else echo $tag . " : non envoyé à un administrateur (" . $r['reason'] . ")\n";
    }
    if ($parti) { $stats['associations']++; if (!$dry) echo $tag . " [$seg] : e-mail du mois envoyé\n"; }
    elseif ($echec && !$dry) { ak_envoi_rendre($pdo, 'mois-assokit', $oid, $cle); echo $tag . " : aucun e-mail parti (panne), repris au prochain passage\n"; }
}

echo "→ " . ($dry ? "Recevraient" : "Envoyé à") . " " . $stats['associations'] . " association(s)" . ($dry ? "" : " (" . $stats['envoyes'] . " e-mail(s))")
   . " · sans chiffre : " . $stats['sans_chiffre'] . " · hors public : " . $stats['hors_public'] . " · arrêt après 6 : " . $stats['arretees']
   . " · e-mail récent : " . $stats['recentes'] . " · sans destinataire : " . $stats['bloques'] . ($stats['echecs'] ? " · échecs : " . $stats['echecs'] : "")
   . " · dont « reconnexion » : " . $stats['reconnexion'] . " · inactives sans envoi : " . $stats['inactives_sans_envoi'] . "\n";
if (!$dry) ak_lot_terminer($pdo, count($rows) >= $place);
