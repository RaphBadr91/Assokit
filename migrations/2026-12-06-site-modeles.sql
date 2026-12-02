SET NAMES utf8mb4;
-- Migration : 5 modèles de site (Élan, Scène, Lien, Éveil, Horizon). Idempotente, relançable.
-- Les contenus JSON ne sont PAS réécrits : le code convertit à la volée le schéma v1 en v2
-- (modèle Horizon, couleurs actuelles conservées). Seule la colonne theme est normalisée.
SET @ak_has_sites = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'org_sites');
SET @ak_sql = IF(@ak_has_sites > 0, 'ALTER TABLE org_sites MODIFY COLUMN theme VARCHAR(30) NOT NULL DEFAULT ''horizon''', 'SELECT 1');
PREPARE ak_stmt FROM @ak_sql; EXECUTE ak_stmt; DEALLOCATE PREPARE ak_stmt;
SET @ak_sql = IF(@ak_has_sites > 0, 'UPDATE org_sites SET theme = ''horizon'' WHERE theme IS NULL OR theme NOT IN (''elan'',''scene'',''lien'',''eveil'',''horizon'')', 'SELECT 1');
PREPARE ak_stmt FROM @ak_sql; EXECUTE ak_stmt; DEALLOCATE PREPARE ak_stmt;
SET @ak_has_imgs = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'org_site_images');
SET @ak_sql = IF(@ak_has_imgs > 0, 'ALTER TABLE org_site_images ADD COLUMN IF NOT EXISTS usage_kind VARCHAR(20) NULL AFTER alt', 'SELECT 1');
PREPARE ak_stmt FROM @ak_sql; EXECUTE ak_stmt; DEALLOCATE PREPARE ak_stmt;
