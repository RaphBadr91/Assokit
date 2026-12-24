<?php
/**
 * ============================================================
 * ASSOKIT — « Assokit est disponible sur Google Play » (et, plus tard, sur l'App Store)
 * ============================================================
 * Sur un téléphone Android (navigateur, jamais l'application), à la première visite d'une page autorisée :
 * un écran de choix [Télécharger l'application] / [Continuer sur le site]. Le choix est mémorisé 30 jours
 * (cookie « ak_app_store ») ; ensuite, un petit bandeau discret, refermable. Bandeau fermé : plus rien
 * pendant 30 jours.
 *
 * iPhone : tout est prêt mais ÉTEINT tant qu'Apple n'a pas validé l'app. Le jour venu :
 *   /usr/local/bin/php cli-apps-stores.php --ios-on --app-store-id=NNNNNNNNNN
 * allume le même écran sur iPhone et la balise Safari <meta name="apple-itunes-app">.
 * Interrupteurs : cli-apps-stores.php (état en base, table assokit_reglages, recopié dans
 * uploads/apps-stores.json pour les pages vitrines qui n'ouvrent pas la base). Sans aucun réglage
 * (juste après le déploiement) : Android ALLUMÉ, iPhone ÉTEINT.
 *
 * Ne s'affiche JAMAIS :
 *   - dans l'application (agent « AssokitApp », iPhone et Android) : aucune balise, aucun octet de plus ;
 *   - aux robots (Googlebot…), sur ordinateur, sur tablette (choix : le site y est pleinement utilisable
 *     et un écran plein écran y serait plus gênant qu'utile ; l'app est pensée pour le téléphone) ;
 *   - hors de la LISTE BLANCHE ci-dessous : jamais sur les pages destinées au public des associations
 *     (factures, devis, adhésions, dons, billetterie, sites, désinscription, invitations, mots de passe,
 *     liens à jeton, webhooks, API, fichiers, cron) ni sur les pages de paiement ou d'abonnement Assokit ;
 *   - en plein écran à un visiteur qui arrive d'un moteur de recherche (Google pénalise les interstitiels
 *     intrusifs) : il voit le bandeau ;
 *   - sans JavaScript : le balisage est rendu par le serveur mais masqué (attribut hidden), la page reste
 *     entièrement utilisable ; aucune redirection, le contenu de la page reste dans le HTML.
 *
 * Mesure : clics « Télécharger », « Continuer », fermeture du bandeau et affichages de l'écran, comptés sans
 * aucune donnée personnelle (compteurs dans assokit_reglages, apps-stores-clic.php), lus par
 * cli-apps-stores.php --etat.
 *
 * Documentation : docs/APPS-STORES.md.
 * ============================================================
 */

if (!defined('AK_STORES_ANDROID_PACKAGE')) define('AK_STORES_ANDROID_PACKAGE', 'fr.assokit.app');
if (!defined('AK_STORES_COOKIE'))          define('AK_STORES_COOKIE', 'ak_app_store');
if (!defined('AK_STORES_COOKIE_DAYS'))     define('AK_STORES_COOKIE_DAYS', 30);
if (!defined('AK_STORES_STATE_FILE'))      define('AK_STORES_STATE_FILE', __DIR__ . '/uploads/apps-stores.json');
if (!defined('AK_STORES_UTM_SOURCE'))      define('AK_STORES_UTM_SOURCE', 'assokit.fr');

/** Clés des interrupteurs dans assokit_reglages. */
if (!defined('AK_STORES_KEY_ANDROID')) define('AK_STORES_KEY_ANDROID', 'apps_stores_android');
if (!defined('AK_STORES_KEY_IOS'))     define('AK_STORES_KEY_IOS', 'apps_stores_ios');
if (!defined('AK_STORES_KEY_IOS_ID'))  define('AK_STORES_KEY_IOS_ID', 'apps_stores_ios_id');

if (!function_exists('ak_stores_pages_vitrine')) {
    /** Pages vitrines d'Assokit (includes-public.php) : prospects et curieux. */
    function ak_stores_pages_vitrine(): array {
        return [
            'index.php', 'fonctionnalites.php', 'tarifs.php', 'a-propos.php', 'contact.php', 'avis.php', 'application.php',
            'blog.php', 'blog-article.php',
            'logiciel-association.php', 'logiciel-association-gratuit.php', 'logiciel-adherents.php',
            'logiciel-comptabilite-association.php', 'logiciel-cotisation-association.php', 'logiciel-facturation.php',
            'logiciel-gestion-tpe.php', 'pour-associations.php', 'pour-tpe.php', 'pour-organismes.php',
            'comptabilite-analytique.php', 'alternative-helloasso.php',
            'guide-association-loi-1901.php', 'guide-comptabilite-association.php', 'modeles-gratuits-association.php',
            'modele-convocation-assemblee-generale.php', 'modele-proces-verbal-assemblee-generale.php',
            'modele-recu-fiscal-association.php', 'modele-statuts-association.php',
        ];
    }
}

if (!function_exists('ak_stores_pages_espace')) {
    /**
     * Espace connecté des responsables (administrateurs, coordinateurs, référents, agents de collectivité) : pages
     * d'accueil et de liste. Pas les formulaires d'édition (barres d'action collantes en bas d'écran), ni « Mes
     * factures » (mon-asso-factures : factures de l'ABONNEMENT Assokit, bouton « Régulariser » vers Stripe).
     * Un simple membre (adhérent) connecté n'y voit rien : voir ak_stores_staff_session().
     */
    function ak_stores_pages_espace(): array {
        return [
            'dashboard.php', 'projets.php', 'agenda.php', 'mon-agenda.php', 'adherents.php', 'messages.php',
            'notifications.php', 'communication.php', 'cotisations.php', 'subventions.php', 'assemblees.php',
            'emargement.php', 'comptabilite.php', 'factures.php', 'mon-asso-devis.php',
            'mon-asso-clients.php', 'parametres.php', 'support.php',
            'mairie-dashboard.php', 'mairie-associations.php',
        ];
    }
}

