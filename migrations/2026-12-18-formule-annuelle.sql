-- Formule annuelle : 12 mois payés 10 (« 2 mois offerts »), pour Essentiel, Pro et Équipe, par carte ou SEPA (Stripe).
-- Voir annual-billing-helpers.php et docs/formule-annuelle.md.
--
-- 1) asso_plans.stripe_price_id_yearly : prix Stripe ANNUEL de la formule (10 × le prix mensuel HT de la ligne,
--    jamais saisi à la main), créé par « Configurer Stripe automatiquement » ou par
--    « php cli-formule-annuelle.php --preparer-prix » (lookup_key ak_formule_<slug>_annuel, même produit Stripe
--    que le prix mensuel). Vide : la formule ne se vend qu'au mois.
-- 2) asso_subscriptions.billing_cycle : « yearly » pour un abonnement par carte payé à l'année (écrit par la
--    synchronisation Stripe, d'après la périodicité du prix) ; NULL ou « monthly » sinon. La colonne existe déjà sur
--    certaines bases : rien n'est alors changé.
--
-- La vente à l'année reste FERMÉE après cette migration : elle s'ouvre seulement avec
--   /usr/local/bin/php cli-formule-annuelle.php --activer
-- (une fois les conditions générales mises à jour, voir docs/formule-annuelle.md).
--
-- Idempotente : relançable sans effet.
--   /usr/local/bin/php migrations/run.php 2026-12-18-formule-annuelle.sql

ALTER TABLE asso_plans ADD COLUMN IF NOT EXISTS stripe_price_id_yearly VARCHAR(191) NULL DEFAULT NULL;
ALTER TABLE asso_subscriptions ADD COLUMN IF NOT EXISTS billing_cycle VARCHAR(20) NULL DEFAULT NULL;
