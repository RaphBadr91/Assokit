<?php
/**
 * sitemap-sites.xml.php — Sitemap des sites internet des associations (option « Site internet Assokit »)
 * --------------------------------------------------------------
 * URL servie : /sitemap-sites.xml (via .htaccess), déclarée dans l'index /sitemap.xml.
 * Seuls les sites PUBLICS (ak_site_is_public) et ouverts aux moteurs de recherche (seo_indexable)
 * sont listés, à leur adresse canonique, avec lastmod = date de la dernière publication.
 * Un site servi sur un domaine personnel n'est pas listé ici : un sitemap d'assokit.fr ne peut
 * déclarer que des adresses d'assokit.fr (l'association déclare son domaine elle-même).
 * Tables absentes (migration 2026-11-12 pas encore passée) : sitemap vide, jamais d'erreur.
 * --------------------------------------------------------------
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/site-helpers.php';

header('Content-Type: application/xml; charset=utf-8');
header('X-Robots-Tag: noindex');

$urls = [];
try {
    if (isset($pdo) && $pdo instanceof PDO && ak_site_tables_ready($pdo)) {
        $rows = $pdo->query("SELECT * FROM org_sites WHERE status = 'online' AND seo_indexable = 1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $base_host = aksite_base_host();
        foreach ($rows as $s) {
            if (!ak_site_is_public($pdo, $s)) continue;
            $loc = ak_site_public_url($s);
            if (strtolower((string)parse_url($loc, PHP_URL_HOST)) !== $base_host) continue;
            $ts = !empty($s['published_at']) ? strtotime((string)$s['published_at']) : false;
            $urls[] = [$loc, $ts ? date('Y-m-d', $ts) : null];
        }
    }
} catch (Throwable $e) {
    error_log('sitemap-sites : ' . $e->getMessage());
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($urls as [$loc, $lastmod]): ?>
    <url>
        <loc><?= htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></loc>
<?php if ($lastmod): ?>
        <lastmod><?= $lastmod ?></lastmod>
<?php endif; ?>
        <changefreq>weekly</changefreq>
        <priority>0.5</priority>
    </url>
<?php endforeach; ?>
</urlset>
