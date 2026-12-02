<?php
/**
 * plan-upsell.php — Fonctions « grisées » de la grille tarifaire (upsell sur le site)
 * ------------------------------------------------------------------
 * Une fonction non incluse dans la formule reste VISIBLE, grisée, avec une pastille (« 🔒 Pro »,
 * « 🔒 Équipe ») ; un clic ouvre une fenêtre unique (<dialog id="akUpsellDialog">, émise par
 * render_foot) qui dit quelle formule l'inclut, à quel prix (lu en base) et, pour un
 * administrateur, propose « Passer à <Formule> ». Le serveur reste la seule vérité : les pages
 * verrou (akc_lock_page), les refus JSON (akc_deny_json) et les tests akc_has ne changent pas ;
 * sans JavaScript, un lien grisé mène à la page verrou du serveur.
 *
 * Chargé à la fin de plan-controls.php. Fichier sans effet de bord (ni session, ni config).
 *
 *   akc_upsell($pdo, $org, $feature)              état complet (verrou, essai, formule, prix, textes)
 *   akc_lock_attrs($pdo, $org, $feature, $title)  ' data-ak-lock="feature_x" aria-disabled="true"' ou ''
 *   akc_lock_pill($pdo, $org, $feature)           pastille HTML ou ''
 *   akc_upsell_register($pdo, $org, $feature, $title)  inscrit la fonction dans la fenêtre de la page
 *   akc_upsell_footer()                           <dialog> + configuration + script ('' si rien d'inscrit)
 *   akc_upsell_limit($pdo, $org, $limit_col)      formule supérieure pour un plafond (membres, gestionnaires…)
 *
 * Rien n'est grisé ni affiché : grille pas en service (akc_grille_live), pas d'association,
 * compte plateforme hors incarnation (akc_has laisse passer). Dans l'appli et pour le compte
 * d'examen (ak_billing_hidden) : « Non incluse dans votre formule », sans nom de formule, sans
 * prix, sans bouton (règle Apple 3.1.1). Jamais la classe ak-upsell ni l'attribut data-upsell
 * sur un élément verrouillé : l'appli les masque (APP_ONLY_CSS).
 * Administrateur d'une association en essai dont l'abonnement peut être activé avec le premier
 * prélèvement à la fin de l'essai (ak_trial_activation_offer, mode « setup ») : la fenêtre ajoute
 * sous son bouton « 0 € aujourd’hui · fonction ouverte dès le JJ/MM, à la fin de votre essai »
 * (masquée sans bouton) : la carte enregistrée n'ouvre la formule choisie qu'au premier prélèvement.
 * ------------------------------------------------------------------
 */

