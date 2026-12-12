-- Blocos extras do relatório mensal (público, posição, vídeo, campanhas). Rodar uma vez, à mão.
-- Sem ela a coleta segue igual e o PDF sai só com as páginas de antes.
CREATE TABLE IF NOT EXISTS local_month_extra (
  account_id VARCHAR(64) NOT NULL,
  month CHAR(7) NOT NULL,
  ate DATE NOT NULL,
  dados MEDIUMTEXT NOT NULL,
  synced_at DATETIME NOT NULL,
  PRIMARY KEY (account_id, month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
