<?php
// includes/conexao.php — o banco derruba a conexão parada por mais de 20 segundos, e uma conversa com a Meta passa disso.
// Database::query() reconecta sozinho; getConnection() devolve a conexão morta, e abrir transação nela falha ("server has gone away").

/** Conexão pronta para abrir transação depois de falar com um serviço de fora. Uma trava (GET_LOCK) pedida antes pode ter caído com a conexão anterior. */
function conexaoViva($db) {
    $db->fetch('SELECT 1 AS viva');   // reconecta, se for o caso
    return $db->getConnection();
}
