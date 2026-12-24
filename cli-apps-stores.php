<?php
/**
 * ============================================================
 * ASSOKIT — Interrupteurs de l'écran « Assokit est disponible sur Google Play / l'App Store »
 * ============================================================
 * En SSH, depuis ~/public_html :
 *
 *   /usr/local/bin/php cli-apps-stores.php                       état (identique à --etat)
 *   /usr/local/bin/php cli-apps-stores.php --etat                état, liens et compteurs de clics
 *   /usr/local/bin/php cli-apps-stores.php --android-on          allume l'écran et le bandeau sur Android
 *   /usr/local/bin/php cli-apps-stores.php --android-off         les éteint sur Android
 *   /usr/local/bin/php cli-apps-stores.php --ios-on --app-store-id=1234567890
 *                                                                 le jour où Apple a validé l'app : allume l'écran
 *                                                                 sur iPhone et la balise Safari apple-itunes-app
 *   /usr/local/bin/php cli-apps-stores.php --ios-off             les éteint sur iPhone (l'identifiant est gardé)
 *
 * L'état est enregistré en base (table assokit_reglages, créée si absente) et recopié dans
 * uploads/apps-stores.json, que lisent les pages vitrines (elles n'ouvrent pas la base). Relançable sans risque.
 * Sans aucun réglage (juste après le déploiement) : Android allumé, iPhone éteint.
 * Rien ne change jamais dans l'application (agent AssokitApp). Documentation : docs/APPS-STORES.md.
 * ============================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/apps-stores.php';

$opt = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) $opt[$m[1]] = $m[2] ?? true;
    else { fwrite(STDERR, "Option inconnue : $arg\n"); exit(2); }
}
$known = ['etat', 'android-on', 'android-off', 'ios-on', 'ios-off', 'app-store-id', 'aide', 'help'];
foreach (array_keys($opt) as $k) {
    if (!in_array($k, $known, true)) { fwrite(STDERR, "Option inconnue : --$k (voir --aide)\n"); exit(2); }
}
if (isset($opt['aide']) || isset($opt['help'])) {
    echo "Options : --etat | --android-on | --android-off | --ios-on --app-store-id=NNN | --ios-off\n";
    exit(0);
}
if (isset($opt['android-on'], $opt['android-off']) || isset($opt['ios-on'], $opt['ios-off'])) {
    fwrite(STDERR, "Options contradictoires.\n"); exit(2);
}
if (!isset($pdo) || !$pdo instanceof PDO) { fwrite(STDERR, "Base de données inaccessible (config.php).\n"); exit(1); }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/** Crée la table si besoin (même définition que lecture-seule-date.php et migrations/2026-12-18-relances-achat.sql). */
$ensure_table = function () use ($pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS assokit_reglages (
        cle        VARCHAR(64)  NOT NULL PRIMARY KEY,
        valeur     VARCHAR(255) NULL,
        updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
$set = function (string $cle, string $valeur) use ($pdo): void {
    $pdo->prepare("INSERT INTO assokit_reglages (cle, valeur) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), updated_at = NOW()")->execute([$cle, $valeur]);
};
/** État en base, avec les valeurs par défaut pour ce qui n'est pas enregistré. */
$db_state = function () use ($pdo): array {
    $s = ak_stores_state_db($pdo);
    return $s ?? ['android' => true, 'ios' => false, 'ios_id' => '', 'source' => 'defaut'];
};
/** Recopie l'état de la base dans uploads/apps-stores.json (lu par les pages). */
$write_file = function (array $s): bool {
    $dir = dirname(AK_STORES_STATE_FILE);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $json = json_encode(['android' => (bool)$s['android'], 'ios' => (bool)$s['ios'], 'ios_id' => (string)$s['ios_id'],
        'maj' => date('c'), 'note' => 'Écrit par cli-apps-stores.php. Ne pas modifier à la main : relancer la commande.'],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = AK_STORES_STATE_FILE . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) return false;
    if (!@rename($tmp, AK_STORES_STATE_FILE)) { @unlink($tmp); return false; }
    @chmod(AK_STORES_STATE_FILE, 0644);
    return true;
};

$changes = [];
$wants_change = isset($opt['android-on']) || isset($opt['android-off']) || isset($opt['ios-on']) || isset($opt['ios-off']);
if (isset($opt['app-store-id']) && !isset($opt['ios-on'])) {
    fwrite(STDERR, "--app-store-id s'utilise avec --ios-on.\n"); exit(2);
}
if ($wants_change) {
    try {
        $ensure_table();
        $before = $db_state();
        // Identifiant App Store vérifié AVANT toute écriture (rien n'est changé si la commande est incomplète)
        $id = '';
        if (isset($opt['ios-on'])) {
            $id = is_string($opt['app-store-id'] ?? null) ? trim($opt['app-store-id']) : '';
            $id = (string) preg_replace('/^id/i', '', $id);
            if ($id === '' && preg_match('/^\d{6,12}$/', $before['ios_id'])) $id = $before['ios_id'];   // déjà enregistré
            if (!preg_match('/^\d{6,12}$/', $id)) {
                fwrite(STDERR, "--ios-on demande l'identifiant App Store numérique : --app-store-id=1234567890\n"
                    . "(App Store Connect › l'app › Informations sur l'app › Identifiant Apple ; c'est aussi le nombre après « id » dans le lien apps.apple.com).\n");
                exit(2);
            }
        }
        if (isset($opt['android-on']))  { $set(AK_STORES_KEY_ANDROID, '1'); $changes[] = 'Android : ALLUMÉ'; }
        if (isset($opt['android-off'])) { $set(AK_STORES_KEY_ANDROID, '0'); $changes[] = 'Android : ÉTEINT'; }
        if (isset($opt['ios-on'])) {
            $set(AK_STORES_KEY_IOS_ID, $id);
            $set(AK_STORES_KEY_IOS, '1');
            $changes[] = "iPhone : ALLUMÉ (App Store id $id)";
        }
        if (isset($opt['ios-off'])) { $set(AK_STORES_KEY_IOS, '0'); $changes[] = 'iPhone : ÉTEINT'; }
        // Android jamais enregistré : on fige la valeur par défaut (allumé) pour que la base dise tout
        $now = ak_stores_state_db($pdo);
        if ($now !== null && !isset($opt['android-on']) && !isset($opt['android-off'])) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM assokit_reglages WHERE cle = ?");
            $chk->execute([AK_STORES_KEY_ANDROID]);
            if ((int)$chk->fetchColumn() === 0) $set(AK_STORES_KEY_ANDROID, '1');
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "Écriture en base impossible : " . $e->getMessage() . "\n"); exit(1);
    }
}

// Recopie (toujours, même pour --etat, si la base a un état et que le fichier diffère)
$db = $db_state();
$file_raw = is_file(AK_STORES_STATE_FILE) ? @file_get_contents(AK_STORES_STATE_FILE) : false;
$file = is_string($file_raw) ? json_decode($file_raw, true) : null;
$in_sync = is_array($file) && (bool)($file['android'] ?? false) === (bool)$db['android']
    && (bool)($file['ios'] ?? false) === (bool)$db['ios'] && (string)($file['ios_id'] ?? '') === (string)$db['ios_id'];
$file_note = '';
if (!$in_sync && ($wants_change || $db['source'] === 'base')) {
    $file_note = $write_file($db)
        ? 'recopié à l’instant'
        : 'ÉCRITURE IMPOSSIBLE — les pages vitrines gardent l’ancien état ou la valeur par défaut (Android allumé). Vérifiez les droits du dossier uploads/.';
    if ($file_note === 'recopié à l’instant') $in_sync = true;
}
ak_stores_state(true);
$eff = ak_stores_state();

echo "Écran « Assokit est disponible sur le store »\n";
foreach ($changes as $c) echo "  ✔ $c\n";
if ($changes) echo "\n";
$onoff = fn(bool $b) => $b ? 'ALLUMÉ' : 'éteint';
echo "  Android (Google Play) : " . $onoff((bool)$db['android']) . "\n";
echo "  iPhone (App Store)    : " . $onoff((bool)$db['ios']) . ($db['ios_id'] !== '' ? "  (id {$db['ios_id']})" : '  (aucun identifiant App Store enregistré)') . "\n";
echo "  Source en base        : " . ($db['source'] === 'base' ? 'assokit_reglages' : 'aucun réglage enregistré (valeurs par défaut)') . "\n";
echo "  Fichier des pages     : " . str_replace(__DIR__ . '/', '', AK_STORES_STATE_FILE) . ' — '
    . ($file_note !== '' ? $file_note : (is_array($file) ? ($in_sync ? 'à jour' : 'DIFFÉRENT de la base (relancez une commande --…-on/off)') : 'absent (valeurs par défaut : Android allumé, iPhone éteint)')) . "\n";
echo "  Ce que voient les pages : Android " . $onoff((bool)$eff['android']) . ", iPhone " . $onoff((bool)$eff['ios']) . "\n";
echo "  Lien Google Play (écran)   : " . ak_stores_play_url('ecran-choix') . "\n";
echo "  Lien Google Play (bandeau) : " . ak_stores_play_url('bandeau') . "\n";
if ($db['ios_id'] !== '') echo "  Lien App Store             : " . ak_stores_appstore_url($db['ios_id']) . "\n";

// Compteurs
$rows = [];
try {
    $st = $pdo->query("SELECT cle, valeur FROM assokit_reglages WHERE cle LIKE 'appstore\\_%'");
    foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $rows[$r[0]] = (int)$r[1];
} catch (Throwable $e) {}
$month = date('Ym');
$labels = [
    'ecran_affiche'       => 'Écran de choix affiché',
    'ecran_telecharger'   => '« Télécharger » (écran)',
    'ecran_continuer'     => '« Continuer sur le site »',
    'bandeau_telecharger' => '« Télécharger » (bandeau)',
    'bandeau_fermer'      => 'Bandeau refermé',
];
echo "\nClics mesurés (sans donnée personnelle) — total / ce mois-ci (" . substr($month, 4, 2) . '/' . substr($month, 0, 4) . ")\n";
foreach (['android' => 'Android', 'ios' => 'iPhone'] as $p => $pl) {
    $any = false;
    foreach ($labels as $k => $l) {
        if (isset($rows["appstore_n_{$p}_{$k}"])) { $any = true; break; }
    }
    if (!$any && $p === 'ios' && !$db['ios']) continue;
    echo "  $pl\n";
    foreach ($labels as $k => $l) {
        $t = $rows["appstore_n_{$p}_{$k}"] ?? 0;
        $mm = $rows["appstore_m{$month}_{$p}_{$k}"] ?? 0;
        echo '    ' . $l . str_repeat(' ', max(1, 30 - mb_strlen($l, 'UTF-8'))) . str_pad((string)$t, 8, ' ', STR_PAD_LEFT) . ' / ' . $mm . "\n";
    }
    $aff = $rows["appstore_n_{$p}_ecran_affiche"] ?? 0;
    $tel = ($rows["appstore_n_{$p}_ecran_telecharger"] ?? 0);
    if ($aff > 0) echo '    Part de « Télécharger » à l’écran de choix : ' . round(100 * $tel / $aff) . " %\n";
}
echo "\nLes installations réelles se lisent dans la Play Console (Statistiques › Acquisition, provenance « assokit.fr »).\n";
exit($file_note !== '' && strpos($file_note, 'IMPOSSIBLE') !== false ? 1 : 0);
