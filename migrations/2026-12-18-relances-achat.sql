-- Relances d'achat (docs/RELANCES-ACHAT.md) : réglages de la plateforme.
--
-- assokit_reglages : une ligne par réglage de la plateforme, lu par le code (jamais config.php).
--   Clé « demarrage_lecture_seule_effet » : date d'effet de l'accès limité de la formule Démarrage (AAAA-MM-JJ),
--   écrite par cli-preavis-lecture-seule.php --envoyer après le préavis de 30 jours (CGU § 12), effacée par
--   --annuler. Lue par lecture-seule-date.php : sans ligne, rien ne change.
--
-- Les autres tables utilisées par les e-mails (marketing_optouts, marketing_envois) sont créées par
-- migrations/2026-12-18-emails-assokit-opposition.sql ; le carnet cron_envois existe déjà
-- (migrations/2026-09-17-cron-envois.sql).
--
-- Idempotente : relançable sans effet.
--   /usr/local/bin/php migrations/run.php 2026-12-18-relances-achat.sql

CREATE TABLE IF NOT EXISTS assokit_reglages (
  cle        VARCHAR(64)  NOT NULL,
  valeur     VARCHAR(255) NULL DEFAULT NULL,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (cle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE assokit_reglages ADD COLUMN IF NOT EXISTS valeur VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE assokit_reglages ADD COLUMN IF NOT EXISTS updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
