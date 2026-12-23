<?php
// cron/sync.php
// Executa sincronização de dados da Meta — apenas via CLI (cron job)
// php cron/sync.php [dias] — quantos dias de gasto por conta reler; sem o número, 30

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

$dias = $argv[1] ?? '30';
if (!preg_match('/^[1-9]\d{0,2}$/', $dias)) { echo "Uso: php cron/sync.php [dias, de 1 a 999]\n"; exit(1); }

$sync = new SyncService();

try {
    $r1 = $sync->syncAccounts();
    app_log('info', 'Sync contas: ' . ($r1['message'] ?? 'ok'), $r1);

    $r2 = $sync->syncSpend((int)$dias);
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
