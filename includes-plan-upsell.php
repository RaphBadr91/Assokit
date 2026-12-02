<?php
/**
 * includes-plan-upsell.php — Cartes d'incitation du tableau de bord (site uniquement).
 * --------------------------------------------------------------
 * ak_render_dashboard_upsell($pdo, $org_id, $role) est appelée par dashboard.php, dans le bloc
 * « MA FORMULE », juste après la carte ak_render_plan_usage_card. Elle émet AU PLUS :
 *   - UNE carte d'upsell de formule :
 *       · carte d'essai (« Il vous reste X jours d'essai Pro ») : grille en service, essai en cours,
 *         aucun abonnement souscrit pendant l'essai ; masquable 14 jours, réaffichée quand il reste
 *         3 jours ou moins (clé de masquage distincte) ;
 *       · OU carte « Votre essai est terminé : vos données vous attendent » (ADMINISTRATEUR, essai terminé
 *         sans formule) : ce qu'il garde (volumes réels) et « Réactiver mon abonnement » ; masquable 7 jours ;
 *       · OU carte « Ce que Pro vous apporterait » : grille en service, formule courante Essentiel ;
 *         masquable 30 jours ;
 *   - la carte de l'option « Site internet » (indépendante de la grille) :
 *       · pas de commande, option vendable : présentation et prix, ADMINISTRATEUR seulement,
 *         masquable 30 jours ;
 *       · commande existante : état de la commande et du site, SANS prix (administrateur et
 *         coordinateur), compacte, non masquable.
 *
 * Règles :
 *   - rien dans l'appli ni pour le compte d'examen (ak_billing_hidden : Apple 3.1.1), rien pour un
 *     compte plateforme hors incarnation (akc_is_platform ; en incarnation, le fondateur voit les
 *     cartes du client), rien pour un rôle qui n'est pas gestionnaire ;
 *   - prix LUS EN BASE (asso_plans, asso_options via ak_site_option_price) et montrés à
 *     l'administrateur seulement ; la date du premier prélèvement (« 0 € aujourd’hui · premier
 *     prélèvement le … ») n'est annoncée que si ak_trial_activation_offer (trial-activation-helpers.php,
 *     même calcul que la page de paiement) la donne en mode « setup » ; les autres rôles lisent
 *     « Demandez à l’administrateur de votre association d’activer l’abonnement. », sans prix ;
 *   - fonctions des autres chantiers (option site : site-helpers.php, site-billing-helpers.php,
 *     ak_site_option_price d'includes-pricing.php) appelées seulement si elles existent : sinon la
 *     carte correspondante n'est pas émise ;
 *   - masquage par navigateur (localStorage, try/catch) ; sans JavaScript, la carte reste affichée ;
 *   - toute erreur : carte non émise (jamais d'erreur visible).
 * Fichier sans effet de bord (ni session, ni config.php).
 * --------------------------------------------------------------
 */

