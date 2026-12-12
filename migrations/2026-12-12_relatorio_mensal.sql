-- Relatório mensal de negócios locais: coletas novas. Rodar uma vez, à mão (o deploy não roda SQL).
-- Antes de rodar, o sistema continua como hoje e a coleta nova apenas avisa que falta a migração.
CREATE TABLE IF NOT EXISTS local_ads (
  account_id VARCHAR(50) NOT NULL,
  ad_id VARCHAR(50) NOT NULL,
  name VARCHAR(255) NULL,
  piece_key VARCHAR(190) NOT NULL,
  piece_approx TINYINT(1) NOT NULL DEFAULT 0,
  media VARCHAR(10) NOT NULL DEFAULT 'foto',
  destination VARCHAR(20) NULL,
  conv_goal TINYINT(1) NOT NULL DEFAULT 0,
  thumb_url TEXT NULL,
  created_date DATE NULL,
  PRIMARY KEY (account_id, ad_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS local_ad_daily (
  account_id VARCHAR(50) NOT NULL,
  ad_id VARCHAR(50) NOT NULL,
  snapshot_date DATE NOT NULL,
  spend DECIMAL(12,2) NOT NULL DEFAULT 0,
  fx_ok TINYINT(1) NOT NULL DEFAULT 1,
  impressions INT UNSIGNED NOT NULL DEFAULT 0,
  conversations INT UNSIGNED NOT NULL DEFAULT 0,
  first_replies INT UNSIGNED NOT NULL DEFAULT 0,
  interactions INT UNSIGNED NOT NULL DEFAULT 0,
  ig_follows INT UNSIGNED NULL,
  video_p25 INT UNSIGNED NOT NULL DEFAULT 0,
  video_p100 INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (account_id, ad_id, snapshot_date),
  KEY idx_conta_data (account_id, snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Alcance do mês inteiro, pedido à Meta sem divisão por dia (alcance não se soma).
CREATE TABLE IF NOT EXISTS local_month_reach (
  account_id VARCHAR(50) NOT NULL,
  month CHAR(7) NOT NULL,
  reach INT UNSIGNED NOT NULL DEFAULT 0,
  synced_at DATETIME NOT NULL,
  PRIMARY KEY (account_id, month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
