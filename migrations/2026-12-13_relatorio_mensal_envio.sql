-- Relatório mensal: textos do mês, e-mail por cliente e fila de envio. Rodar uma vez, à mão,
-- depois de 2026-12-12_relatorio_mensal.sql. Nada é enviado só por rodar isto.
CREATE TABLE IF NOT EXISTS local_report_notes (
  client_id INT NOT NULL,
  month CHAR(7) NOT NULL,
  fizemos TEXT NULL,
  proximo TEXT NULL,
  precisamos TEXT NULL,
  vendas INT UNSIGNED NULL,
  PRIMARY KEY (client_id, month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS local_report_config (
  client_id INT NOT NULL PRIMARY KEY,
  report_email VARCHAR(190) NULL,
  report_auto TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS local_report_queue (
  id INT AUTO_INCREMENT PRIMARY KEY,
  client_id INT NOT NULL,
  month CHAR(7) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  recipient VARCHAR(190) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'pendente',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(255) NULL,
  claim VARCHAR(32) NULL,
  claimed_at DATETIME NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  envio_key VARCHAR(40) NULL,
  UNIQUE KEY uq_envio (envio_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
