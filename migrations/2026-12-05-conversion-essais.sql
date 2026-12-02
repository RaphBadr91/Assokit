-- Conversion des essais : date à laquelle un essai devient un abonnement payé (cockpit fondateur, entonnoir).
-- Écrite par ak_end_trial_after_payment (paiement Stripe) et ak_org_set_plan (passage à la main sur une formule payante),
-- seulement quand l'association avait une fin d'essai. Aucune reprise des conversions passées.
ALTER TABLE organizations ADD COLUMN IF NOT EXISTS trial_converted_at DATETIME NULL;
ALTER TABLE organizations ADD INDEX IF NOT EXISTS idx_org_trial_converted (trial_converted_at);
-- Début du suivi (affiché « Suivi depuis le … » dans le cockpit) ; conservé si la migration est relancée
INSERT IGNORE INTO asso_stripe_config (config_key, config_value, updated_at)
VALUES ('trial_conversion_since', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'), NOW());