if (!function_exists('ak_stores_whitelist')) {
    /**
     * LISTE BLANCHE des pages où l'écran ou le bandeau peut apparaître (nom du script PHP).
     * Toute autre page : rien. Ajouter une page ici, c'est accepter qu'un visiteur Android y voie l'écran.
     */
    function ak_stores_whitelist(): array {
        return array_merge(ak_stores_pages_vitrine(), ['connexion.php', 'signup.php'], ak_stores_pages_espace());
    }
}

if (!function_exists('ak_stores_never')) {
    /**
     * Garde-fou indépendant de la liste blanche : ces pages ne montrent JAMAIS rien, même si quelqu'un
     * les ajoutait par erreur à la liste. Paiement, factures et abonnement Assokit (le paiement ne se fait que sur
     * le site), pages du public des associations, jetons, désinscription, mots de passe, API, fichiers, cron.
     */
    function ak_stores_never(string $script): bool {
        return (bool) preg_match('/^(mon-asso-plan|mon-asso-paiement|mon-asso-annuler-abonnement|mon-asso-factur|facturation'
            . '|stripe-|action-|abonnement'
            . '|paiement|facture-|devis-|adhesion|adherer|don|billet|site|desinscription|invitation|accepter|rejoindre'
            . '|mot-de-passe|definir-mot-de-passe|changer-mot-de-passe|reset|valider-|espace-public|ag-public|qr|carte|p\.php'
            . '|api|webhook|cron|fichier|telecharger|download|export|super-admin|fondateur|admin)/i', $script);
    }
}

if (!function_exists('ak_stores_script')) {
    /** Nom du script PHP servi (« index.php »…). */
    function ak_stores_script(): string {
        return strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? ($_SERVER['PHP_SELF'] ?? ''))));
    }
}

if (!function_exists('ak_stores_page_allowed')) {
    function ak_stores_page_allowed(?string $script = null): bool {
        $script = $script ?? ak_stores_script();
        if ($script === '' || ak_stores_never($script)) return false;
        return in_array($script, ak_stores_whitelist(), true);
    }
}

if (!function_exists('ak_stores_is_app')) {
    /** Requête de l'application (WebView, agent « AssokitApp »), comme ak_is_mobile_app() d'app-context.php. */
    function ak_stores_is_app(string $ua): bool {
        return stripos($ua, 'AssokitApp') !== false;
    }
}

if (!function_exists('ak_stores_is_bot')) {
    /** Robots, aperçus de liens et outils de mesure : jamais d'écran ni de bandeau. */
    function ak_stores_is_bot(string $ua): bool {
        if (trim($ua) === '') return true;
        // « Google-Read-Aloud », « DuplexWeb-Google », « Google-PageRenderer »… s'annoncent comme un téléphone Android :
        // tout agent « google-xxx » ou « xxx-google », et tout « (compatible; …; +https://page-d-aide) » de robot.
        return (bool) preg_match('/bot\b|bot\/|crawl|spider|slurp|mediapartners|adsbot|google-[a-z]|-google\b|googleother'
            . '|apis-google|feedfetcher|storebot|lighthouse|headless|pagespeed|facebookexternalhit|preview|embedly|bingpreview'
            . '|yandex|baidu|\(compatible;[^)]*\+?https?:\/\/'
            . '|curl\/|wget\/|python|httpclient|okhttp|java\/|go-http|axios|node-fetch/i', $ua);
    }
}

if (!function_exists('ak_stores_platform')) {
    /**
     * Téléphone concerné : 'android', 'ios' ou null (ordinateur, tablette, app, robot).
     * Android : Chrome, Samsung Internet, Firefox, Edge, Android Go… (« Android » + « Mobile »). Tablettes Android
     * (sans « Mobile ») exclues. iPhone/iPod seulement (un iPad se présente comme un Mac et n'est pas visé).
     */
    function ak_stores_platform(string $ua): ?string {
        if ($ua === '' || ak_stores_is_app($ua) || ak_stores_is_bot($ua)) return null;
        if (stripos($ua, 'Android') !== false) return stripos($ua, 'Mobile') !== false ? 'android' : null;
        if (preg_match('/iPhone|iPod/i', $ua)) return 'ios';
        return null;
    }
}

if (!function_exists('ak_stores_is_ios_safari')) {
    /** Safari d'iPhone (pas Chrome, Firefox, Edge… ni une app tierce) : il affiche lui-même la bannière apple-itunes-app. */
    function ak_stores_is_ios_safari(string $ua): bool {
        return (bool) preg_match('/iPhone|iPod/i', $ua) && (bool) preg_match('/Version\/[\d.]+.*Safari\//', $ua)
            && !preg_match('/CriOS|FxiOS|EdgiOS|OPiOS|GSA\/|FBAN|FBAV|Instagram|Line\//', $ua);
    }
}

if (!function_exists('ak_stores_search_referrer')) {
    /** Le visiteur arrive-t-il d'un moteur de recherche ? (Google, Bing, Qwant, DuckDuckGo, Ecosia, Yahoo…) */
    function ak_stores_search_referrer(string $ref): bool {
        if ($ref === '') return false;
        if (stripos($ref, 'googlequicksearchbox') !== false) return true;   // appli Google d'Android
        $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
        if ($host === '') return false;
        return (bool) preg_match('/(^|\.)(google\.(?:[a-z]{2,3}|co\.[a-z]{2}|com\.[a-z]{2})|bing\.com|qwant\.com|duckduckgo\.com|ecosia\.org'
            . '|yahoo\.(?:com|[a-z]{2}|co\.jp)|search\.brave\.com|startpage\.com|lilo\.org|yandex\.(?:ru|com)|baidu\.com)$/', $host);
    }
}

