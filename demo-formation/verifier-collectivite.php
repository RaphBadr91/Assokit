<?php
/**
 * demo-formation/verifier-collectivite.php — Contrôle du compte de démonstration de la collectivité.
 * ------------------------------------------------------------------
 * Usage, en SSH, depuis ~/public_html :
 *
 *     /usr/local/bin/php demo-formation/verifier-collectivite.php
 *
 * Lecture seule. Vérifie que collectivite@demo-f.assokit.fr s'ouvre (mot de passe de la démo,
 * compte actif, sans 2FA, e-mail vérifié, conditions acceptées) et que son espace n'est pas vide
 * (collectivité « Ville de Démoville » active, DEMO F et les associations fictives suivies).
 * Code de sortie 1 au moindre problème. Le compte est créé par 60-collectivite.php, rejoué
 * chaque nuit avec le reste de la démo (seed-demo-formation.php).
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI uniquement.\n");
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/run.php';
require_once __DIR__ . '/60-collectivite.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "PDO indisponible (config.php).\n");
    exit(1);
}
DF::$pdo = $pdo;
DF::reset_caches();

$email = DFC_LOCAL . '@' . DF_DOMAINE;
$p = dfc_controle();
echo 'Compte collectivité : ', $email, "\n";
if (!$p) {
    $c = $pdo->prepare("SELECT po.id, po.name, po.type, po.status FROM users u JOIN parent_orgs po ON po.id = u.parent_org_id WHERE u.email = ?");
    $c->execute([$email]);
    $po = $c->fetch(PDO::FETCH_ASSOC);
    echo "  collectivité : {$po['name']} (#{$po['id']}, {$po['type']}, {$po['status']})\n";
    $q = $pdo->prepare("SELECT o.name, (SELECT COUNT(*) FROM users u WHERE u.org_id = o.id AND u.deleted_at IS NULL) AS n
                          FROM organizations o WHERE o.parent_org_id = ? AND o.deleted_at IS NULL ORDER BY o.name");
    $q->execute([(int)$po['id']]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) echo sprintf("  suit : %-45s %4d comptes et adhérents\n", $o['name'], $o['n']);
    echo "Compte opérationnel (mot de passe commun de la démo).\n";
    exit(0);
}
echo "À CORRIGER\n";
foreach ($p as $x) echo "  - $x\n";
exit(1);
