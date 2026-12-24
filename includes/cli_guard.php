<?php
// includes/cli_guard.php — tarefas de cron só rodam por linha de comando.
// Aberta pelo navegador, a tarefa executaria trabalho pesado ou enviaria mensagens a quem souber o endereço.
// Chamada com __FILE__: se o arquivo foi incluído por outra página (ex.: settings.php inclui cron/sync_fx.php), não bloqueia.

/** Decisão pura (testável): bloquear só quando o pedido web é para o próprio arquivo da tarefa. */
function cronDeveBloquear(string $sapi, $arquivoDoPedido, string $arquivoDaTarefa): bool {
    if ($sapi === 'cli') return false;
    $pedido = $arquivoDoPedido ? realpath((string)$arquivoDoPedido) : false;
    $tarefa = realpath($arquivoDaTarefa);
    return $pedido === false || $tarefa === false || $pedido === $tarefa;   // dúvida = bloqueia
}

function exigirLinhaDeComando(string $arquivo): void {
    if (cronDeveBloquear(PHP_SAPI, $_SERVER['SCRIPT_FILENAME'] ?? null, $arquivo)) {
        http_response_code(403);
        exit('Acesso negado');
    }
}
