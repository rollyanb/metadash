-- Funil de conversão: clique no link e visualização da página. Idempotente (MariaDB).
-- NULL = não coletado; 0 = coletado e não houve.
ALTER TABLE conversion_snapshots ADD COLUMN IF NOT EXISTS link_clicks INT UNSIGNED NULL;
ALTER TABLE conversion_snapshots ADD COLUMN IF NOT EXISTS landing_views INT UNSIGNED NULL;
ALTER TABLE campaign_conversion_snapshots ADD COLUMN IF NOT EXISTS link_clicks INT UNSIGNED NULL;
ALTER TABLE campaign_conversion_snapshots ADD COLUMN IF NOT EXISTS landing_views INT UNSIGNED NULL;
