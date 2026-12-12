<?php
// cron/send_local_reports.php — fila do relatório mensal. Só pela linha de comando.
// Sem o interruptor geral ligado, nada é enviado a cliente. Sugestão: 0 9 * * *
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
set_time_limit(0);
date_default_timezone_set('America/Sao_Paulo');
$base = dirname(__DIR__);
require_once $base . '/config/database.php';
require_once $base . '/includes/local_report_mail.php';
require_once $base . '/includes/local_report_sync.php';

$db = Database::getInstance();
if (!lrTabelasProntas($db)) { echo "Relatório mensal: falta rodar a migração 2026-12-12_relatorio_mensal.sql\n"; exit; }
try { $db->fetchAll("SELECT 1 FROM local_report_queue LIMIT 1"); }
catch (Throwable $e) { echo "Relatório mensal: falta rodar a migração 2026-12-13_relatorio_mensal_envio.sql\n"; exit; }
if (!lrBibliotecaInstalada()) { echo "Relatório mensal: biblioteca de e-mail não instalada\n"; exit; }
$novos = lrEnfileirarAutomatico($db, date('Y-m-d'));
$r = lrProcessarFila($db, lrGeradorPadrao($db), lrEnviadorSmtp($db));
echo "Relatório mensal: {$novos} na fila · {$r['enviado']} enviado(s) · {$r['erro']} erro(s) · {$r['incerto']} sem confirmação\n";