if (!function_exists('ak_stores_external_referrer')) {
    /**
     * Le visiteur arrive-t-il d'un AUTRE site (ni Assokit, ni un moteur de recherche) ? Par exemple le bouton
     * « Espace adhérent » posé sur le site d'une association (extension WordPress Assokit) : c'est le public de
     * l'association, pas un responsable. Seulement un référent web (http/https) : « android-app://… » (appli Gmail…)
     * n'est pas un site.
     */
    function ak_stores_external_referrer(string $ref, string $host = ''): bool {
        if ($ref === '' || !preg_match('#^https?://#i', $ref) || ak_stores_search_referrer($ref)) return false;
        $rh = strtolower((string) parse_url($ref, PHP_URL_HOST));
        if ($rh === '') return false;
        $host = strtolower((string) preg_replace('/:\d+$/', '', $host));
        if ($host !== '' && $rh === $host) return false;
        return !preg_match('/(^|\.)assokit\.fr$/', $rh);
    }
}

if (!function_exists('ak_stores_next_allowed')) {
    /**
     * /connexion?next=… : la page visée après la connexion doit elle-même être autorisée. Un lien « Régler ma
     * facture » (/mon-asso-plan), « Mes factures », un projet, une page à jeton… → rien sur la connexion.
     */
    function ak_stores_next_allowed($next): bool {
        if ($next === null || $next === '') return true;
        if (!is_string($next)) return false;
        $next = trim($next);
        if ($next === '') return true;
        if ($next[0] !== '/' || strlen($next) > 1000) return false;
        $path = strtolower((string) parse_url('https://assokit.fr' . $next, PHP_URL_PATH));
        $base = basename($path);
        if ($path === '' || $path === '/' || $base === '') $base = 'index.php';
        if (substr($base, -4) !== '.php') $base .= '.php';
        if (substr_count(trim($path, '/'), '/') > 0) return false;           // /projet/12, /blog/…, /site/… : non
        return ak_stores_page_allowed($base);
    }
}

if (!function_exists('ak_stores_staff_session')) {
    /**
     * Espace connecté : seulement un responsable (administrateur, coordinateur, référent, agent de collectivité).
     * Un adhérent connecté (rôle « member ») fait partie du public des associations : rien. Incarnation par le
     * fondateur : rien.
     */
    function ak_stores_staff_session(): bool {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) return false;
        if (!empty($_SESSION['impersonation_target_user_id'])) return false;
        if (!empty($_SESSION['parent_org_id'])) return true;
        return in_array((string)($_SESSION['user_role'] ?? ''), ['admin', 'coordinator', 'referent', 'follower'], true);
    }
}

if (!function_exists('ak_stores_request_ok')) {
    /**
     * Conditions propres à la requête, en plus de la liste blanche (pour l'écran, le bandeau ET la balise Safari) :
     *  - connexion.php : pas par-dessus un message (compte supprimé ?deleted=1, ?acces=desactive|ferme|attente…),
     *    pas quand la page visée ensuite (?next=) n'est pas autorisée (paiement, factures, abonnement…), pas pour
     *    un visiteur venu d'un autre site (le site d'une association : ses adhérents) ;
     *  - espace connecté : responsable seulement (ak_stores_staff_session).
     */
    function ak_stores_request_ok(string $script): bool {
        if ($script === 'connexion.php') {
            if (isset($_GET['deleted']) || isset($_GET['acces'])) return false;
            if (!ak_stores_next_allowed($_GET['next'] ?? null)) return false;
            if (ak_stores_external_referrer((string)($_SERVER['HTTP_REFERER'] ?? ''), (string)($_SERVER['HTTP_HOST'] ?? ''))) return false;
            return true;
        }
        if (in_array($script, ak_stores_pages_espace(), true)) return ak_stores_staff_session();
        return true;
    }
}

if (!function_exists('ak_stores_state')) {
    /**
     * Interrupteurs : ['android' => bool, 'ios' => bool, 'ios_id' => string, 'source' => 'fichier'|'base'|'defaut'].
     * 1) uploads/apps-stores.json (écrit par cli-apps-stores.php ; lu sans ouvrir la base), 2) sinon la base si la
     * page l'a déjà ouverte, 3) sinon les valeurs par défaut : Android allumé, iPhone éteint.
     * iPhone n'est allumé qu'avec un identifiant App Store numérique valable.
     */
    function ak_stores_state(bool $reset = false): array {
        static $cache = null;
        if ($reset) { $cache = null; return []; }
        if ($cache !== null) return $cache;
        $st = ['android' => true, 'ios' => false, 'ios_id' => '', 'source' => 'defaut'];
        $raw = is_file(AK_STORES_STATE_FILE) ? @file_get_contents(AK_STORES_STATE_FILE) : false;
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($j)) {
            $st = ['android' => !empty($j['android']), 'ios' => !empty($j['ios']), 'ios_id' => (string)($j['ios_id'] ?? ''), 'source' => 'fichier'];
        } elseif (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            $db = ak_stores_state_db($GLOBALS['pdo']);
            if ($db !== null) $st = $db;
        }
        if (!preg_match('/^\d{6,12}$/', $st['ios_id'])) { $st['ios_id'] = ''; $st['ios'] = false; }
        return $cache = $st;
    }
}

if (!function_exists('ak_stores_state_db')) {
    /** Interrupteurs lus en base (null : table absente, base illisible ou aucun réglage enregistré). Lecture seule. */
    function ak_stores_state_db(PDO $pdo): ?array {
        $mode = null;
        try { $mode = $pdo->getAttribute(PDO::ATTR_ERRMODE); if ($mode !== PDO::ERRMODE_EXCEPTION) $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {}
        try {
            $st = $pdo->prepare("SELECT cle, valeur FROM assokit_reglages WHERE cle IN (?, ?, ?)");
            $st->execute([AK_STORES_KEY_ANDROID, AK_STORES_KEY_IOS, AK_STORES_KEY_IOS_ID]);
            $v = [];
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $v[$r[0]] = (string) $r[1];
            if (!$v) return null;
            return [
                'android' => ($v[AK_STORES_KEY_ANDROID] ?? '1') === '1',
                'ios'     => ($v[AK_STORES_KEY_IOS] ?? '0') === '1',
                'ios_id'  => (string)($v[AK_STORES_KEY_IOS_ID] ?? ''),
                'source'  => 'base',
            ];
        } catch (Throwable $e) {
            return null;
        } finally {
            if ($mode !== null && $mode !== PDO::ERRMODE_EXCEPTION) { try { $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode); } catch (Throwable $e) {} }
        }
    }
}