if (!function_exists('ak_render_dashboard_upsell')) {

if (!function_exists('ak_get_current_plan') && is_file(__DIR__ . '/plan-helpers.php')) require_once __DIR__ . '/plan-helpers.php';
if (!function_exists('ak_price_eur') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';
// Offre d'activation de l'abonnement (« 0 € aujourd’hui », date du premier prélèvement, volumes gardés) : si absente, cartes d'avant
if (!function_exists('ak_trial_activation_offer') && is_file(__DIR__ . '/trial-activation-helpers.php')) require_once __DIR__ . '/trial-activation-helpers.php';

/** Échappement HTML de la maison. */
function ak_upsell_e($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Faut-il montrer une carte d'incitation à cet utilisateur ? Ni appli / compte d'examen, ni compte
 * plateforme hors incarnation, ni rôle autre que gestionnaire, ni association inconnue.
 */
function ak_upsell_viewer_ok(int $org_id, string $role): bool {
    if ($org_id <= 0) return false;
    if (function_exists('ak_billing_hidden') && ak_billing_hidden()) return false;
    $roles = function_exists('ak_manager_roles') ? ak_manager_roles() : ['admin', 'coordinator', 'referent'];
    if (!in_array($role, $roles, true)) return false;
    if (function_exists('akc_is_platform')) {
        if (akc_is_platform()) return false;
    } elseif (function_exists('current_user')) {
        $u = current_user() ?: [];
        if (!empty($u['is_super_admin']) || !empty($u['is_founder'])
            || in_array((string)($u['role'] ?? ''), ['super_admin', 'founder'], true)) return false;
    }
    return true;
}

/** Grille de novembre 2026 en service (akc_grille_live, sinon même lecture en ligne). */
function ak_upsell_grid_live(PDO $pdo): bool {
    if (function_exists('akc_grille_live')) return akc_grille_live($pdo);
    try {
        return (int)$pdo->query("SELECT COALESCE(MAX(grille_version), 0) FROM asso_plans")->fetchColumn() >= 202611;
    } catch (Throwable $e) {
        return false;
    }
}

/** Ligne asso_plans d'après son slug (cache de plan-helpers.php si disponible). */
function ak_upsell_plan_row(PDO $pdo, string $slug): ?array {
    if (function_exists('ak_plan_by_slug')) return ak_plan_by_slug($pdo, $slug);
    try {
        $q = $pdo->prepare("SELECT * FROM asso_plans WHERE slug = ? LIMIT 1");
        $q->execute([$slug]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** La ligne porte-t-elle sa version de la grille (prix de /tarifs) ? Colonne absente : non. */
function ak_upsell_row_at_grid(?array $p): bool {
    if (!$p || !array_key_exists('grille_version', $p)) return false;
    $v = defined('AK_GRID_VERSION') ? (int)AK_GRID_VERSION : 202611;
    return (int)($p['grille_version'] ?? 0) >= $v;
}

/**
 * Ligne de Pro servant à la comparaison : `assokit` à la grille, sinon `pro-essai` (mêmes fonctions,
 * ligne `assokit` encore à l'ancien prix pendant la transition). ['row' => ligne|null, 'pending' => bool,
 * 'label' => « Pro », 'price_cents' => int|null (seulement si Pro est vendable)].
 */
function ak_upsell_pro_info(PDO $pdo): array {
    $out = ['row' => null, 'pending' => false, 'label' => 'Pro', 'price_cents' => null];
    $pro = ak_upsell_plan_row($pdo, 'assokit');
    if ($pro && ak_upsell_row_at_grid($pro)) {
        $out['row'] = $pro;
        $sellable = function_exists('ak_pc_plan_is_sellable')
            ? ak_pc_plan_is_sellable($pro)
            : (!empty($pro['is_visible']) && (int)($pro['price_cents'] ?? 0) > 0 && empty($pro['is_trial'])
               && empty($pro['is_custom_quote']));
        if ($sellable) $out['price_cents'] = (int)$pro['price_cents'];
    } else {
        $out['row'] = ak_upsell_plan_row($pdo, 'pro-essai');
        $out['pending'] = true;
    }
    if ($pro) {
        $out['label'] = function_exists('ak_plan_label') ? ak_plan_label('assokit', $pro['name'] ?? null) : 'Pro';
    }
    return $out;
}

/** « 21,99 € HT/mois », ou '' si le prix n'est pas connu. */
function ak_upsell_month_label(?int $cents): string {
    if ($cents === null || $cents <= 0 || !function_exists('ak_price_eur')) return '';
    return ak_price_eur($cents) . "\u{00A0}HT/mois";
}

/**
 * Différence entre Pro (ligne `assokit`, ou `pro-essai` si Pro est en attente de la grille) et
 * Essentiel (ligne `ak-essentiel`), lue en base :
 *   'features' : libellés COMPLETS d'ak_plan_feature_keys des fonctions à 1 dans Pro et à 0 dans
 *                Essentiel (colonne absente d'un côté : ignorée ; domaine personnel jamais cité) ;
 *   'limits'   : « 500 membres au lieu de 20 », « 300 crédits IA par mois au lieu de 30 »…
 *                (limites plus hautes, ou sans plafond, dans Pro).
 * Jamais de valeur codée en dur : rien si une des deux lignes manque.
 */
function ak_upsell_pro_vs_essentiel(PDO $pdo): array {
    static $memo = [];
    $k = spl_object_id($pdo);
    if (isset($memo[$k])) return $memo[$k];
    $out = ['features' => [], 'limits' => []];
    $pro = ak_upsell_pro_info($pdo)['row'];
    $ess = ak_upsell_plan_row($pdo, 'ak-essentiel');
    if (!$pro || !$ess) return $memo[$k] = $out;

    $features = function_exists('ak_plan_feature_keys') ? ak_plan_feature_keys() : [];
    unset($features['feature_custom_domain']);
    foreach ($features as $col => $label) {
        if (!array_key_exists($col, $pro) || !array_key_exists($col, $ess)) continue;
        if (!empty($pro[$col]) && empty($ess[$col])) $out['features'][] = $label;
    }

    // Noms courts des volumes (« 500 membres ») ; une limite inconnue reprend le libellé d'ak_plan_limit_keys
    $nouns = [
        'limit_adherents'                 => 'membres',
        'limit_managers'                  => 'gestionnaires',
        'limit_users'                     => 'comptes utilisateurs',
        'limit_contacts'                  => 'contacts',
        'limit_invoices_total'            => 'factures',
        'limit_quotes_total'              => 'devis',
        'limit_ai_text_per_month'         => 'crédits IA par mois',
        'limit_ai_image_per_month'        => 'images IA par mois',
        'limit_emails_per_month'          => 'e-mails groupés par mois',
        'limit_mail_ai_batches_per_month' => 'lots de tri IA de la boîte mail par mois',
    ];
    $limits = function_exists('ak_plan_limit_keys') ? ak_plan_limit_keys() : [];
    $fmt = function ($n): string {
        return function_exists('ak_plan_fmt_int') ? ak_plan_fmt_int($n) : number_format((int)$n, 0, ',', "\u{00A0}");
    };
    foreach ($limits as $col => $label) {
        if (!array_key_exists($col, $pro) || !array_key_exists($col, $ess)) continue;
        $noun = $nouns[$col] ?? mb_strtolower((string)$label, 'UTF-8');
        $p = ($pro[$col] === null || $pro[$col] === '') ? null : (int)$pro[$col];   // null = sans plafond
        $e = ($ess[$col] === null || $ess[$col] === '') ? null : (int)$ess[$col];
        if ($e === null) continue;                    // Essentiel sans plafond : rien à gagner
        if ($p === null) {
            $out['limits'][] = ucfirst($noun) . ' sans plafond' . ($e > 0 ? ' au lieu de ' . $fmt($e) : '');
        } elseif ($p > $e) {
            $out['limits'][] = $fmt($p) . ' ' . $noun . ($e > 0 ? ' au lieu de ' . $fmt($e) : ' (non inclus avec Essentiel)');
        }
    }
    return $memo[$k] = $out;
}

/** Styles des cartes, émis une seule fois par page. */
function ak_upsell_cards_css(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<style>'
        . '.ak-upsell-card{position:relative;background:#fff;border:1px solid #E2E8F0;border-radius:14px;padding:16px 18px;margin-bottom:18px;color:#0F172A;}'
        . '.ak-upsell-card[hidden]{display:none!important;}'
        . '.ak-upsell-card--pro{background:linear-gradient(135deg,#F0FDF4 0%,#fff 70%);border-color:#A7F3D0;}'
        . '.ak-upsell-card--site{background:linear-gradient(135deg,#EFF6FF 0%,#fff 70%);border-color:#BFDBFE;}'
        . '.ak-upsell-card--compact{padding:12px 16px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;}'
        . '.ak-upsell-kicker{font-size:11px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:#64748B;}'
        . '.ak-upsell-title{font-size:16px;font-weight:700;margin:2px 0 8px;line-height:1.35;padding-right:70px;}'
        . '.ak-upsell-card--compact .ak-upsell-title{margin:0;padding:0;font-size:14px;}'
        . '.ak-upsell-lead{font-size:13px;color:#475569;margin:0 0 6px;line-height:1.5;}'
        . '.ak-upsell-list{list-style:none;padding:0;margin:0 0 10px;display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:3px 16px;font-size:12.5px;color:#334155;line-height:1.5;}'
        . '.ak-upsell-list li::before{content:"✓ ";color:#059669;font-weight:700;}'
        . '.ak-upsell-vol{font-size:12.5px;color:#334155;margin:0 0 10px;line-height:1.5;}'
        . '.ak-upsell-foot{display:flex;align-items:center;gap:10px 14px;flex-wrap:wrap;margin-top:6px;}'
        . '.ak-upsell-price{font-size:14px;font-weight:700;color:#047857;}'
        . '.ak-upsell-note{font-size:12.5px;color:#475569;line-height:1.5;}'
        . '.ak-upsell-btn{display:inline-flex;align-items:center;gap:6px;background:linear-gradient(180deg,#059669 0%,#047857 100%);color:#fff;padding:9px 16px;border-radius:9px;font-size:13px;font-weight:700;text-decoration:none;}'
        . '.ak-upsell-card--site .ak-upsell-btn{background:#1E40AF;}'
        . '.ak-upsell-card--site .ak-upsell-price{color:#1E40AF;}'
        . '.ak-upsell-link{font-size:13px;font-weight:600;color:#047857;text-decoration:none;white-space:nowrap;}'
        . '.ak-upsell-card--site .ak-upsell-link{color:#1E40AF;}'
        . '.ak-upsell-dismiss{position:absolute;top:10px;right:12px;background:none;border:0;color:#64748B;font-size:12px;font-weight:600;cursor:pointer;padding:4px 6px;border-radius:6px;}'
        . '.ak-upsell-dismiss:hover,.ak-upsell-dismiss:focus-visible{background:#F1F5F9;color:#0F172A;}'
        . '@media (max-width:480px){.ak-upsell-title{padding-right:0;margin-top:22px;}.ak-upsell-btn{width:100%;justify-content:center;}}'
        . '</style>';
}

/**
 * Script de masquage, émis une seule fois : masque chaque carte [data-ak-dismiss-key] dont le
 * masquage date de moins de data-ak-dismiss-days jours ; le bouton [data-ak-dismiss] enregistre la
 * date. localStorage inaccessible (navigation privée, stockage bloqué) : la carte reste affichée.
 */
function ak_upsell_cards_script(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<script>(function(){'
        . 'var DAY=86400000;'
        . 'function get(k){try{return window.localStorage.getItem(k);}catch(e){return null;}}'
        . 'function set(k,v){try{window.localStorage.setItem(k,v);}catch(e){}}'
        . 'var cards=document.querySelectorAll(".ak-upsell-card[data-ak-dismiss-key]");'
        . 'for(var i=0;i<cards.length;i++){var c=cards[i];var t=parseInt(get(c.getAttribute("data-ak-dismiss-key"))||"0",10);'
        . 'var d=parseInt(c.getAttribute("data-ak-dismiss-days")||"0",10);'
        . 'if(t>0&&d>0&&(Date.now()-t)<d*DAY){c.hidden=true;}}'
        . 'document.addEventListener("click",function(ev){var b=ev.target&&ev.target.closest?ev.target.closest("[data-ak-dismiss]"):null;'
        . 'if(!b)return;var c=b.closest(".ak-upsell-card[data-ak-dismiss-key]");if(!c)return;ev.preventDefault();'
        . 'set(c.getAttribute("data-ak-dismiss-key"),String(Date.now()));c.hidden=true;});'
        . '})();</script>';
}

/** Ouverture d'une carte masquable. */
function ak_upsell_card_open(string $card, string $mod, string $key, int $days): string {
    $attrs = ' data-ak-card="' . ak_upsell_e($card) . '"';
    if ($key !== '' && $days > 0) {
        $attrs .= ' data-ak-dismiss-key="' . ak_upsell_e($key) . '" data-ak-dismiss-days="' . (int)$days . '"';
    }
    $h = '<section class="ak-upsell ak-upsell-card ' . ak_upsell_e($mod) . '"' . $attrs . '>';
    if ($key !== '' && $days > 0) {
        $h .= '<button type="button" class="ak-upsell-dismiss" data-ak-dismiss aria-label="Masquer cette carte">Masquer</button>';
    }
    return $h;
}

/** Utilisateur courant (identifiant), pour les clés de masquage. */
function ak_upsell_user_id(): int {
    if (!function_exists('current_user')) return 0;
    $u = current_user() ?: [];
    return (int)($u['id'] ?? 0);
}

/** Liste « fonctions + volumes » commune aux deux cartes de formule. */
function ak_upsell_diff_html(array $diff, string $lead, string $vol_lead): string {
    $h = '';
    if ($diff['features']) {
        $h .= '<p class="ak-upsell-lead">' . ak_upsell_e($lead) . '</p><ul class="ak-upsell-list">';
        foreach ($diff['features'] as $f) $h .= '<li>' . ak_upsell_e($f) . '</li>';
        $h .= '</ul>';
    }
    if ($diff['limits']) {
        $h .= '<p class="ak-upsell-vol"><strong>' . ak_upsell_e($vol_lead) . '</strong> ' . ak_upsell_e(implode(' · ', $diff['limits'])) . '</p>';
    }
    return $h;
}

/** Pied des cartes de formule : prix et bouton (administrateur) ou phrase (autres rôles). */
function ak_upsell_pro_foot(PDO $pdo, string $role, string $btn_label): string {
    $pro = ak_upsell_pro_info($pdo);
    $label = $pro['label'] !== '' ? $pro['label'] : 'Pro';
    $h = '<div class="ak-upsell-foot">';
    if ($role !== 'admin') {
        $h .= '<span class="ak-upsell-note">Demandez à l’administrateur de votre structure de passer à ' . ak_upsell_e($label) . '.</span>';
    } elseif ($pro['price_cents'] !== null) {
        $h .= '<span class="ak-upsell-price">' . ak_upsell_e($label . ' : ' . ak_upsell_month_label($pro['price_cents'])) . '</span>'
            . '<a class="ak-upsell-btn" href="/mon-asso-plan?plan=assokit#formules">' . ak_upsell_e($btn_label) . '</a>';
    } else {
        // Pro pas encore vendable (transition de la grille) : ni prix, ni bouton vers Pro
        $h .= '<span class="ak-upsell-note">La formule ' . ak_upsell_e($label) . ' sera disponible à la souscription très prochainement.</span>'
            . '<a class="ak-upsell-link" href="/mon-asso-plan#formules">Voir les formules →</a>';
    }
    return $h . '</div>';
}

/** Phrase commune aux rôles qui ne paient pas (essai à activer). */
function ak_upsell_ask_admin(): string {
    return 'Demandez à l’administrateur de votre association d’activer l’abonnement.';
}

/**
 * Offre d'activation affichable (ak_trial_activation_offer, show et mode connus), sinon null :
 * fichier du lot absent, Stripe non prêt, formule non vendable… → les cartes gardent leur pied d'avant.
 */
function ak_upsell_activation_offer(PDO $pdo, int $org_id): ?array {
    if (!function_exists('ak_trial_activation_offer')) return null;
    try {
        $o = ak_trial_activation_offer($pdo, $org_id);
    } catch (Throwable $e) {
        return null;
    }
    if (empty($o['show']) || !in_array((string)($o['mode'] ?? ''), ['setup', 'payment'], true)) return null;
    return $o;
}

/** « Vous gardez vos 42 membres, 7 factures et 3 devis. » (volumes réels), '' si rien ou fonction absente. */
function ak_upsell_kept_sentence(PDO $pdo, int $org_id): string {
    if (!function_exists('ak_trial_kept_sentence')) return '';
    try {
        return (string)ak_trial_kept_sentence($pdo, $org_id);
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Pied de la carte d'essai quand l'abonnement peut être activé (administrateur) : prix lu en base,
 * « 0 € aujourd’hui · premier prélèvement le … » (mode setup seulement), bouton « Activer mon
 * abonnement » vers la page de paiement, volumes gardés et réassurance.
 */
function ak_upsell_activation_foot(PDO $pdo, int $org_id, array $o): string {
    $h = '';
    $kept = ak_upsell_kept_sentence($pdo, $org_id);
    if ($kept !== '') $h .= '<p class="ak-upsell-vol"><strong>' . ak_upsell_e($kept) . '</strong></p>';
    $h .= '<div class="ak-upsell-foot">';
    $price = trim((string)($o['plan_label'] ?? '') . ' : ' . (string)($o['price_label'] ?? ''), ' :');
    if ((string)($o['price_label'] ?? '') !== '') $h .= '<span class="ak-upsell-price">' . ak_upsell_e($price) . '</span>';
    if ($o['mode'] === 'setup' && (string)($o['first_charge_fr'] ?? '') !== '') {
        $h .= '<span class="ak-upsell-note"><strong>' . ak_upsell_e('0 € aujourd’hui') . '</strong> · '
            . ak_upsell_e('premier prélèvement le ' . $o['first_charge_fr']) . '</span>';
    }
    $h .= '<a class="ak-upsell-btn" href="' . ak_upsell_e((string)$o['url']) . '">Activer mon abonnement</a>';
    $h .= '</div><p class="ak-upsell-note" style="margin:8px 0 0;">'
        . ak_upsell_e('🔒 Paiement sécurisé par Stripe · Sans engagement · Annulable à tout moment') . '</p>';
    return $h;
}

/**
 * Carte d'essai : grille en service, essai en cours, aucun abonnement souscrit pendant l'essai.
 * '' sinon (ou si rien ne distingue Pro d'Essentiel en base).
 */
function ak_render_trial_upsell_card(PDO $pdo, int $org_id, string $role): string {
    try {
        if (!ak_upsell_viewer_ok($org_id, $role) || !ak_upsell_grid_live($pdo)) return '';
        if (!function_exists('ak_plan_trial_info')) return '';
        $ti = ak_plan_trial_info($pdo, $org_id);
        if (empty($ti['in_trial']) || !empty($ti['trial_subscribed'])) return '';
        $diff = ak_upsell_pro_vs_essentiel($pdo);
        if (!$diff['features'] && !$diff['limits']) return '';
        $pro_label = ak_upsell_pro_info($pdo)['label'];

        $d = $ti['days_left'] ?? null;
        if (!empty($ti['ends_today']) || ($d !== null && (int)$d <= 0)) {
            $title = 'C’est le dernier jour de votre essai ' . $pro_label;
            $d = 0;
        } elseif ($d !== null) {
            $d = (int)$d;
            $title = 'Il vous reste ' . $d . ' jour' . ($d > 1 ? 's' : '') . ' d’essai ' . $pro_label;
        } else {
            $title = 'Votre essai ' . $pro_label . ' est en cours';
        }
        // Masquable 14 jours ; dans les 3 derniers jours, nouvelle clé : la carte réapparaît
        $uid = ak_upsell_user_id();
        $last = $d !== null && $d <= 3;
        $key = 'ak_upsell_hide_trial_' . ($last ? 'last_' : '') . $org_id . '_' . $uid;

        $h = ak_upsell_card_open('trial', 'ak-upsell-card--pro', $key, 14);
        $h .= '<div class="ak-upsell-kicker">Votre essai</div>';
        $h .= '<div class="ak-upsell-title">' . ak_upsell_e($title) . '</div>';
        $h .= ak_upsell_diff_html($diff, 'Avec Essentiel, vous n’auriez plus :', 'Volumes de ' . $pro_label . ' :');
        $offer = $role === 'admin' ? ak_upsell_activation_offer($pdo, $org_id) : null;
        if ($offer) {
            $h .= ak_upsell_activation_foot($pdo, $org_id, $offer);
        } elseif ($role !== 'admin') {
            $h .= '<div class="ak-upsell-foot"><span class="ak-upsell-note">' . ak_upsell_e(ak_upsell_ask_admin()) . '</span></div>';
        } else {
            $h .= ak_upsell_pro_foot($pdo, $role, 'Passer à ' . $pro_label . ' dès maintenant');
        }
        return $h . '</section>';
    } catch (Throwable $e) {
        error_log('[ak_render_trial_upsell_card] org #' . $org_id . ' : ' . get_class($e));
        return '';
    }
}

/**
 * Carte de fin d'essai, ADMINISTRATEUR seulement : essai terminé sans formule (ak_plan_trial_info
 * trial_expired, ou Démarrage après un essai selon ak_trial_activation_offer). Ce qu'il garde (volumes
 * réels) et « Réactiver mon abonnement » vers le choix des formules. Masquable 7 jours. '' sinon.
 */
function ak_render_trial_ended_card(PDO $pdo, int $org_id, string $role): string {
    try {
        if (!ak_upsell_viewer_ok($org_id, $role) || $role !== 'admin') return '';
        if (!function_exists('ak_plan_trial_info')) return '';
        $ti = ak_plan_trial_info($pdo, $org_id);
        $ended = !empty($ti['trial_expired']);
        if (!$ended && empty($ti['in_trial']) && empty($ti['trial_paused']) && function_exists('ak_trial_activation_offer')) {
            $o = ak_trial_activation_offer($pdo, $org_id);
            $ended = ($o['state'] ?? '') === 'expired';
        }
        if (!$ended) return '';
        // « Réactivez en 2 minutes » seulement si la réactivation est vraiment possible (même règle que le bandeau) :
        // Stripe prêt, formule vendable, association ni suspendue ni refusée à la main (ak_stripe_payment_refusal)
        if (!function_exists('ak_trial_activation_offer')) return '';
        $o = ak_trial_activation_offer($pdo, $org_id);
        if (empty($o['show']) || ($o['state'] ?? '') !== 'expired') return '';
        $key = 'ak_upsell_hide_trial_ended_' . $org_id . '_' . ak_upsell_user_id();
        $h = ak_upsell_card_open('trial-ended', 'ak-upsell-card--pro', $key, 7);
        $h .= '<div class="ak-upsell-kicker">Votre essai</div>';
        $h .= '<div class="ak-upsell-title">Votre essai est terminé : vos données vous attendent</div>';
        $kept = ak_upsell_kept_sentence($pdo, $org_id);
        $h .= '<p class="ak-upsell-lead">' . ak_upsell_e(($kept !== '' ? $kept . ' ' : '') . 'Réactivez en 2 minutes et reprenez où vous en étiez.') . '</p>';
        $h .= '<div class="ak-upsell-foot"><a class="ak-upsell-btn" href="/mon-asso-plan#formules">Réactiver mon abonnement</a>'
            . '<span class="ak-upsell-note">' . ak_upsell_e('Paiement sécurisé par Stripe · Sans engagement') . '</span></div>';
        return $h . '</section>';
    } catch (Throwable $e) {
        error_log('[ak_render_trial_ended_card] org #' . $org_id . ' : ' . get_class($e));
        return '';
    }
}

/** Carte « Ce que Pro vous apporterait » : grille en service, formule courante Essentiel. */
function ak_render_essentiel_upsell_card(PDO $pdo, int $org_id, string $role): string {
    try {
        if (!ak_upsell_viewer_ok($org_id, $role) || !ak_upsell_grid_live($pdo)) return '';
        if (!function_exists('ak_get_current_plan')) return '';
        $cur = ak_get_current_plan($pdo, $org_id);
        if (!$cur || (string)($cur['slug'] ?? '') !== 'ak-essentiel' || !empty($cur['is_trial'])) return '';
        if (function_exists('ak_plan_trial_info')) {
            $ti = ak_plan_trial_info($pdo, $org_id);
            if (!empty($ti['in_trial']) || !empty($ti['cancel_scheduled'])) return '';
        }
        $diff = ak_upsell_pro_vs_essentiel($pdo);
        if (!$diff['features'] && !$diff['limits']) return '';
        $pro_label = ak_upsell_pro_info($pdo)['label'];

        $key = 'ak_upsell_hide_essentiel_' . $org_id . '_' . ak_upsell_user_id();
        $h = ak_upsell_card_open('essentiel', 'ak-upsell-card--pro', $key, 30);
        $h .= '<div class="ak-upsell-kicker">Votre formule</div>';
        $h .= '<div class="ak-upsell-title">Ce que ' . ak_upsell_e($pro_label) . ' vous apporterait</div>';
        $h .= ak_upsell_diff_html($diff, 'En plus de tout ce que comprend Essentiel :', 'Et plus de volume :');
        $h .= ak_upsell_pro_foot($pdo, $role, 'Passer à ' . $pro_label);
        return $h . '</section>';
    } catch (Throwable $e) {
        error_log('[ak_render_essentiel_upsell_card] org #' . $org_id . ' : ' . get_class($e));
        return '';
    }
}

/** Charge (si présents) les fichiers de l'option site ; vrai si les fonctions utiles existent. */
function ak_upsell_site_load(): bool {
    if (!function_exists('ak_site_get') && is_file(__DIR__ . '/site-helpers.php')) require_once __DIR__ . '/site-helpers.php';
    if (!function_exists('ak_site_billing_get') && is_file(__DIR__ . '/site-billing-helpers.php')) require_once __DIR__ . '/site-billing-helpers.php';
    if (!function_exists('ak_site_option_price') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';
    return function_exists('ak_site_billing_get') && function_exists('ak_site_billing_status');
}

/** Tables de l'option prêtes (contenu ET facturation) ; faux si on ne peut pas le savoir. */
function ak_upsell_site_tables_ok(PDO $pdo): bool {
    if (function_exists('ak_site_tables_ready') && !ak_site_tables_ready($pdo)) return false;
    if (function_exists('ak_site_billing_ready')) return ak_site_billing_ready($pdo);
    return function_exists('ak_site_tables_ready');
}

/**
 * Carte de l'option « Site internet » (indépendante de la grille) :
 *   - pas de commande, option vendable : présentation et prix, administrateur seulement ; pendant
 *     l'essai : « Disponible dès que vous choisissez une formule payante » ; masquable 30 jours ;
 *   - commande existante : état, sans prix, administrateur et coordinateur ; compacte, non masquable.
 * Fonctions ou tables absentes : ''.
 */
function ak_render_site_option_card(PDO $pdo, int $org_id, string $role): string {
    try {
        if (!ak_upsell_viewer_ok($org_id, $role)) return '';
        if (!in_array($role, ['admin', 'coordinator'], true)) return '';
        if (!ak_upsell_site_load() || !ak_upsell_site_tables_ok($pdo)) return '';

        $row = ak_site_billing_get($pdo, $org_id);
        $status = ak_site_billing_status($row);
        $site = function_exists('ak_site_get') ? ak_site_get($pdo, $org_id) : null;

        // ---- Commande existante : état, sans prix ----
        if ($row && $status !== 'none') {
            $bill = function_exists('ak_site_billing_status_label') ? (string)ak_site_billing_status_label($row) : '';
            $pub = ($site && function_exists('ak_site_status_label')) ? (string)ak_site_status_label($site) : '';
            $state = implode(' · ', array_values(array_filter([$pub, $bill], fn($s) => trim($s) !== '')));
            $online = $site && (string)($site['status'] ?? '') === 'online' && function_exists('ak_site_public_url')
                && (!function_exists('ak_site_is_public') || ak_site_is_public($pdo, $site));
            $h = ak_upsell_card_open('site', 'ak-upsell-card--site ak-upsell-card--compact', '', 0);
            $h .= '<div style="font-size:22px;line-height:1;" aria-hidden="true">🌐</div>';
            $h .= '<div style="flex:1;min-width:200px;"><div class="ak-upsell-title">Votre site internet</div>';
            if ($state !== '') $h .= '<div class="ak-upsell-note">' . ak_upsell_e($state) . '</div>';
            $h .= '</div><div class="ak-upsell-foot" style="margin-top:0;">';
            if ($online) {
                $url = (string)ak_site_public_url($site);
                if (preg_match('#^https?://#i', $url) || strncmp($url, '/', 1) === 0) {
                    $h .= '<a class="ak-upsell-link" href="' . ak_upsell_e($url) . '" target="_blank" rel="noopener">Voir mon site ↗</a>';
                }
            }
            if ($site) $h .= '<a class="ak-upsell-link" href="/mon-asso-site">Gérer mon site →</a>';
            elseif ($role === 'admin') $h .= '<a class="ak-upsell-link" href="/mon-asso-plan-site">Suivre ma commande →</a>';
            return $h . '</div></section>';
        }

        // ---- Pas de commande : présentation, administrateur seulement ----
        if ($role !== 'admin' || !function_exists('ak_site_option_price')) return '';
        $price = ak_site_option_price($pdo);
        if (empty($price['sellable']) || (string)($price['label'] ?? '') === '') return '';
        $trial = false;
        if (function_exists('ak_site_order_eligibility')) {
            $el = ak_site_order_eligibility($pdo, $org_id);
            $code = (string)($el['code'] ?? '');
            if (!in_array($code, ['ok', 'trial'], true)) return '';
            $trial = $code === 'trial';
        } elseif (function_exists('ak_plan_trial_info')) {
            $ti = ak_plan_trial_info($pdo, $org_id);
            $trial = !empty($ti['in_trial']) && empty($ti['trial_subscribed']);
        }
        $months = (int)($price['min_months'] ?? 0);
        $key = 'ak_upsell_hide_site_' . $org_id . '_' . ak_upsell_user_id();
        $h = ak_upsell_card_open('site', 'ak-upsell-card--site', $key, 30);
        $h .= '<div class="ak-upsell-kicker">🌐 Nouveau</div>';
        $h .= '<div class="ak-upsell-title">Votre site internet, en option</div>';
        $h .= '<ul class="ak-upsell-list">'
            . '<li>Un site à votre nom, préparé avec vous par l’équipe Assokit</li>'
            . '<li>Vos événements, adhésions et dons repris depuis Assokit</li>'
            . '<li>Hébergé et maintenu par nos soins ; vous modifiez vos textes quand vous le souhaitez</li>'
            . '</ul>';
        $h .= '<div class="ak-upsell-foot">';
        $h .= '<span class="ak-upsell-price">' . ak_upsell_e((string)$price['label']) . '</span>';
        if ($months > 0) {
            $h .= '<span class="ak-upsell-note">Engagement minimum de ' . $months . ' mois à compter de la première mensualité.</span>';
        }
        $h .= '</div><div class="ak-upsell-foot">';
        if ($trial) {
            $h .= '<span class="ak-upsell-note">Disponible dès que vous choisissez une formule payante.</span>';
        }
        $h .= '<a class="ak-upsell-btn" href="/mon-asso-plan#site-internet">Découvrir</a>';
        return $h . '</div></section>';
    } catch (Throwable $e) {
        error_log('[ak_render_site_option_card] org #' . $org_id . ' : ' . get_class($e));
        return '';
    }
}

/**
 * Orchestration du tableau de bord : une seule carte de formule (essai, fin d'essai, sinon Essentiel), puis la
 * carte de l'option site ; styles et script de masquage émis une fois, seulement s'il y a une carte.
 */
function ak_render_dashboard_upsell(PDO $pdo, int $org_id, string $role): string {
    if (!ak_upsell_viewer_ok($org_id, $role)) return '';
    $plan_card = ak_render_trial_upsell_card($pdo, $org_id, $role);
    if ($plan_card === '') $plan_card = ak_render_trial_ended_card($pdo, $org_id, $role);
    if ($plan_card === '') $plan_card = ak_render_essentiel_upsell_card($pdo, $org_id, $role);
    $site_card = ak_render_site_option_card($pdo, $org_id, $role);
    $cards = $plan_card . $site_card;
    if ($cards === '') return '';
    $out = ak_upsell_cards_css() . $cards;
    if (strpos($cards, 'data-ak-dismiss-key=') !== false) $out .= ak_upsell_cards_script();
    return $out;
}

}
