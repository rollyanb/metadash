<?php
// cron/sync_local_report.php — dados do relatório mensal dos negócios locais. Só pela linha de comando.
// Sugestão de agendamento: uma vez por dia (30 6 * * *).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
set_time_limit(0);
date_default_timezone_set('America/Sao_Paulo');

$base = dirname(__DIR__);
require_once $base . '/config/database.php';
require_once $base . '/includes/meta_api.php';
require_once $base . '/includes/fx.php';
require_once $base . '/includes/local_report_sync.php';

$db = Database::getInstance();
if (!lrTabelasProntas($db)) { echo "Relatório mensal: falta rodar a migração 2026-12-12_relatorio_mensal.sql\n"; exit; }
$token = (new MetaAPI())->getTokenValue();
if (!$token) { echo "Token da Meta não configurado\n"; exit; }

$api = 'https://graph.facebook.com/' . (function_exists('metaApiVersion') ? metaApiVersion() : 'v21.0');
// Mês corrente e os dois anteriores: o relatório compara com o mês anterior e precisa saber o que já rodava.
$desde = date('Y-m-01', strtotime(date('Y-m-01') . ' -2 months'));
$meses = [date('Y-m', strtotime($desde . ' +1 month')), date('Y-m')];

$contas = $db->fetchAll("SELECT DISTINCT lca.account_id FROM local_client_accounts lca
                         JOIN local_clients c ON c.id = lca.client_id AND c.status = 'active'");
$linhas = 0; $erros = [];
foreach ($contas as $c) {
    $id = $c['account_id'];
    $moeda = FX::moedaDaConta($db, $id);
    $brl = function ($v, $data) use ($db, $moeda) {
        if ($moeda === 'BRL') return $v;
        $valor = FX::paraBRL($db, $v, $moeda, $data)[0];
        return [$valor, lrCotacaoReal($db, $moeda, $data)];
    };
    try {
        $falhas = [];
        $linhas += lrSincronizarConta($db, 'lrMetaGet', $brl, $api, $token, $id, $desde, date('Y-m-d'), $meses, $falhas);
        foreach ($falhas as $f) $erros[] = $id . ' ' . mb_substr($f, 0, 150);
    } catch (Throwable $e) {
        $erros[] = $id . ': ' . mb_substr(lrSemToken($e->getMessage()), 0, 150);
    }
    usleep(400000);
}
$msg = "{$linhas} linha(s) em " . count($contas) . ' conta(s)' . ($erros ? ' · ' . count($erros) . ' erro(s): ' . implode(' | ', array_slice($erros, 0, 3)) : '');
echo "Relatório mensal: {$msg}\n";
try {
    $db->execute("INSERT INTO sync_log (sync_type, status, message) VALUES ('local_report', ?, ?)", [$erros ? 'partial' : 'ok', $msg]);
} catch (Exception $e) {}
