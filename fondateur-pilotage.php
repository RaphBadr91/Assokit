<?php
/**
 * fondateur-pilotage.php
 * --------------------------------------------------------------
 * Page-hub "Pilotage Fondateur" : regroupe tous les outils Fondateur
 * sous forme de cartes cliquables (au lieu d'un long menu déroulant).
 * Accès réservé au Fondateur.
 * --------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
require_once __DIR__ . '/superadmin-layout.php';
require_once __DIR__ . '/sa-permissions.php';
require_login();
$user = sa_require_super_admin();
$ctx = sa_get_permissions_context();

if (empty($ctx['is_founder'])) {
    http_response_code(403);
    sa_render_head('Accès refusé');
    sa_render_sidebar('fondateur-pilotage');
    echo '<div style="max-width:560px;margin:50px auto;text-align:center;padding:34px;background:var(--sa-bg-2);border:1px solid var(--sa-border);border-radius:16px;">';
    echo '<div style="font-size:44px;margin-bottom:12px;">🏗️</div>';
    echo '<h1 style="font-size:20px;margin:0 0 10px;">Réservé au Fondateur</h1>';
    echo '<p style="color:var(--sa-ink-3);font-size:14px;">Cette section de pilotage est accessible uniquement au Fondateur de la plateforme.</p>';
    echo '<a href="/super-admin" class="sa-btn sa-btn-ghost" style="margin-top:16px;">← Retour au dashboard</a>';
    echo '</div>';
    sa_render_foot();
    exit;
}

// Groupes de cartes
$groups = [
    [
        'label' => 'Plateforme',
        'accent' => '#FCD34D',
        'items' => [
            ['ic' => '🏛️', 'title' => 'Associations',        'desc' => 'Gérer toutes les organisations',        'url' => '/super-admin/associations'],
            ['ic' => '💳', 'title' => 'Abonnements',         'desc' => 'Factures, paiements, impayés',          'url' => '/super-admin/abonnements'],
            ['ic' => '💬', 'title' => 'Support',             'desc' => 'Tickets et demandes des assos',         'url' => '/super-admin/support'],
            ['ic' => '📊', 'title' => 'Stats approfondies',  'desc' => 'Emails, SMS, usage de la plateforme',   'url' => '/super-admin/stats'],
            ['ic' => '👑', 'title' => 'Super admins',        'desc' => 'Créer, gérer et supprimer les SA',      'url' => '/super-admin/super-admins'],
        ],
    ],
    [
        'label' => 'Monétisation',
        'accent' => '#34D399',
        'items' => [
            ['ic' => '💶', 'title' => 'Tarifs & TVA',     'desc' => 'Taux de TVA et tarifs de référence',       'url' => '/fondateur-pricing'],
            ['ic' => '💼', 'title' => 'Plans tarifaires',  'desc' => 'Formules, prix, quotas et options',        'url' => '/fondateur-plans'],
            ['ic' => '💳', 'title' => 'Config Stripe',     'desc' => 'Clés API et paiement en ligne',            'url' => '/fondateur-stripe-config'],
            ['ic' => '🌐', 'title' => 'Sites internet',    'desc' => 'Commandes, mise en ligne, suspension',     'url' => '/fondateur-sites'],
        ],
    ],
    [
        'label' => 'Croissance & acquisition',
        'accent' => '#A78BFA',
        'items' => [
            ['ic' => '🚀', 'title' => 'Prospection',           'desc' => 'Emailing rentrée · relances · suivi',        'url' => '/fondateur-prospection', 'tag' => 'EMAILING'],
            ['ic' => '📣', 'title' => 'Campagnes e-mail',      'desc' => 'Objet, message, pièce jointe · envoi par lots', 'url' => '/fondateur-campagnes', 'tag' => 'CAMPAGNE'],
            ['ic' => '📋', 'title' => 'Listes d\'adresses',     'desc' => 'Groupes de contacts · import Excel ou CSV',  'url' => '/fondateur-listes'],
            ['ic' => '🌱', 'title' => 'Créer un compte',       'desc' => 'Nouvelle organisation en création directe', 'url' => '/fondateur-create-organization'],
            ['ic' => '🏛️', 'title' => 'Collectivités & Mairies', 'desc' => 'Mairies, CAF, départements…',              'url' => '/super-admin-mairies', 'tag' => 'MULTI-ASSO'],
            ['ic' => '🌐', 'title' => 'Domaines',              'desc' => 'Sous-domaines et domaines personnalisés',   'url' => '/fondateur-domains'],
            ['ic' => '📇', 'title' => 'Cartes de visite QR',   'desc' => 'Fiches contact scannables · sans réimpression', 'url' => '/fondateur-cartes', 'tag' => 'QR CODE'],
            ['ic' => '✍️', 'title' => 'Blog SEO',              'desc' => 'Articles et référencement naturel',         'url' => '/admin-blog/', 'ext' => true],
        ],
    ],
    [
        'label' => 'Configuration plateforme',
        'accent' => '#60A5FA',
        'items' => [
            ['ic' => '⚙️', 'title' => 'Paramètres société', 'desc' => 'Infos légales, TVA, IBAN, logo Assokit', 'url' => '/fondateur-cockpit/societe', 'tag' => 'FONDATEUR'],
        ],
    ],
    [
        'label' => 'Supervision & sécurité',
        'accent' => '#F87171',
        'items' => [
            ['ic' => '📊', 'title' => 'Connexions et usage',  'desc' => 'Par association, par membre, minute par minute', 'url' => '/fondateur-connexions'],
            ['ic' => '🕵️', 'title' => 'Activité utilisateurs', 'desc' => 'Journal d\'activité de la plateforme',   'url' => '/fondateur-activity.php'],
            ['ic' => '🔐', 'title' => 'Journal d\'accès',      'desc' => 'Connexions et accès sensibles',          'url' => '/fondateur-cockpit/access-logs'],
            ['ic' => '🛡️', 'title' => 'Cockpit CRON',         'desc' => 'Relances, essais, renouvellements',       'url' => '/admin-cron-login', 'tag' => 'RÉAUTH 15 MIN'],
        ],
    ],
];

// Collectivités & Mairies : carte montrée seulement à qui peut ouvrir la page (même contrôle
// qu'elle : ak_require_mairie_manager), jamais un lien vers un refus.
require_once __DIR__ . '/includes-permissions.php';
if (is_file(__DIR__ . '/includes-mairie-channels.php')) require_once __DIR__ . '/includes-mairie-channels.php';
if (!(function_exists('ak_can_manage_mairies') ? ak_can_manage_mairies($user) : is_platform_admin($user))) {
    foreach ($groups as &$g) {
        $g['items'] = array_values(array_filter($g['items'], fn($it) => $it['url'] !== '/super-admin-mairies'));
    }
    unset($g);
}

// Sites internet : pastille « N À PRÉPARER » (option payée, site encore en préparation) quand il y en a
if (!function_exists('ak_site_mrr_summary') && is_file(__DIR__ . '/site-billing-helpers.php')) require_once __DIR__ . '/site-billing-helpers.php';
try {
    $fp_sites_todo = function_exists('ak_site_mrr_summary') ? (int) (ak_site_mrr_summary($pdo)['to_prepare'] ?? 0) : 0;
} catch (Throwable $e) { $fp_sites_todo = 0; }
if ($fp_sites_todo > 0) {
    foreach ($groups as &$g) {
        foreach ($g['items'] as &$it) if ($it['url'] === '/fondateur-sites') $it['tag'] = $fp_sites_todo . ' À PRÉPARER';
        unset($it);
    }
    unset($g);
}

sa_render_head('Pilotage Fondateur');
sa_render_sidebar('fondateur-pilotage');
?>

<style>
.fp-head { display:flex; align-items:flex-end; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:26px; }
.fp-title { font-size:28px; font-weight:800; letter-spacing:-0.03em; display:flex; align-items:center; gap:12px; margin:0; }
.fp-seal { font-size:11.5px; font-weight:800; letter-spacing:.05em; padding:5px 12px; border-radius:999px; background:linear-gradient(135deg,#FCD34D,#F59E0B); color:#3A2A08; box-shadow:0 8px 18px -6px rgba(245,158,11,.55); }
.fp-sub { color:var(--sa-ink-3); font-size:13.5px; margin-top:8px; }

.fp-group { margin-bottom:26px; }
.fp-group-label { font-size:11px; font-weight:800; letter-spacing:.08em; text-transform:uppercase; color:var(--sa-ink-4); display:flex; align-items:center; gap:9px; margin:0 0 12px; }
.fp-group-label::before { content:""; width:9px; height:9px; border-radius:3px; background:var(--fp-accent,#FCD34D); box-shadow:0 0 0 4px color-mix(in srgb, var(--fp-accent,#FCD34D) 18%, transparent); }

.fp-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:14px; }
.fp-card {
    display:flex; align-items:center; gap:14px; padding:18px 18px; border-radius:16px;
    background: linear-gradient(180deg, rgba(255,255,255,.03), rgba(255,255,255,0) 60%), var(--sa-bg-2);
    border:1px solid rgba(255,255,255,.09); text-decoration:none;
    box-shadow:0 1px 2px rgba(0,0,0,.3), 0 20px 44px -24px rgba(0,0,0,.75);
    transition:transform .14s ease, border-color .14s ease;
    position:relative; overflow:hidden;
}
.fp-card::before { content:""; position:absolute; inset:0 0 auto 0; height:3px; background:var(--fp-accent,#FCD34D); opacity:.85; }
.fp-card:hover { transform:translateY(-3px); border-color:color-mix(in srgb, var(--fp-accent,#FCD34D) 55%, transparent); }
.fp-card-ic { width:46px; height:46px; flex:none; border-radius:13px; display:grid; place-items:center; font-size:22px; background:color-mix(in srgb, var(--fp-accent,#FCD34D) 14%, var(--sa-bg-3)); }
.fp-card-b { flex:1; min-width:0; }
.fp-card-t { font-size:15px; font-weight:700; color:var(--sa-ink); letter-spacing:-0.01em; display:flex; align-items:center; gap:6px; }
.fp-card-t .ext { font-size:11px; opacity:.5; }
.fp-card-d { font-size:12.5px; color:var(--sa-ink-3); margin-top:3px; line-height:1.4; }
.fp-card-go { flex:none; color:var(--sa-ink-4); font-size:16px; transition:transform .14s ease, color .14s ease; }
.fp-card:hover .fp-card-go { transform:translateX(3px); color:var(--sa-ink-2); }
.fp-card-tag { position:absolute; top:10px; right:12px; font-size:9px; font-weight:800; letter-spacing:.04em; padding:2px 7px; border-radius:5px; background:color-mix(in srgb, var(--fp-accent,#FCD34D) 18%, var(--sa-bg-3)); color:var(--fp-accent,#FCD34D); }

@media (max-width:560px){ .fp-grid{ grid-template-columns:1fr; } }
</style>

<div class="fp-head">
    <div>
        <h1 class="fp-title">⭐ Pilotage Fondateur <span class="fp-seal">🏗️ FONDATEUR</span></h1>
        <div class="fp-sub">Tous vos outils de pilotage de la plateforme, regroupés au même endroit.</div>
    </div>
    <a href="/super-admin" class="sa-btn sa-btn-ghost sa-btn-sm">← Dashboard</a>
</div>

<?php foreach ($groups as $g): ?>
<div class="fp-group" style="--fp-accent:<?= h($g['accent']) ?>;">
    <div class="fp-group-label"><?= h($g['label']) ?></div>
    <div class="fp-grid">
        <?php foreach ($g['items'] as $it): ?>
        <a href="<?= h($it['url']) ?>" class="fp-card"<?= !empty($it['ext']) ? ' target="_blank" rel="noopener"' : '' ?>>
            <?php if (!empty($it['tag'])): ?><span class="fp-card-tag"><?= h($it['tag']) ?></span><?php endif; ?>
            <div class="fp-card-ic"><?= $it['ic'] ?></div>
            <div class="fp-card-b">
                <div class="fp-card-t"><?= h($it['title']) ?><?= !empty($it['ext']) ? ' <span class="ext">↗</span>' : '' ?></div>
                <div class="fp-card-d"><?= h($it['desc']) ?></div>
            </div>
            <div class="fp-card-go">→</div>
        </a>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<?php sa_render_foot(); ?>
