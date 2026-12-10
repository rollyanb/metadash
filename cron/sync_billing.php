<?php
// cron/sync_billing.php — cobranças da Meta do dia (CLI).
// Uso: php sync_billing.php [dias] [--seco]
// Sugestão de agendamento: 0 6 * * *
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Acesso negado'); }
set_time_limit(0);
date_default_timezone_set('America/Sao_Paulo');

$base = dirname(__DIR__);
require_once $base . '/config/config.php';
require_once $base . '/config/database.php';
require_once $base . '/includes/logger.php';
require_once $base . '/includes/billing_sync.php';

$seco = in_array('--seco', $argv, true);
$dias = isset($argv[1]) && ctype_digit($argv[1]) ? (int)$argv[1] : 90;
$db = Database::getInstance();

try {
    $r = billingSyncAll($db, $dias, $seco, 0, 900);
    $msg = ($seco ? '[seco] ' : '') . $r['novas'] . ' cobrança(s) nova(s), '
         . count($r['erros']) . ' conta(s) com erro, ' . $r['total'] . ' conta(s)'
         . ($r['proximo'] !== null ? ' (parcial)' : '');
    $status = ($r['erros'] || $r['proximo'] !== null) ? 'partial' : 'ok';
    app_log('info', 'Sync faturas: ' . $msg, ['erros' => $r['erros']]);
    if (!$seco) {
        try { $db->execute("INSERT INTO sync_log (sync_type, status, message) VALUES ('billing', ?, ?)", [$status, $msg]); }
        catch (Exception $e) { app_log('error', 'sync_log billing: ' . $e->getMessage()); }
    }
    echo "FATURAS: $msg\n";
} catch (Throwable $e) {
    app_log('error', 'Sync faturas falhou: ' . $e->getMessage());
    echo "FATURAS ERRO: " . $e->getMessage() . "\n";
    exit(1);
}
