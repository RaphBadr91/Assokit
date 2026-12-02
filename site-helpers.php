<?php
/**
 * site-helpers.php — Option « Site internet Assokit » : contenu, adresse, publication, visibilité.
 * ------------------------------------------------------------------------------------------------
 * Une association qui a souscrit l'option dispose d'un site vitrine d'une page, servi par site.php
 * à l'adresse https://assokit.fr/site/<adresse> (puis, quand le fondateur l'active, sur un domaine
 * personnel). Ce fichier regroupe tout ce qui touche au CONTENU et à la PUBLICATION ; la facturation
 * est dans site-billing-helpers.php (qui agit sur la visibilité UNIQUEMENT par ak_site_set_offline et
 * ak_site_set_online, définies ici).
 *
 * Tables (migrations/2026-11-12-site-internet.sql) : org_sites, org_site_images, org_site_log,
 * asso_site_subscriptions (lue ici, jamais écrite), asso_options (lue ici).
 *
 * Règles :
 *   - un site par association (index unique) ; adresse unique (index unique : l'erreur 1062 donne
 *     « Cette adresse est déjà prise. ») ;
 *   - deux contenus JSON : content_draft (brouillon, modifié dans /mon-asso-site) et content_live (publié,
 *     SEULE source de la page publique). Un brouillon n'est jamais visible publiquement ;
 *   - le contenu est du texte brut, assaini par ak_site_sanitize_content (liste blanche du schéma v2,
 *     256 Ko au plus, liens http/https seulement, images référencées par identifiant de la MÊME
 *     association) ; un contenu v1 est converti à la volée (ak_site_upgrade_content), sans perte ;
 *   - 5 modèles (Élan, Scène, Lien, Éveil, Horizon : registre plus bas, gabarits dans site-templates/) ;
 *     le modèle, les couleurs et la police font partie du contenu (clé « design ») : le site public suit
 *     donc la version PUBLIÉE ; theme / color_primary / color_secondary en sont une copie (cockpit) ;
 *   - visibilité publique (ak_site_is_public) : site « online » + contenu publié + association ni
 *     supprimée, ni fermée, ni suspendue par l'équipe + (table de facturation absente OU une ligne de
 *     facturation active ou en retard) ;
 *   - l'org_id vient TOUJOURS de l'appelant (session côté association, fondateur côté cockpit), jamais
 *     d'un champ de formulaire.
 *
 * Fichier sans effet de bord : aucune session, aucun require de config.php, aucune sortie.
 * ------------------------------------------------------------------------------------------------
 */

if (!defined('AK_SITE_SUBDOMAINS_LIVE')) define('AK_SITE_SUBDOMAINS_LIVE', false);   // <adresse>.assokit.fr (certificat joker requis)
if (!defined('AK_SITE_BASE_URL'))        define('AK_SITE_BASE_URL', 'https://assokit.fr');

/* =============================================================================================
 * Utilitaires internes (préfixe aksite_)
 * ============================================================================================= */

if (!function_exists('aksite_table_exists')) {
    /** La table existe-t-elle ? (mis en cache par table) */
    function aksite_table_exists(PDO $pdo, string $table): bool
    {
        static $cache = [];
        if (!preg_match('/^[a-z0-9_]+$/', $table)) return false;
        if (array_key_exists($table, $cache)) return $cache[$table];
        try {
            $pdo->query("SELECT 1 FROM `$table` LIMIT 0");
            return $cache[$table] = true;
        } catch (Throwable $e) {
            return $cache[$table] = false;
        }
    }
}

if (!function_exists('aksite_h')) {
    function aksite_h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('aksite_text')) {
    /**
     * Texte brut assaini : UTF-8 valide, sans caractères de contrôle (sauf saut de ligne si $multiline),
     * fins de ligne normalisées, espaces de bord retirés, coupé à $max caractères.
     */
    function aksite_text($v, int $max, bool $multiline = false): string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v)) return '';
        $s = (string)$v;
        if (function_exists('mb_scrub')) $s = mb_scrub($s, 'UTF-8');
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = $multiline
            ? preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $s)
            : preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = (string)$s;
        if ($multiline) $s = preg_replace("/\n{3,}/", "\n\n", $s);
        $s = trim((string)$s);
        if (mb_strlen($s, 'UTF-8') > $max) $s = rtrim(mb_substr($s, 0, $max, 'UTF-8'));
        return $s;
    }
}

if (!function_exists('aksite_user_row')) {
    /** Ligne users d'un acteur (cache) ; null si inconnu. */
    function aksite_user_row(PDO $pdo, ?int $uid): ?array
    {
        static $cache = [];
        $uid = (int)$uid;
        if ($uid <= 0) return null;
        if (array_key_exists($uid, $cache)) return $cache[$uid];
        try {
            $st = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $st->execute([$uid]);
            return $cache[$uid] = ($st->fetch(PDO::FETCH_ASSOC) ?: null);
        } catch (Throwable $e) {
            return $cache[$uid] = null;
        }
    }
}

if (!function_exists('aksite_actor_is_platform')) {
    /** L'acteur est-il un compte plateforme (fondateur, super-admin) ? Lu sur la ligne users. */
    function aksite_actor_is_platform(PDO $pdo, ?int $uid): bool
    {
        $u = aksite_user_row($pdo, $uid);
        if (!$u) return false;
        if (function_exists('ak_user_is_platform')) return ak_user_is_platform($u);
        return !empty($u['is_super_admin']) || !empty($u['is_founder']) || !empty($u['is_platform_admin'])
            || in_array((string)($u['role'] ?? ''), ['super_admin', 'founder'], true);
    }
}

