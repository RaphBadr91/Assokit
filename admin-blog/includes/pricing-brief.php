<?php
/**
 * pricing-brief.php — la grille tarifaire d'Assokit, lue en base, pour les consignes du générateur
 * d'articles (build_system_prompt_for_article, claude.php).
 * --------------------------------------------------------------
 * Les prix viennent d'asso_plans et d'asso_options (même lecture que /tarifs : ak_pricing_state,
 * ak_site_option_price, includes-pricing.php à la racine du site). Aucun montant n'est écrit ici :
 * quand la grille change dans Pilotage › Plans tarifaires, les articles générés ensuite citent les
 * nouveaux prix. Base injoignable ou grille absente : consigne de ne citer AUCUN prix (renvoi vers
 * /tarifs), jamais un prix de repli.
 * --------------------------------------------------------------
 */

if (!function_exists('ak_blog_pricing_brief')) {
    function ak_blog_pricing_brief(): string
    {
        $none = "TARIFS D'ASSOKIT : grille indisponible au moment de la rédaction. Ne cite AUCUN prix d'Assokit, "
              . "ni montant, ni ordre de grandeur, ni écart entre formules ; si le sujet l'exige, renvoie simplement vers la page Tarifs (/tarifs).";
        try {
            $root = dirname(__DIR__, 2);
            if (!is_file($root . '/includes-pricing.php')) return $none;
            require_once $root . '/includes-pricing.php';
            $pdo = DB::pdo();
            $st = ak_pricing_state($pdo);
            if (($st['source'] ?? '') !== 'db') return $none;
            // La ligne de chaque formule doit porter la grille en vigueur (sinon : référence de repli, pas la base)
            $rows = $pdo->query("SELECT slug FROM asso_plans WHERE slug IN ('ak-essentiel','assokit','ak-equipe')
                                   AND COALESCE(grille_version, 0) >= " . (int)AK_GRID_VERSION . " AND price_cents > 0")->fetchAll(PDO::FETCH_COLUMN);
            if (count($rows) < 3) return $none;

            $nb = "\u{00A0}";
            $p = fn(string $slug) => ak_price_split((int)$st['plans'][$slug]['price'], $st['vat_rate'])['per_month'];
            $trial = defined('AK_TRIAL_DAYS') ? (int)AK_TRIAL_DAYS : 14;
            $lines = [];
            $lines[] = "TARIFS D'ASSOKIT (grille en vigueur, lue en base le " . date('d/m/Y') . " ; ce sont les SEULS montants d'Assokit que tu peux citer) :";
            $lines[] = "- Essai gratuit de {$trial} jours sur la formule Pro, sans carte bancaire et sans engagement.";
            $lines[] = '- Essentiel : ' . $p('ak-essentiel') . ' ; Pro : ' . $p('assokit') . ' ; Équipe : ' . $p('ak-equipe')
                     . ' ; Sur-mesure (grandes fédérations, ligues, collectivités) : sur devis, sans montant.';
            // Volumes (membres, bureau compris) lus avec les prix : jamais un ancien plafond (ex. 50 pour Essentiel)
            $vol = function (string $slug) use ($st): string {
                $a = $st['plans'][$slug]['adherents'] ?? null;
                return $a === null ? 'membres sans plafond' : 'jusqu’à ' . number_format((int)$a, 0, ',', ' ') . ' membres';
            };
            $lines[] = '- Membres (bureau compris) : Essentiel ' . $vol('ak-essentiel') . ' ; Pro ' . $vol('assokit')
                     . ' ; Équipe ' . $vol('ak-equipe') . ' ; Sur-mesure : volumes fixés au devis.';
            $lines[] = '- Formules mensuelles, sans engagement. ' . ak_vat_note($pdo);
            $site = ak_site_option_price($pdo);
            if (!empty($site['sellable'])) {
                $lines[] = '- Option Site internet, avec toute formule payante : ' . $site['label'] . ', ' . $site['commitment'] . '.';
            }
            $lines[] = "RÈGLES SUR LES PRIX : l'article ne fait pas la promotion d'Assokit (le bloc Assokit est ajouté ensuite). "
                     . "Si un prix d'Assokit doit vraiment apparaître (comparatif d'outils, coût de création d'une association), "
                     . "reprends exactement un montant ci-dessus avec « HT/mois », sans l'arrondir, sans calculer d'écart entre formules "
                     . "(« dès … » seulement avec le plus petit prix, celui d'Essentiel) ; sinon, renvoie vers la page Tarifs (/tarifs). N'écris jamais un autre prix ni un autre nombre de membres pour Assokit, "
                     . "même vu dans un ancien article.";
            return str_replace($nb, ' ', implode("\n", $lines));
        } catch (Throwable $e) {
            return $none;
        }
    }
}
