-- ------------------------------------------------------------------
-- Grille tarifaire (chantier site) : texte du blog.
-- L'article « Créer une association loi 1901 » (seed-blog-articles.php) annonçait
-- « à partir de 13 €/mois pour le plan Démarrage avec tarif réduit asso » : ce prix
-- et cette formule n'existent pas. La phrase est remplacée par le prix réel le plus bas
-- de la grille (Essentiel : 14,99 € HT/mois depuis le 04/12/2026 ; 19,99 € avant).
-- Ne touche que la colonne content_md de asso_blog_articles, seulement si l'une des
-- anciennes phrases exactes y figure encore :
--   1. la phrase d'origine (« 13 €/mois … Démarrage ») → prix d'Essentiel en vigueur ;
--   2. la phrase écrite par la première version de cette migration (« dès 19,99 € HT/mois
--      (formule Essentiel) ») → 14,99 €. Seule cette phrase exacte est visée : un texte
--      retouché à la main ensuite n'est jamais écrasé. Les autres mentions de prix des
--      articles relèvent de cli-maj-prix-articles.php (simulation, sauvegarde, « À RELIRE »).
--
-- Idempotente : relancée, elle ne trouve plus les anciennes phrases (0 ligne modifiée).
-- Lancement : php migrations/run.php 2026-11-09-grille-site-blog.sql
-- ------------------------------------------------------------------

UPDATE asso_blog_articles
   SET content_md = REPLACE(content_md,
       'Outils de gestion (comme Assokit) : à partir de 13 €/mois pour le plan Démarrage avec tarif réduit asso',
       'Outils de gestion (comme Assokit) : dès 14,99 € HT/mois (formule Essentiel), après un essai gratuit de 14 jours')
 WHERE content_md LIKE '%à partir de 13 €/mois pour le plan Démarrage%';

UPDATE asso_blog_articles
   SET content_md = REPLACE(content_md,
       'Outils de gestion (comme Assokit) : dès 19,99 € HT/mois (formule Essentiel), après un essai gratuit de 14 jours',
       'Outils de gestion (comme Assokit) : dès 14,99 € HT/mois (formule Essentiel), après un essai gratuit de 14 jours')
 WHERE content_md LIKE '%Outils de gestion (comme Assokit) : dès 19,99 € HT/mois (formule Essentiel)%';
