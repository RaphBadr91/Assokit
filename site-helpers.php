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
 *   - le contenu est du texte brut, assaini par ak_site_sanitize_content (liste blanche du schéma v1,
 *     200 Ko au plus, URL en https seulement, images référencées par identifiant de la MÊME association) ;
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
    /** Brouillon de départ, prérempli avec les informations de l'association. */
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
        return [
            'v' => 1,
            'hero' => ['title' => $name, 'subtitle' => '', 'image_id' => null, 'cta' => $email !== '' ? 'contact' : 'none'],
            'sections' => [
                ['type' => 'presentation', 'title' => 'Qui sommes-nous ?', 'text' => ''],
                ['type' => 'evenements', 'title' => 'Nos prochains événements', 'enabled' => true, 'limit' => 6],
                ['type' => 'contact', 'title' => 'Nous contacter', 'email' => $email,
                 'phone' => aksite_text($org['billing_phone'] ?? '', 30), 'adresse' => aksite_text($addr, 300)],
            ],
            'reseaux' => [],
            'legal' => ['directeur_publication' => aksite_text($director, 120), 'email_contact' => $email],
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
    /** Aperçu du brouillon (réservé à l'association et à l'équipe Assokit). */
    function ak_site_preview_url(array $site): string
    {
        return '/site/' . rawurlencode((string)($site['slug'] ?? '')) . '?apercu=1';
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
        $content = ak_site_sanitize_content($content, $pdo, $org_id);
        $missing = ak_site_legal_missing($pdo, $org_id, $content);
        if ($missing) return ['ok' => false, 'error' => 'Informations légales à compléter : ' . implode(' ; ', $missing) . '.'];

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
        $content = ak_site_sanitize_content($content, $pdo, $org_id);
        $missing = ak_site_legal_missing($pdo, $org_id, $content);
        if ($missing) return ['ok' => false, 'error' => 'Complétez d’abord vos informations légales : ' . implode(' ; ', $missing) . '.'];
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
 * Contenu : schéma v1 et assainissement
 * ============================================================================================= */

if (!function_exists('ak_site_section_types')) {
    /** Types de sections (libellés de l'éditeur). */
    function ak_site_section_types(): array
    {
        return [
            'presentation' => 'Présentation',
            'activites'    => 'Activités',
            'horaires'     => 'Horaires',
            'lieux'        => 'Lieux',
            'evenements'   => 'Prochains événements (automatique)',
            'projets'      => 'Projets (pages publiques de vos projets)',
            'adhesion'     => 'Adhésion en ligne',
            'don'          => 'Don en ligne',
            'contact'      => 'Contact',
        ];
    }
}

if (!function_exists('ak_site_default_section_title')) {
    /** Titre affiché d'une section quand l'association n'en a pas saisi. */
    function ak_site_default_section_title(string $type): string
    {
        return ['presentation' => 'Présentation', 'activites' => 'Nos activités', 'horaires' => 'Horaires',
                'lieux' => 'Où nous trouver', 'evenements' => 'Prochains événements', 'projets' => 'Nos projets',
                'adhesion' => 'Adhérer', 'don' => 'Faire un don', 'contact' => 'Contact'][$type] ?? '';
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

if (!function_exists('ak_site_sanitize_content')) {
    /**
     * Assainit un contenu de site selon le schéma v1 (liste blanche). Toute clé inconnue est rejetée et
     * signalée dans $errors ; les valeurs invalides (URL hors https ou hors liste, e-mail, image d'une autre
     * association, projet ou campagne qui n'appartient pas à l'association) sont écartées et signalées.
     * Le JSON produit fait au plus 200 Ko (au-delà : sections coupées et erreur).
     * Les textes sont du texte brut : ils seront rendus par nl2br(htmlspecialchars(...)).
     */
    function ak_site_sanitize_content(array $in, PDO $pdo, int $org_id, ?array &$errors = null): array
    {
        $errors = [];
        $known = static function (array $arr, array $allowed, string $where) use (&$errors): void {
            foreach (array_keys($arr) as $k) {
                if (!in_array((string)$k, $allowed, true)) $errors[] = 'Champ inconnu ignoré : ' . $where . '.' . mb_substr((string)$k, 0, 40);
            }
        };
        $known($in, ['v', 'hero', 'sections', 'reseaux', 'legal'], 'contenu');
        $img_ids = aksite_org_image_ids($pdo, $org_id);
        $img = static function ($v) use ($img_ids, &$errors): ?int {
            if ($v === null || $v === '' || $v === 0 || $v === '0') return null;
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) { $errors[] = 'Image invalide ignorée.'; return null; }
            $id = (int)$v;
            if (!isset($img_ids[$id])) { $errors[] = 'Image introuvable ignorée.'; return null; }
            return $id;
        };
        $bool = static fn($v): bool => $v === true || $v === 1 || $v === '1' || $v === 'on';

        $out = ['v' => 1];

        // Bandeau
        $h = is_array($in['hero'] ?? null) ? $in['hero'] : [];
        $known($h, ['title', 'subtitle', 'image_id', 'cta'], 'bandeau');
        $cta = (string)($h['cta'] ?? 'none');
        $out['hero'] = [
            'title'    => aksite_text($h['title'] ?? '', 120),
            'subtitle' => aksite_text($h['subtitle'] ?? '', 300, true),
            'image_id' => $img($h['image_id'] ?? null),
            'cta'      => in_array($cta, ['adhesion', 'don', 'contact', 'none'], true) ? $cta : 'none',
        ];

        // Sections
        $out['sections'] = [];
        $secs = is_array($in['sections'] ?? null) ? array_values($in['sections']) : [];
        if (count($secs) > 12) { $errors[] = '12 sections au plus : les suivantes sont ignorées.'; $secs = array_slice($secs, 0, 12); }
        $types = ak_site_section_types();
        foreach ($secs as $i => $s) {
            if (!is_array($s)) continue;
            $type = (string)($s['type'] ?? '');
            if (!isset($types[$type])) { $errors[] = 'Section de type inconnu ignorée.'; continue; }
            $title = aksite_text($s['title'] ?? '', 120);
            $where = 'section ' . ($i + 1);
            switch ($type) {
                case 'presentation':
                    $known($s, ['type', 'title', 'text'], $where);
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'text' => aksite_text($s['text'] ?? '', 5000, true)];
                    break;
                case 'activites':
                    $known($s, ['type', 'title', 'items'], $where);
                    $items = [];
                    foreach (array_slice(is_array($s['items'] ?? null) ? array_values($s['items']) : [], 0, 12) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['title', 'text', 'image_id'], $where . ' (activité)');
                        $row = ['title' => aksite_text($it['title'] ?? '', 120), 'text' => aksite_text($it['text'] ?? '', 1500, true),
                                'image_id' => $img($it['image_id'] ?? null)];
                        if ($row['title'] === '' && $row['text'] === '' && $row['image_id'] === null) continue;
                        $items[] = $row;
                    }
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'items' => $items];
                    break;
                case 'horaires':
                    $known($s, ['type', 'title', 'items'], $where);
                    $items = [];
                    foreach (array_slice(is_array($s['items'] ?? null) ? array_values($s['items']) : [], 0, 20) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['label', 'jours', 'heures', 'lieu'], $where . ' (horaire)');
                        $row = ['label' => aksite_text($it['label'] ?? '', 120), 'jours' => aksite_text($it['jours'] ?? '', 120),
                                'heures' => aksite_text($it['heures'] ?? '', 120), 'lieu' => aksite_text($it['lieu'] ?? '', 200)];
                        if (implode('', $row) === '') continue;
                        $items[] = $row;
                    }
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'items' => $items];
                    break;
                case 'lieux':
                    $known($s, ['type', 'title', 'items'], $where);
                    $items = [];
                    foreach (array_slice(is_array($s['items'] ?? null) ? array_values($s['items']) : [], 0, 10) as $it) {
                        if (!is_array($it)) continue;
                        $known($it, ['nom', 'adresse'], $where . ' (lieu)');
                        $row = ['nom' => aksite_text($it['nom'] ?? '', 120), 'adresse' => aksite_text($it['adresse'] ?? '', 300, true)];
                        if (implode('', $row) === '') continue;
                        $items[] = $row;
                    }
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'items' => $items];
                    break;
                case 'evenements':
                    $known($s, ['type', 'title', 'enabled', 'limit'], $where);
                    $limit = (int)($s['limit'] ?? 6);
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'enabled' => $bool($s['enabled'] ?? true),
                                          'limit' => max(1, min(12, $limit ?: 6))];
                    break;
                case 'projets':
                    $known($s, ['type', 'title', 'enabled', 'project_ids'], $where);
                    $ids = [];
                    foreach (is_array($s['project_ids'] ?? null) ? $s['project_ids'] : [] as $pid) {
                        if (is_int($pid) || (is_string($pid) && ctype_digit($pid))) $ids[(int)$pid] = true;
                    }
                    $ids = array_slice(array_keys($ids), 0, 12);
                    $valid = aksite_org_project_ids($pdo, $org_id, $ids);
                    if (count($valid) < count($ids)) $errors[] = 'Projet introuvable ignoré.';
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'enabled' => $bool($s['enabled'] ?? true), 'project_ids' => $valid];
                    break;
                case 'adhesion':
                case 'don':
                    $known($s, ['type', 'title', 'enabled', 'campaign_id'], $where);
                    $cid = (int)($s['campaign_id'] ?? 0);
                    if ($cid > 0 && !aksite_campaign_belongs($pdo, $org_id, $cid, $type === 'don')) { $errors[] = 'Campagne introuvable ignorée.'; $cid = 0; }
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'enabled' => $bool($s['enabled'] ?? true), 'campaign_id' => $cid ?: null];
                    break;
                case 'contact':
                    $known($s, ['type', 'title', 'email', 'phone', 'adresse'], $where);
                    $mail = aksite_clean_email($s['email'] ?? '');
                    if ($mail === '' && trim((string)($s['email'] ?? '')) !== '') $errors[] = 'Adresse e-mail de contact invalide ignorée.';
                    $phone = aksite_text($s['phone'] ?? '', 30);
                    if ($phone !== '' && !preg_match('/^[0-9 +().\-]{4,30}$/', $phone)) { $errors[] = 'Numéro de téléphone invalide ignoré.'; $phone = ''; }
                    $out['sections'][] = ['type' => $type, 'title' => $title, 'email' => $mail, 'phone' => $phone,
                                          'adresse' => aksite_text($s['adresse'] ?? '', 300, true)];
                    break;
            }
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

        // Taille maximale : 200 Ko
        while (strlen(aksite_encode($out)) > 200 * 1024 && $out['sections']) {
            array_pop($out['sections']);
            $errors[] = 'Contenu trop volumineux (200 Ko au plus) : la dernière section a été retirée.';
        }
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
            foreach ($cands as $c) if (is_string($c) && preg_match('/^#[0-9A-Fa-f]{6}$/', $c)) return strtoupper($c);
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
