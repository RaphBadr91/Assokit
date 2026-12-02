-- ============================================================
-- Lecture seule : associations sur Essentiel (ou en essai) qui ont plus de 20 membres
-- ============================================================
-- Grille du 04/12/2026 : Essentiel passe de 50 à 20 membres, bureau compris
-- (migrations/2026-12-04-grille-1499-2199.sql). Ce script ne modifie RIEN : il liste les associations
-- dont la formule courante est Essentiel, ou qui sont en essai, avec plus de 20 membres : comptes actifs et
-- non supprimés de la table users, le compte d'ak_get_usage (plan-helpers.php) quand la table asso_adherents
-- n'existe pas, ce qui est le cas de l'application (aucune migration ne la crée).
--   - Abonnement Essentiel EN COURS : la baisse de 50 à 20 membres est une réduction de volume, à annoncer
--     par e-mail au moins 30 jours avant (CGU, article 4). Tous ses membres restent (rien n'est supprimé) ;
--     seul l'ajout d'un nouveau membre est refusé, avec le lien « Passer à Pro ».
--   - Essai : à la fin de l'essai, Essentiel ne lui sera pas proposé tant qu'elle a plus de 20 membres
--     (ak_pc_usage_blockers) ; Pro (500 membres) reste proposé.
-- Lancement : /usr/local/bin/php migrations/run.php 2026-12-04-verif-essentiel-20-membres.sql
-- (ou onglet SQL de phpMyAdmin). Ignoré par « run.php --all ».
-- ============================================================
SELECT o.id AS association, o.name AS nom, p.slug AS formule, s.status AS statut,
       (SELECT COUNT(*) FROM users u WHERE u.org_id = o.id AND u.deleted_at IS NULL AND u.is_active = 1) AS membres
FROM organizations o
JOIN asso_subscriptions s ON s.id = (SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
                                     WHERE s2.org_id = o.id
                                     ORDER BY (s2.status = 'active') DESC, (s2.status = 'trial') DESC, s2.id DESC LIMIT 1)
JOIN asso_plans p ON p.id = s.plan_id
WHERE o.deleted_at IS NULL
  AND COALESCE(o.slug, '') NOT LIKE 'demo%'
  AND (p.slug = 'ak-essentiel' OR s.status = 'trial' OR p.slug = 'pro-essai')
  AND (SELECT COUNT(*) FROM users u WHERE u.org_id = o.id AND u.deleted_at IS NULL AND u.is_active = 1) > 20
ORDER BY p.slug, membres DESC;
