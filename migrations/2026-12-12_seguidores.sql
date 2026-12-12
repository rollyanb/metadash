-- Total real de seguidores dos negócios locais. Rodar uma vez, à mão. Sem ela as telas seguem como antes.
CREATE TABLE IF NOT EXISTS local_followers (
  client_id INT NOT NULL,
  canal VARCHAR(10) NOT NULL,
  data DATE NOT NULL,
  origem VARCHAR(6) NOT NULL,
  total INT UNSIGNED NOT NULL,
  PRIMARY KEY (client_id, canal, data, origem)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS local_client_social (
  client_id INT NOT NULL PRIMARY KEY,
  page_id VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