if (!function_exists('aksite_org')) {
    /** Ligne organizations (colonnes utiles au site) ; null si absente. */
    function aksite_org(PDO $pdo, int $org_id): ?array
    {
        if ($org_id <= 0) return null;
        try {
            $st = $pdo->prepare('SELECT * FROM organizations WHERE id = ? LIMIT 1');
            $st->execute([$org_id]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            return $o ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('aksite_org_state')) {
    /**
     * État de l'association pour la page publique : 'ok' | 'closed' (supprimée ou fermée) | 'suspended'
     * (suspendue À LA MAIN par l'équipe, motif renseigné). La fin d'essai passe aussi l'association en
     * « suspended », mais SANS motif (app-context.php) : ce n'est pas une suspension, le site reste visible.
     */
    function aksite_org_state(?array $org): string
    {
        if (!$org) return 'closed';
        if (!empty($org['deleted_at'])) return 'closed';
        $status = (string)($org['status'] ?? '');
        if ($status === 'cancelled') return 'closed';
        if ($status === 'suspended' && trim((string)($org['suspended_reason'] ?? '')) !== '') return 'suspended';
        return 'ok';
    }
}

if (!function_exists('aksite_billing_state')) {
    /**
     * Facturation de l'option, lue directement (sans dépendre du lot facturation) :
     *   null      → table de facturation absente (aucune contrainte) ;
     *   'live'    → une ligne active ou en retard ;
     *   'ended'   → la dernière ligne (hors abandon) est terminée ;
     *   'none'    → aucune ligne vivante (commande en attente de règlement, abandonnée, ou rien).
     */
    function aksite_billing_state(PDO $pdo, int $org_id): ?string
    {
        if (!aksite_table_exists($pdo, 'asso_site_subscriptions')) return null;
        try {
            $st = $pdo->prepare("SELECT status FROM asso_site_subscriptions WHERE org_id = ? AND status <> 'abandoned' ORDER BY id DESC LIMIT 5");
            $st->execute([$org_id]);
            $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return 'none';
        }
        foreach ($rows as $s) if (in_array($s, ['active', 'overdue'], true)) return 'live';
        if ($rows && $rows[0] === 'ended') return 'ended';
        return 'none';
    }
}

if (!function_exists('aksite_decode')) {
    /** JSON du contenu → tableau (vide si absent ou illisible). */
    function aksite_decode(?string $json): array
    {
        if ($json === null || $json === '') return [];
        $d = json_decode($json, true);
        return is_array($d) ? $d : [];
    }
}

if (!function_exists('aksite_encode')) {
    function aksite_encode(array $content): string
    {
        return (string)json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

/* =============================================================================================
 * Tables, lecture
 * ============================================================================================= */

if (!function_exists('ak_site_tables_ready')) {
    /** Les tables de l'option existent-elles (org_sites) ? Mis en cache. */
    function ak_site_tables_ready(PDO $pdo): bool
    {
        return aksite_table_exists($pdo, 'org_sites');
    }
}

if (!function_exists('ak_site_get')) {
    /** Site de l'association, ou null (aucun site, ou tables absentes). */
    function ak_site_get(PDO $pdo, int $org_id): ?array
    {
        if ($org_id <= 0 || !ak_site_tables_ready($pdo)) return null;
        try {
            $st = $pdo->prepare('SELECT * FROM org_sites WHERE org_id = ? LIMIT 1');
            $st->execute([$org_id]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ak_site_by_slug')) {
    /**
     * Site par son adresse. Trouvé par l'ancienne adresse (previous_slug) : clé `_redirect => true`
     * (site.php renvoie alors une 301 vers l'adresse actuelle).
     */
    function ak_site_by_slug(PDO $pdo, string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '' || !preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/', $slug)) return null;
        if (!ak_site_tables_ready($pdo)) return null;
        try {
            $st = $pdo->prepare('SELECT * FROM org_sites WHERE slug = ? LIMIT 1');
            $st->execute([$slug]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
            $st = $pdo->prepare('SELECT * FROM org_sites WHERE previous_slug = ? ORDER BY id DESC LIMIT 1');
            $st->execute([$slug]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) { $row['_redirect'] = true; return $row; }
        } catch (Throwable $e) {}
        return null;
    }
}

if (!function_exists('aksite_normalize_host')) {
    /** Nom d'hôte en minuscules, sans port ni point final ; '' si invalide. */
    function aksite_normalize_host(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('/:\d+$/', '', $host);
        $host = rtrim((string)$host, '.');
        if ($host === '' || strlen($host) > 191) return '';
        if (!preg_match('/^(?=.{4,191}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) return '';
        return $host;
    }
}

if (!function_exists('aksite_base_host')) {
    /** Hôte de AK_SITE_BASE_URL (assokit.fr). */
    function aksite_base_host(): string
    {
        return strtolower((string)(parse_url(AK_SITE_BASE_URL, PHP_URL_HOST) ?: 'assokit.fr'));
    }
}

if (!function_exists('ak_site_by_host')) {
    /**
     * Site servi par un nom d'hôte : domaine personnel ACTIF (correspondance exacte), ou
     * <adresse>.assokit.fr quand les sous-domaines sont ouverts (AK_SITE_SUBDOMAINS_LIVE).
     */
    function ak_site_by_host(PDO $pdo, string $host): ?array
    {
        $host = aksite_normalize_host($host);
        if ($host === '' || !ak_site_tables_ready($pdo)) return null;
        $base = aksite_base_host();
        if ($host === $base || $host === 'www.' . $base) return null;
        try {
            $st = $pdo->prepare('SELECT * FROM org_sites WHERE custom_domain = ? AND custom_domain_active = 1 LIMIT 1');
            $st->execute([$host]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        } catch (Throwable $e) {
            return null;
        }
        if (AK_SITE_SUBDOMAINS_LIVE) {
            $suffix = '.' . $base;
            if (substr($host, -strlen($suffix)) === $suffix) {
                $label = substr($host, 0, -strlen($suffix));
                if (strpos($label, '.') === false) {
                    $row = ak_site_by_slug($pdo, $label);
                    if ($row && empty($row['_redirect'])) return $row;
                }
            }
        }
        return null;
    }
}

/* =============================================================================================
 * Adresse (slug)
 * ============================================================================================= */

if (!function_exists('ak_site_reserved_slugs')) {
    /** Adresses interdites : liste des sous-domaines réservés (domain-helpers.php) + noms techniques. */
    function ak_site_reserved_slugs(): array
    {
        // Recopie de ak_validate_subdomain_slug (domain-helpers.php) : ne pas modifier ce fichier-là.
        $subdomains = ['www', 'admin', 'api', 'mail', 'webmail', 'cpanel',
                       'app', 'dashboard', 'login', 'signup', 'support',
                       'help', 'docs', 'blog', 'contact', 'pro', 'shop',
                       'store', 'demo', 'test', 'staging', 'dev', 'beta',
                       'assokit', 'rbps', 'security', 'webhooks', 'cdn'];
        $technical = ['send', 'site', 'ftp', 'smtp', 'imap', 'pop', 'autodiscover', 'autoconfig', 'whm', 'webdisk',
                      'cpcalendars', 'cpcontacts', 'ns1', 'ns2', 'mx', 'assets', 'uploads', 'static', 'img', 'media',
                      'status', 'fondateur', 'super-admin', 'paiement', 'stripe', 'www', 'mail', 'webmail', 'cpanel',
                      'admin', 'api', 'app'];
        return array_values(array_unique(array_merge($subdomains, $technical)));
    }
}

if (!function_exists('ak_site_validate_slug')) {
    /** null si l'adresse est valide, sinon le message à afficher. */
    function ak_site_validate_slug(string $slug): ?string
    {
        if ($slug === '') return 'Choisissez une adresse pour votre site.';
        $len = strlen($slug);
        if ($len < 3) return 'L’adresse doit compter au moins 3 caractères.';
        if ($len > 40) return 'L’adresse ne peut pas dépasser 40 caractères.';
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/', $slug)) {
            return 'L’adresse ne peut contenir que des lettres minuscules sans accent, des chiffres et des tirets (ni au début ni à la fin).';
        }
        if (strpos($slug, '--') !== false) return 'L’adresse ne peut pas contenir deux tirets à la suite.';
        if (in_array($slug, ak_site_reserved_slugs(), true)) return 'Cette adresse est réservée. Choisissez-en une autre.';
        return null;
    }
}

if (!function_exists('aksite_slugify')) {
    /** Nom libre → adresse candidate (translittération, minuscules, tirets). */
    function aksite_slugify(string $s): string
    {
        $s = trim($s);
        if (function_exists('mb_scrub')) $s = mb_scrub($s, 'UTF-8');
        $map = ['à'=>'a','á'=>'a','â'=>'a','ä'=>'a','ã'=>'a','å'=>'a','æ'=>'ae','ç'=>'c','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e',
                'ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','ø'=>'o','œ'=>'oe',
                'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y','ß'=>'ss','’'=>'-','\''=>'-','&'=>'-et-'];
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, $map);
        if (function_exists('iconv') && preg_match('/[^\x00-\x7F]/', $s)) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($t) && $t !== '') $s = strtolower($t);
        }
        $s = preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = preg_replace('/-{2,}/', '-', (string)$s);
        $s = trim((string)$s, '-');
        if (strlen($s) > 40) $s = rtrim(substr($s, 0, 40), '-');
        return $s;
    }
}

if (!function_exists('aksite_slug_taken')) {
    /** Adresse déjà utilisée (ou gardée en redirection) par un AUTRE site ? */
    function aksite_slug_taken(PDO $pdo, string $slug, int $org_id): bool
    {
        if (!ak_site_tables_ready($pdo)) return false;
        try {
            $st = $pdo->prepare('SELECT 1 FROM org_sites WHERE (slug = ? OR previous_slug = ?) AND org_id <> ? LIMIT 1');
            $st->execute([$slug, $slug, $org_id]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_site_suggest_slug')) {
    /** Adresse proposée : celle du site s'il existe, sinon l'identifiant de l'association ou son nom. */
    function ak_site_suggest_slug(PDO $pdo, int $org_id): string
    {
        $site = ak_site_get($pdo, $org_id);
        if ($site) return (string)$site['slug'];
        $org = aksite_org($pdo, $org_id) ?: [];
        $cands = [];
        foreach ([(string)($org['slug'] ?? ''), (string)($org['name'] ?? ''), (string)($org['legal_name'] ?? '')] as $raw) {
            $c = aksite_slugify(strtolower($raw));
            if ($c !== '') $cands[] = $c;
        }
        $cands[] = 'asso-' . $org_id;
        foreach ($cands as $c) {
            if (ak_site_validate_slug($c) !== null) continue;
            if (!aksite_slug_taken($pdo, $c, $org_id)) return $c;
            for ($i = 2; $i <= 30; $i++) {
                $sfx = '-' . $i;
                $try = rtrim(substr($c, 0, 40 - strlen($sfx)), '-') . $sfx;
                if (ak_site_validate_slug($try) === null && !aksite_slug_taken($pdo, $try, $org_id)) return $try;
            }
        }
        return 'asso-' . $org_id . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
    }
}

if (!function_exists('aksite_default_content')) {
    /** Brouillon de départ (schéma v2, modèle Horizon, palette Sarcelle), prérempli avec les informations de l'association. */
    function aksite_default_content(PDO $pdo, int $org_id): array
    {
        $org = aksite_org($pdo, $org_id) ?: [];
        $name = aksite_text($org['name'] ?? '', 120);
        $email = (string)($org['billing_email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
        $addr = trim(implode(', ', array_filter([
            trim((string)($org['billing_address_street'] ?? '')),
            trim(trim((string)($org['billing_address_zip'] ?? '')) . ' ' . trim((string)($org['billing_address_city'] ?? ''))),
        ])));
        $director = trim((string)($org['president_first_name'] ?? '') . ' ' . (string)($org['president_last_name'] ?? ''));
        $phone = aksite_text($org['billing_phone'] ?? '', 30);
        if ($phone !== '' && !preg_match('/^[0-9 +().\-]{4,30}$/', $phone)) $phone = '';
        $tpl = ak_site_default_template_id();
        $pal = ak_site_template($tpl)['palettes'][0];
        return [
            'v' => 2,
            'design' => ['template' => $tpl, 'palette' => $pal['id'], 'primary' => $pal['primary'], 'accent' => $pal['accent'],
                         'font' => ak_site_template($tpl)['default_font'], 'logo_image_id' => null, 'hide_logo' => false, 'short_name' => ''],
            'hero' => ['kicker' => '', 'title' => $name, 'subtitle' => '', 'image_id' => null, 'cta' => $email !== '' ? 'contact' : 'none',
                       'cta_label' => '', 'cta_url' => '', 'cta2' => 'none', 'cta2_label' => ''],
            'sections' => [
                ['id' => 'presentation-1', 'type' => 'presentation', 'title' => 'Qui sommes-nous ?', 'intro' => '', 'visible' => true,
                 'text' => '', 'image_id' => null, 'points' => []],
                ['id' => 'evenements-1', 'type' => 'evenements', 'title' => 'Nos prochains événements', 'intro' => '', 'visible' => true, 'limit' => 6],
                ['id' => 'contact-1', 'type' => 'contact', 'title' => 'Nous contacter', 'intro' => '', 'visible' => true,
                 'email' => $email, 'phone' => $phone, 'adresse' => aksite_text($addr, 300, true), 'map' => true],
            ],
            'reseaux' => [],
            'legal' => ['directeur_publication' => aksite_text($director, 120), 'email_contact' => $email],
            'seo' => ['title' => '', 'description' => ''],
        ];
    }
}

if (!function_exists('ak_site_ensure')) {
    /**
     * Crée le site (brouillon) de l'association s'il n'existe pas. Site déjà présent (reprise après une
     * fin d'option) : la même ligne est rendue, adresse inchangée.
     * @return array{ok:bool, site_id:int, error:string}
     */
    function ak_site_ensure(PDO $pdo, int $org_id, string $slug, int $actor): array
    {
        if ($org_id <= 0) return ['ok' => false, 'site_id' => 0, 'error' => 'Association inconnue.'];
        if (!ak_site_tables_ready($pdo)) return ['ok' => false, 'site_id' => 0, 'error' => 'L’option Site internet n’est pas encore disponible.'];
        $site = ak_site_get($pdo, $org_id);
        if ($site) return ['ok' => true, 'site_id' => (int)$site['id'], 'error' => ''];

        $slug = trim($slug);
        $err = ak_site_validate_slug($slug);
        if ($err !== null) return ['ok' => false, 'site_id' => 0, 'error' => $err];
        if (!aksite_org($pdo, $org_id)) return ['ok' => false, 'site_id' => 0, 'error' => 'Association inconnue.'];
        if (aksite_slug_taken($pdo, $slug, $org_id)) return ['ok' => false, 'site_id' => 0, 'error' => 'Cette adresse est déjà prise.'];

        try {
            $st = $pdo->prepare("INSERT INTO org_sites (org_id, slug, status, content_draft, draft_updated_at, draft_updated_by, created_at, updated_at)
                                 VALUES (?, ?, 'draft', ?, NOW(), ?, NOW(), NOW())");
            $st->execute([$org_id, $slug, aksite_encode(aksite_default_content($pdo, $org_id)), $actor > 0 ? $actor : null]);
            $id = (int)$pdo->lastInsertId();
        } catch (PDOException $e) {
            $dup = ((int)($e->errorInfo[1] ?? 0) === 1062);
            if ($dup) {
                // Course : le site de cette association vient d'être créé par une autre requête.
                $site = ak_site_get($pdo, $org_id);
                if ($site) return ['ok' => true, 'site_id' => (int)$site['id'], 'error' => ''];
                return ['ok' => false, 'site_id' => 0, 'error' => 'Cette adresse est déjà prise.'];
            }
            error_log('[site] ak_site_ensure : ' . $e->getMessage());
            return ['ok' => false, 'site_id' => 0, 'error' => 'Le site n’a pas pu être créé. Réessayez dans un instant.'];
        }
        ak_site_log($pdo, $id, $org_id, $actor > 0 ? $actor : null, 'created', ['slug' => $slug]);
        return ['ok' => true, 'site_id' => $id, 'error' => ''];
    }
}

/* =============================================================================================
 * Adresses publiques
 * ============================================================================================= */

if (!function_exists('ak_site_public_url')) {
    /** Adresse canonique : domaine personnel actif > sous-domaine (si ouvert) > assokit.fr/site/<adresse>. */
    function ak_site_public_url(array $site): string
    {
        $dom = strtolower(trim((string)($site['custom_domain'] ?? '')));
        if ($dom !== '' && !empty($site['custom_domain_active']) && aksite_normalize_host($dom) === $dom) {
            return 'https://' . $dom . '/';
        }
        $slug = (string)($site['slug'] ?? '');
        if (AK_SITE_SUBDOMAINS_LIVE) return 'https://' . $slug . '.' . aksite_base_host() . '/';
        return rtrim(AK_SITE_BASE_URL, '/') . '/site/' . $slug;
    }
}

if (!function_exists('ak_site_mentions_url')) {
    /** Adresse canonique de la page « Mentions légales » du site. */
    function ak_site_mentions_url(array $site): string
    {
        $u = ak_site_public_url($site);
        return substr($u, -1) === '/' ? $u . 'mentions-legales' : $u . '/mentions-legales';
    }
}

if (!function_exists('ak_site_preview_url')) {
    /**
     * Aperçu du brouillon (réservé à l'association et à l'équipe Assokit). $tpl : aperçu du brouillon dans
     * un AUTRE modèle (rien n'est enregistré ; site.php n'honore « modele » qu'en aperçu autorisé).
     */
    function ak_site_preview_url(array $site, ?string $tpl = null): string
    {
        $u = '/site/' . rawurlencode((string)($site['slug'] ?? '')) . '?apercu=1';
        if ($tpl !== null && in_array($tpl, AK_SITE_TEMPLATE_IDS, true)) $u .= '&modele=' . $tpl;
        return $u;
    }
}

if (!function_exists('ak_site_demo_url')) {
    /** Page de démonstration publique d'un modèle (contenu fictif, sans base ni session). */
    function ak_site_demo_url(string $tpl): string
    {
        return '/site-demo.php?modele=' . aksite_template_id($tpl);
    }
}

/* =============================================================================================
 * Visibilité et états
 * ============================================================================================= */

if (!function_exists('ak_site_is_public')) {
    /**
     * Le site est-il visible du public ? Statut « online », contenu publié, association ni supprimée,
     * ni fermée, ni suspendue par l'équipe, et (table de facturation absente OU une ligne active/en retard).
     */
    function ak_site_is_public(PDO $pdo, array $site): bool
    {
        if (($site['status'] ?? '') !== 'online') return false;
        if (trim((string)($site['content_live'] ?? '')) === '' || !aksite_decode($site['content_live'] ?? null)) return false;
        $org_id = (int)($site['org_id'] ?? 0);
        if (aksite_org_state(aksite_org($pdo, $org_id)) !== 'ok') return false;
        $billing = aksite_billing_state($pdo, $org_id);
        return $billing === null || $billing === 'live';
    }
}

if (!function_exists('aksite_public_state')) {
    /**
     * Réponse de la page publique : ['code' => 200|404|410|503, 'kind' => 'ok'|'unknown'|'draft'|'unavailable'|'gone'].
     * 404 : brouillon (jamais publié) ; 503 : hors ligne pour suspension ou impayé, association suspendue
     * par l'équipe, ou facturation non active ; 410 : option terminée, association fermée ou supprimée.
     */
    function aksite_public_state(PDO $pdo, array $site): array
    {
        $org_state = aksite_org_state(aksite_org($pdo, (int)$site['org_id']));
        if ($org_state === 'closed') return ['code' => 410, 'kind' => 'gone'];
        $status = (string)($site['status'] ?? 'draft');
        if ($status === 'offline') {
            return in_array((string)$site['offline_reason'], ['ended', 'org_closed'], true)
                ? ['code' => 410, 'kind' => 'gone'] : ['code' => 503, 'kind' => 'unavailable'];
        }
        if ($status !== 'online' || !aksite_decode($site['content_live'] ?? null)) return ['code' => 404, 'kind' => 'draft'];
        if ($org_state === 'suspended') return ['code' => 503, 'kind' => 'unavailable'];
        $billing = aksite_billing_state($pdo, (int)$site['org_id']);
        if ($billing === 'ended') return ['code' => 410, 'kind' => 'gone'];
        if ($billing === 'none') return ['code' => 503, 'kind' => 'unavailable'];
        return ['code' => 200, 'kind' => 'ok'];
    }
}

if (!function_exists('ak_site_status_label')) {
    /** État du site en français, SANS prix. */
    function ak_site_status_label(array $site): string
    {
        $status = (string)($site['status'] ?? 'draft');
        if ($status === 'online') return 'En ligne';
        if ($status === 'offline') {
            switch ((string)($site['offline_reason'] ?? '')) {
                case 'founder':    return 'Hors ligne (suspendu par l’équipe Assokit)';
                case 'unpaid':     return 'Hors ligne (paiement de l’option en attente)';
                case 'ended':      return 'Hors ligne (option terminée)';
                case 'org_closed': return 'Hors ligne (espace fermé)';
            }
            return 'Hors ligne';
        }
        return 'En préparation';
    }
}

if (!function_exists('ak_site_legal_missing')) {
    /**
     * Informations légales manquantes pour publier (mentions légales obligatoires) : liste de libellés.
     * Vide = la publication est possible. $content : contenu à publier (par défaut, le brouillon).
     */
    function ak_site_legal_missing(PDO $pdo, int $org_id, ?array $content = null): array
    {
        $missing = [];
        $org = aksite_org($pdo, $org_id) ?: [];
        if ($content === null) {
            $site = ak_site_get($pdo, $org_id);
            $content = $site ? aksite_decode($site['content_draft'] ?? null) : [];
        }
        if (trim((string)($org['name'] ?? '')) === '') $missing[] = 'Nom de la structure (Paramètres › Organisation)';
        $street = trim((string)($org['billing_address_street'] ?? ''));
        $city = trim((string)($org['billing_address_city'] ?? ''));
        if ($street === '' || $city === '') $missing[] = 'Adresse du siège (Paramètres › Organisation)';
        $ids = trim((string)($org['rna_number'] ?? '')) . trim((string)($org['siren'] ?? '')) . trim((string)($org['siret'] ?? ''));
        if ($ids === '') $missing[] = 'Numéro RNA, SIREN ou SIRET (Paramètres › Organisation)';
        $legal = is_array($content['legal'] ?? null) ? $content['legal'] : [];
        if (trim((string)($legal['directeur_publication'] ?? '')) === '') $missing[] = 'Directeur ou directrice de la publication (rubrique « Informations légales » ci-dessous)';
        $mail = (string)($legal['email_contact'] ?? '');
        if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) $missing[] = 'Adresse e-mail de contact des mentions légales (rubrique « Informations légales » ci-dessous)';
        return $missing;
    }
}

if (!function_exists('ak_site_log')) {
    /** Journal (org_site_log). Silencieux en cas d'erreur. */
    function ak_site_log(PDO $pdo, ?int $site_id, int $org_id, ?int $actor, string $action, array $details = []): void
    {
        if (!aksite_table_exists($pdo, 'org_site_log')) return;
        try {
            $pdo->prepare('INSERT INTO org_site_log (site_id, org_id, actor_user_id, action, details_json, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
                ->execute([$site_id ?: null, $org_id, ($actor && $actor > 0) ? $actor : null, substr($action, 0, 40),
                           $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
        } catch (Throwable $e) {
            error_log('[site] journal : ' . $e->getMessage());
        }
    }
}

/* =============================================================================================
 * Publication
 * ============================================================================================= */

if (!function_exists('ak_site_founder_go_live')) {
    /**
     * Première mise en ligne par l'équipe Assokit (après préparation du site). Copie le brouillon vers la
     * version publiée si besoin, contrôle les mentions légales, puis passe le site « online ».
     * Ne contrôle PAS la facturation : l'appelant vérifie ak_site_billing_allows_online().
     * @return array{ok:bool, error:string}
     */
    function ak_site_founder_go_live(PDO $pdo, int $org_id, int $actor): array
    {
        $site = ak_site_get($pdo, $org_id);
        if (!$site) return ['ok' => false, 'error' => 'Aucun site pour cette association.'];
        if (aksite_org_state(aksite_org($pdo, $org_id)) === 'closed') return ['ok' => false, 'error' => 'L’association est fermée.'];
        if ($site['status'] === 'online' && aksite_decode($site['content_live'] ?? null)) return ['ok' => true, 'error' => ''];

        $live = aksite_decode($site['content_live'] ?? null);
        $copy = empty($site['first_online_at']) || !$live;
        $content = $copy ? aksite_decode($site['content_draft'] ?? null) : $live;
        if (!$content) return ['ok' => false, 'error' => 'Le contenu du site est vide : préparez-le d’abord.'];
        $content = ak_site_sanitize_content($content, $pdo, $org_id, $ignored, ['site' => $site]);
        $missing = ak_site_legal_missing($pdo, $org_id, $content);
        if ($missing) return ['ok' => false, 'error' => 'Informations légales à compléter : ' . implode(' ; ', $missing) . '.'];
        $todo = ak_site_placeholder_report($content);
        if ($todo) return ['ok' => false, 'error' => 'Texte d’exemple à remplacer : ' . implode(' ; ', array_map(static fn($t) => '« ' . $t['label'] . ' »', $todo)) . '.'];

        try {
            $sql = "UPDATE org_sites SET status = 'online', offline_reason = NULL, offline_at = NULL,
                           first_online_at = COALESCE(first_online_at, NOW()), updated_at = NOW()"
                 . ($copy ? ", content_live = ?, published_at = NOW(), published_by_user_id = ?" : '')
                 . " WHERE id = ?";
            $args = $copy ? [aksite_encode($content), $actor > 0 ? $actor : null, (int)$site['id']] : [(int)$site['id']];
            $pdo->prepare($sql)->execute($args);
        } catch (Throwable $e) {
            error_log('[site] mise en ligne : ' . $e->getMessage());
            return ['ok' => false, 'error' => 'La mise en ligne a échoué. Réessayez dans un instant.'];
        }
        ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'go_live', ['slug' => $site['slug'], 'copied_draft' => $copy]);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_publish')) {
    /**
     * Republication par l'association : le brouillon devient la version publiée. Site déjà en ligne
     * seulement (la première mise en ligne est faite par l'équipe Assokit).
     * @return array{ok:bool, error:string}
     */
    function ak_site_publish(PDO $pdo, int $org_id, int $actor): array
    {
        $site = ak_site_get($pdo, $org_id);
        if (!$site) return ['ok' => false, 'error' => 'Aucun site pour cette association.'];
        if ($site['status'] !== 'online') {
            return ['ok' => false, 'error' => $site['status'] === 'draft'
                ? 'Votre site sera mis en ligne par l’équipe Assokit. Vous pourrez ensuite publier vos modifications vous-même.'
                : 'Votre site est hors ligne : les modifications ne peuvent pas être publiées pour le moment.'];
        }
        $content = aksite_decode($site['content_draft'] ?? null);
        if (!$content) return ['ok' => false, 'error' => 'Le brouillon est vide.'];
        $content = ak_site_sanitize_content($content, $pdo, $org_id, $ignored, ['site' => $site]);
        $missing = ak_site_legal_missing($pdo, $org_id, $content);
        if ($missing) return ['ok' => false, 'error' => 'Complétez d’abord vos informations légales : ' . implode(' ; ', $missing) . '.'];
        $todo = ak_site_placeholder_report($content);
        if ($todo) {
            return ['ok' => false, 'error' => 'Texte d’exemple à remplacer avant de publier : '
                . implode(' ; ', array_map(static fn($t) => '« ' . $t['label'] . ' »', $todo))
                . '. Remplacez ces consignes par vos propres textes, ou masquez la section.'];
        }
        try {
            $pdo->prepare('UPDATE org_sites SET content_live = ?, published_at = NOW(), published_by_user_id = ?, updated_at = NOW() WHERE id = ?')
                ->execute([aksite_encode($content), $actor > 0 ? $actor : null, (int)$site['id']]);
        } catch (Throwable $e) {
            error_log('[site] publication : ' . $e->getMessage());
            return ['ok' => false, 'error' => 'La publication a échoué. Réessayez dans un instant.'];
        }
        ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'published');
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_set_offline')) {
    /**
     * Met le site hors ligne. $reason : founder | unpaid | ended | org_closed. Idempotent ; un motif plus
     * fort n'est jamais remplacé par un motif plus faible (unpaid < founder < ended < org_closed) : un site
     * suspendu par l'équipe ne revient pas en ligne parce qu'un impayé est réglé. Un site jamais mis en
     * ligne (brouillon) reste un brouillon : rien n'est public.
     */
    function ak_site_set_offline(PDO $pdo, int $org_id, string $reason, ?int $actor = null): bool
    {
        $rank = ['unpaid' => 1, 'founder' => 2, 'ended' => 3, 'org_closed' => 4];
        if (!isset($rank[$reason])) return false;
        $site = ak_site_get($pdo, $org_id);
        if (!$site) return false;
        if ($site['status'] === 'draft') {
            ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'offline', ['reason' => $reason, 'note' => 'brouillon, rien à retirer']);
            return true;
        }
        if ($site['status'] === 'offline') {
            $cur = (string)($site['offline_reason'] ?? '');
            if (($rank[$cur] ?? 0) >= $rank[$reason]) return true;
        }
        try {
            $pdo->prepare("UPDATE org_sites SET status = 'offline', offline_reason = ?, offline_at = NOW(), updated_at = NOW() WHERE id = ?")
                ->execute([$reason, (int)$site['id']]);
        } catch (Throwable $e) {
            error_log('[site] mise hors ligne : ' . $e->getMessage());
            return false;
        }
        ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'offline', ['reason' => $reason, 'previous' => $site['status'] . ($site['offline_reason'] ? '/' . $site['offline_reason'] : '')]);
        return true;
    }
}

if (!function_exists('ak_site_set_online')) {
    /**
     * Remet en ligne un site déjà mis en ligne une fois. Refusé si : jamais mis en ligne ou contenu publié
     * absent ; suspendu par l'équipe et l'acteur n'est pas un compte plateforme ; association fermée ;
     * table de facturation présente sans ligne active ou en retard.
     * @return array{ok:bool, error:string}
     */
    function ak_site_set_online(PDO $pdo, int $org_id, ?int $actor = null): array
    {
        $site = ak_site_get($pdo, $org_id);
        if (!$site) return ['ok' => false, 'error' => 'Aucun site pour cette association.'];
        if ($site['status'] === 'online') return ['ok' => true, 'error' => ''];
        if (empty($site['first_online_at']) || !aksite_decode($site['content_live'] ?? null)) {
            return ['ok' => false, 'error' => 'Ce site n’a jamais été mis en ligne : utilisez « Mettre en ligne ».'];
        }
        if (($site['offline_reason'] ?? '') === 'founder' && !aksite_actor_is_platform($pdo, $actor)) {
            return ['ok' => false, 'error' => 'Ce site a été suspendu par l’équipe Assokit : seule l’équipe peut le rétablir.'];
        }
        if (aksite_org_state(aksite_org($pdo, $org_id)) === 'closed') return ['ok' => false, 'error' => 'L’association est fermée.'];
        $billing = aksite_billing_state($pdo, $org_id);
        if ($billing !== null && $billing !== 'live') {
            return ['ok' => false, 'error' => 'Aucun abonnement actif à l’option Site internet pour cette association.'];
        }
        try {
            $pdo->prepare("UPDATE org_sites SET status = 'online', offline_reason = NULL, offline_at = NULL, updated_at = NOW() WHERE id = ?")
                ->execute([(int)$site['id']]);
        } catch (Throwable $e) {
            error_log('[site] remise en ligne : ' . $e->getMessage());
            return ['ok' => false, 'error' => 'La remise en ligne a échoué. Réessayez dans un instant.'];
        }
        ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'online', ['previous_reason' => $site['offline_reason']]);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_change_slug')) {
    /**
     * Change l'adresse du site. Par l'association : seulement avant la première mise en ligne. Par l'équipe
     * Assokit (compte plateforme) : à tout moment ; l'ancienne adresse d'un site déjà en ligne est gardée en
     * redirection 301 (previous_slug).
     * @return array{ok:bool, error:string}
     */
    function ak_site_change_slug(PDO $pdo, int $org_id, string $slug, int $actor): array
    {
        $site = ak_site_get($pdo, $org_id);
        if (!$site) return ['ok' => false, 'error' => 'Aucun site pour cette association.'];
        $slug = trim($slug);
        if ($slug === (string)$site['slug']) return ['ok' => true, 'error' => ''];
        $err = ak_site_validate_slug($slug);
        if ($err !== null) return ['ok' => false, 'error' => $err];
        $platform = aksite_actor_is_platform($pdo, $actor);
        if (!empty($site['first_online_at']) && !$platform) {
            return ['ok' => false, 'error' => 'L’adresse ne peut plus être modifiée après la mise en ligne. Écrivez-nous si vous devez la changer.'];
        }
        if (aksite_slug_taken($pdo, $slug, $org_id)) return ['ok' => false, 'error' => 'Cette adresse est déjà prise.'];
        $prev = !empty($site['first_online_at']) ? (string)$site['slug'] : ($site['previous_slug'] ?? null);
        if ($prev === $slug) $prev = null;
        try {
            $pdo->prepare('UPDATE org_sites SET slug = ?, previous_slug = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$slug, $prev, (int)$site['id']]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'Cette adresse est déjà prise.'];
            error_log('[site] changement d’adresse : ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Le changement d’adresse a échoué.'];
        }
        ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'slug_changed', ['from' => $site['slug'], 'to' => $slug]);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_set_custom_domain')) {
    /**
     * Domaine personnel (saisi par le fondateur une fois l'alias et le certificat posés dans cPanel).
     * $domain vide ou null : retiré. Jamais un nom d'assokit.fr.
     * @return array{ok:bool, error:string}
     */
    function ak_site_set_custom_domain(PDO $pdo, int $org_id, ?string $domain, bool $active, int $actor): array
    {
        $site = ak_site_get($pdo, $org_id);
        if (!$site) return ['ok' => false, 'error' => 'Aucun site pour cette association.'];
        $raw = strtolower(trim((string)$domain));
        $raw = preg_replace('#^https?://#', '', $raw);
        $raw = preg_replace('#[/?\#].*$#', '', (string)$raw);
        $dom = null;
        if ($raw !== '') {
            $dom = aksite_normalize_host($raw);
            if ($dom === '') return ['ok' => false, 'error' => 'Nom de domaine invalide (exemple : mon-association.fr).'];
            $base = aksite_base_host();
            if ($dom === $base || substr($dom, -strlen('.' . $base)) === '.' . $base) {
                return ['ok' => false, 'error' => 'Ce nom de domaine appartient à Assokit.'];
            }
        }
        $active = $dom !== null && $active;
        try {
            $pdo->prepare('UPDATE org_sites SET custom_domain = ?, custom_domain_active = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$dom, $active ? 1 : 0, (int)$site['id']]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'Ce nom de domaine est déjà utilisé par un autre site.'];
            error_log('[site] domaine : ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Le domaine n’a pas pu être enregistré.'];
        }
        ak_site_log($pdo, (int)$site['id'], $org_id, $actor, 'domain_set', ['domain' => $dom, 'active' => $active]);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_nav_visible')) {
    /**
     * Entrée « Site internet » du menu : tables prêtes, administrateur ou coordinateur, hors appli et compte
     * d'examen, et (un site existe OU l'option est proposée à la vente, lue dans asso_options).
     */
    function ak_site_nav_visible(PDO $pdo, int $org_id, string $role): bool
    {
        if ($org_id <= 0 || !in_array($role, ['admin', 'coordinator'], true)) return false;
        if (!ak_site_tables_ready($pdo)) return false;
        if (function_exists('ak_billing_hidden') && ak_billing_hidden()) return false;
        if (ak_site_get($pdo, $org_id)) return true;
        return aksite_option_sellable($pdo);
    }
}

if (!function_exists('aksite_option_sellable')) {
    /** L'option est-elle proposée à la vente (asso_options.is_sellable, lu directement) ? */
    function aksite_option_sellable(PDO $pdo): bool
    {
        if (!aksite_table_exists($pdo, 'asso_options')) return false;
        try {
            $st = $pdo->prepare("SELECT is_sellable FROM asso_options WHERE slug = 'site-internet' LIMIT 1");
            $st->execute();
            return (int)$st->fetchColumn() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/* =============================================================================================
 * Modèles de site (registre) : Élan, Scène, Lien, Éveil, Horizon
 * ---------------------------------------------------------------------------------------------
 * Chaque modèle vit dans site-templates/<id>/ : manifest.php (identité, palettes), sample.php
 * (contenu d'exemple neutre), demo.php (page de démonstration) et ses gabarits. Ces fichiers sont
 * lus par un require isolé, mis en cache, et TOLÉRÉS ABSENTS : la table de secours ci-dessous prend
 * le relais (nom, cible, palette Sarcelle). Tout identifiant inconnu (dont l'ancien 'classique')
 * vaut 'horizon', le modèle par défaut, de structure équivalente à l'ancien gabarit unique.
 * ============================================================================================= */

if (!defined('AK_SITE_TEMPLATE_IDS')) define('AK_SITE_TEMPLATE_IDS', ['elan', 'scene', 'lien', 'eveil', 'horizon']);
if (!defined('AK_SITE_SECTION_LIMIT')) define('AK_SITE_SECTION_LIMIT', 20);
if (!defined('AK_SITE_CONTENT_MAX'))   define('AK_SITE_CONTENT_MAX', 256 * 1024);

if (!function_exists('ak_site_default_template_id')) {
    function ak_site_default_template_id(): string
    {
        return 'horizon';
    }
}

if (!function_exists('aksite_template_id')) {
    /** Identifiant de modèle valide ; tout le reste (NULL, '', 'classique', inconnu) ⇒ 'horizon'. */
    function aksite_template_id($id): string
    {
        return (is_string($id) && in_array($id, AK_SITE_TEMPLATE_IDS, true)) ? $id : ak_site_default_template_id();
    }
}

if (!function_exists('ak_site_template_fallbacks')) {
    /** Table de secours (utilisée si un manifeste manque ou est invalide). Noms et cibles FIXES. */
    function ak_site_template_fallbacks(): array
    {
        return [
            'elan'    => ['name' => 'Élan',    'target' => 'Sport & club',                        'default_font' => 'moderne',
                          'tagline' => 'Un site dynamique pour les clubs et associations sportives.'],
            'scene'   => ['name' => 'Scène',   'target' => 'Culture & événements',                'default_font' => 'classique',
                          'tagline' => 'Un site éditorial pour les structures culturelles et leurs programmes.'],
            'lien'    => ['name' => 'Lien',    'target' => 'Solidarité & humanitaire',            'default_font' => 'moderne',
                          'tagline' => 'Un site chaleureux pour les associations de solidarité.'],
            'eveil'   => ['name' => 'Éveil',   'target' => 'Éducation, jeunesse & loisirs',       'default_font' => 'arrondie',
                          'tagline' => 'Un site clair et joyeux pour l’éducation, la jeunesse et les loisirs.'],
            'horizon' => ['name' => 'Horizon', 'target' => 'Professionnel, fédération, TPE',      'default_font' => 'moderne',
                          'tagline' => 'Un site sobre et institutionnel pour les fédérations, réseaux et entreprises.'],
        ];
    }
}

if (!function_exists('aksite_template_dir')) {
    function aksite_template_dir(): string
    {
        return __DIR__ . '/site-templates';
    }
}

if (!function_exists('aksite_template_require')) {
    /**
     * Lit site-templates/<id>/<fichier>.php (manifest | sample | demo) par un require isolé : aucune variable
     * du code appelant n'est visible, toute sortie est jetée, une erreur rend null. Mis en cache.
     */
    function aksite_template_require(string $id, string $file): ?array
    {
        static $cache = [];
        if (!in_array($id, AK_SITE_TEMPLATE_IDS, true) || !in_array($file, ['manifest', 'sample', 'demo'], true)) return null;
        $key = $id . '/' . $file;
        if (array_key_exists($key, $cache)) return $cache[$key];
        $path = aksite_template_dir() . '/' . $id . '/' . $file . '.php';
        if (!is_file($path)) return $cache[$key] = null;
        $level = ob_get_level();
        ob_start();
        try {
            $r = (static function (string $__f) { return require $__f; })($path);
        } catch (Throwable $e) {
            error_log('[site] modèle ' . $key . ' illisible : ' . $e->getMessage());
            $r = null;
        }
        while (ob_get_level() > $level) ob_end_clean();
        return $cache[$key] = (is_array($r) ? $r : null);
    }
}

if (!function_exists('aksite_hex')) {
    /** Couleur '#RRGGBB' en majuscules, ou null. */
    function aksite_hex($v): ?string
    {
        return (is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}\z/', $v)) ? strtoupper($v) : null;
    }
}

if (!function_exists('aksite_sarcelle')) {
    function aksite_sarcelle(): array
    {
        return ['id' => 'sarcelle', 'label' => 'Sarcelle', 'primary' => '#0F766E', 'accent' => '#B45309'];
    }
}

if (!function_exists('aksite_validate_manifest')) {
    /** Manifeste validé ; table de secours + palette Sarcelle si absent ou invalide. Clé 'valid' : manifeste retenu. */
    function aksite_validate_manifest(string $id, ?array $m): array
    {
        $fb = ak_site_template_fallbacks()[$id] ?? ak_site_template_fallbacks()['horizon'];
        $base = [
            'id' => $id, 'name' => $fb['name'], 'target' => $fb['target'], 'tagline' => $fb['tagline'], 'description' => '',
            'bg' => '#FFFFFF', 'bg_alt' => '#F7F7F5', 'ink' => '#1F2933', 'dark' => false, 'default_font' => $fb['default_font'],
            'palettes' => [aksite_sarcelle()], 'suggested_sections' => ['presentation', 'activites', 'evenements', 'contact'],
            'thumb' => '/assets/sites/thumbs/' . $id . '.svg', 'css' => '/assets/sites/' . $id . '.css', 'valid' => false,
        ];
        if (!$m) return $base;
        $fonts = ak_site_fonts();
        $bg = aksite_hex($m['bg'] ?? null);
        $bg_alt = aksite_hex($m['bg_alt'] ?? null);
        $ink = aksite_hex($m['ink'] ?? null);
        $palettes = [];
        foreach (is_array($m['palettes'] ?? null) ? $m['palettes'] : [] as $p) {
            if (!is_array($p)) continue;
            $pid = (string)($p['id'] ?? '');
            $pp = aksite_hex($p['primary'] ?? null);
            $pa = aksite_hex($p['accent'] ?? null);
            if (!preg_match('/^[a-z0-9-]{2,20}$/', $pid) || in_array($pid, ['custom', 'structure'], true) || !$pp || !$pa) continue;
            if (isset($palettes[$pid])) continue;
            $label = aksite_text($p['label'] ?? '', 40);
            $palettes[$pid] = ['id' => $pid, 'label' => $label !== '' ? $label : $pid, 'primary' => $pp, 'accent' => $pa];
            if (count($palettes) >= 8) break;
        }
        $font = (string)($m['default_font'] ?? '');
        $thumb = (string)($m['thumb'] ?? '');
        $css = (string)($m['css'] ?? '');
        $ok = ($m['id'] ?? null) === $id && $bg && $bg_alt && $ink && $palettes && isset($fonts[$font])
            && preg_match('#^/assets/sites/thumbs/[a-z0-9-]+\.svg$#', $thumb) && preg_match('#^/assets/sites/[a-z0-9-]+\.css$#', $css);
        if (!$ok) {
            error_log('[site] manifeste du modèle « ' . $id . ' » invalide : table de secours utilisée.');
            return $base;
        }
        $palettes = array_values($palettes);
        if ($id === 'horizon' && $palettes[0]['id'] !== 'sarcelle') {
            // La 1re palette d'Horizon est TOUJOURS Sarcelle (couleurs par défaut des sites existants).
            $palettes = array_values(array_filter($palettes, static fn($p) => $p['id'] !== 'sarcelle'));
            array_unshift($palettes, aksite_sarcelle());
        }
        $types = ak_site_section_types();
        $suggested = [];
        foreach (is_array($m['suggested_sections'] ?? null) ? $m['suggested_sections'] : [] as $t) {
            if (is_string($t) && isset($types[$t]) && !in_array($t, $suggested, true)) $suggested[] = $t;
        }
        $tagline = aksite_text($m['tagline'] ?? '', 120);
        return [
            'id' => $id, 'name' => $fb['name'], 'target' => $fb['target'],
            'tagline' => $tagline !== '' ? $tagline : $fb['tagline'],
            'description' => aksite_text($m['description'] ?? '', 300),
            'bg' => $bg, 'bg_alt' => $bg_alt, 'ink' => $ink, 'dark' => !empty($m['dark']),
            'default_font' => $font, 'palettes' => $palettes,
            'suggested_sections' => $suggested ?: $base['suggested_sections'],
            'thumb' => $thumb, 'css' => $css, 'valid' => true,
        ];
    }
}

if (!function_exists('ak_site_templates')) {
    /** Les 5 modèles (manifestes validés), dans l'ordre d'affichage : id ⇒ manifeste. */
    function ak_site_templates(): array
    {
        static $all = null;
        if ($all !== null) return $all;
        $all = [];
        foreach (AK_SITE_TEMPLATE_IDS as $id) $all[$id] = aksite_validate_manifest($id, aksite_template_require($id, 'manifest'));
        return $all;
    }
}

if (!function_exists('ak_site_template')) {
    /** Manifeste d'un modèle (Horizon si identifiant inconnu). */
    function ak_site_template(?string $id): array
    {
        return ak_site_templates()[aksite_template_id($id)];
    }
}

if (!function_exists('ak_site_fonts')) {
    /** Polices proposées : id ⇒ ['label', 'head' (pile des titres), 'body' (pile du texte)]. Aucune police externe. */
    function ak_site_fonts(): array
    {
        $sys = 'system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,"Noto Sans",sans-serif';
        return [
            'moderne'     => ['label' => 'Moderne', 'head' => $sys, 'body' => $sys],
            'classique'   => ['label' => 'Classique', 'head' => '"AK Fraunces","Iowan Old Style","Palatino Linotype","Book Antiqua",Palatino,Georgia,"Noto Serif",serif', 'body' => $sys],
            'arrondie'    => ['label' => 'Arrondie', 'head' => '"AK Nunito",ui-rounded,"SF Pro Rounded","Arial Rounded MT Bold","Trebuchet MS",system-ui,sans-serif', 'body' => $sys],
            'geometrique' => ['label' => 'Géométrique', 'head' => '"AK Geist",' . $sys, 'body' => '"AK Geist",' . $sys],
        ];
    }
}

if (!function_exists('ak_site_template_sample')) {
    /** Contenu d'exemple d'un modèle (sample.php) : ['hero' => ['kicker','subtitle'], 'sections' => [...]] ; vide si absent. */
    function ak_site_template_sample(string $tpl): array
    {
        $s = aksite_template_require(aksite_template_id($tpl), 'sample') ?: [];
        $hero = is_array($s['hero'] ?? null) ? $s['hero'] : [];
        $types = ak_site_section_types();
        $secs = [];
        foreach (is_array($s['sections'] ?? null) ? $s['sections'] : [] as $sec) {
            if (is_array($sec) && isset($types[(string)($sec['type'] ?? '')])) $secs[] = $sec;
        }
        return ['hero' => ['kicker' => aksite_text($hero['kicker'] ?? '', 80), 'subtitle' => aksite_text($hero['subtitle'] ?? '', 300, true)],
                'sections' => $secs];
    }
}

if (!function_exists('aksite_placeholder_key')) {
    /** Forme normalisée d'un texte pour le comparer aux textes d'exemple (espaces, apostrophes, casse). */
    function aksite_placeholder_key($s): string
    {
        if (!is_string($s)) return '';
        $s = str_replace(["\u{2019}", "\u{2018}", "\u{00A0}", "\u{202F}"], ["'", "'", ' ', ' '], $s);
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
    }
}

if (!function_exists('ak_site_sample_strings')) {
    /**
     * Textes d'exemple des 5 modèles (sample.php) : consignes à remplacer (« Présentez ici… », « Nom du
     * groupe », « Écrivez ici une question fréquente »…). Les TITRES de section n'en font pas partie (ils sont
     * de vrais titres). Ensemble [clé normalisée => true].
     */
    function ak_site_sample_strings(): array
    {
        static $set = null;
        if ($set !== null) return $set;
        $set = [];
        $add = static function ($v) use (&$set): void {
            $k = aksite_placeholder_key($v);
            if (mb_strlen($k, 'UTF-8') >= 3) $set[$k] = true;
        };
        foreach (AK_SITE_TEMPLATE_IDS as $tpl) {
            $s = ak_site_template_sample($tpl);
            $add($s['hero']['kicker'] ?? '');
            $add($s['hero']['subtitle'] ?? '');
            foreach ($s['sections'] as $sec) {
                foreach (['intro', 'text'] as $k) $add($sec[$k] ?? '');
                foreach ((array)($sec['points'] ?? []) as $p) $add($p);
                foreach ((array)($sec['items'] ?? []) as $it) {
                    if (!is_array($it)) continue;
                    foreach ($it as $k => $v) if (is_string($v) && !in_array($k, ['link', 'url'], true)) $add($v);
                }
            }
        }
        return $set;
    }
}

if (!function_exists('aksite_is_placeholder')) {
    /** Vrai si le texte est, à l'identique, un texte d'exemple d'un modèle. */
    function aksite_is_placeholder($s): bool
    {
        $k = aksite_placeholder_key($s);
        return $k !== '' && isset(ak_site_sample_strings()[$k]);
    }
}

if (!function_exists('ak_site_placeholder_report')) {
    /**
     * Sections (et bandeau) qui contiennent encore un texte d'exemple, à remplacer avant publication.
     * Seules les sections affichées comptent. @return array<int, array{sid:string, label:string}>
     */
    function ak_site_placeholder_report(array $content): array
    {
        $out = [];
        $h = is_array($content['hero'] ?? null) ? $content['hero'] : [];
        foreach (['kicker', 'title', 'subtitle'] as $k) {
            if (aksite_is_placeholder($h[$k] ?? '')) { $out[] = ['sid' => 'hero', 'label' => 'Bandeau d’accueil']; break; }
        }
        foreach (is_array($content['sections'] ?? null) ? $content['sections'] : [] as $s) {
            if (!is_array($s) || empty($s['visible'])) continue;
            $hit = aksite_is_placeholder($s['intro'] ?? '') || aksite_is_placeholder($s['text'] ?? '');
            foreach ((array)($s['points'] ?? []) as $p) $hit = $hit || aksite_is_placeholder($p);
            foreach ((array)($s['items'] ?? []) as $it) {
                if (!is_array($it)) continue;
                foreach ($it as $k => $v) if (!in_array($k, ['link', 'url'], true) && aksite_is_placeholder($v)) { $hit = true; break; }
            }
            if (!$hit) continue;
            $type = (string)($s['type'] ?? '');
            $title = trim((string)($s['title'] ?? ''));
            $out[] = ['sid' => (string)($s['id'] ?? ''), 'label' => $title !== '' ? $title : ak_site_default_section_title($type)];
        }
        return $out;
    }
}

if (!function_exists('ak_site_strip_placeholders')) {
    /**
     * Défense en profondeur pour le site PUBLIC : tout texte d'exemple resté tel quel est vidé (l'élément,
     * puis la section, disparaissent s'ils deviennent vides). Jamais appliqué en aperçu ni en démonstration.
     */
    function ak_site_strip_placeholders(array $content): array
    {
        if (is_array($content['hero'] ?? null)) {
            foreach (['kicker', 'title', 'subtitle'] as $k) if (aksite_is_placeholder($content['hero'][$k] ?? '')) $content['hero'][$k] = '';
        }
        foreach (is_array($content['sections'] ?? null) ? $content['sections'] : [] as $i => $s) {
            if (!is_array($s)) continue;
            foreach (['intro', 'text'] as $k) if (aksite_is_placeholder($s[$k] ?? '')) $s[$k] = '';
            if (is_array($s['points'] ?? null)) $s['points'] = array_values(array_filter($s['points'], static fn($p) => !aksite_is_placeholder($p)));
            if (is_array($s['items'] ?? null)) {
                foreach ($s['items'] as $j => $it) {
                    if (!is_array($it)) continue;
                    foreach ($it as $k => $v) if (!in_array($k, ['link', 'url'], true) && aksite_is_placeholder($v)) $it[$k] = '';
                    $s['items'][$j] = $it;
                }
            }
            $content['sections'][$i] = $s;
        }
        return $content;
    }
}

if (!function_exists('ak_site_template_demo')) {
    /**
     * Données de la page de démonstration (demo.php), contrôlées : images d'illustration à ids NÉGATIFS et
     * chemins /assets/sites/demo/… uniquement, événements fictifs relatifs à aujourd'hui, campagnes fictives.
     * Jamais écrites dans un site.
     */
    function ak_site_template_demo(string $tpl): array
    {
        $tpl = aksite_template_id($tpl);
        $d = aksite_template_require($tpl, 'demo') ?: [];
        $images = [];
        foreach (is_array($d['images'] ?? null) ? $d['images'] : [] as $id => $im) {
            if (!is_int($id) || $id >= 0 || !is_array($im)) continue;
            $path = (string)($im['path'] ?? '');
            if (!preg_match('#^/assets/sites/demo/[a-z0-9-]+\.svg$#', $path)) continue;
            $images[$id] = ['id' => $id, 'path' => $path, 'width' => max(1, (int)($im['width'] ?? 1600)),
                            'height' => max(1, (int)($im['height'] ?? 900)), 'alt' => aksite_text($im['alt'] ?? '', 200)];
        }
        $events = [];
        foreach (is_array($d['events'] ?? null) ? array_slice($d['events'], 0, 12) : [] as $ev) {
            if (!is_array($ev)) continue;
            $title = aksite_text($ev['title'] ?? '', 160);
            if ($title === '') continue;
            $time = (string)($ev['time'] ?? '');
            $events[] = ['title' => $title, 'days' => max(0, min(365, (int)($ev['days'] ?? 7))),
                         'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '',
                         'location' => aksite_text($ev['location'] ?? '', 200)];
        }
        $campaigns = [];
        foreach (['adhesion', 'don'] as $k) {
            $c = is_array($d['campaigns'][$k] ?? null) ? $d['campaigns'][$k] : null;
            if ($c && aksite_text($c['name'] ?? '', 160) !== '') {
                $campaigns[$k] = ['name' => aksite_text($c['name'], 160), 'description' => aksite_text($c['description'] ?? '', 600, true)];
            }
        }
        $content = is_array($d['content'] ?? null) ? $d['content'] : [];
        $org_name = aksite_text($d['org_name'] ?? '', 120);
        return ['org_name' => $org_name !== '' ? $org_name : 'Votre association', 'content' => $content,
                'images' => $images, 'events' => $events, 'campaigns' => $campaigns];
    }
}

/* =============================================================================================
 * Couleurs : contraste WCAG, couleurs lisibles, palettes, jetons CSS
 * ============================================================================================= */

if (!function_exists('aksite_rgb')) {
    function aksite_rgb(string $hex): array
    {
        $hex = aksite_hex($hex) ?? '#000000';
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }
}

if (!function_exists('aksite_rgb_hex')) {
    function aksite_rgb_hex(array $rgb): string
    {
        return sprintf('#%02X%02X%02X', ...array_map(static fn($v) => max(0, min(255, (int)round($v))), $rgb));
    }
}

if (!function_exists('aksite_luminance')) {
    /** Luminance relative WCAG 2.x. */
    function aksite_luminance(string $hex): float
    {
        $c = [];
        foreach (aksite_rgb($hex) as $v) {
            $v /= 255;
            $c[] = $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}

if (!function_exists('ak_site_contrast')) {
    /** Rapport de contraste WCAG entre deux couleurs (1 à 21). */
    function ak_site_contrast(string $hex1, string $hex2): float
    {
        $a = aksite_luminance($hex1);
        $b = aksite_luminance($hex2);
        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }
}

if (!function_exists('aksite_rgb_to_hsl')) {
    function aksite_rgb_to_hsl(array $rgb): array
    {
        [$r, $g, $b] = array_map(static fn($v) => $v / 255, $rgb);
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max == $min) return [0.0, 0.0, $l];
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        if ($max == $r)      $h = ($g - $b) / $d + ($g < $b ? 6 : 0);
        elseif ($max == $g)  $h = ($b - $r) / $d + 2;
        else                 $h = ($r - $g) / $d + 4;
        return [$h / 6, $s, $l];
    }
}

if (!function_exists('aksite_hsl_to_rgb')) {
    function aksite_hsl_to_rgb(float $h, float $s, float $l): array
    {
        if ($s == 0.0) return [$l * 255, $l * 255, $l * 255];
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $f = static function (float $t) use ($p, $q): float {
            if ($t < 0) $t += 1;
            if ($t > 1) $t -= 1;
            if ($t < 1 / 6) return $p + ($q - $p) * 6 * $t;
            if ($t < 1 / 2) return $q;
            if ($t < 2 / 3) return $p + ($q - $p) * (2 / 3 - $t) * 6;
            return $p;
        };
        return [$f($h + 1 / 3) * 255, $f($h) * 255, $f($h - 1 / 3) * 255];
    }
}

if (!function_exists('aksite_readable_on_all')) {
    /**
     * $hex rendu lisible (contraste ≥ $min) sur CHACUN des fonds : la luminosité HSL est baissée (fonds
     * clairs) ou montée (fonds sombres) par pas de 2 % ; teinte et saturation conservées. Repli : noir ou blanc.
     */
    function aksite_readable_on_all(string $hex, array $bgs, float $min = 4.5): string
    {
        $hex = aksite_hex($hex) ?? '#000000';
        $bgs = array_values(array_filter(array_map('aksite_hex', $bgs)));
        if (!$bgs) return $hex;
        $ok = static function (string $c) use ($bgs, $min): bool {
            foreach ($bgs as $bg) if (ak_site_contrast($c, $bg) < $min) return false;
            return true;
        };
        if ($ok($hex)) return $hex;
        $avg = array_sum(array_map('aksite_luminance', $bgs)) / count($bgs);
        $darken = $avg > 0.18;
        [$h, $s, $l] = aksite_rgb_to_hsl(aksite_rgb($hex));
        for ($i = 0; $i < 60; $i++) {
            $l = $darken ? $l - 0.02 : $l + 0.02;
            if ($l <= 0 || $l >= 1) break;
            $c = aksite_rgb_hex(aksite_hsl_to_rgb($h, $s, $l));
            if ($ok($c)) return $c;
        }
        foreach ($darken ? ['#000000', '#FFFFFF'] : ['#FFFFFF', '#000000'] as $c) if ($ok($c)) return $c;
        return $darken ? '#000000' : '#FFFFFF';
    }
}

if (!function_exists('ak_site_readable_on')) {
    /** Variante de $hex lisible sur $bg (contraste ≥ $min), par pas de luminosité HSL. */
    function ak_site_readable_on(string $hex, string $bg, float $min = 4.5): string
    {
        return aksite_readable_on_all($hex, [$bg], $min);
    }
}

if (!function_exists('aksite_on_color')) {
    /** Couleur de texte posée SUR un fond coloré : blanc si lisible, sinon encre, sinon noir (≥ 4,5:1 garanti). */
    function aksite_on_color(string $hex): string
    {
        foreach (['#FFFFFF', '#111827'] as $c) if (ak_site_contrast($hex, $c) >= 4.5) return $c;
        return ak_site_contrast($hex, '#000000') >= ak_site_contrast($hex, '#FFFFFF') ? '#000000' : '#FFFFFF';
    }
}

if (!function_exists('aksite_mix')) {
    /** Mélange $ratio de $fg sur $bg (sRGB). */
    function aksite_mix(string $fg, string $bg, float $ratio): string
    {
        $a = aksite_rgb($fg);
        $b = aksite_rgb($bg);
        return aksite_rgb_hex([$a[0] * $ratio + $b[0] * (1 - $ratio), $a[1] * $ratio + $b[1] * (1 - $ratio), $a[2] * $ratio + $b[2] * (1 - $ratio)]);
    }
}

if (!function_exists('aksite_design_tokens')) {
    /** Jetons de couleur (hex validés) du design : posés sur :root par le gabarit. */
    function aksite_design_tokens(array $design): array
    {
        $m = ak_site_template($design['template'] ?? null);
        $first = $m['palettes'][0];
        $p = aksite_hex($design['primary'] ?? null) ?? $first['primary'];
        $a = aksite_hex($design['accent'] ?? null) ?? $first['accent'];
        $on_p = aksite_on_color($p);
        $on_a = aksite_on_color($a);
        return [
            'primary' => $p, 'on-primary' => $on_p,
            'primary-ink' => aksite_readable_on_all($p, [$m['bg'], $m['bg_alt']]),
            'primary-soft' => aksite_mix($p, $m['bg'], 0.12),
            'accent' => $a, 'on-accent' => $on_a,
            'accent-ink' => aksite_readable_on_all($a, [$m['bg'], $m['bg_alt']]),
            'accent-soft' => aksite_mix($a, $m['bg'], 0.12),
            'secondary' => $a, 'on-secondary' => $on_a,
        ];
    }
}

if (!function_exists('aksite_ratio_fr')) {
    function aksite_ratio_fr(float $r): string
    {
        return str_replace('.', ',', (string)round($r, 1)) . ':1';
    }
}

if (!function_exists('ak_site_design_report')) {
    /**
     * Contrôle des couleurs d'un design pour l'éditeur : jetons, rapports de contraste, ajustements
     * appliqués automatiquement et messages en français.
     * @return array{tokens: array, ratios: array{on_primary: float, primary_on_bg: float, on_accent: float, accent_on_bg: float}, adjusted: array{primary: bool, accent: bool}, warnings: string[]}
     */
    function ak_site_design_report(array $design): array
    {
        $t = aksite_design_tokens($design);
        $m = ak_site_template($design['template'] ?? null);
        $on_bg = static fn(string $c): float => min(ak_site_contrast($c, $m['bg']), ak_site_contrast($c, $m['bg_alt']));
        $ratios = [
            'on_primary' => round(ak_site_contrast($t['primary'], $t['on-primary']), 2),
            'primary_on_bg' => round($on_bg($t['primary']), 2),
            'on_accent' => round(ak_site_contrast($t['accent'], $t['on-accent']), 2),
            'accent_on_bg' => round($on_bg($t['accent']), 2),
        ];
        $adjusted = ['primary' => $t['primary-ink'] !== $t['primary'], 'accent' => $t['accent-ink'] !== $t['accent']];
        $verb = $m['dark'] ? 'éclaircie' : 'assombrie';
        $warnings = [];
        // Palette du modèle : couleurs choisies par le modèle, ajustements attendus (texte) : pas d'alerte.
        $own = in_array((string)($design['palette'] ?? ''), array_column($m['palettes'], 'id'), true);
        $adjusted_msg = !$own;
        if ($adjusted['primary'] && $adjusted_msg) {
            $warnings[] = 'Votre couleur principale est peu contrastée sur le fond : elle sera ' . $verb . ' pour les textes (contraste ' . aksite_ratio_fr($ratios['primary_on_bg']) . ').';
        }
        if ($adjusted['accent'] && $adjusted_msg) {
            $warnings[] = 'Votre couleur d’accent est peu contrastée sur le fond : elle sera ' . $verb . ' pour les textes (contraste ' . aksite_ratio_fr($ratios['accent_on_bg']) . ').';
        }
        if ($ratios['on_primary'] < 4.5) $warnings[] = 'Le texte posé sur votre couleur principale manque de contraste (' . aksite_ratio_fr($ratios['on_primary']) . ').';
        if ($ratios['on_accent'] < 4.5) $warnings[] = 'Le texte posé sur votre couleur d’accent manque de contraste (' . aksite_ratio_fr($ratios['on_accent']) . ').';
        [$r1, $g1, $b1] = aksite_rgb($t['primary']);
        [$r2, $g2, $b2] = aksite_rgb($t['accent']);
        if (!$own && sqrt(($r1 - $r2) ** 2 + ($g1 - $g2) ** 2 + ($b1 - $b2) ** 2) < 60) {
            $warnings[] = 'Vos deux couleurs sont très proches : choisissez une couleur d’accent plus différente pour faire ressortir les boutons.';
        }
        return ['tokens' => $t, 'ratios' => $ratios, 'adjusted' => $adjusted, 'warnings' => $warnings];
    }
}

if (!function_exists('ak_site_palettes')) {
    /**
     * Palettes proposées pour un modèle : celles du manifeste + 'structure' (couleurs de la structure,
     * Paramètres › Organisation) si l'organisation a une couleur principale valide.
     */
    function ak_site_palettes(string $tpl, ?array $org): array
    {
        $m = ak_site_template($tpl);
        $out = $m['palettes'];
        $p = aksite_hex($org['branding_primary_color'] ?? null);
        if ($p) {
            $a = aksite_hex($org['branding_secondary_color'] ?? null) ?? $m['palettes'][0]['accent'];
            $out[] = ['id' => 'structure', 'label' => 'Couleurs de votre structure', 'primary' => $p, 'accent' => $a];
        }
        return $out;
    }
}

/* =============================================================================================
 * Contenu : schéma v2 et assainissement
 * ============================================================================================= */

if (!function_exists('ak_site_section_types')) {
    /** Types de sections (libellés de l'éditeur), dans l'ordre de présentation. */
    function ak_site_section_types(): array
    {
        return [
            'presentation' => 'Présentation / mission',
            'activites'    => 'Activités ou services',
            'chiffres'     => 'Chiffres clés',
            'horaires'     => 'Horaires',
            'lieux'        => 'Lieux',
            'evenements'   => 'Prochains événements (automatique)',
            'projets'      => 'Projets (pages publiques)',
            'equipe'       => 'Équipe / bureau',
            'galerie'      => 'Galerie photos',
            'temoignages'  => 'Témoignages',
            'partenaires'  => 'Partenaires',
            'adhesion'     => 'Adhésion en ligne',
            'don'          => 'Don en ligne',
            'faq'          => 'Questions fréquentes',
            'contact'      => 'Contact',
        ];
    }
}

if (!function_exists('ak_site_section_meta')) {
    /** Méta des types : label, aide de l'éditeur, données automatiques, nombre d'éléments maxi, champs des éléments. */
    function ak_site_section_meta(): array
    {
        $L = ak_site_section_types();
        $m = [
            'presentation' => ['help' => 'Présentez votre structure : qui vous êtes, ce que vous faites, pour qui. Ajoutez une image et jusqu’à 6 points forts.',
                               'auto' => false, 'max_items' => 0, 'item_fields' => []],
            'activites'    => ['help' => 'Une carte par activité ou service : un titre, un court texte, une image et, si besoin, un lien.',
                               'auto' => false, 'max_items' => 12, 'item_fields' => ['title' => 120, 'text' => 1500, 'image_id' => 0, 'link' => 300, 'link_label' => 40]],
            'chiffres'     => ['help' => 'Quelques chiffres vrais et vérifiables (adhérents, années d’existence…). La section n’apparaît que si au moins un chiffre est complet.',
                               'auto' => false, 'max_items' => 6, 'item_fields' => ['value' => 20, 'label' => 80]],
            'horaires'     => ['help' => 'Vos créneaux réguliers : activité, jours, heures et lieu.',
                               'auto' => false, 'max_items' => 20, 'item_fields' => ['label' => 120, 'jours' => 120, 'heures' => 120, 'lieu' => 200]],
            'lieux'        => ['help' => 'Les adresses où vous retrouver ; un lien « Voir sur la carte » est ajouté automatiquement.',
                               'auto' => false, 'max_items' => 10, 'item_fields' => ['nom' => 120, 'adresse' => 300]],
            'evenements'   => ['help' => 'Vos prochains événements publics publiés dans Assokit s’affichent automatiquement. Sans événement à venir, la section est masquée.',
                               'auto' => true, 'max_items' => 0, 'item_fields' => []],
            'projets'      => ['help' => 'Choisissez les projets dont la page publique est partagée.',
                               'auto' => true, 'max_items' => 12, 'item_fields' => []],
            'equipe'       => ['help' => 'Les membres du bureau ou de l’équipe : nom, rôle, quelques mots et une photo (avec leur accord).',
                               'auto' => false, 'max_items' => 24, 'item_fields' => ['name' => 80, 'role' => 80, 'text' => 300, 'image_id' => 0]],
            'galerie'      => ['help' => 'Vos photos, avec une courte légende. Utilisez uniquement des images dont vous avez les droits.',
                               'auto' => false, 'max_items' => 24, 'item_fields' => ['image_id' => 0, 'caption' => 150]],
            'temoignages'  => ['help' => 'Uniquement de vrais témoignages, avec l’accord de leur auteur.',
                               'auto' => false, 'max_items' => 12, 'item_fields' => ['quote' => 600, 'author' => 80, 'role' => 80]],
            'partenaires'  => ['help' => 'Vos partenaires et financeurs : nom, logo et lien vers leur site.',
                               'auto' => false, 'max_items' => 24, 'item_fields' => ['name' => 80, 'image_id' => 0, 'url' => 300]],
            'adhesion'     => ['help' => 'Un bouton vers votre page d’adhésion en ligne Assokit. Choisissez une campagne ou laissez « automatique » (la plus récente ouverte).',
                               'auto' => true, 'max_items' => 0, 'item_fields' => []],
            'don'          => ['help' => 'Un bouton vers votre page de don en ligne Assokit. Choisissez une campagne ou laissez « automatique » (la plus récente ouverte).',
                               'auto' => true, 'max_items' => 0, 'item_fields' => []],
            'faq'          => ['help' => 'Les questions que l’on vous pose souvent, avec leur réponse.',
                               'auto' => false, 'max_items' => 20, 'item_fields' => ['q' => 200, 'a' => 2000]],
            'contact'      => ['help' => 'E-mail, téléphone et adresse. Un lien « Voir sur la carte » peut être ajouté sous l’adresse.',
                               'auto' => false, 'max_items' => 0, 'item_fields' => []],
        ];
        foreach ($m as $k => &$v) $v = ['label' => $L[$k]] + $v;
        unset($v);
        return $m;
    }
}

if (!function_exists('ak_site_section_limit')) {
    function ak_site_section_limit(): int
    {
        return AK_SITE_SECTION_LIMIT;
    }
}

if (!function_exists('ak_site_default_section_title')) {
    /** Titre affiché d'une section quand l'association n'en a pas saisi. */
    function ak_site_default_section_title(string $type): string
    {
        return ['presentation' => 'Qui sommes-nous ?', 'activites' => 'Nos activités', 'chiffres' => 'Chiffres clés',
                'horaires' => 'Horaires', 'lieux' => 'Où nous trouver', 'evenements' => 'Prochains événements',
                'projets' => 'Nos projets', 'equipe' => 'L’équipe', 'galerie' => 'En images', 'temoignages' => 'Ils en parlent',
                'partenaires' => 'Nos partenaires', 'adhesion' => 'Adhérer', 'don' => 'Faire un don',
                'faq' => 'Questions fréquentes', 'contact' => 'Contact'][$type] ?? '';
    }
}

if (!function_exists('aksite_section_id_free')) {
    /** Identifiant '<type>-<n>' libre (n à partir de $start), au plus 24 caractères. */
    function aksite_section_id_free(string $type, array $used, int $start = 1): string
    {
        for ($n = max(1, $start); $n < 1000; $n++) {
            $id = substr($type, 0, 20) . '-' . $n;
            if (!isset($used[$id])) return $id;
        }
        return substr($type, 0, 12) . '-' . bin2hex(random_bytes(4));
    }
}

if (!function_exists('ak_site_new_section')) {
    /** Section v2 vide (identifiant unique dans $content). Type inconnu : section « presentation ». */
    function ak_site_new_section(string $type, array $content): array
    {
        if (!isset(ak_site_section_types()[$type])) $type = 'presentation';
        $used = [];
        foreach (is_array($content['sections'] ?? null) ? $content['sections'] : [] as $s) {
            if (is_array($s) && is_string($s['id'] ?? null)) $used[$s['id']] = true;
        }
        $s = ['id' => aksite_section_id_free($type, $used), 'type' => $type, 'title' => '', 'intro' => '', 'visible' => true];
        switch ($type) {
            case 'presentation': $s += ['text' => '', 'image_id' => null, 'points' => []]; break;
            case 'evenements':   $s += ['limit' => 6]; break;
            case 'projets':      $s += ['project_ids' => []]; break;
            case 'adhesion':
            case 'don':          $s += ['campaign_id' => null, 'text' => '']; break;
            case 'contact':      $s += ['email' => '', 'phone' => '', 'adresse' => '', 'map' => true]; break;
            default:             $s += ['items' => []];
        }
        return $s;
    }
}

if (!function_exists('ak_site_social_hosts')) {
    /** Réseaux acceptés et leurs hôtes (liste blanche). site_web : tout hôte en https. */
    function ak_site_social_hosts(): array
    {
        return [
            'facebook'  => ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'fb.me', 'web.facebook.com'],
            'instagram' => ['instagram.com', 'www.instagram.com'],
            'linkedin'  => ['linkedin.com', 'www.linkedin.com', 'fr.linkedin.com'],
            'youtube'   => ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'],
            'tiktok'    => ['tiktok.com', 'www.tiktok.com'],
            'x'         => ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com', 'mobile.twitter.com'],
            'site_web'  => null,
        ];
    }
}

if (!function_exists('aksite_clean_url')) {
    /** URL https valide (hôte dans $hosts si fourni) ; '' sinon. Jamais d'identifiants ni de port exotique. */
    function aksite_clean_url($v, ?array $hosts): string
    {
        if (!is_string($v)) return '';
        $v = trim($v);
        if ($v === '') return '';
        if (strlen($v) > 300 || preg_match('/[\x00-\x20"<>\\\\^`{|}]/', $v)) return '';
        if (stripos($v, 'https://') !== 0) return '';
        if (!filter_var($v, FILTER_VALIDATE_URL)) return '';
        $p = parse_url($v);
        if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return '';
        if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
        $host = strtolower($p['host']);
        if (aksite_normalize_host($host) !== $host) return '';
        if ($hosts !== null && !in_array($host, $hosts, true)) return '';
        return $v;
    }
}

if (!function_exists('aksite_clean_link')) {
    /**
     * Lien saisi par l'association : http(s) (≤ 300 caractères, sans identifiants ni port, hôte valide) ;
     * avec $mail_tel, aussi mailto:<e-mail valide> et tel:[0-9+]{3,20}. Tout le reste (javascript:, data:,
     * « //hôte », chemins relatifs…) ⇒ ''.
     */
    function aksite_clean_link($v, bool $mail_tel = false): string
    {
        if (!is_string($v)) return '';
        $v = trim($v);
        if ($v === '' || strlen($v) > 300 || preg_match('/[\x00-\x20"<>\\\\^`{|}]/', $v)) return '';
        if ($mail_tel) {
            if (stripos($v, 'mailto:') === 0) {
                $mail = substr($v, 7);
                return (strlen($mail) <= 191 && filter_var($mail, FILTER_VALIDATE_EMAIL)) ? 'mailto:' . $mail : '';
            }
            if (stripos($v, 'tel:') === 0) {
                $tel = substr($v, 4);
                return preg_match('/^[0-9+]{3,20}$/', $tel) ? 'tel:' . $tel : '';
            }
        }
        if (!preg_match('#^https?://#i', $v)) return '';
        if (!filter_var($v, FILTER_VALIDATE_URL)) return '';
        $p = parse_url($v);
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) return '';
        if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
        $host = strtolower($p['host']);
        if (aksite_normalize_host($host) !== $host) return '';
        return $v;
    }
}

if (!function_exists('aksite_clean_email')) {
    function aksite_clean_email($v): string
    {
        if (!is_string($v)) return '';
        $v = trim($v);
        if ($v === '' || strlen($v) > 191) return '';
        return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
    }
}

if (!function_exists('aksite_org_image_ids')) {
    /** Identifiants des images actives de l'association : [id => true]. */
    function aksite_org_image_ids(PDO $pdo, int $org_id): array
    {
        $ids = [];
        if (aksite_table_exists($pdo, 'org_site_images')) {
            try {
                $st = $pdo->prepare('SELECT id FROM org_site_images WHERE org_id = ? AND deleted_at IS NULL');
                $st->execute([$org_id]);
                $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            } catch (Throwable $e) {}
        }
        return array_fill_keys($ids, true);
    }
}

if (!function_exists('ak_site_upgrade_content')) {
    /**
     * Schéma v1 → v2, SANS perte : design (modèle = theme du site s'il est valide, sinon Horizon ; couleurs
     * actuelles du site, sinon celles de la structure, sinon Sarcelle ; police « moderne »), bandeau
     * (accroche vide…), sections (identifiant '<type>-<n>', intro vide, visible = enabled pour les sections
     * automatiques), contact avec lien de carte, SEO vide. Les clés v2 déjà présentes sont gardées.
     * Le résultat n'est pas encore assaini : ak_site_sanitize_content le fait.
     */
    function ak_site_upgrade_content(array $c, ?array $site = null, ?array $org = null): array
    {
        $tpl = aksite_template_id($site['theme'] ?? null);
        $primary = aksite_hex($site['color_primary'] ?? null) ?? aksite_hex($org['branding_primary_color'] ?? null) ?? '#0F766E';
        $accent = aksite_hex($site['color_secondary'] ?? null) ?? aksite_hex($org['branding_secondary_color'] ?? null) ?? '#B45309';
        $palette = 'custom';
        foreach (ak_site_template($tpl)['palettes'] as $p) {
            if ($p['primary'] === $primary && $p['accent'] === $accent) { $palette = $p['id']; break; }
        }
        $design = ['template' => $tpl, 'palette' => $palette, 'primary' => $primary, 'accent' => $accent,
                   'font' => 'moderne', 'logo_image_id' => null, 'hide_logo' => false, 'short_name' => ''];
        if (is_array($c['design'] ?? null)) $design = $c['design'] + $design;

        $h = is_array($c['hero'] ?? null) ? $c['hero'] : [];
        $hero = $h + ['kicker' => '', 'title' => '', 'subtitle' => '', 'image_id' => null, 'cta' => 'none',
                      'cta_label' => '', 'cta_url' => '', 'cta2' => 'none', 'cta2_label' => ''];

        $sections = [];
        $n = [];
        foreach (is_array($c['sections'] ?? null) ? array_values($c['sections']) : [] as $s) {
            if (!is_array($s)) continue;
            $type = (string)($s['type'] ?? '');
            $n[$type] = ($n[$type] ?? 0) + 1;
            $s += ['id' => $type . '-' . $n[$type], 'intro' => ''];
            if (!array_key_exists('visible', $s)) $s['visible'] = array_key_exists('enabled', $s) ? $s['enabled'] : true;
            unset($s['enabled']);
            if ($type === 'presentation') $s += ['image_id' => null, 'points' => []];
            if ($type === 'contact') $s += ['map' => true];
            $sections[] = $s;
        }
        $out = $c;
        $out['v'] = 2;
        $out['design'] = $design;
        $out['hero'] = $hero;
        $out['sections'] = $sections;
        if (!is_array($out['seo'] ?? null)) $out['seo'] = ['title' => '', 'description' => ''];
        return $out;
    }
}

if (!function_exists('ak_site_sanitize_content')) {
    /**
     * Assainit un contenu de site selon le schéma v2 (liste blanche). Un contenu v1 (v absent ou 1) est
     * d'abord converti (ak_site_upgrade_content). Toute clé inconnue est rejetée et signalée dans $errors
     * (la clé 'enabled' est acceptée comme alias de 'visible') ; les valeurs invalides (lien hors http/https,
     * e-mail, image d'une autre association, projet ou campagne d'une autre association) sont écartées et
     * signalées. 20 sections au plus ; JSON de 256 Ko au plus (au-delà : sections retirées depuis la fin).
     * Les textes sont du texte brut, échappés au rendu. Retour TOUJOURS en v2.
     * $opts : 'image_ids' => [id => true] (images autorisées, sinon celles de l'association),
     *         'site' / 'org' => lignes utilisées par la conversion v1 (lues si absentes).
     */
    function ak_site_sanitize_content(array $in, PDO $pdo, int $org_id, ?array &$errors = null, array $opts = []): array
    {
        return aksite_sanitize($in, $pdo, $org_id, $errors, $opts);
    }
}

if (!function_exists('aksite_bool')) {
    function aksite_bool($v, bool $default): bool
    {
        if ($v === null) return $default;
        if ($v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true' || $v === 'yes') return true;
        return false;
    }
}

if (!function_exists('aksite_sanitize')) {
    /** Cœur de l'assainissement (PDO facultatif : page de démonstration, sans base). Voir ak_site_sanitize_content. */
    function aksite_sanitize(array $in, ?PDO $pdo, int $org_id, ?array &$errors = null, array $opts = []): array
    {
        $errors = [];
        $known = static function (array $arr, array $allowed, string $where) use (&$errors): void {
            foreach (array_keys($arr) as $k) {
                if (!in_array((string)$k, $allowed, true)) $errors[] = 'Champ inconnu ignoré : ' . $where . '.' . mb_substr((string)$k, 0, 40);
            }
        };

        // Conversion v1 → v2
        $v = $in['v'] ?? null;
        if ($v === null || (int)$v === 1) {
            $site = $opts['site'] ?? ($pdo ? ak_site_get($pdo, $org_id) : null);
            $org = $opts['org'] ?? ($pdo ? aksite_org($pdo, $org_id) : null);
            $in = ak_site_upgrade_content($in, is_array($site) ? $site : null, is_array($org) ? $org : null);
        }
        $known($in, ['v', 'design', 'hero', 'sections', 'reseaux', 'legal', 'seo'], 'contenu');

        $img_ids = is_array($opts['image_ids'] ?? null) ? $opts['image_ids'] : ($pdo ? aksite_org_image_ids($pdo, $org_id) : []);
        $img = static function ($v) use ($img_ids, &$errors): ?int {
            if ($v === null || $v === '' || $v === 0 || $v === '0') return null;
            if (!is_int($v) && !(is_string($v) && preg_match('/^-?[0-9]{1,10}$/', $v))) { $errors[] = 'Image invalide ignorée.'; return null; }
            $id = (int)$v;
            if (!isset($img_ids[$id])) { $errors[] = 'Image introuvable ignorée.'; return null; }
            return $id;
        };
        $list = static fn($v, int $max): array => array_slice(is_array($v) ? array_values($v) : [], 0, $max);

        $out = ['v' => 2];

        // Design
        $d = is_array($in['design'] ?? null) ? $in['design'] : [];
        $known($d, ['template', 'palette', 'primary', 'accent', 'font', 'logo_image_id', 'hide_logo', 'short_name'], 'design');
        $tpl = aksite_template_id($d['template'] ?? null);
        $m = ak_site_template($tpl);
        $palette = is_string($d['palette'] ?? null) ? $d['palette'] : 'custom';
        $primary = aksite_hex($d['primary'] ?? null);
        $accent = aksite_hex($d['accent'] ?? null);
        $pal_found = null;
        foreach ($m['palettes'] as $p) if ($p['id'] === $palette) { $pal_found = $p; break; }
        if ($pal_found) {
            $primary = $pal_found['primary'];
            $accent = $pal_found['accent'];
        } elseif ($palette === 'structure') {
            $org = $opts['org'] ?? ($pdo ? aksite_org($pdo, $org_id) : null);
            $sp = aksite_hex($org['branding_primary_color'] ?? null);
            if ($sp) {
                $primary = $sp;
                $accent = aksite_hex($org['branding_secondary_color'] ?? null) ?? $m['palettes'][0]['accent'];
            } elseif ($org !== null) {
                $palette = 'custom';
            }
        } else {
            $palette = 'custom';
        }
        if (!$primary || !$accent) {
            if (($d['primary'] ?? '') !== '' && !$primary) $errors[] = 'Couleur principale invalide : couleur du modèle utilisée.';
            $primary = $primary ?? $m['palettes'][0]['primary'];
            $accent = $accent ?? $m['palettes'][0]['accent'];
        }
        $font = (string)($d['font'] ?? '');
        $out['design'] = [
            'template' => $tpl, 'palette' => $palette, 'primary' => $primary, 'accent' => $accent,
            'font' => isset(ak_site_fonts()[$font]) ? $font : $m['default_font'],
            'logo_image_id' => $img($d['logo_image_id'] ?? null),
            'hide_logo' => aksite_bool($d['hide_logo'] ?? null, false),
            'short_name' => aksite_text($d['short_name'] ?? '', 40),
        ];

        // Bandeau
        $h = is_array($in['hero'] ?? null) ? $in['hero'] : [];
        $known($h, ['kicker', 'title', 'subtitle', 'image_id', 'cta', 'cta_label', 'cta_url', 'cta2', 'cta2_label'], 'bandeau');
        $ctas = ['none', 'contact', 'adhesion', 'don', 'evenements', 'activites', 'lien'];
        $cta = (string)($h['cta'] ?? 'none');
        $cta2 = (string)($h['cta2'] ?? 'none');
        $cta_url = aksite_clean_link($h['cta_url'] ?? '');
        if ($cta_url === '' && trim((string)($h['cta_url'] ?? '')) !== '') $errors[] = 'Lien du bouton du bandeau refusé : il doit commencer par https:// ou http://.';
        $out['hero'] = [
            'kicker'     => aksite_text($h['kicker'] ?? '', 80),
            'title'      => aksite_text($h['title'] ?? '', 120),
            'subtitle'   => aksite_text($h['subtitle'] ?? '', 300, true),
            'image_id'   => $img($h['image_id'] ?? null),
            'cta'        => in_array($cta, $ctas, true) ? $cta : 'none',
            'cta_label'  => aksite_text($h['cta_label'] ?? '', 40),
            'cta_url'    => $cta_url,
            'cta2'       => (in_array($cta2, $ctas, true) && $cta2 !== 'lien') ? $cta2 : 'none',
            'cta2_label' => aksite_text($h['cta2_label'] ?? '', 40),
        ];

        // Sections
        $out['sections'] = [];
        $secs = is_array($in['sections'] ?? null) ? array_values($in['sections']) : [];
        $limit = ak_site_section_limit();
        if (count($secs) > $limit) { $errors[] = $limit . ' sections au plus : les suivantes sont ignorées.'; $secs = array_slice($secs, 0, $limit); }
        $types = ak_site_section_types();
        $used = [];
        $counter = [];
        $common = ['id', 'type', 'title', 'intro', 'visible', 'enabled'];
        foreach ($secs as $i => $s) {
            if (!is_array($s)) continue;
            $type = (string)($s['type'] ?? '');
            if (!isset($types[$type])) { $errors[] = 'Section de type inconnu ignorée.'; continue; }
            $where = 'section ' . ($i + 1);
            $counter[$type] = ($counter[$type] ?? 0) + 1;
            $sid = is_string($s['id'] ?? null) ? $s['id'] : '';
            if (!preg_match('/^[a-z0-9-]{2,24}$/', $sid) || isset($used[$sid])) $sid = aksite_section_id_free($type, $used, $counter[$type]);
            $used[$sid] = true;
            $vis = array_key_exists('visible', $s) ? $s['visible'] : ($s['enabled'] ?? null);
            $row = ['id' => $sid, 'type' => $type, 'title' => aksite_text($s['title'] ?? '', 120),
                    'intro' => aksite_text($s['intro'] ?? '', 400, true), 'visible' => aksite_bool($vis, true)];
            switch ($type) {
                case 'presentation':
                    $known($s, array_merge($common, ['text', 'image_id', 'points']), $where);
                    $points = [];
                    foreach ($list($s['points'] ?? null, 6) as $p) {
                        $p = aksite_text($p, 120);
                        if ($p !== '') $points[] = $p;
                    }
                    $row += ['text' => aksite_text($s['text'] ?? '', 5000, true), 'image_id' => $img($s['image_id'] ?? null), 'points' => $points];
                    break;
                case 'activites':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 12) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['title', 'text', 'image_id', 'link', 'link_label'], $where . ' (activité)');
                        $link = aksite_clean_link($it['link'] ?? '');
                        if ($link === '' && trim((string)($it['link'] ?? '')) !== '') $errors[] = 'Lien d’activité refusé : il doit commencer par https:// ou http://.';
                        $r = ['title' => aksite_text($it['title'] ?? '', 120), 'text' => aksite_text($it['text'] ?? '', 1500, true),
                              'image_id' => $img($it['image_id'] ?? null), 'link' => $link, 'link_label' => aksite_text($it['link_label'] ?? '', 40)];
                        if ($r['title'] === '' && $r['text'] === '' && $r['image_id'] === null) continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'chiffres':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 6) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['value', 'label'], $where . ' (chiffre)');
                        $r = ['value' => aksite_text($it['value'] ?? '', 20), 'label' => aksite_text($it['label'] ?? '', 80)];
                        if ($r['value'] === '' && $r['label'] === '') continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'horaires':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 20) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['label', 'jours', 'heures', 'lieu'], $where . ' (horaire)');
                        $r = ['label' => aksite_text($it['label'] ?? '', 120), 'jours' => aksite_text($it['jours'] ?? '', 120),
                              'heures' => aksite_text($it['heures'] ?? '', 120), 'lieu' => aksite_text($it['lieu'] ?? '', 200)];
                        if (implode('', $r) === '') continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'lieux':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 10) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['nom', 'adresse'], $where . ' (lieu)');
                        $r = ['nom' => aksite_text($it['nom'] ?? '', 120), 'adresse' => aksite_text($it['adresse'] ?? '', 300, true)];
                        if (implode('', $r) === '') continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'evenements':
                    $known($s, array_merge($common, ['limit']), $where);
                    $lim = (int)($s['limit'] ?? 6);
                    $row['limit'] = max(1, min(12, $lim ?: 6));
                    break;
                case 'projets':
                    $known($s, array_merge($common, ['project_ids']), $where);
                    $ids = [];
                    foreach (is_array($s['project_ids'] ?? null) ? $s['project_ids'] : [] as $pid) {
                        if (is_int($pid) || (is_string($pid) && ctype_digit($pid))) $ids[(int)$pid] = true;
                    }
                    $ids = array_slice(array_keys($ids), 0, 12);
                    $valid = $pdo ? aksite_org_project_ids($pdo, $org_id, $ids) : [];
                    if (count($valid) < count($ids)) $errors[] = 'Projet introuvable ignoré.';
                    $row['project_ids'] = $valid;
                    break;
                case 'equipe':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 24) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['name', 'role', 'text', 'image_id'], $where . ' (membre)');
                        $r = ['name' => aksite_text($it['name'] ?? '', 80), 'role' => aksite_text($it['role'] ?? '', 80),
                              'text' => aksite_text($it['text'] ?? '', 300, true), 'image_id' => $img($it['image_id'] ?? null)];
                        if ($r['name'] === '' && $r['role'] === '') continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'galerie':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 24) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['image_id', 'caption'], $where . ' (photo)');
                        $iid = $img($it['image_id'] ?? null);
                        if ($iid === null) continue;
                        $items[] = ['image_id' => $iid, 'caption' => aksite_text($it['caption'] ?? '', 150)];
                    }
                    $row['items'] = $items;
                    break;
                case 'temoignages':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 12) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['quote', 'author', 'role'], $where . ' (témoignage)');
                        $r = ['quote' => aksite_text($it['quote'] ?? '', 600, true), 'author' => aksite_text($it['author'] ?? '', 80),
                              'role' => aksite_text($it['role'] ?? '', 80)];
                        if ($r['quote'] === '' && $r['author'] === '' && $r['role'] === '') continue;
                        if ($r['quote'] === '' || $r['author'] === '') { $errors[] = 'Témoignage incomplet ignoré : la citation et son auteur sont obligatoires.'; continue; }
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'partenaires':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 24) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['name', 'image_id', 'url'], $where . ' (partenaire)');
                        $url = aksite_clean_link($it['url'] ?? '');
                        if ($url === '' && trim((string)($it['url'] ?? '')) !== '') $errors[] = 'Lien de partenaire refusé : il doit commencer par https:// ou http://.';
                        $r = ['name' => aksite_text($it['name'] ?? '', 80), 'image_id' => $img($it['image_id'] ?? null), 'url' => $url];
                        if ($r['name'] === '' && $r['image_id'] === null) continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'adhesion':
                case 'don':
                    $known($s, array_merge($common, ['campaign_id', 'text']), $where);
                    $cid = (int)($s['campaign_id'] ?? 0);
                    if ($cid > 0 && (!$pdo || !aksite_campaign_belongs($pdo, $org_id, $cid, $type === 'don'))) { $errors[] = 'Campagne introuvable : choix automatique.'; $cid = 0; }
                    $row += ['campaign_id' => $cid ?: null, 'text' => aksite_text($s['text'] ?? '', 600, true)];
                    break;
                case 'faq':
                    $known($s, array_merge($common, ['items']), $where);
                    $items = [];
                    foreach ($list($s['items'] ?? null, 20) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['q', 'a'], $where . ' (question)');
                        $r = ['q' => aksite_text($it['q'] ?? '', 200), 'a' => aksite_text($it['a'] ?? '', 2000, true)];
                        if ($r['q'] === '' && $r['a'] === '') continue;
                        $items[] = $r;
                    }
                    $row['items'] = $items;
                    break;
                case 'contact':
                    $known($s, array_merge($common, ['email', 'phone', 'adresse', 'map']), $where);
                    $mail = aksite_clean_email($s['email'] ?? '');
                    if ($mail === '' && trim((string)($s['email'] ?? '')) !== '') $errors[] = 'Adresse e-mail de contact invalide ignorée.';
                    $phone = aksite_text($s['phone'] ?? '', 30);
                    if ($phone !== '' && !preg_match('/^[0-9 +().\-]{4,30}$/', $phone)) { $errors[] = 'Numéro de téléphone invalide ignoré.'; $phone = ''; }
                    $row += ['email' => $mail, 'phone' => $phone, 'adresse' => aksite_text($s['adresse'] ?? '', 300, true),
                             'map' => aksite_bool($s['map'] ?? null, true)];
                    break;
            }
            $out['sections'][] = $row;
        }

        // Réseaux
        $out['reseaux'] = [];
        $r = is_array($in['reseaux'] ?? null) ? $in['reseaux'] : [];
        $hosts = ak_site_social_hosts();
        $known($r, array_keys($hosts), 'réseaux');
        foreach ($hosts as $k => $allowed) {
            $raw = $r[$k] ?? '';
            if (!is_string($raw) || trim($raw) === '') continue;
            $u = aksite_clean_url($raw, $allowed);
            if ($u === '') { $errors[] = 'Lien « ' . $k . ' » refusé : il doit commencer par https:// et pointer vers le bon site.'; continue; }
            $out['reseaux'][$k] = $u;
        }

        // Informations légales
        $l = is_array($in['legal'] ?? null) ? $in['legal'] : [];
        $known($l, ['directeur_publication', 'email_contact'], 'légal');
        $lm = aksite_clean_email($l['email_contact'] ?? '');
        if ($lm === '' && trim((string)($l['email_contact'] ?? '')) !== '') $errors[] = 'Adresse e-mail des mentions légales invalide ignorée.';
        $out['legal'] = ['directeur_publication' => aksite_text($l['directeur_publication'] ?? '', 120), 'email_contact' => $lm];

        // Référencement
        $sq = is_array($in['seo'] ?? null) ? $in['seo'] : [];
        $known($sq, ['title', 'description'], 'référencement');
        $out['seo'] = ['title' => aksite_text($sq['title'] ?? '', 70), 'description' => aksite_text($sq['description'] ?? '', 160)];

        // Taille maximale
        while (strlen(aksite_encode($out)) > AK_SITE_CONTENT_MAX && $out['sections']) {
            array_pop($out['sections']);
            $errors[] = 'Contenu trop volumineux (256 Ko au plus) : la dernière section a été retirée.';
        }
        $errors = array_values(array_unique($errors));
        return $out;
    }
}

if (!function_exists('aksite_org_project_ids')) {
    /** Parmi $ids, les projets de l'association (dossier de l'association, non archivés). */
    function aksite_org_project_ids(PDO $pdo, int $org_id, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
        if (!$ids) return [];
        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT p.id FROM projects p JOIN folders f ON f.id = p.folder_id
                                 WHERE p.id IN ($in) AND f.org_id = ? AND p.archived_at IS NULL AND f.archived_at IS NULL");
            $st->execute(array_merge($ids, [$org_id]));
            $ok = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Throwable $e) {
            return [];
        }
        return array_values(array_filter($ids, static fn($i) => isset($ok[$i])));
    }
}

if (!function_exists('aksite_campaign_belongs')) {
    /** La campagne appartient-elle à l'association et est-elle du bon genre (don ou adhésion) ? */
    function aksite_campaign_belongs(PDO $pdo, int $org_id, int $cid, bool $don): bool
    {
        try {
            $st = $pdo->prepare('SELECT kind FROM cotisation_campaigns WHERE id = ? AND org_id = ? LIMIT 1');
            $st->execute([$cid, $org_id]);
            $k = $st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
        if ($k === false) return false;
        return $don ? $k === 'don' : $k !== 'don';
    }
}

/* =============================================================================================
 * Données automatiques (lecture seule, au rendu)
 * ============================================================================================= */

if (!function_exists('ak_site_images_map')) {
    /** Images actives de l'association : [id => ligne]. */
    function ak_site_images_map(PDO $pdo, int $org_id): array
    {
        if (!aksite_table_exists($pdo, 'org_site_images')) return [];
        try {
            $st = $pdo->prepare('SELECT * FROM org_site_images WHERE org_id = ? AND deleted_at IS NULL ORDER BY id DESC');
            $st->execute([$org_id]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!preg_match('#^/uploads/sites/' . $org_id . '/[a-f0-9]{32}\.(jpg|webp|png)$#', (string)$r['path'])) continue;
                $out[(int)$r['id']] = $r;
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ak_site_auto_events')) {
    /** Prochains événements publics publiés de l'association (lien vers leur page publique). */
    function ak_site_auto_events(PDO $pdo, int $org_id, int $limit): array
    {
        $limit = max(1, min(12, $limit));
        try {
            $st = $pdo->prepare("SELECT id, title, start_date, end_date, location, public_slug FROM communication_events
                                 WHERE org_id = ? AND is_public = 1 AND status = 'published' AND public_slug IS NOT NULL
                                   AND public_slug <> '' AND start_date >= NOW()
                                 ORDER BY start_date ASC LIMIT $limit");
            $st->execute([$org_id]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
                if (!preg_match('/^[A-Za-z0-9_-]{1,120}$/', (string)$e['public_slug'])) continue;
                $e['url'] = rtrim(AK_SITE_BASE_URL, '/') . '/evenement-public/' . rawurlencode((string)$e['public_slug']);
                $out[] = $e;
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ak_site_auto_projects')) {
    /**
     * Projets choisis qui ont une page publique (jeton de partage valide le plus récent), projet et dossier non
     * archivés, dossier de l'association. Ordre du choix conservé.
     */
    function ak_site_auto_projects(PDO $pdo, int $org_id, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
        if (!$ids) return [];
        $rows = ak_site_shareable_projects($pdo, $org_id);
        $out = [];
        foreach ($ids as $id) if (isset($rows[$id])) $out[] = $rows[$id];
        return $out;
    }
}

if (!function_exists('ak_site_shareable_projects')) {
    /** Projets de l'association qui ont un lien public valide : [id => ['id','name','description','url']]. */
    function ak_site_shareable_projects(PDO $pdo, int $org_id): array
    {
        try {
            $st = $pdo->prepare("SELECT p.id, p.name, p.description,
                       (SELECT t.token FROM project_share_tokens t
                         WHERE t.project_id = p.id AND t.revoked_at IS NULL AND (t.expires_at IS NULL OR t.expires_at > NOW())
                         ORDER BY t.created_at DESC, t.id DESC LIMIT 1) AS token
                  FROM projects p JOIN folders f ON f.id = p.folder_id
                 WHERE f.org_id = ? AND p.archived_at IS NULL AND f.archived_at IS NULL
                 ORDER BY p.name LIMIT 300");
            $st->execute([$org_id]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                if (!preg_match('/^[a-f0-9]{32,64}$/', (string)$p['token'])) continue;
                $out[(int)$p['id']] = ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'description' => (string)$p['description'],
                                       'url' => rtrim(AK_SITE_BASE_URL, '/') . '/projet-public/' . $p['token']];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ak_site_campaigns')) {
    /** Campagnes de l'association (éditeur) : [id => ['id','name','kind']] ; $don : dons ou adhésions. */
    function ak_site_campaigns(PDO $pdo, int $org_id, bool $don): array
    {
        try {
            $st = $pdo->prepare("SELECT id, name, kind FROM cotisation_campaigns WHERE org_id = ? AND archived_at IS NULL ORDER BY id DESC LIMIT 100");
            $st->execute([$org_id]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (($c['kind'] === 'don') !== $don) continue;
                $out[(int)$c['id']] = $c;
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ak_site_auto_campaign')) {
    /**
     * Lien public d'une campagne d'adhésion ou de don, seulement si elle est ouverte : jeton existant (jamais
     * créé ici), campagne ouverte (ak_connect_campaign_open), pages publiques ouvertes (akc_public_pages_open),
     * pas de don pour une entreprise (ak_connect_org_is_tpe). null sinon.
     * @return ?array{name:string, url:string, description:string}
     */
    function ak_site_auto_campaign(PDO $pdo, int $org_id, ?int $cid, bool $don): ?array
    {
        if (!$cid || $cid <= 0) return null;
        try {
            $st = $pdo->prepare('SELECT * FROM cotisation_campaigns WHERE id = ? AND org_id = ? LIMIT 1');
            $st->execute([$cid, $org_id]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        if (!$c) return null;
        if ((($c['kind'] ?? '') === 'don') !== $don) return null;
        $tok = (string)($c['public_token'] ?? '');
        if (!preg_match('/^[a-f0-9]{32,64}$/', $tok)) return null;
        if (!function_exists('ak_connect_campaign_open') && is_file(__DIR__ . '/stripe-connect-helpers.php')) require_once __DIR__ . '/stripe-connect-helpers.php';
        if (function_exists('ak_connect_campaign_open')) {
            if (ak_connect_campaign_open($c) !== null) return null;
        } elseif (empty($c['is_active']) || !empty($c['archived_at'])) {
            return null;
        }
        if (!function_exists('akc_public_pages_open') && is_file(__DIR__ . '/plan-controls.php')) require_once __DIR__ . '/plan-controls.php';
        if (function_exists('akc_public_pages_open') && !akc_public_pages_open($pdo, $org_id)) return null;
        if ($don) {
            // Pas de don pour une entreprise (TPE) : même règle que ak_connect_org_is_tpe, lue directement
            // si cette fonction (ou ak_db_columns, qu'elle utilise) n'est pas chargée.
            try {
                $tpe = (function_exists('ak_connect_org_is_tpe') && function_exists('ak_db_columns'))
                    ? ak_connect_org_is_tpe($pdo, $org_id)
                    : ((string)((aksite_org($pdo, $org_id) ?: [])['org_type'] ?? '') === 'tpe');
            } catch (Throwable $e) {
                return null;
            }
            if ($tpe) return null;
        }
        return ['name' => (string)$c['name'], 'description' => (string)($c['description'] ?? ''),
                'url' => rtrim(AK_SITE_BASE_URL, '/') . ($don ? '/don/' : '/cotiser/') . $tok];
    }
}

/* =============================================================================================
 * Images
 * ============================================================================================= */

if (!function_exists('ak_site_image_delete')) {
    /**
     * Supprime une image de l'association : chemin LU EN BASE (jamais reçu du formulaire), contrôlé par
     * realpath dans uploads/sites/<org_id>/. Les contenus qui la citent l'ignorent ensuite.
     * @return array{ok:bool, error:string}
     */
    function ak_site_image_delete(PDO $pdo, int $org_id, int $image_id, int $actor): array
    {
        if ($org_id <= 0 || $image_id <= 0 || !aksite_table_exists($pdo, 'org_site_images')) return ['ok' => false, 'error' => 'Image introuvable.'];
        try {
            $st = $pdo->prepare('SELECT * FROM org_site_images WHERE id = ? AND org_id = ? AND deleted_at IS NULL LIMIT 1');
            $st->execute([$image_id, $org_id]);
            $img = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Image introuvable.'];
        }
        if (!$img) return ['ok' => false, 'error' => 'Image introuvable.'];
        $path = (string)$img['path'];
        if (preg_match('#^/uploads/sites/' . $org_id . '/[a-f0-9]{32}\.(jpg|webp|png)$#', $path)) {
            $dir = realpath(__DIR__ . '/uploads/sites/' . $org_id);
            $file = realpath(__DIR__ . $path);
            if ($dir !== false && $file !== false && strpos($file, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($file)) @unlink($file);
        }
        try {
            $pdo->prepare('UPDATE org_site_images SET deleted_at = NOW() WHERE id = ? AND org_id = ?')->execute([$image_id, $org_id]);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'La suppression a échoué.'];
        }
        ak_site_log($pdo, (int)$img['site_id'], $org_id, $actor, 'image_deleted', ['image_id' => $image_id]);
        return ['ok' => true, 'error' => ''];
    }
}

/* =============================================================================================
 * Rendu : couleurs
 * ============================================================================================= */

if (!function_exists('ak_site_colors')) {
    /** Couleurs du site (hex validés) et couleurs de texte lisibles calculées par luminance. */
    function ak_site_colors(array $site, ?array $org = null): array
    {
        $pick = static function (...$cands): string {
            foreach ($cands as $c) if (is_string($c) && preg_match('/^#[0-9A-Fa-f]{6}\z/', $c)) return strtoupper($c);
            return '';
        };
        $p = $pick($site['color_primary'] ?? null, $org['branding_primary_color'] ?? null, '#0F766E');
        $s = $pick($site['color_secondary'] ?? null, $org['branding_secondary_color'] ?? null, '#B45309');
        $ink = static function (string $hex): string {
            $c = [];
            foreach ([1, 3, 5] as $i) {
                $v = hexdec(substr($hex, $i, 2)) / 255;
                $c[] = $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }
            $l = 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
            // Contraste avec le blanc (1.05/(l+0.05)) contre le noir ((l+0.05)/0.05) : le meilleur des deux.
            return (1.05 / ($l + 0.05)) >= (($l + 0.05) / 0.05) ? '#FFFFFF' : '#111827';
        };
        return ['primary' => $p, 'secondary' => $s, 'on_primary' => $ink($p), 'on_secondary' => $ink($s)];
    }
}

if (!function_exists('ak_site_auto_campaign_pick')) {
    /**
     * Campagne AUTOMATIQUE (section adhésion/don sans campagne choisie) : la plus récente du bon genre qui a
     * un jeton public et qui est ouverte (mêmes règles que ak_site_auto_campaign). null sinon.
     * @return ?array{name:string, url:string, description:string}
     */
    function ak_site_auto_campaign_pick(PDO $pdo, int $org_id, bool $don): ?array
    {
        try {
            $st = $pdo->prepare("SELECT id FROM cotisation_campaigns WHERE org_id = ? AND " . ($don ? "kind = 'don'" : "kind <> 'don'")
                              . " AND public_token IS NOT NULL AND public_token <> '' ORDER BY id DESC LIMIT 10");
            $st->execute([$org_id]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            return null;
        }
        foreach ($ids as $cid) {
            $c = ak_site_auto_campaign($pdo, $org_id, $cid, $don);
            if ($c) return $c;
        }
        return null;
    }
}

/* =============================================================================================
 * Éditeur : brouillon, changement de modèle, sections suggérées (API pour mon-asso-site.php)
 * ============================================================================================= */

if (!function_exists('ak_site_get_draft')) {
    /** Brouillon v2 assaini (contenu de départ si vide). */
    function ak_site_get_draft(PDO $pdo, array $site, ?array $org = null): array
    {
        $org_id = (int)($site['org_id'] ?? 0);
        $org = $org ?? aksite_org($pdo, $org_id);
        $draft = aksite_decode($site['content_draft'] ?? null) ?: aksite_default_content($pdo, $org_id);
        return ak_site_sanitize_content($draft, $pdo, $org_id, $ignored, ['site' => $site, 'org' => $org]);
    }
}

if (!function_exists('ak_site_save_draft')) {
    /**
     * Enregistre le brouillon : assainit, écrit content_draft, theme = design.template, color_primary /
     * color_secondary = design.primary / accent, draft_updated_at/by, updated_at, et les colonnes autorisées
     * de $cols (['seo_indexable' => 0|1]). Toujours limité au site de l'association (id ET org_id).
     * @return array{ok: bool, errors: string[], content: array}
     */
    function ak_site_save_draft(PDO $pdo, array $site, array $content, int $actor, array $cols = []): array
    {
        $site_id = (int)($site['id'] ?? 0);
        $org_id = (int)($site['org_id'] ?? 0);
        if ($site_id <= 0 || $org_id <= 0) return ['ok' => false, 'errors' => ['Site introuvable.'], 'content' => $content];
        $clean = ak_site_sanitize_content($content, $pdo, $org_id, $errors, ['site' => $site]);
        $set = ['content_draft = ?', 'theme = ?', 'color_primary = ?', 'color_secondary = ?', 'draft_updated_at = NOW()',
                'draft_updated_by = ?', 'updated_at = NOW()'];
        $args = [aksite_encode($clean), $clean['design']['template'], $clean['design']['primary'], $clean['design']['accent'],
                 $actor > 0 ? $actor : null];
        // Version publiée encore au format v1 : son modèle et ses couleurs viennent des colonnes theme /
        // color_* que l'on va réécrire avec ceux du BROUILLON. On la fige d'abord en v2 (modèle et couleurs
        // actuellement en ligne), dans le même UPDATE, pour que le site public ne change qu'à la publication.
        try {
            $cur = $pdo->prepare('SELECT * FROM org_sites WHERE id = ? AND org_id = ?');
            $cur->execute([$site_id, $org_id]);
            $row = $cur->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $row = null;
        }
        if (!$row) return ['ok' => false, 'errors' => ['Site introuvable.'], 'content' => $clean];
        $live = aksite_decode($row['content_live'] ?? null);
        if ($live && (int)($live['v'] ?? 1) !== 2) {
            $frozen = ak_site_sanitize_content($live, $pdo, $org_id, $ignored, ['site' => $row, 'org' => aksite_org($pdo, $org_id)]);
            $set[] = 'content_live = ?';
            $args[] = aksite_encode($frozen);
        }
        if (array_key_exists('seo_indexable', $cols)) {
            $set[] = 'seo_indexable = ?';
            $args[] = (int)$cols['seo_indexable'] === 1 ? 1 : 0;
        }
        $args[] = $site_id;
        $args[] = $org_id;
        try {
            $st = $pdo->prepare('UPDATE org_sites SET ' . implode(', ', $set) . ' WHERE id = ? AND org_id = ?');
            $st->execute($args);
        } catch (Throwable $e) {
            error_log('[site] enregistrement du brouillon : ' . $e->getMessage());
            $errors[] = 'L’enregistrement a échoué. Réessayez dans un instant.';
            return ['ok' => false, 'errors' => $errors, 'content' => $clean];
        }
        return ['ok' => true, 'errors' => $errors, 'content' => $clean];
    }
}

if (!function_exists('ak_site_apply_template')) {
    /**
     * Change de modèle SANS toucher au contenu : design.template ; palette d'un modèle ⇒ 1re palette du
     * nouveau modèle (palette « custom » ou « structure » conservée) ; police par défaut de l'ancien modèle
     * ⇒ police par défaut du nouveau (police choisie conservée).
     */
    function ak_site_apply_template(array $content, string $tpl): array
    {
        $tpl = aksite_template_id($tpl);
        $d = is_array($content['design'] ?? null) ? $content['design'] : [];
        $old = ak_site_template($d['template'] ?? null);
        $new = ak_site_template($tpl);
        $d['template'] = $tpl;
        $pal = (string)($d['palette'] ?? '');
        if (!in_array($pal, ['custom', 'structure'], true)) {
            $p = $new['palettes'][0];
            $d['palette'] = $p['id'];
            $d['primary'] = $p['primary'];
            $d['accent'] = $p['accent'];
        }
        $font = (string)($d['font'] ?? '');
        if ($font === '' || $font === $old['default_font'] || !isset(ak_site_fonts()[$font])) $d['font'] = $new['default_font'];
        $content['design'] = $d;
        return $content;
    }
}

if (!function_exists('ak_site_add_suggested_sections')) {
    /**
     * Ajoute (sans rien écraser) les sections d'exemple du modèle (sample.php) dont le type est absent, dans
     * la limite de 20 sections, et complète l'accroche et le sous-titre du bandeau s'ils sont vides.
     * @return array{content: array, added: int}
     */
    function ak_site_add_suggested_sections(array $content, string $tpl): array
    {
        $sample = ak_site_template_sample($tpl);
        $secs = is_array($content['sections'] ?? null) ? array_values($content['sections']) : [];
        $present = [];
        foreach ($secs as $s) if (is_array($s)) $present[(string)($s['type'] ?? '')] = true;
        $added = 0;
        foreach ($sample['sections'] as $s) {
            $type = (string)$s['type'];
            if (isset($present[$type]) || count($secs) >= ak_site_section_limit()) continue;
            $new = ak_site_new_section($type, ['sections' => $secs]);
            unset($s['id'], $s['enabled']);
            $s = array_merge($new, array_intersect_key($s, $new + ['text' => 1, 'items' => 1, 'points' => 1, 'limit' => 1]));
            $s['id'] = $new['id'];
            $secs[] = $s;
            $present[$type] = true;
            $added++;
        }
        $content['sections'] = $secs;
        $hero = is_array($content['hero'] ?? null) ? $content['hero'] : [];
        if (trim((string)($hero['kicker'] ?? '')) === '' && $sample['hero']['kicker'] !== '') $hero['kicker'] = $sample['hero']['kicker'];
        if (trim((string)($hero['subtitle'] ?? '')) === '' && $sample['hero']['subtitle'] !== '') $hero['subtitle'] = $sample['hero']['subtitle'];
        $content['hero'] = $hero;
        return ['content' => $content, 'added' => $added];
    }
}
