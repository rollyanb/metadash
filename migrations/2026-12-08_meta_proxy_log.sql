-- Log do api/meta_proxy.php (a tabela também é criada sozinha no primeiro uso)
CREATE TABLE IF NOT EXISTS meta_proxy_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME NOT NULL,
    method VARCHAR(8) NOT NULL,
    path VARCHAR(255) NOT NULL,
    http_status SMALLINT NOT NULL,
    INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