if (!function_exists('ak_stores_play_url')) {
    /** Lien Google Play, avec la provenance mesurée (referrer utm_source / utm_medium). */
    function ak_stores_play_url(string $medium): string {
        $ref = 'utm_source=' . AK_STORES_UTM_SOURCE . '&utm_medium=' . $medium;
        return 'https://play.google.com/store/apps/details?id=' . AK_STORES_ANDROID_PACKAGE . '&referrer=' . rawurlencode($ref);
    }
}

if (!function_exists('ak_stores_appstore_url')) {
    function ak_stores_appstore_url(string $id): string {
        return 'https://apps.apple.com/fr/app/id' . rawurlencode($id);
    }
}

if (!function_exists('ak_stores_context')) {
    /**
     * Que montrer à cette requête ? null (rien) ou ['platform' => 'android'|'ios', 'mode' => 'ecran'|'bandeau'].
     * Le serveur décide ; le script de la page peut seulement en montrer MOINS (jamais plus).
     */
    function ak_stores_context(): ?array {
        static $cache = false;
        if ($cache !== false) return $cache;
        $cache = null;
        if (PHP_SAPI === 'cli') return null;
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (ak_stores_is_app($ua)) return null;                              // l'application : jamais
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') return null;            // formulaire renvoyé : pas de distraction
        $script = ak_stores_script();
        if (!ak_stores_page_allowed($script) || !ak_stores_request_ok($script)) return null;
        $platform = ak_stores_platform($ua);
        if ($platform === null) return null;
        $state = ak_stores_state();
        if (empty($state[$platform])) return null;
        $choix = (string)($_COOKIE[AK_STORES_COOKIE] ?? '');
        if ($choix === 'f') return null;                                    // bandeau refermé : rien pendant 30 jours
        $mode = in_array($choix, ['c', 't', 'b'], true) ? 'bandeau' : 'ecran';
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if ($mode === 'ecran' && ak_stores_search_referrer($ref)) $mode = 'bandeau';
        // Inscription depuis un autre site (article, partenaire…) : bandeau seulement, pas d'interstitiel
        if ($mode === 'ecran' && $script === 'signup.php' && ak_stores_external_referrer($ref, (string)($_SERVER['HTTP_HOST'] ?? ''))) $mode = 'bandeau';
        // Safari d'iPhone affiche sa propre bannière (balise apple-itunes-app) : pas de second bandeau
        if ($platform === 'ios' && $mode === 'bandeau' && ak_stores_is_ios_safari($ua)) return null;
        return $cache = ['platform' => $platform, 'mode' => $mode];
    }
}

if (!function_exists('ak_stores_head_html')) {
    /** Balise Safari <meta name="apple-itunes-app"> : seulement iPhone allumé, page autorisée, hors application. */
    function ak_stores_head_html(): string {
        if (PHP_SAPI === 'cli') return '';
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (ak_stores_is_app($ua)) return '';
        $script = ak_stores_script();
        if (!ak_stores_page_allowed($script) || !ak_stores_request_ok($script)) return '';
        $state = ak_stores_state();
        if (empty($state['ios']) || $state['ios_id'] === '') return '';
        return '<meta name="apple-itunes-app" content="app-id=' . htmlspecialchars($state['ios_id'], ENT_QUOTES, 'UTF-8') . "\">\n";
    }
}

if (!function_exists('ak_stores_hides_pwa_prompt')) {
    /**
     * L'invite « Installer Assokit » (raccourci web) du tableau de bord se tait quand l'écran ou le bandeau du store
     * concerne ce visiteur : on ne propose pas deux installations différentes. Hors application uniquement.
     */
    function ak_stores_hides_pwa_prompt(): bool {
        if (PHP_SAPI === 'cli') return false;
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (ak_stores_is_app($ua)) return false;
        $platform = ak_stores_platform($ua);
        if ($platform === null) return false;
        $state = ak_stores_state();
        return !empty($state[$platform]);
    }
}

if (!function_exists('ak_stores_badge_svg')) {
    /** Bouton « Disponible sur Google Play » / « Télécharger dans l'App Store », dessiné en SVG (aucune image téléchargée). */
    function ak_stores_badge_svg(string $platform): string {
        if ($platform === 'ios') {
            // Le caractère U+F8FF est le logo Apple sur iPhone (seul appareil où ce bouton s'affiche)
            return '<svg class="ak-store-badge-svg" viewBox="0 0 180 54" width="180" height="54" aria-hidden="true" focusable="false">'
                . '<rect x="0.5" y="0.5" width="179" height="53" rx="9" fill="#000" stroke="#A6A6A6"/>'
                . '<text x="16" y="38" fill="#fff" font-size="28" font-family="-apple-system,system-ui,sans-serif">&#xF8FF;</text>'
                . '<text x="50" y="22" fill="#fff" font-size="10" font-family="-apple-system,system-ui,sans-serif">Télécharger dans</text>'
                . '<text x="50" y="41" fill="#fff" font-size="19" font-weight="600" font-family="-apple-system,system-ui,sans-serif">l’App Store</text>'
                . '</svg>';
        }
        return '<svg class="ak-store-badge-svg" viewBox="0 0 180 54" width="180" height="54" aria-hidden="true" focusable="false">'
            . '<rect x="0.5" y="0.5" width="179" height="53" rx="9" fill="#000" stroke="#A6A6A6"/>'
            . '<g transform="translate(14 12)">'
            . '<path d="M1.2 0.6C0.9 0.9 0.7 1.4 0.7 2v26c0 .6.2 1.1.5 1.4l.1.1L15.9 15v-.3L1.3.5z" fill="#00D7FE"/>'
            . '<path d="M20.8 19.9L15.9 15v-.3l4.9-4.9.1.1 5.8 3.3c1.7.9 1.7 2.5 0 3.4l-5.8 3.3z" fill="#FFCE00"/>'
            . '<path d="M20.9 19.8L15.9 14.9 1.2 29.5c.5.6 1.4.6 2.4.1l17.3-9.8" fill="#FF3A44"/>'
            . '<path d="M20.9 10L3.6.2C2.6-.4 1.7-.3 1.2.3l14.7 14.6z" fill="#00F076"/>'
            . '</g>'
            . '<text x="52" y="22" fill="#fff" font-size="10" letter-spacing=".4" font-family="Roboto,Arial,sans-serif">DISPONIBLE SUR</text>'
            . '<text x="52" y="42" fill="#fff" font-size="20" font-family="Roboto,Arial,sans-serif">Google Play</text>'
            . '</svg>';
    }
}

