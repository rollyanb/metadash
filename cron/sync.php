<?php
// cron/sync.php
// Executa sincronização de dados da Meta — apenas via CLI (cron job)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Acesso negado');
}

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/config/database.php';
require_once ROOT_PATH . '/includes/logger.php';
require_once ROOT_PATH . '/includes/meta_api.php';
require_once ROOT_PATH . '/includes/sync_service.php';

$sync = new SyncService();

try {
    $r1 = $sync->syncAccounts();
    app_log('info', 'Sync contas: ' . ($r1['message'] ?? 'ok'), $r1);

    $r2 = $sync->syncSpend(30);
    app_log('info', 'Sync gastos: ' . ($r2['message'] ?? 'ok'), $r2);

    echo "Sync OK\n";
    echo "Contas: " . ($r1['message'] ?? '') . "\n";
    echo "Gastos: " . ($r2['message'] ?? '') . "\n";
} catch (Throwable $e) {
    app_log('error', 'Sync falhou: ' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    echo "Sync ERRO: " . $e->getMessage() . "\n";
    exit(1);
}
