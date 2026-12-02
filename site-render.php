<?php
/**
 * site-render.php — Moteur de rendu des sites internet des associations (5 modèles).
 * ------------------------------------------------------------------------------------------------
 * ak_site_view_model() transforme un contenu v2 ASSAINI en « vue » $V : chaînes BRUTES (jamais
 * échappées ici), liens DÉJÀ filtrés, images résolues ({src, w, h, alt}), sections vides ou masquées
 * retirées. Les gabarits (site-templates/<modèle>/ puis site-templates/_base/) reçoivent $V et une
 * instance AkSiteRender $R, qui fournit l'échappement ($R->e, $R->nl), les images ($R->img), les icônes
 * ($R->icon) et l'inclusion des morceaux de gabarit ($R->partial, $R->section).
 *
 * Utilisé par site.php (site public, aperçu) et site-demo.php (démonstration, sans base ni session).
 * Fichier sans effet de bord (aucune sortie, aucune session, aucun require de config.php).
 * ------------------------------------------------------------------------------------------------
 */

require_once __DIR__ . '/site-helpers.php';

if (!function_exists('aksite_fr_date')) {
    /** « samedi 12 décembre 2026 à 18 h 30 » (heure omise si minuit ou $with_time faux). */
    function aksite_fr_date(int $ts, bool $with_time = true): string
    {
        $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
        $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $s = $jours[(int)date('w', $ts)] . ' ' . (int)date('j', $ts) . ' ' . $mois[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
        if ($with_time && date('H:i', $ts) !== '00:00') $s .= ' à ' . aksite_fr_time($ts);
        return $s;
    }
}

if (!function_exists('aksite_fr_time')) {
    function aksite_fr_time(int $ts): string
    {
        return date('G', $ts) . ' h ' . date('i', $ts);
    }
}

if (!function_exists('aksite_fr_month_short')) {
    function aksite_fr_month_short(int $ts): string
    {
        return ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][(int)date('n', $ts) - 1];
    }
}

if (!function_exists('aksite_cut')) {
    /** Texte sur une ligne, coupé à $max caractères (« … » compris). */
    function aksite_cut(string $s, int $max): string
    {
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if (mb_strlen($s, 'UTF-8') <= $max) return $s;
        return rtrim(mb_substr($s, 0, $max - 1, 'UTF-8')) . '…';
    }
}

if (!function_exists('aksite_map_href')) {
    /** Lien « Voir sur la carte » (recherche OpenStreetMap ; aucun service chargé dans la page). */
    function aksite_map_href(string $adresse): ?string
    {
        $q = trim((string)preg_replace('/\s+/u', ' ', $adresse));
        return $q === '' ? null : 'https://www.openstreetmap.org/search?query=' . rawurlencode($q);
    }
}

if (!function_exists('aksite_event_item')) {
    /** Élément d'événement de la vue, à partir d'un horodatage. */
    function aksite_event_item(string $title, string $href, int $ts, string $location): array
    {
        $has_time = date('H:i', $ts) !== '00:00';
        return [
            'title' => $title, 'href' => $href, 'start' => date('Y-m-d\TH:i', $ts),
            'date_label' => aksite_fr_date($ts), 'day' => (string)(int)date('j', $ts), 'month' => aksite_fr_month_short($ts),
            'time' => $has_time ? aksite_fr_time($ts) : '', 'location' => $location,
        ];
    }
}