if (!function_exists('ak_stores_render')) {
    /**
     * Balisage (masqué), styles et script de l'écran de choix et du bandeau. Chaîne vide quand rien ne concerne
     * cette requête (application, robot, ordinateur, page hors liste blanche, interrupteur éteint, bandeau refermé).
     * À afficher juste avant </body>.
     */
    function ak_stores_render(): string {
        static $done = false;                      // une seule fois par page
        if ($done) return '';
        $ctx = ak_stores_context();
        if ($ctx === null) return '';
        $p = $ctx['platform'];
        $state = ak_stores_state();
        $h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        if ($p === 'ios') {
            $store = 'l’App Store';
            $url_ecran = $url_bandeau = ak_stores_appstore_url($state['ios_id']);
            $titre = 'Assokit est disponible sur l’App Store';
            $bandeau_titre = 'Assokit sur l’App Store';
            $bandeau_texte = 'L’application Assokit pour iPhone';
            $badge_label = 'Télécharger dans l’App Store';
        } else {
            $store = 'Google Play';
            $url_ecran = ak_stores_play_url('ecran-choix');
            $url_bandeau = ak_stores_play_url('bandeau');
            $titre = 'Assokit est disponible sur Google Play';
            $bandeau_titre = 'Assokit sur Google Play';
            $bandeau_texte = 'L’application Assokit pour Android';
            $badge_label = 'Disponible sur Google Play';
        }
        $texte = 'Gérez votre association ou votre TPE depuis votre téléphone : adhérents, factures, agenda, messages…';
        $max_age = (int) AK_STORES_COOKIE_DAYS * 86400;
        $done = true;
        $page = ['connexion.php' => 'connexion', 'signup.php' => 'signup'][ak_stores_script()] ?? 'autre';
        $ios_safari = ($p === 'ios' && ak_stores_is_ios_safari((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) ? '1' : '0';

        ob_start();
        ?>
<div id="ak-store" class="ak-store" data-mode="<?= $h($ctx['mode']) ?>" data-platform="<?= $h($p) ?>" data-cookie="<?= $h(AK_STORES_COOKIE) ?>" data-max-age="<?= $max_age ?>" data-safari="<?= $ios_safari ?>" data-page="<?= $h($page) ?>" hidden>
<?php if ($ctx['mode'] === 'ecran'): ?>
  <div class="ak-store-ecran" role="dialog" aria-modal="true" aria-labelledby="ak-store-titre" aria-describedby="ak-store-texte" hidden>
    <div class="ak-store-carte">
      <img class="ak-store-icone" src="/icons/icon-192.png" alt="" width="76" height="76">
      <h2 class="ak-store-titre" id="ak-store-titre" tabindex="-1"><?= $h($titre) ?></h2>
      <p class="ak-store-texte" id="ak-store-texte"><?= $h($texte) ?></p>
      <a class="ak-store-btn ak-store-btn-1" href="<?= $h($url_ecran) ?>" data-ak-store="telecharger" rel="noopener">Télécharger l’application</a>
      <button type="button" class="ak-store-btn ak-store-btn-2" data-ak-store="continuer">Continuer sur le site</button>
      <a class="ak-store-badge" href="<?= $h($url_ecran) ?>" data-ak-store="telecharger" rel="noopener" aria-label="<?= $h($badge_label) ?> : télécharger l’application"><?= ak_stores_badge_svg($p) ?></a>
      <p class="ak-store-note">Le site reste accessible depuis votre navigateur, avec le même compte.</p>
    </div>
  </div>
<?php endif; ?>
  <div class="ak-store-bandeau" role="region" aria-label="Application Assokit sur <?= $h($store) ?>" hidden>
    <img class="ak-store-bandeau-icone" src="/icons/icon-192.png" alt="" width="36" height="36">
    <p class="ak-store-bandeau-texte"><strong><?= $h($bandeau_titre) ?></strong><span><?= $h($bandeau_texte) ?></span></p>
    <a class="ak-store-bandeau-btn" href="<?= $h($url_bandeau) ?>" data-ak-store="telecharger" rel="noopener">Télécharger</a>
    <button type="button" class="ak-store-fermer" data-ak-store="fermer" aria-label="Fermer ce bandeau"><svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 3.5l9 9m0-9l-9 9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
  </div>
</div>
<style id="ak-store-css">
.ak-store[hidden],.ak-store [hidden],.ak-store-bandeau[hidden]{display:none!important}
html.ak-store-ouvert,html.ak-store-ouvert body{overflow:hidden!important}
.ak-store-ecran{position:fixed;inset:0;z-index:2147483000;background:#fff;color:#0F172A;overflow-y:auto;-webkit-overflow-scrolling:touch;display:flex;align-items:center;justify-content:center;padding:max(24px,env(safe-area-inset-top)) 20px max(24px,env(safe-area-inset-bottom));box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Geist',Arial,sans-serif;-webkit-text-size-adjust:100%}
.ak-store-carte{width:100%;max-width:400px;text-align:center;margin:auto}
.ak-store-icone{display:block;width:76px;height:76px;border-radius:18px;margin:0 auto 22px;box-shadow:0 6px 20px rgba(15,23,42,.14)}
.ak-store-titre{font-size:24px;line-height:1.25;font-weight:700;letter-spacing:-.01em;margin:0 0 12px;color:#0F172A}
.ak-store-titre:focus,.ak-store-titre:focus-visible{outline:none}
.ak-store-texte{font-size:16px;line-height:1.5;color:#334155;margin:0 0 28px}
.ak-store-btn{display:flex;align-items:center;justify-content:center;box-sizing:border-box;width:100%;min-height:50px;padding:12px 18px;border-radius:12px;font:inherit;font-size:16px;font-weight:600;text-decoration:none;cursor:pointer;margin:0 0 12px;-webkit-tap-highlight-color:transparent}
.ak-store-btn-1{background:#047857;color:#fff;border:0}
.ak-store-btn-1:hover{background:#065F46;color:#fff}
.ak-store-btn-2{background:#fff;color:#0F172A;border:1.5px solid #64748B}
.ak-store-btn-2:hover{background:#F1F5F9}
.ak-store-btn:focus-visible,.ak-store-badge:focus-visible,.ak-store-bandeau-btn:focus-visible,.ak-store-fermer:focus-visible{outline:3px solid #1D4ED8;outline-offset:2px}
.ak-store-badge{display:inline-block;margin:10px 0 0;line-height:0;border-radius:10px}
.ak-store-badge-svg{display:block;width:180px;height:54px}
.ak-store-note{font-size:13.5px;line-height:1.45;color:#475569;margin:18px 0 0}
.ak-store-bandeau{grid-column:1/-1;display:flex;align-items:center;gap:10px;box-sizing:border-box;width:100%;padding:8px 8px 8px 12px;background:#F8FAFC;border-bottom:1px solid #E2E8F0;color:#0F172A;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Geist',Arial,sans-serif;font-size:14px;line-height:1.3;position:relative;z-index:60}
.ak-store-bandeau.ak-store-bas{position:fixed;left:0;right:0;bottom:0;border-bottom:0;border-top:1px solid #E2E8F0;padding-bottom:max(8px,env(safe-area-inset-bottom));z-index:2147482000;box-shadow:0 -4px 16px rgba(15,23,42,.08)}
.ak-store-bandeau-icone{width:36px;height:36px;border-radius:9px;flex:none}
.ak-store-bandeau-texte{flex:1;min-width:0;margin:0;display:flex;flex-direction:column}
.ak-store-bandeau-texte strong{font-weight:650;font-size:14px;color:#0F172A;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden}
.ak-store-bandeau-texte span{font-size:12.5px;color:#475569;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ak-store-bandeau-btn{flex:none;background:#047857;color:#fff;text-decoration:none;font-weight:600;font-size:14px;padding:9px 14px;border-radius:9px;min-height:40px;box-sizing:border-box;display:inline-flex;align-items:center}
.ak-store-bandeau-btn:hover{background:#065F46;color:#fff}
.ak-store-fermer{flex:none;width:40px;height:40px;display:inline-flex;align-items:center;justify-content:center;background:transparent;border:0;border-radius:9px;color:#475569;cursor:pointer;padding:0}
.ak-store-fermer:hover{background:#E2E8F0;color:#0F172A}
@media (max-width:419px){.ak-store-bandeau-texte span{display:none}}
@media (max-width:359px){.ak-store-titre{font-size:21px}.ak-store-texte{font-size:15px;margin-bottom:22px}.ak-store-bandeau{gap:8px;padding-left:10px}.ak-store-bandeau-texte strong{font-size:13.5px}.ak-store-bandeau-btn{padding:9px 11px}}
@media (prefers-reduced-motion:no-preference){.ak-store-ecran{animation:ak-store-in .22s ease-out}.ak-store-bandeau{animation:ak-store-fade .25s ease-out}}
@keyframes ak-store-in{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
@keyframes ak-store-fade{from{opacity:0}to{opacity:1}}
</style>
<script id="ak-store-js">
(function () {
  var root = document.getElementById('ak-store');
  if (!root) return;
  function retirer() { if (root && root.parentNode) root.parentNode.removeChild(root); }
  try {
    var ua = navigator.userAgent || '';
    var plat = root.getAttribute('data-platform');
    // Garde du navigateur (page servie depuis un cache, par exemple) : application, robot, autre appareil → rien
    if (/AssokitApp/i.test(ua) || /bot\b|bot\/|crawl|spider|slurp|lighthouse|headless|preview|google-[a-z]|-google\b|googleother|apis-google|feedfetcher|\(compatible;[^)]*\+?https?:\/\//i.test(ua)) return retirer();
    if (plat === 'android' && !(/Android/i.test(ua) && /Mobile/i.test(ua))) return retirer();
    if (plat === 'ios' && !/iPhone|iPod/i.test(ua)) return retirer();

    var C = root.getAttribute('data-cookie'), MAX = parseInt(root.getAttribute('data-max-age'), 10) || 2592000;
    var lire = function () {
      try { var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + C + '=([a-z])')); return m ? m[1] : ''; } catch (e) { return ''; }
    };
    var ecrire = function (v) {
      try {
        document.cookie = C + '=' + v + ';max-age=' + MAX + ';path=/;SameSite=Lax' + (location.protocol === 'https:' ? ';Secure' : '');
        return lire() === v;
      } catch (e) { return false; }
    };
    var compter = function (surface, action) {
      try {
        var d = 'p=' + plat + '&s=' + surface + '&a=' + action;
        if (navigator.sendBeacon && navigator.sendBeacon('/apps-stores-clic', new Blob([d], { type: 'application/x-www-form-urlencoded' }))) return;
        var x = new XMLHttpRequest(); x.open('POST', '/apps-stores-clic', true);
        x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded'); x.send(d);
      } catch (e) {}
    };
    var moteur = function () {
      var r = document.referrer || '';
      if (/googlequicksearchbox/i.test(r)) return true;
      var m = r.match(/^https?:\/\/([^\/?#:]+)/i); if (!m) return false;
      return /(^|\.)(google\.(?:[a-z]{2,3}|co\.[a-z]{2}|com\.[a-z]{2})|bing\.com|qwant\.com|duckduckgo\.com|ecosia\.org|yahoo\.(?:com|[a-z]{2}|co\.jp)|search\.brave\.com|startpage\.com|lilo\.org|yandex\.(?:ru|com)|baidu\.com)$/i.test(m[1]);
    };

    var externe = function () {
      var r = document.referrer || '';
      var m = r.match(/^https?:\/\/([^\/?#:]+)/i); if (!m || moteur()) return false;
      var h = m[1].toLowerCase();
      return h !== location.hostname.toLowerCase() && !/(^|\.)assokit\.fr$/.test(h);
    };
    var page = root.getAttribute('data-page');

    var etat = lire();
    if (etat === 'f') return retirer();
    var mode = root.getAttribute('data-mode');               // le serveur décide ; ici on ne peut qu'en montrer moins
    if (etat === 'c' || etat === 't' || etat === 'b') mode = 'bandeau';
    // Arrivée depuis un moteur de recherche : bandeau seulement, et pas d'écran plein écran sur les pages suivantes
    if (!etat && moteur()) { mode = 'bandeau'; ecrire('b'); }
    // Venu d'un autre site (le site d'une association, ses adhérents) : rien sur la connexion, bandeau sur l'inscription
    if (externe()) { if (page === 'connexion') return retirer(); if (page === 'signup') mode = 'bandeau'; }
    if (mode === 'ecran') {
      // Choix impossible à mémoriser (cookies bloqués) : l'écran reviendrait à chaque page → bandeau seulement
      var essai = false;
      try { document.cookie = C + '_t=1;max-age=60;path=/;SameSite=Lax'; essai = document.cookie.indexOf(C + '_t=1') !== -1; document.cookie = C + '_t=;max-age=0;path=/'; } catch (e) {}
      if (!essai) mode = 'bandeau';
    }
    if (mode === 'bandeau' && plat === 'ios' && root.getAttribute('data-safari') === '1') return retirer();

    var ecran = root.querySelector('.ak-store-ecran');
    var bandeau = root.querySelector('.ak-store-bandeau');

    var montrerBandeau = function () {
      if (!bandeau || !document.body) return retirer();
      var d = '';
      try { d = getComputedStyle(document.body).display; } catch (e) {}
      var pb0 = null, ro = null, caler = null;
      if (d === 'flex' || d === 'inline-flex') {
        // Corps en flex (connexion, inscription) : bandeau fixé en bas, et autant de place laissée sous la page
        // pour que les derniers liens (« Se connecter », « Parler à un conseiller ») restent accessibles
        bandeau.className += ' ak-store-bas'; document.body.appendChild(bandeau);
        pb0 = document.body.style.paddingBottom;
        var base = 0; try { base = parseFloat(getComputedStyle(document.body).paddingBottom) || 0; } catch (e) {}
        caler = function () { if (bandeau.parentNode) document.body.style.paddingBottom = (base + bandeau.offsetHeight) + 'px'; };
      }
      else { document.body.insertBefore(bandeau, document.body.firstChild); }
      bandeau.hidden = false;
      retirer();
      if (caler) {
        caler();
        try { if (window.ResizeObserver) { ro = new ResizeObserver(caler); ro.observe(bandeau); } else { window.addEventListener('resize', caler); } } catch (e) {}
      }
      var liberer = function () {
        if (!caler) return;
        try { if (ro) ro.disconnect(); else window.removeEventListener('resize', caler); } catch (e) {}
        document.body.style.paddingBottom = pb0 || '';
        caler = null;
      };
      var liens = bandeau.querySelectorAll('[data-ak-store]');
      for (var i = 0; i < liens.length; i++) {
        liens[i].addEventListener('click', function (ev) {
          var a = this.getAttribute('data-ak-store');
          if (a === 'telecharger') { compter('bandeau', 'telecharger'); return; }
          if (a === 'fermer') { ecrire('f'); compter('bandeau', 'fermer'); if (bandeau.parentNode) bandeau.parentNode.removeChild(bandeau); liberer(); }
        });
      }
    };

    if (mode !== 'ecran' || !ecran) return montrerBandeau();

    var avant = null, inertes = [], ferme = false, veille = null, histo = false;
    var focusables = function () {
      return Array.prototype.filter.call(ecran.querySelectorAll('a[href],button,[tabindex="-1"]'), function (el) { return el.offsetParent !== null || el === document.activeElement; });
    };
    var clavier = function (ev) {
      if (ev.key === 'Escape' || ev.key === 'Esc') { ev.preventDefault(); continuer(); return; }
      if (ev.key !== 'Tab') return;
      var f = focusables().filter(function (el) { return el.getAttribute('tabindex') !== '-1'; });
      if (!f.length) return;
      var first = f[0], last = f[f.length - 1];
      if (!ecran.contains(document.activeElement)) { ev.preventDefault(); first.focus(); return; }
      if (ev.shiftKey && (document.activeElement === first || document.activeElement.getAttribute('tabindex') === '-1')) { ev.preventDefault(); last.focus(); }
      else if (!ev.shiftKey && document.activeElement === last) { ev.preventDefault(); first.focus(); }
    };
    // Geste « Retour » d'Android : ferme l'écran (= « Continuer »), comme une fenêtre plein écran native.
    // CloseWatcher (Chrome, Samsung Internet récents) ; sinon une entrée d'historique (history.pushState).
    var surRetour = function () { histo = false; window.removeEventListener('popstate', surRetour); continuer(); };
    var fermer = function (revenir) {
      if (ferme) return;
      ferme = true;
      document.removeEventListener('keydown', clavier, true);
      document.documentElement.classList.remove('ak-store-ouvert');
      for (var i = 0; i < inertes.length; i++) { inertes[i].removeAttribute('inert'); inertes[i].removeAttribute('aria-hidden'); }
      inertes = [];
      retirer();
      if (veille) { var v = veille; veille = null; try { v.destroy(); } catch (e) {} }
      if (histo) {
        histo = false; window.removeEventListener('popstate', surRetour);
        // Fermé par un bouton : on retire l'entrée d'historique ajoutée, pour qu'un « Retour » ne fasse pas du surplace
        if (revenir) { try { if (history.state && history.state.akStore) history.back(); } catch (e) {} }
      }
      try { if (avant && avant.focus && document.contains(avant)) avant.focus(); } catch (e) {}
    };
    var continuer = function () { if (ferme) return; ecrire('c'); compter('ecran', 'continuer'); fermer(true); };
    var rendreInertes = function () {
      if (ferme || !document.body) return;
      var kids = document.body.children;
      for (var i = 0; i < kids.length; i++) {
        var k = kids[i];
        if (k === root || k.tagName === 'SCRIPT' || k.tagName === 'STYLE' || k.hasAttribute('inert')) continue;
        k.setAttribute('inert', ''); k.setAttribute('aria-hidden', 'true'); inertes.push(k);
      }
    };
    var ouvrir = function () {
      avant = document.activeElement;
      // Enfant direct de <body> (certaines pages enveloppent le pied de page) : seul le reste de la page devient inerte
      if (root.parentNode !== document.body) document.body.appendChild(root);
      root.hidden = false; ecran.hidden = false;
      document.documentElement.classList.add('ak-store-ouvert');
      rendreInertes();
      document.addEventListener('keydown', clavier, true);
      var t = ecran.querySelector('.ak-store-titre'); if (t) t.focus();
      try {
        if (typeof window.CloseWatcher === 'function') { veille = new window.CloseWatcher(); veille.onclose = function () { veille = null; continuer(); }; }
      } catch (e) { veille = null; }
      if (!veille && window.history && history.pushState) {
        try { history.pushState({ akStore: 1 }, ''); histo = true; window.addEventListener('popstate', surRetour); } catch (e) { histo = false; }
      }
      compter('ecran', 'affiche');
    };
    var actions = ecran.querySelectorAll('[data-ak-store]');
    for (var j = 0; j < actions.length; j++) {
      actions[j].addEventListener('click', function () {
        var a = this.getAttribute('data-ak-store');
        if (a === 'continuer') { continuer(); return; }
        // « Télécharger » : le lien s'ouvre (Google Play) ; l'écran se ferme ensuite, sans toucher à l'historique
        if (a === 'telecharger' && !ferme) { ecrire('t'); compter('ecran', 'telecharger'); setTimeout(function () { fermer(false); }, 400); }
      });
    }
    // Le script est en fin de page : ouverture immédiate (pas d'éclair de la page avant l'écran) ; ce qui serait
    // encore analysé après devient inerte au DOMContentLoaded
    if (document.body) {
      ouvrir();
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', rendreInertes);
    } else {
      document.addEventListener('DOMContentLoaded', ouvrir);
    }
  } catch (e) { retirer(); }
})();
</script>
<?php
        return (string) ob_get_clean();
    }
}

if (!function_exists('ak_stores_event_ok')) {
    /** Événements mesurés (aucune autre valeur n'est enregistrée). */
    function ak_stores_event_ok(string $p, string $s, string $a): bool {
        if (!in_array($p, ['android', 'ios'], true)) return false;
        if ($s === 'ecran') return in_array($a, ['affiche', 'telecharger', 'continuer'], true);
        if ($s === 'bandeau') return in_array($a, ['telecharger', 'fermer'], true);
        return false;
    }
}

if (!function_exists('ak_stores_count')) {
    /**
     * +1 sur le compteur total et sur celui du mois (assokit_reglages, clés « appstore_n_… » et « appstore_mAAAAMM_… »).
     * Aucune donnée personnelle : ni adresse IP, ni agent, ni compte. Crée la table si elle manque.
     */
    function ak_stores_count(PDO $pdo, string $p, string $s, string $a): bool {
        if (!ak_stores_event_ok($p, $s, $a)) return false;
        $suffix = $p . '_' . $s . '_' . $a;
        $keys = ['appstore_n_' . $suffix, 'appstore_m' . date('Ym') . '_' . $suffix];
        $sql = "INSERT INTO assokit_reglages (cle, valeur) VALUES (?, '1')
                ON DUPLICATE KEY UPDATE valeur = CAST(CAST(valeur AS UNSIGNED) + 1 AS CHAR)";
        $mode = null;
        try { $mode = $pdo->getAttribute(PDO::ATTR_ERRMODE); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {}
        try {
            for ($try = 0; $try < 2; $try++) {
                try {
                    $st = $pdo->prepare($sql);
                    foreach ($keys as $k) $st->execute([$k]);
                    return true;
                } catch (Throwable $e) {
                    if ($try > 0) throw $e;
                    $pdo->exec("CREATE TABLE IF NOT EXISTS assokit_reglages (
                        cle        VARCHAR(64)  NOT NULL PRIMARY KEY,
                        valeur     VARCHAR(255) NULL,
                        updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
            }
        } catch (Throwable $e) {
            error_log('[ak_stores_count] ' . get_class($e));
        } finally {
            if ($mode !== null) { try { $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode); } catch (Throwable $e) {} }
        }
        return false;
    }
}
