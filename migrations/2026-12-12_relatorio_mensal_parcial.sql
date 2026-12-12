-- Alcance do dia 1 ao dia N (mês em andamento e mesmos dias do anterior). Rodar uma vez, à mão,
-- depois de 2026-12-12_relatorio_mensal.sql. Sem ela o parcial sai com "sem dado" no alcance.
CREATE TABLE IF NOT EXISTS local_period_reach (
  account_id VARCHAR(64) NOT NULL,
  month CHAR(7) NOT NULL,
  ate_dia TINYINT UNSIGNED NOT NULL,
  reach INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (account_id, month, ate_dia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
