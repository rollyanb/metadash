<?php
// cron/process_event_sync_queue.php
// Worker da fila de sincronização de gasto de campanhas de eventos.
//
// Consome event_sync_runs (status 'queued') — a mesma tabela em que o botão da tela
// (api/sync_event_campaigns.php) e o agendador (cron/sync_campaigns.php) enfileiram —
// e executa runEventCampaignSpendSync(), que é quem de fato grava em
// campaign_snapshots e recalcula a projeção do evento.
//
// Protegido por MySQL GET_LOCK: apenas uma instância por vez.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Acesso negado');
}

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/config/database.php';
require_once ROOT_PATH . '/includes/logger.php';
require_once ROOT_PATH . '/includes/conexao.php';
require_once ROOT_PATH . '/includes/event_campaign_sync.php';

date_default_timezone_set('America/Sao_Paulo');

define('MAX_RUNTIME', 1200);   // 20 min — o cron dispara a cada minuto, o lock evita sobreposição
define('MAX_ATTEMPTS', 3);
set_time_limit(MAX_RUNTIME);
$startedAt = time();

$db  = Database::getInstance();
$pdo = $db->getConnection();

$locked = $db->fetch("SELECT GET_LOCK('metadash_event_sync_worker', 0) AS got");
if (!$locked || empty($locked['got'])) {
    echo "Outro worker em execução — saindo.\n";
    exit(0);
}

register_shutdown_function(function () use ($db) {
    try { $db->execute("SELECT RELEASE_LOCK('metadash_event_sync_worker')"); }
    catch (Throwable $e) { /* conexão pode já ter fechado */ }
});

// Execuções abandonadas (worker morto no meio) voltam para a fila.
$db->execute(
    "UPDATE event_sync_runs SET status='queued', updated_at=NOW()
     WHERE status='running' AND updated_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
);

// Execuções que já esgotaram as tentativas não podem ficar presas em 'queued':
// o agendador não enfileira um evento que tenha run em 'queued'/'running'.
$db->execute(
    "UPDATE event_sync_runs
     SET status='failed', finished_at=NOW(), updated_at=NOW(),
         message=COALESCE(message,'Falhou após o número máximo de tentativas.')
     WHERE status='queued' AND attempts >= ?",
    [MAX_ATTEMPTS]
);

$processados = 0;
$ok = 0;
$falhas = 0;

try {
    while (true) {
        if ((time() - $startedAt) >= MAX_RUNTIME - 60) {
            app_log('info', 'process_event_sync_queue: limite de tempo atingido, encerrando');
            break;
        }

        // A execução anterior pode ter deixado o banco esperando demais: a conexão muda e a trava cai junto.
        $pdo = conexaoViva($db);
        $locked = $db->fetch("SELECT GET_LOCK('metadash_event_sync_worker', 0) AS got");
        if (empty($locked['got'])) { echo "Outro worker assumiu a fila — saindo.\n"; break; }

        $pdo->beginTransaction();
        $run = $db->fetch(
            "SELECT id, event_id, date_start, date_end, attempts
             FROM event_sync_runs
             WHERE status='queued' AND attempts < ?
             ORDER BY created_at ASC, id ASC
             LIMIT 1
             FOR UPDATE SKIP LOCKED",
            [MAX_ATTEMPTS]
        );

        if (!$run) { $pdo->rollBack(); break; }

        $db->execute(
            "UPDATE event_sync_runs
             SET status='running', attempts=attempts+1, started_at=NOW(), updated_at=NOW()
             WHERE id=?",
            [$run['id']]
        );
        $pdo->commit();

        try {
            // O motor grava status, mensagem e progresso finais por conta própria.
            $r = runEventCampaignSpendSync($db, $run);
            $ok++;
            app_log('info', "event_sync run #{$run['id']}: " . ($r['status'] ?? '?'),
                    ['event_id' => $run['event_id'], 'message' => $r['message'] ?? null]);
            echo "run #{$run['id']} (evento {$run['event_id']}): " . ($r['status'] ?? '?') . "\n";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $falhas++;
            $tentativas = (int)$run['attempts'] + 1;
            $esgotou    = $tentativas >= MAX_ATTEMPTS;

            $db->execute(
                $esgotou
                    ? "UPDATE event_sync_runs SET status='failed', message=?, finished_at=NOW(), updated_at=NOW() WHERE id=?"
                    : "UPDATE event_sync_runs SET status='queued', message=?, updated_at=NOW() WHERE id=?",
                [mb_substr('Erro: ' . $e->getMessage(), 0, 1000), $run['id']]
            );
            app_log('error', "event_sync run #{$run['id']} falhou: " . $e->getMessage(),
                    ['event_id' => $run['event_id'], 'tentativa' => $tentativas]);
            echo "run #{$run['id']} (evento {$run['event_id']}): ERRO — {$e->getMessage()}\n";
        }

        $processados++;
        usleep(300000); // 300ms entre execuções para não saturar a Meta
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    app_log('error', 'process_event_sync_queue: erro fatal: ' . $e->getMessage());
    echo "Erro fatal: {$e->getMessage()}\n";
    exit(1);
}

echo "Worker finalizado — {$processados} execução(ões): {$ok} ok, {$falhas} com erro.\n";
exit(0);