if (!function_exists('akc_upsell')) {

/** Libellés courts avec article, pour le titre « Débloquez <libellé> avec <Formule> ». */
function akc_upsell_short_labels(): array
{
    return [
        'feature_advanced_stats'     => 'les prévisions et l’analytique illimitée',
        'feature_recurring_invoices' => 'les factures récurrentes et relances automatiques',
        'feature_signature_quotes'   => 'la signature des devis en ligne',
        'feature_ai_assistant'       => 'l’assistant IA',
        'feature_mail_inbox'         => 'la boîte mail intégrée',
        'feature_mail_ai_sort'       => 'le tri IA de la boîte mail',
        'feature_ai_daily_all'       => 'les priorités IA pour chaque membre',
        'feature_anomalies'          => 'la détection des anomalies',
        'feature_team_planning'      => 'le planning d’équipe',
        'feature_prospection'        => 'la prospection partagée',
        'feature_activity_log'       => 'le journal d’activité',
        'feature_shared_inbox'       => 'la boîte mail partagée',
        'feature_treasurer_digest'   => 'le point du lundi du trésorier',
        'feature_email_diffusion'    => 'les envois groupés d’e-mails',
    ];
}

/** Rôle de l'utilisateur connecté (compte incarné pendant une incarnation). */
function akc_upsell_role(): string
{
    $u = function_exists('current_user') ? (current_user() ?: []) : [];
    return (string)($u['role'] ?? ($_SESSION['role'] ?? ''));
}

/** Prix mensuel HT lu en base : « 21,99 € HT/mois ». */
function akc_upsell_price_label(?int $cents): string
{
    if ($cents === null || $cents <= 0) return '';
    if (!function_exists('ak_price_eur') && is_file(__DIR__ . '/includes-pricing.php')) {
        try { require_once __DIR__ . '/includes-pricing.php'; } catch (Throwable $e) {}
    }
    $eur = function_exists('ak_price_eur') ? ak_price_eur($cents)
         : number_format($cents / 100, 2, ',', "\u{00A0}") . "\u{00A0}€";
    return $eur . ' HT/mois';
}

/**
 * État « upsell » d'une fonction pour l'association de la session.
 * @return array{locked:bool, trial_included:bool, feature:string, title:string, required_slug:string,
 *   required_label:string, price_label:string, can_upgrade:bool, hidden:bool, cta_url:string,
 *   heading:string, message:string, pill:string}
 */
function akc_upsell(PDO $pdo, int $org_id, string $feature): array
{
    static $cache = [];
    $col = function_exists('ak_plan_feature_col') ? ak_plan_feature_col($feature) : null;
    if ($col === null) {
        $f = strtolower(trim($feature));
        $col = preg_match('/^(feature_)?[a-z0-9_]+$/', $f) ? (strncmp($f, 'feature_', 8) === 0 ? $f : 'feature_' . $f) : '';
    }
    $out = ['locked' => false, 'trial_included' => false, 'feature' => (string)$col, 'title' => '',
            'required_slug' => '', 'required_label' => '', 'price_label' => '', 'can_upgrade' => false,
            'hidden' => false, 'cta_url' => '', 'heading' => '', 'message' => '', 'pill' => ''];
    if ($col === '' || $org_id <= 0) return $out;
    $hidden = function_exists('ak_billing_hidden') && ak_billing_hidden();
    $role = akc_upsell_role();
    $key = $org_id . '|' . $col . '|' . ($hidden ? 1 : 0) . '|' . $role;
    if (isset($cache[$key])) return $cache[$key];
    try {
        // Grille pas en service, compte plateforme hors incarnation, fondations absentes : rien
        if (!akc_load() || !akc_grille_live($pdo) || akc_is_platform()) return $cache[$key] = $out;
        $labels = akc_upsell_short_labels();
        $title = $labels[$col] ?? (function_exists('ak_plan_feature_label') ? mb_strtolower(ak_plan_feature_label($col), 'UTF-8') : 'cette fonction');
        $out['title'] = $title;
        $out['hidden'] = $hidden;
        $has = akc_has($pdo, $org_id, $col);
        if ($has) {
            // Essai Pro : fonction ouverte pendant l'essai mais absente d'Essentiel → pastille d'information
            $cur = function_exists('ak_get_current_plan') ? ak_get_current_plan($pdo, $org_id) : null;
            $in_trial = $cur && ((string)($cur['slug'] ?? '') === 'pro-essai' || !empty($cur['is_trial']));
            if (!$in_trial || $hidden) return $cache[$key] = $out;
            $ess = function_exists('ak_plan_by_slug') ? ak_plan_by_slug($pdo, 'ak-essentiel') : null;
            if (empty($cur[$col]) || !$ess || !array_key_exists($col, $ess) || !empty($ess[$col])) return $cache[$key] = $out;
            $out['trial_included'] = true;
        } else {
            $out['locked'] = true;
        }

        if ($hidden) {
            // Appli, compte d'examen : ni formule, ni prix, ni bouton
            $out['heading'] = 'Non incluse dans votre formule';
            $out['message'] = 'Cette fonction n’est pas incluse dans votre formule.';
            $out['pill'] = '🔒';
            return $cache[$key] = $out;
        }

        $row = function_exists('ak_plan_required_row') ? ak_plan_required_row($pdo, $col) : null;
        if ($row) {
            $out['required_slug'] = (string)$row['slug'];
            $out['required_label'] = (string)$row['label'];
        } else {
            $sm = function_exists('ak_plan_by_slug') ? ak_plan_by_slug($pdo, 'sur-mesure') : null;
            $out['required_slug'] = 'sur-mesure';
            $out['required_label'] = $sm && function_exists('ak_plan_display_name') ? ak_plan_display_name($sm) : 'Sur-mesure';
        }
        $label = $out['required_label'];
        $sellable = $row && !empty($row['sellable']) && $row['price_cents'] !== null;
        $out['pill'] = $label;
        $out['heading'] = 'Débloquez ' . $title . ' avec ' . $label;
        if ($sellable) {
            $out['price_label'] = akc_upsell_price_label((int)$row['price_cents']);
            $out['can_upgrade'] = $role === 'admin';
            if ($out['can_upgrade']) {
                $out['cta_url'] = '/mon-asso-plan?plan=' . rawurlencode($out['required_slug']) . '#formules';
                $out['message'] = 'Passez à la formule ' . $label
                    . ($out['price_label'] !== '' ? ' (' . $out['price_label'] . ')' : '')
                    . ' pour profiter de cette option.';
            } else {
                $out['message'] = 'Demandez à l’administrateur de votre structure de passer à ' . $label . '.';
            }
        } elseif ($row && !empty($row['pending'])) {
            $out['message'] = 'La formule ' . $label . ' sera disponible à la souscription très prochainement.';
        } else {
            $out['message'] = 'Cette fonction fait partie de la formule ' . $label . ' : contactez-nous.';
        }
    } catch (Throwable $e) {
        error_log('[akc_upsell] ' . get_class($e));
        $out = array_merge($out, ['locked' => false, 'trial_included' => false, 'pill' => '', 'cta_url' => '', 'can_upgrade' => false]);
    }
    return $cache[$key] = $out;
}

/**
 * Registre de la page : fonctions verrouillées présentes à l'écran (configuration de la fenêtre).
 * $col + $cfg : ajout (la première inscription d'une fonction fait foi). Renvoie le registre.
 */
function akc_upsell_registry(?string $col = null, ?array $cfg = null): array
{
    static $reg = [];
    if ($col !== null && $cfg !== null && !isset($reg[$col])) $reg[$col] = $cfg;
    return $reg;
}

/** Inscrit une fonction verrouillée dans la fenêtre de la page (rien si elle n'est pas verrouillée). */
function akc_upsell_register(PDO $pdo, int $org_id, string $feature, string $title = ''): void
{
    $u = akc_upsell($pdo, $org_id, $feature);
    if (empty($u['locked'])) return;
    $heading = $u['heading'];
    if (trim($title) !== '' && !$u['hidden'] && $u['required_label'] !== '') {
        $heading = 'Débloquez ' . trim($title) . ' avec ' . $u['required_label'];
    }
    $cfg = [
        // Appli : seuls le titre et le message neutres servent (aucun libellé de fonction ni formule)
        'title'     => $u['hidden'] ? '' : (trim($title) !== '' ? trim($title) : $u['title']),
        'heading'   => $heading,
        'message'   => $u['message'],
        'cta'       => $u['can_upgrade'] ? $u['cta_url'] : '',
        'cta_label' => $u['can_upgrade'] && $u['cta_url'] !== '' ? 'Passer à ' . $u['required_label'] : '',
    ];
    // Nom de la formule (titre d'un élément qui porte data-ak-lock-title) : jamais dans l'appli
    if (!$u['hidden'] && $u['required_label'] !== '') $cfg['plan'] = $u['required_label'];
    akc_upsell_registry($u['feature'], $cfg);
}

/**
 * Attributs d'un élément verrouillé : ' data-ak-lock="feature_x" aria-disabled="true"'
 * (+ data-ak-lock-title), '' si la fonction est incluse. Inscrit la fonction dans la fenêtre.
 */
function akc_lock_attrs(PDO $pdo, int $org_id, string $feature, string $title = ''): string
{
    $u = akc_upsell($pdo, $org_id, $feature);
    if (empty($u['locked'])) return '';
    akc_upsell_register($pdo, $org_id, $feature, $title);
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return ' data-ak-lock="' . $e($u['feature']) . '" aria-disabled="true"'
         . (trim($title) !== '' ? ' data-ak-lock-title="' . $e(trim($title)) . '"' : '');
}

/**
 * Pastille : « 🔒 Pro » / « 🔒 Équipe » (verrou), « Pro » (information pendant l'essai Pro),
 * « 🔒 » seul dans l'appli. '' sinon.
 */
function akc_lock_pill(PDO $pdo, int $org_id, string $feature): string
{
    $u = akc_upsell($pdo, $org_id, $feature);
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (!empty($u['locked'])) {
        if ($u['hidden']) {
            return '<span class="ak-plan-pill ak-plan-pill--neutral" title="Non incluse dans votre formule">🔒</span>';
        }
        return '<span class="ak-plan-pill ak-plan-pill--lock" title="' . $e('Incluse avec la formule ' . $u['pill']) . '">🔒 ' . $e($u['pill']) . '</span>';
    }
    if (!empty($u['trial_included']) && !$u['hidden'] && $u['pill'] !== '') {
        return '<span class="ak-plan-pill ak-plan-pill--info" title="' . $e('Fonction de la formule ' . $u['pill']) . '">' . $e($u['pill']) . '</span>';
    }
    return '';
}

/**
 * « 0 € aujourd’hui · fonction ouverte dès le JJ/MM, à la fin de votre essai » pour la fenêtre : administrateur, hors appli, association
 * de la session en essai sans abonnement souscrit, offre d'activation en mode setup (trial-activation-helpers.php).
 * '' sinon (fichier absent compris).
 */
function akc_upsell_setup_note(): string
{
    try {
        if ((function_exists('ak_billing_hidden') && ak_billing_hidden()) || akc_upsell_role() !== 'admin') return '';
        $pdo = (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) ? $GLOBALS['pdo'] : null;
        $u = function_exists('current_user') ? (current_user() ?: []) : [];
        $org_id = (int)($u['org_id'] ?? 0);
        if (!$pdo || $org_id <= 0) return '';
        if (!function_exists('ak_trial_activation_offer') && is_file(__DIR__ . '/trial-activation-helpers.php')) require_once __DIR__ . '/trial-activation-helpers.php';
        if (!function_exists('ak_trial_activation_offer')) return '';
        $o = ak_trial_activation_offer($pdo, $org_id);
        if (empty($o['show']) || ($o['mode'] ?? '') !== 'setup' || ($o['state'] ?? '') !== 'trial' || empty($o['first_charge_ts'])) return '';
        // La fonction verrouillée s'ouvre au premier prélèvement, pas à l'enregistrement de la carte : on le dit
        return '0 € aujourd’hui · fonction ouverte dès le ' . date('d/m', (int)$o['first_charge_ts']) . ', à la fin de votre essai';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Fenêtre unique de la page (appelée par render_foot) : <dialog>, configuration et script.
 * '' si aucune fonction verrouillée n'a été inscrite, ou si elle a déjà été émise.
 */
function akc_upsell_footer(): string
{
    static $done = false;
    $reg = akc_upsell_registry();
    if ($done || !$reg) return '';
    $done = true;
    $hidden = function_exists('ak_billing_hidden') && ak_billing_hidden();
    $cfg = ['admin' => akc_upsell_role() === 'admin' && !$hidden, 'hidden' => $hidden, 'features' => $reg];
    $json = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    if ($json === false) return '';
    $v = @filemtime(__DIR__ . '/assets/ak-upsell.js') ?: 1;
    $setup = akc_upsell_setup_note();
    // Sous le bouton (dernier de la ligne) ; masquée quand la fenêtre n'a pas de bouton (#akUpsellCta[hidden])
    $setup_html = $setup === '' ? '' : '<p class="ak-lock-dialog__setup" style="order:3;flex-basis:100%;margin:2px 0 0;text-align:center;font-size:13px;font-weight:600;color:#047857;">'
        . htmlspecialchars($setup, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
        . '<style>#akUpsellCta[hidden]+.ak-lock-dialog__setup{display:none!important;}</style>';
    return "\n" . '<dialog id="akUpsellDialog" class="ak-lock-dialog" aria-labelledby="akUpsellTitle" aria-describedby="akUpsellText">'
         . '<div class="ak-lock-dialog__box">'
         . '<div class="ak-lock-dialog__icon" aria-hidden="true">🔒</div>'
         . '<h2 id="akUpsellTitle" class="ak-lock-dialog__title"></h2>'
         . '<p id="akUpsellText" class="ak-lock-dialog__text"></p>'
         . '<div class="ak-lock-dialog__actions">'
         . '<a id="akUpsellCta" class="btn btn-primary" hidden></a>'
         . $setup_html
         . '<button type="button" id="akUpsellClose" class="btn btn-ghost">Fermer</button>'
         . '</div></div></dialog>' . "\n"
         . '<script>window.AK_UPSELL=' . $json . ';</script>' . "\n"
         . '<script src="/assets/ak-upsell.js?v=' . (int)$v . '"></script>' . "\n";
}

/**
 * Plafond atteint (membres, gestionnaires, comptes) : formule vendable la moins chère, à la grille,
 * dont la limite $limit_col est plus haute que celle de la formule courante, ou illimitée.
 * Administrateur seulement (can_upgrade), jamais dans l'appli ni sans la grille.
 * @return array{slug:string, label:string, price_label:string, cta_url:string, can_upgrade:bool}
 */
function akc_upsell_limit(PDO $pdo, int $org_id, string $limit_col): array
{
    $out = ['slug' => '', 'label' => '', 'price_label' => '', 'cta_url' => '', 'can_upgrade' => false];
    if ($org_id <= 0 || !preg_match('/^limit_[a-z0-9_]+$/', $limit_col)) return $out;
    if (function_exists('ak_billing_hidden') && ak_billing_hidden()) return $out;
    try {
        if (!akc_load() || !akc_grille_live($pdo) || akc_is_platform()) return $out;
        if (!function_exists('ak_get_current_plan') || !function_exists('ak_plan_rows')) return $out;
        $cur = ak_get_current_plan($pdo, $org_id);
        if (!$cur || !array_key_exists($limit_col, $cur)) return $out;
        $cur_limit = $cur[$limit_col];
        if ($cur_limit === null || $cur_limit === '') return $out;   // déjà illimité
        $cur_limit = (int)$cur_limit;
        $v = defined('AK_GRID_VERSION') ? (int)AK_GRID_VERSION : 202611;
        $never = defined('AK_PLAN_NEVER_VISIBLE') && is_array(AK_PLAN_NEVER_VISIBLE) ? AK_PLAN_NEVER_VISIBLE : ['fondateur', 'pro-essai', 'demarrage'];
        foreach (ak_plan_rows($pdo) as $p) {
            $slug = (string)($p['slug'] ?? '');
            if (empty($p['is_visible']) || (int)($p['price_cents'] ?? 0) <= 0) continue;
            if (!empty($p['is_trial']) || !empty($p['is_custom_quote']) || $slug === 'sur-mesure' || in_array($slug, $never, true)) continue;
            if ((int)($p['grille_version'] ?? 0) < $v || $slug === (string)($cur['slug'] ?? '')) continue;
            if (!array_key_exists($limit_col, $p)) continue;
            $lim = $p[$limit_col];
            if ($lim !== null && $lim !== '' && (int)$lim <= $cur_limit) continue;
            $out['slug'] = $slug;
            $out['label'] = function_exists('ak_plan_display_name') ? ak_plan_display_name($p) : (string)($p['name'] ?? $slug);
            $out['price_label'] = akc_upsell_price_label((int)$p['price_cents']);
            $out['can_upgrade'] = akc_upsell_role() === 'admin';
            $out['cta_url'] = $out['can_upgrade'] ? '/mon-asso-plan?plan=' . rawurlencode($slug) . '#formules' : '';
            return $out;
        }
    } catch (Throwable $e) {
        error_log('[akc_upsell_limit] ' . get_class($e));
    }
    return ['slug' => '', 'label' => '', 'price_label' => '', 'cta_url' => '', 'can_upgrade' => false];
}

}