if (!function_exists('ak_site_view_model')) {
    /**
     * Vue du site pour les gabarits. $content : contenu v2 assaini (un contenu v1 est converti ici).
     * $ctx : page ('home'|'mentions'), is_preview, is_demo, in_app, template_override (aperçu seulement),
     *        home_href, mentions_href, canonical, mentions_canonical, base_abs, images (démo), demo (démo).
     */
    function ak_site_view_model($pdo, array $site, array $org, array $content, array $ctx): array
    {
        $pdo = ($pdo instanceof PDO) ? $pdo : null;
        $page = (($ctx['page'] ?? 'home') === 'mentions') ? 'mentions' : 'home';
        $is_demo = !empty($ctx['is_demo']);
        $is_preview = !empty($ctx['is_preview']) && !$is_demo;
        $in_app = !empty($ctx['in_app']);
        $org_id = (int)($site['org_id'] ?? ($org['id'] ?? 0));
        $demo = is_array($ctx['demo'] ?? null) ? $ctx['demo'] : [];
        if ($is_demo) $pdo = null;

        // Images : celles de l'association (ou de la démonstration), jamais d'ailleurs.
        $images = [];
        if (is_array($ctx['images'] ?? null)) {
            foreach ($ctx['images'] as $id => $im) if (is_array($im)) $images[(int)$id] = $im;
        } elseif ($pdo) {
            $images = ak_site_images_map($pdo, $org_id);
        }
        if ((int)($content['v'] ?? 0) !== 2) {
            $content = aksite_sanitize($content, $pdo, $org_id, $ignored, ['site' => $site, 'org' => $org,
                                       'image_ids' => array_fill_keys(array_keys($images), true)]);
        }

        // Modèle (aperçu d'un autre modèle : changement simulé, rien n'est enregistré)
        $override = $ctx['template_override'] ?? null;
        $overridden = false;
        if (is_string($override) && in_array($override, AK_SITE_TEMPLATE_IDS, true) && ($is_preview || $is_demo)
            && $override !== aksite_template_id($content['design']['template'] ?? null)) {
            $content = ak_site_apply_template($content, $override);
            $overridden = true;
        }
        // Site public : un texte d'exemple resté tel quel n'est jamais montré (la publication le refuse déjà).
        if (!$is_preview && !$is_demo && function_exists('ak_site_strip_placeholders')) $content = ak_site_strip_placeholders($content);
        $design = is_array($content['design'] ?? null) ? $content['design'] : [];
        $tpl = aksite_template_id($design['template'] ?? null);
        $manifest = ak_site_template($tpl);
        $font = (string)($design['font'] ?? '');
        if (!isset(ak_site_fonts()[$font])) $font = $manifest['default_font'];
        $design['template'] = $tpl;

        $org_name = trim((string)($org['name'] ?? ''));
        if ($org_name === '') $org_name = $is_demo ? 'Votre association' : 'Notre association';
        $brand_name = trim((string)($design['short_name'] ?? ''));
        if ($brand_name === '') $brand_name = $org_name;
        $legal_name = trim((string)($org['legal_name'] ?? '')) !== '' ? trim((string)$org['legal_name']) : $org_name;

        $img = static function ($id, string $fallback_alt = '') use ($images): ?array {
            $id = (int)$id;
            if ($id === 0 || !isset($images[$id])) return null;
            $r = $images[$id];
            $src = (string)($r['path'] ?? '');
            if (!preg_match('#^/(uploads/sites/[0-9]+/[a-f0-9]{32}\.(jpg|webp|png)|assets/sites/demo/[a-z0-9-]+\.svg)$#', $src)) return null;
            $alt = trim((string)($r['alt'] ?? ''));
            return ['src' => $src, 'w' => (int)($r['width'] ?? 0), 'h' => (int)($r['height'] ?? 0), 'alt' => $alt !== '' ? $alt : $fallback_alt];
        };

        // Logo : image du site choisie, sinon logo de la structure (jamais un SVG téléversé)
        $logo = null;
        if (empty($design['hide_logo'])) {
            $logo = $img($design['logo_image_id'] ?? null, 'Logo de ' . $org_name);
            if (!$logo && !$is_demo) {
                $lp = (string)($org['logo_path'] ?? '');
                if (preg_match('#^/uploads/asso-logos/[A-Za-z0-9._-]+\.(png|jpe?g|webp)$#i', $lp) && is_file(__DIR__ . $lp)) {
                    $sz = @getimagesize(__DIR__ . $lp);
                    $logo = ['src' => $lp, 'w' => (int)($sz[0] ?? 0), 'h' => (int)($sz[1] ?? 0), 'alt' => 'Logo de ' . $org_name];
                }
            }
        }

        // Sections : données automatiques lues ici (lecture seule) ; une section masquée ou vide est retirée.
        $blocks = [];
        $targets = ['contact' => '', 'adhesion' => '', 'don' => '', 'evenements' => '', 'activites' => ''];
        $contact = null;
        $faq_items = [];
        $events_ld = [];
        foreach (($page === 'home' && is_array($content['sections'] ?? null)) ? $content['sections'] : [] as $s) {
            if (!is_array($s) || empty($s['visible'])) continue;
            $type = (string)($s['type'] ?? '');
            $sid = (string)($s['id'] ?? '');
            if (!preg_match('/^[a-z0-9-]{2,24}$/', $sid)) continue;
            $data = null;
            $items = is_array($s['items'] ?? null) ? $s['items'] : [];
            switch ($type) {
                case 'presentation':
                    if (trim((string)($s['text'] ?? '')) === '') break;
                    $data = ['text' => (string)$s['text'], 'image' => $img($s['image_id'] ?? null),
                             'points' => array_values(array_filter(array_map('strval', (array)($s['points'] ?? [])), static fn($p) => trim($p) !== ''))];
                    break;
                case 'activites':
                    $out = [];
                    foreach ($items as $it) {
                        $im = $img($it['image_id'] ?? null, (string)($it['title'] ?? ''));
                        if (trim((string)($it['title'] ?? '')) === '' && trim((string)($it['text'] ?? '')) === '' && !$im) continue;
                        $href = aksite_clean_link($it['link'] ?? '');
                        $out[] = ['title' => (string)($it['title'] ?? ''), 'text' => (string)($it['text'] ?? ''), 'image' => $im,
                                  'href' => $href !== '' ? $href : null,
                                  'link_label' => trim((string)($it['link_label'] ?? '')) !== '' ? (string)$it['link_label'] : 'En savoir plus'];
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'chiffres':
                    $out = [];
                    foreach ($items as $it) {
                        $v = trim((string)($it['value'] ?? ''));
                        $l = trim((string)($it['label'] ?? ''));
                        if ($v !== '' && $l !== '') $out[] = ['value' => $v, 'label' => $l];
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'horaires':
                    $out = [];
                    foreach ($items as $it) {
                        $r = ['label' => (string)($it['label'] ?? ''), 'jours' => (string)($it['jours'] ?? ''),
                              'heures' => (string)($it['heures'] ?? ''), 'lieu' => (string)($it['lieu'] ?? '')];
                        if (trim(implode('', $r)) !== '') $out[] = $r;
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'lieux':
                    $out = [];
                    foreach ($items as $it) {
                        $r = ['nom' => (string)($it['nom'] ?? ''), 'adresse' => (string)($it['adresse'] ?? '')];
                        if (trim(implode('', $r)) === '') continue;
                        $r['map_href'] = aksite_map_href($r['adresse']);
                        $out[] = $r;
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'evenements':
                    $limit = max(1, min(12, (int)($s['limit'] ?? 6)));
                    $out = [];
                    if ($is_demo) {
                        foreach (array_slice((array)($demo['events'] ?? []), 0, $limit) as $ev) {
                            $day = strtotime('today +' . (int)($ev['days'] ?? 7) . ' days');
                            $ts = ($ev['time'] ?? '') !== '' ? strtotime(date('Y-m-d', $day) . ' ' . $ev['time']) : $day;
                            $out[] = aksite_event_item((string)$ev['title'], '#s-' . $sid, (int)$ts, (string)($ev['location'] ?? ''));
                        }
                    } elseif ($pdo) {
                        foreach (ak_site_auto_events($pdo, $org_id, $limit) as $ev) {
                            $ts = strtotime((string)($ev['start_date'] ?? ''));
                            if (!$ts) continue;
                            $out[] = aksite_event_item((string)$ev['title'], (string)$ev['url'], $ts, trim((string)($ev['location'] ?? '')));
                        }
                    }
                    if ($out) { $data = ['items' => $out]; $events_ld = array_merge($events_ld, $out); }
                    break;
                case 'projets':
                    $out = [];
                    if ($pdo) {
                        foreach (ak_site_auto_projects($pdo, $org_id, (array)($s['project_ids'] ?? [])) as $p) {
                            $out[] = ['name' => (string)$p['name'], 'excerpt' => aksite_cut(strip_tags((string)$p['description']), 220), 'href' => (string)$p['url']];
                        }
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'equipe':
                    $out = [];
                    foreach ($items as $it) {
                        $n = (string)($it['name'] ?? '');
                        $r = (string)($it['role'] ?? '');
                        if (trim($n . $r) === '') continue;
                        $out[] = ['name' => $n, 'role' => $r, 'text' => (string)($it['text'] ?? ''), 'image' => $img($it['image_id'] ?? null, $n)];
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'galerie':
                    $out = [];
                    foreach ($items as $it) {
                        $cap = (string)($it['caption'] ?? '');
                        $im = $img($it['image_id'] ?? null, $cap);
                        if (!$im) continue;
                        $out[] = ['image' => $im, 'caption' => $cap, 'full_href' => $im['src']];
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'temoignages':
                    $out = [];
                    foreach ($items as $it) {
                        $q = (string)($it['quote'] ?? '');
                        $a = (string)($it['author'] ?? '');
                        if (trim($q) === '' || trim($a) === '') continue;
                        $out[] = ['quote' => $q, 'author' => $a, 'role' => (string)($it['role'] ?? '')];
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'partenaires':
                    $out = [];
                    foreach ($items as $it) {
                        $n = (string)($it['name'] ?? '');
                        $im = $img($it['image_id'] ?? null, $n !== '' ? $n : 'Partenaire');
                        if (trim($n) === '' && !$im) continue;
                        $href = aksite_clean_link($it['url'] ?? '');
                        $out[] = ['name' => $n, 'image' => $im, 'href' => $href !== '' ? $href : null];
                    }
                    if ($out) $data = ['items' => $out];
                    break;
                case 'adhesion':
                case 'don':
                    $don = $type === 'don';
                    $c = null;
                    if ($is_demo) {
                        $dc = $demo['campaigns'][$type] ?? null;
                        if (is_array($dc)) $c = ['name' => (string)$dc['name'], 'description' => (string)($dc['description'] ?? ''), 'url' => '#s-' . $sid];
                    } elseif ($pdo) {
                        $cid = (int)($s['campaign_id'] ?? 0);
                        $c = $cid > 0 ? ak_site_auto_campaign($pdo, $org_id, $cid, $don) : ak_site_auto_campaign_pick($pdo, $org_id, $don);
                    }
                    if (!$c) break;
                    $text = trim((string)($s['text'] ?? '')) !== '' ? (string)$s['text'] : mb_substr(trim((string)$c['description']), 0, 600, 'UTF-8');
                    $data = ['campaign' => ['name' => (string)$c['name'], 'text' => $text, 'href' => (string)$c['url'],
                                            'button_label' => $don ? 'Faire un don' : 'Adhérer en ligne']];
                    if ($targets[$type] === '') $targets[$type] = (string)$c['url'];
                    break;
                case 'faq':
                    $out = [];
                    foreach ($items as $it) {
                        $q = (string)($it['q'] ?? '');
                        $a = (string)($it['a'] ?? '');
                        if (trim($q) === '' || trim($a) === '') continue;
                        $out[] = ['q' => $q, 'a' => $a];
                    }
                    if ($out) { $data = ['items' => $out]; $faq_items = array_merge($faq_items, $out); }
                    break;
                case 'contact':
                    $email = aksite_clean_email($s['email'] ?? '');
                    $phone = (string)($s['phone'] ?? '');
                    $tel = (string)preg_replace('/[^0-9+]/', '', $phone);
                    $adr = (string)($s['adresse'] ?? '');
                    if ($email === '' && trim($phone) === '' && trim($adr) === '') break;
                    $data = ['email' => $email, 'mailto' => $email !== '' ? 'mailto:' . $email : '',
                             'phone' => $phone, 'tel' => strlen($tel) >= 3 ? 'tel:' . substr($tel, 0, 20) : '',
                             'adresse' => $adr, 'map_href' => !empty($s['map']) ? aksite_map_href($adr) : null];
                    if ($contact === null) $contact = $data;
                    break;
            }
            if ($data === null) continue;
            $title = trim((string)($s['title'] ?? '')) !== '' ? (string)$s['title'] : ak_site_default_section_title($type);
            $blocks[] = ['type' => $type, 'sid' => $sid, 'anchor' => 's-' . $sid, 'title' => $title,
                         'intro' => (string)($s['intro'] ?? ''), 'data' => $data];
            if (in_array($type, ['contact', 'evenements', 'activites'], true) && $targets[$type] === '') $targets[$type] = '#s-' . $sid;
        }

        // Bandeau
        $h = is_array($content['hero'] ?? null) ? $content['hero'] : [];
        $labels = ['contact' => 'Nous contacter', 'adhesion' => 'Adhérer', 'don' => 'Faire un don',
                   'evenements' => 'Nos événements', 'activites' => 'Nos activités', 'lien' => 'En savoir plus'];
        $ctas = [];
        foreach ([['cta', 'cta_label', 'primary'], ['cta2', 'cta2_label', 'secondary']] as [$k, $lk, $kind]) {
            $t = (string)($h[$k] ?? 'none');
            if (!isset($labels[$t]) || ($k === 'cta2' && $t === 'lien')) continue;
            $href = '';
            if ($t === 'lien') {
                $href = aksite_clean_link($h['cta_url'] ?? '');
            } elseif ($targets[$t] !== '') {
                $href = $targets[$t];
            } elseif (($t === 'adhesion' || $t === 'don') && $pdo && $page === 'home') {
                $c = ak_site_auto_campaign_pick($pdo, $org_id, $t === 'don');
                $href = $c ? (string)$c['url'] : '';
            }
            if ($href === '') continue;
            $lab = trim((string)($h[$lk] ?? ''));
            $ctas[] = ['href' => $href, 'label' => $lab !== '' ? $lab : $labels[$t], 'kind' => $ctas ? 'secondary' : 'primary', 'type' => $t];
        }
        $hero_title = trim((string)($h['title'] ?? '')) !== '' ? (string)$h['title'] : $org_name;
        $tlen = mb_strlen(trim($hero_title), 'UTF-8');
        $hero = ['kicker' => (string)($h['kicker'] ?? ''), 'title' => $hero_title, 'subtitle' => (string)($h['subtitle'] ?? ''),
                 'image' => $img($h['image_id'] ?? null), 'ctas' => $ctas,
                 // Longueur du titre : les modèles réduisent la taille des titres longs (classe s-hero-long|xlong sur <body>).
                 'size' => $tlen > 80 ? 'xlong' : ($tlen > 48 ? 'long' : '')];

        // Navigation (8 premières sections)
        $nav = [];
        foreach (array_slice($blocks, 0, 8) as $b) $nav[] = ['href' => '#' . $b['anchor'], 'label' => aksite_cut($b['title'], 28)];

        // Réseaux sociaux
        $social_labels = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube',
                          'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'site_web' => 'Site web'];
        $social = [];
        $hosts = ak_site_social_hosts();
        foreach (is_array($content['reseaux'] ?? null) ? $content['reseaux'] : [] as $k => $u) {
            if (!array_key_exists($k, $hosts)) continue;
            $u = aksite_clean_url($u, $hosts[$k]);
            if ($u === '') continue;
            $social[] = ['key' => (string)$k, 'label' => $social_labels[$k], 'href' => $u, 'icon' => $k === 'site_web' ? 'globe' : (string)$k];
        }

        // Adresse du siège
        $street = trim((string)($org['billing_address_street'] ?? ''));
        $zip = trim((string)($org['billing_address_zip'] ?? ''));
        $city = trim((string)($org['billing_address_city'] ?? ''));
        $address_short = trim(implode(', ', array_filter([$street, trim($zip . ' ' . $city)])));

        $legal = is_array($content['legal'] ?? null) ? $content['legal'] : [];
        $provider = [];
        if (!$is_demo) {
            if (!function_exists('pub_legal_identity') && is_file(__DIR__ . '/includes-public.php')) require_once __DIR__ . '/includes-public.php';
            if (function_exists('pub_legal_identity')) { try { $provider = pub_legal_identity(); } catch (Throwable $e) { $provider = []; } }
        }

        $V = [
            'page' => $page, 'is_preview' => $is_preview, 'is_demo' => $is_demo, 'in_app' => $in_app,
            'template' => $tpl, 'template_name' => $manifest['name'], 'font' => $font, 'preview_template' => $overridden && $is_preview,
            'palette' => (string)($design['palette'] ?? 'custom'), 'dark' => (bool)$manifest['dark'],
            'org_name' => $org_name, 'brand_name' => $brand_name, 'legal_name' => $legal_name, 'logo' => $logo,
            'home_href' => (string)($ctx['home_href'] ?? '#contenu'), 'mentions_href' => (string)($ctx['mentions_href'] ?? '#contenu'),
            'canonical' => (string)($ctx['canonical'] ?? ''), 'year' => (int)date('Y'),
            'assokit_href' => $in_app ? '' : 'https://assokit.fr',
            'hero' => $hero, 'blocks' => $blocks, 'nav' => $page === 'home' ? $nav : [], 'social' => $social,
            'contact' => $contact, 'address_short' => $address_short, 'empty' => $page === 'home' && !$blocks,
            'tokens' => aksite_design_tokens($design),
            'legal_info' => [
                'legal_name' => $legal_name, 'legal_form' => trim((string)($org['legal_form'] ?? '')),
                'address_lines' => array_values(array_filter([$street, trim((string)($org['billing_address_complement'] ?? '')), trim($zip . ' ' . $city)])),
                'rna' => trim((string)($org['rna_number'] ?? '')), 'siret' => trim((string)($org['siret'] ?? '')), 'siren' => trim((string)($org['siren'] ?? '')),
                'email' => aksite_clean_email($legal['email_contact'] ?? ''), 'director' => trim((string)($legal['directeur_publication'] ?? '')),
                'provider' => is_array($provider) ? $provider : [],
            ],
        ];
        $V['seo'] = ak_site_seo($V, $content, $site, $org, $ctx, $events_ld, $faq_items);
        return $V;
    }
}

if (!function_exists('ak_site_seo')) {
    /**
     * Balises de tête : titre, description, robots, canonical, Open Graph, Twitter et JSON-LD (@graph :
     * NGO ou Organization, WebSite, Event, FAQPage). JSON encodé avec JSON_HEX_* (jamais de « </script> »).
     */
    function ak_site_seo(array $V, array $content, array $site, array $org, array $ctx, array $events = [], array $faq = []): array
    {
        $seo = is_array($content['seo'] ?? null) ? $content['seo'] : [];
        $org_name = $V['org_name'];
        $page = $V['page'];
        $canonical = $page === 'mentions' ? (string)($ctx['mentions_canonical'] ?? $V['canonical']) : $V['canonical'];
        $base = (string)($ctx['base_abs'] ?? '');
        if ($base === '' && preg_match('#^(https?://[^/]+)#i', $V['canonical'], $m)) $base = $m[1];
        $base = rtrim($base, '/');

        $hero_title = $V['hero']['title'];
        if ($page === 'mentions') {
            $title = 'Mentions légales · ' . $org_name;
        } elseif (trim((string)($seo['title'] ?? '')) !== '') {
            $title = (string)$seo['title'];
        } else {
            $title = $hero_title !== $org_name ? $hero_title . ' · ' . $org_name : $org_name;
        }
        $desc_src = trim((string)($seo['description'] ?? ''));
        if ($desc_src === '') $desc_src = trim($V['hero']['subtitle']);
        if ($desc_src === '') {
            foreach ($V['blocks'] as $b) if ($b['type'] === 'presentation') { $desc_src = (string)$b['data']['text']; break; }
        }
        if ($desc_src === '') $desc_src = 'Site de ' . $org_name . '.';
        $desc = $page === 'mentions' ? 'Mentions légales du site de ' . $org_name . '.' : aksite_cut($desc_src, 160);

        if ($V['is_demo']) $robots = 'noindex, nofollow';
        elseif ($V['is_preview']) $robots = 'noindex, nofollow';
        elseif ($page === 'mentions') $robots = 'noindex, follow';
        elseif (empty($site['seo_indexable'])) $robots = 'noindex, nofollow';
        else $robots = '';

        $abs = static fn(string $src): string => ($base !== '' && $src !== '' && $src[0] === '/') ? $base . $src : '';
        $og_image = '';
        if ($V['hero']['image']) $og_image = $abs($V['hero']['image']['src']);
        elseif ($V['logo']) $og_image = $abs($V['logo']['src']);

        $jsonld = '';
        if ($page === 'home' && !$V['is_demo'] && $V['canonical'] !== '') {
            $oid = $V['canonical'] . '#organisation';
            $ngo = in_array((string)($org['org_type'] ?? ''), ['', 'asso'], true);
            $o = ['@type' => $ngo ? 'NGO' : 'Organization', '@id' => $oid, 'name' => $org_name, 'url' => $V['canonical'], 'description' => $desc];
            if ($V['legal_name'] !== $org_name) $o['legalName'] = $V['legal_name'];
            if ($V['logo'] && $abs($V['logo']['src']) !== '') $o['logo'] = $abs($V['logo']['src']);
            if ($V['contact'] && $V['contact']['email'] !== '') $o['email'] = $V['contact']['email'];
            if ($V['contact'] && trim($V['contact']['phone']) !== '') $o['telephone'] = $V['contact']['phone'];
            $street = trim((string)($org['billing_address_street'] ?? ''));
            $city = trim((string)($org['billing_address_city'] ?? ''));
            if ($street !== '' && $city !== '') {
                $o['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $street, 'postalCode' => trim((string)($org['billing_address_zip'] ?? '')),
                                 'addressLocality' => $city, 'addressCountry' => trim((string)($org['billing_address_country'] ?? '')) ?: 'FR'];
            }
            if ($V['social']) $o['sameAs'] = array_column($V['social'], 'href');
            $graph = [$o, ['@type' => 'WebSite', '@id' => $V['canonical'] . '#site', 'url' => $V['canonical'], 'name' => $org_name,
                           'inLanguage' => 'fr-FR', 'publisher' => ['@id' => $oid]]];
            foreach ($events as $ev) {
                $e = ['@type' => 'Event', 'name' => $ev['title'], 'startDate' => $ev['start'], 'organizer' => ['@id' => $oid]];
                if (preg_match('#^https?://#', $ev['href'])) $e['url'] = $ev['href'];
                if (trim($ev['location']) !== '') $e['location'] = ['@type' => 'Place', 'name' => $ev['location'], 'address' => $ev['location']];
                $graph[] = $e;
            }
            if ($faq) {
                $graph[] = ['@type' => 'FAQPage', 'mainEntity' => array_map(static fn($f) => [
                    '@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]], $faq)];
            }
            $jsonld = (string)json_encode(['@context' => 'https://schema.org', '@graph' => $graph],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return [
            'title' => $title, 'description' => $desc, 'robots' => $robots, 'canonical' => $canonical,
            'og' => ['type' => 'website', 'locale' => 'fr_FR', 'site_name' => $org_name,
                     'title' => $page === 'mentions' ? $title : (trim((string)($seo['title'] ?? '')) !== '' ? (string)$seo['title'] : $hero_title),
                     'description' => $desc, 'url' => $canonical, 'image' => $og_image],
            'twitter_card' => ($og_image !== '' && $V['hero']['image']) ? 'summary_large_image' : 'summary',
            'jsonld' => $jsonld,
        ];
    }
}

if (!function_exists('ak_site_css_links')) {
    /** Feuilles de style du site, dans l'ordre (socle, composants communs, modèle), avec ?v=date du fichier. */
    function ak_site_css_links(string $tpl): array
    {
        $m = ak_site_template($tpl);
        $out = [];
        foreach (['/assets/site.css', '/assets/sites/base.css', $m['css']] as $i => $path) {
            if (!preg_match('#^/assets/(site\.css|sites/[a-z0-9-]+\.css)$#', $path)) continue;
            $file = __DIR__ . $path;
            if (!is_file($file)) { if ($i === 0) $out[] = $path; continue; }
            $out[] = $path . '?v=' . (int)filemtime($file);
        }
        return $out;
    }
}

if (!function_exists('ak_site_tokens_css')) {
    /** Déclaration :root des couleurs (valeurs hex VALIDÉES uniquement ; aucune donnée libre). */
    function ak_site_tokens_css(array $tokens): string
    {
        $css = '';
        foreach ($tokens as $k => $v) {
            if (!preg_match('/^[a-z-]{3,20}$/', (string)$k) || !preg_match('/^#[0-9A-F]{6}\z/', (string)$v)) continue;
            $css .= '--s-' . $k . ':' . $v . ';';
        }
        return ':root{' . $css . '}';
    }
}

if (!class_exists('AkSiteRender')) {
    /**
     * Outils des gabarits. Toute donnée sort par e(), nl(), img() ou icon() ; partial() n'inclut que des
     * fichiers de site-templates/ (modèle courant, puis _base).
     */
    final class AkSiteRender
    {
        private array $V;
        private string $dir;
        private string $tpl;
        private ?array $icons = null;

        public function __construct(array $V, ?string $dir = null)
        {
            if (!defined('AK_SITE_RENDER')) define('AK_SITE_RENDER', true);
            $this->V = $V;
            $this->dir = rtrim($dir ?? aksite_template_dir(), '/');
            $this->tpl = aksite_template_id($V['template'] ?? null);
        }

        public function e($s): string
        {
            return self::typo(htmlspecialchars(is_scalar($s) ? (string)$s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }

        /**
         * Typographie française après échappement : l'espace saisie avant « ; : ? ! » » et après « « » devient
         * insécable (fine), et un nombre reste collé à son unité (18 h 30, 15 €, 12 ans, 30 %). Ne touche qu'aux
         * espaces déjà présentes : une adresse web ou e-mail (sans espace) est inchangée.
         */
        public static function typo(string $s): string
        {
            if ($s === '' || strpbrk($s, ' ') === false) return $s;
            $s = (string)preg_replace('/[ \x{00A0}]+([;:?!»])/u', "\u{202F}$1", $s);
            $s = (string)preg_replace('/«[ \x{00A0}]+/u', "«\u{202F}", $s);
            $s = (string)preg_replace('/(\d) h (?=\d)/u', "$1\u{00A0}h\u{00A0}", $s);
            $s = (string)preg_replace('/(\d) (?=(?:h|€|ans|an|%|km|min|mois|jours|places|personnes)(?![\p{L}\d]))/u', "$1\u{00A0}", $s);
            return $s;
        }

        public function nl($s): string
        {
            return nl2br($this->e($s), false);
        }

        public function template_id(): string
        {
            return $this->tpl;
        }

        /** <img> : width/height posés, chargement différé par défaut ; 'priority' ⇒ fetchpriority="high". */
        public function img(?array $img, string $class = '', array $o = []): string
        {
            if (!$img || !is_string($img['src'] ?? null) || $img['src'] === '') return '';
            $src = (string)$img['src'];
            if (!preg_match('#^/(uploads|assets)/[A-Za-z0-9._/-]+$#', $src) || strpos($src, '..') !== false) return '';
            $alt = !empty($o['decorative']) ? '' : (array_key_exists('alt', $o) && $o['alt'] !== null ? (string)$o['alt'] : (string)($img['alt'] ?? ''));
            $w = (int)($img['w'] ?? 0);
            $h = (int)($img['h'] ?? 0);
            if ($w <= 0 || $h <= 0) { $w = 1200; $h = 800; }
            $priority = !empty($o['priority']);
            $lazy = !$priority && (!array_key_exists('lazy', $o) || $o['lazy']);
            return '<img' . ($class !== '' ? ' class="' . $this->e($class) . '"' : '') . ' src="' . $this->e($src) . '" alt="' . $this->e($alt) . '"'
                 . ' width="' . $w . '" height="' . $h . '"' . ($lazy ? ' loading="lazy"' : '') . ($priority ? ' fetchpriority="high"' : '')
                 . ' decoding="async">';
        }

        /** Icône SVG en ligne (tracés de site-templates/_base/icons.php) ; '' si inconnue. */
        public function icon(string $name, string $class = 's-ico'): string
        {
            if ($this->icons === null) {
                $this->icons = [];
                $f = $this->dir . '/_base/icons.php';
                if (is_file($f)) {
                    $level = ob_get_level();
                    ob_start();
                    try { $r = (static function (string $__f) { return require $__f; })($f); } catch (Throwable $e) { $r = null; }
                    while (ob_get_level() > $level) ob_end_clean();
                    if (is_array($r)) $this->icons = $r;
                }
            }
            $p = $this->icons[$name] ?? null;
            if ($p === null) return '';
            $inner = '';
            foreach ((array)$p as $part) {
                if (!is_string($part) || $part === '') continue;
                if ($part[0] === '<') {
                    // Balisage SVG statique du dépôt : seuls des éléments de dessin, sans attribut d'événement ni lien.
                    if (preg_match('/<\s*(script|foreignobject|a|use|image|style)\b|\bon[a-z]+\s*=|href|javascript:/i', $part)) continue;
                    $inner .= $part;
                } elseif (preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9 ,.\-+eE]+$/', $part)) {
                    $inner .= '<path d="' . $part . '"/>';
                }
            }
            if ($inner === '') return '';
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" class="' . $this->e($class) . '">' . $inner . '</svg>';
        }

        private function resolve(string $name): ?string
        {
            if (!preg_match('#^[a-z0-9/_-]+$#', $name) || strpos($name, '//') !== false) return null;
            static $real = [];
            foreach ([$this->tpl, '_base'] as $d) {
                $f = $this->dir . '/' . $d . '/' . $name . '.php';
                if (!array_key_exists($f, $real)) {
                    $rp = is_file($f) ? realpath($f) : false;
                    $root = realpath($this->dir);
                    $real[$f] = ($rp !== false && $root !== false && strpos($rp, $root . DIRECTORY_SEPARATOR) === 0) ? $rp : null;
                }
                if ($real[$f] !== null) return $real[$f];
            }
            return null;
        }

        public function has_partial(string $name): bool
        {
            return $this->resolve($name) !== null;
        }

        /** Inclut un morceau de gabarit avec $V, $R et $vars (clés ^[a-z][a-z0-9_]*$). Rien si absent. */
        public function partial(string $name, array $vars = []): void
        {
            $file = $this->resolve($name);
            if ($file === null) return;
            $clean = [];
            foreach ($vars as $k => $v) if (is_string($k) && preg_match('/^[a-z][a-z0-9_]*$/', $k)) $clean[$k] = $v;
            (static function (string $__file, array $V, AkSiteRender $R, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                include $__file;
            })($file, $this->V, $this, $clean);
        }

        /** Rend une section (gabarit sections/<type>) ; repli intégré simple si le gabarit manque. */
        public function section(array $b, int $i): void
        {
            $name = 'sections/' . (string)($b['type'] ?? '');
            if ($this->has_partial($name)) { $this->partial($name, ['b' => $b, 'i' => $i]); return; }
            $this->fallback_section($b);
        }

        /** Corps de la page « Mentions légales ». */
        public function mentions(): void
        {
            $L = $this->V['legal_info'] ?? [];
            $P = is_array($L['provider'] ?? null) ? $L['provider'] : [];
            $name = (string)($L['legal_name'] ?? $this->V['org_name']);
            $mail = (string)($L['email'] ?? '');
            $e = [$this, 'e'];
            echo '<section class="s-section s-legal" aria-labelledby="s-legal-t"><div class="s-wrap s-narrow">';
            echo '<h1 id="s-legal-t">Mentions légales</h1>';
            echo '<h2>Éditeur du site</h2><p><strong>' . $e($name) . '</strong>'
               . (($L['legal_form'] ?? '') !== '' ? ', ' . $e($L['legal_form']) : '') . '</p>';
            if (!empty($L['address_lines'])) echo '<p>' . implode('<br>', array_map($e, $L['address_lines'])) . '</p>';
            $li = '';
            if (($L['rna'] ?? '') !== '') $li .= '<li>Numéro RNA : ' . $e($L['rna']) . '</li>';
            if (($L['siret'] ?? '') !== '') $li .= '<li>SIRET : ' . $e($L['siret']) . '</li>';
            elseif (($L['siren'] ?? '') !== '') $li .= '<li>SIREN : ' . $e($L['siren']) . '</li>';
            if ($mail !== '') $li .= '<li>Contact : <a href="mailto:' . $e($mail) . '">' . $e($mail) . '</a></li>';
            if ($li !== '') echo '<ul>' . $li . '</ul>';
            echo '<h2>Directeur de la publication</h2><p>'
               . (($L['director'] ?? '') !== '' ? $e($L['director']) : 'Le représentant légal de ' . $e($name) . '.') . '</p>';
            echo '<h2>Prestataire technique</h2><p>Ce site est réalisé et mis à jour au moyen du service Assokit';
            if (!empty($P['name'])) echo ', édité par ' . $e($P['name']) . (!empty($P['form']) ? ', ' . $e($P['form']) : '');
            echo '.';
            if (!empty($P['address'])) echo '<br>' . $e($P['address']);
            if (!empty($P['siren'])) echo '<br>SIREN : ' . $e($P['siren']) . (!empty($P['rcs']) ? ' · ' . $e($P['rcs']) : '');
            if (!empty($P['email'])) echo '<br>Contact : ' . $e($P['email']);
            echo '</p>';
            echo '<h2>Hébergement</h2><p>O2Switch<br>Chemin des Pardiaux, 63000 Clermont-Ferrand, France<br>Téléphone : 04 44 44 60 40</p>';
            echo '<h2>Données personnelles</h2><p>Ce site ne contient aucun formulaire, aucun outil de mesure d’audience ni aucune publicité. '
               . 'En dehors des journaux techniques tenus par l’hébergeur pour la sécurité du service, il ne collecte aucune donnée personnelle sur ses visiteurs. '
               . 'Les liens vers les pages d’événement, d’adhésion ou de don ouvrent des pages qui précisent leurs propres conditions.</p>';
            if ($mail !== '') {
                echo '<p>Pour toute question sur les données que ' . $e($name) . ' détient à votre sujet, ou pour exercer vos droits, écrivez à '
                   . '<a href="mailto:' . $e($mail) . '">' . $e($mail) . '</a>.</p>';
            }
            echo '<h2>Contenu</h2><p>Les textes et les images publiés sur ce site sont sous la responsabilité de ' . $e($name) . '.</p>';
            echo '<p class="s-back"><a href="' . $e($this->V['home_href']) . '">← Retour à l’accueil du site</a></p>';
            echo '</div></section>';
        }

        /** Rendu intégré minimal (aucun layout.php trouvé) : le site ne casse jamais. */
        public function fallback(): void
        {
            $V = $this->V;
            echo '<header class="s-header"><div class="s-wrap s-header-in"><a class="s-brand" href="' . $this->e($V['home_href']) . '">'
               . $this->img($V['logo'], 's-logo', ['lazy' => false, 'decorative' => true])
               . '<span class="s-brand-name">' . $this->e($V['org_name']) . '</span></a>';
            if ($V['nav']) {
                echo '<nav class="s-nav" aria-label="Menu principal"><ul>';
                foreach ($V['nav'] as $n) echo '<li><a href="' . $this->e($n['href']) . '">' . $this->e($n['label']) . '</a></li>';
                echo '</ul></nav>';
            }
            echo '</div></header><main id="contenu" tabindex="-1">';
            if ($V['page'] === 'mentions') {
                $this->mentions();
            } else {
                $h = $V['hero'];
                echo '<section class="s-hero" aria-labelledby="s-hero-t"><div class="s-wrap">';
                if ($h['kicker'] !== '') echo '<p class="s-hero-kicker">' . $this->e($h['kicker']) . '</p>';
                echo '<h1 id="s-hero-t">' . $this->e($h['title']) . '</h1>';
                if ($h['subtitle'] !== '') echo '<p class="s-hero-sub">' . $this->nl($h['subtitle']) . '</p>';
                foreach ($h['ctas'] as $c) echo '<p><a class="s-btn s-btn--' . $this->e($c['kind']) . '" href="' . $this->e($c['href']) . '">' . $this->e($c['label']) . '</a></p>';
                echo '</div></section>';
                foreach ($V['blocks'] as $b) $this->fallback_section($b);
                if ($V['empty']) echo '<section class="s-section"><div class="s-wrap"><p>Ce site est en cours de rédaction.</p></div></section>';
            }
            echo '</main><footer class="s-footer"><div class="s-wrap"><p>' . $this->e($V['org_name'])
               . ($V['address_short'] !== '' ? ' · ' . $this->e($V['address_short']) : '') . '</p>';
            if ($V['social']) {
                echo '<ul class="s-social">';
                foreach ($V['social'] as $s) echo '<li><a href="' . $this->e($s['href']) . '" rel="noopener noreferrer">' . $this->e($s['label']) . '</a></li>';
                echo '</ul>';
            }
            echo '<p><a href="' . $this->e($V['mentions_href']) . '">Mentions légales</a> · '
               . ($V['assokit_href'] !== '' ? '<a href="' . $this->e($V['assokit_href']) . '" rel="noopener">Site créé avec Assokit</a>' : '<span>Site créé avec Assokit</span>')
               . '</p></div></footer>';
        }

        /** Section en texte simple (repli). */
        private function fallback_section(array $b): void
        {
            $e = [$this, 'e'];
            $d = is_array($b['data'] ?? null) ? $b['data'] : [];
            $sid = (string)($b['sid'] ?? '');
            echo '<section class="s-section s-sec-' . $e($b['type'] ?? '') . '" id="s-' . $e($sid) . '" aria-labelledby="s-' . $e($sid) . '-t"><div class="s-wrap">'
               . '<header class="s-sec-head"><h2 id="s-' . $e($sid) . '-t">' . $e($b['title'] ?? '') . '</h2>'
               . (($b['intro'] ?? '') !== '' ? '<p class="s-sec-intro">' . $this->nl($b['intro']) . '</p>' : '') . '</header>';
            $link = static fn(?string $href, string $label): string => $href ? '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" rel="noopener noreferrer">' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>' : '';
            switch ($b['type'] ?? '') {
                case 'presentation':
                    echo '<p>' . $this->nl($d['text'] ?? '') . '</p>';
                    if (!empty($d['points'])) { echo '<ul>'; foreach ($d['points'] as $p) echo '<li>' . $e($p) . '</li>'; echo '</ul>'; }
                    break;
                case 'adhesion':
                case 'don':
                    $c = $d['campaign'];
                    echo '<div class="s-cta-box"><h3>' . $e($c['name']) . '</h3>' . ($c['text'] !== '' ? '<p>' . $this->nl($c['text']) . '</p>' : '')
                       . '<p><a class="s-btn s-btn--primary" href="' . $e($c['href']) . '">' . $e($c['button_label']) . '</a></p></div>';
                    break;
                case 'contact':
                    echo '<address class="s-contact">';
                    if ($d['email'] !== '') echo '<p><a href="' . $e($d['mailto']) . '">' . $e($d['email']) . '</a></p>';
                    if ($d['phone'] !== '') echo '<p>' . ($d['tel'] !== '' ? '<a href="' . $e($d['tel']) . '">' . $e($d['phone']) . '</a>' : $e($d['phone'])) . '</p>';
                    if ($d['adresse'] !== '') echo '<p>' . $this->nl($d['adresse']) . ($d['map_href'] ? '<br>' . $link($d['map_href'], 'Voir sur la carte') : '') . '</p>';
                    echo '</address>';
                    break;
                default:
                    echo '<ul>';
                    foreach ((array)($d['items'] ?? []) as $it) {
                        $head = (string)($it['title'] ?? $it['name'] ?? $it['nom'] ?? $it['label'] ?? $it['q'] ?? $it['value'] ?? $it['author'] ?? $it['caption'] ?? '');
                        $body = (string)($it['text'] ?? $it['a'] ?? $it['quote'] ?? $it['adresse'] ?? $it['excerpt'] ?? $it['date_label'] ?? '');
                        $extra = trim(implode(' · ', array_filter([(string)($it['role'] ?? ''), (string)($it['jours'] ?? ''), (string)($it['heures'] ?? ''),
                                                                   (string)($it['lieu'] ?? ''), (string)($it['location'] ?? ''),
                                                                   ($b['type'] === 'chiffres') ? (string)($it['label'] ?? '') : ''])));
                        echo '<li>' . ($head !== '' ? '<h3>' . $e($head) . '</h3>' : '') . ($body !== '' ? '<p>' . $this->nl($body) . '</p>' : '')
                           . ($extra !== '' ? '<p>' . $e($extra) . '</p>' : '')
                           . (!empty($it['href']) ? '<p>' . $link((string)$it['href'], (string)($it['link_label'] ?? 'En savoir plus')) . '</p>' : '') . '</li>';
                    }
                    echo '</ul>';
            }
            echo '</div></section>';
        }
    }
}
