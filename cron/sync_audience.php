<?php
// cron/sync_audience.php — perfil de audiência dos eventos ativos.
//
// Busca os breakdowns que a Meta disponibiliza (idade, gênero, região, hora do
// dia e plataforma) para as campanhas vinculadas a cada evento.
//
// Observação importante: desde as mudanças de privacidade de 2021 a Meta
// restringe métricas de conversão de site quando há breakdown. Por isso
// gravamos compras quando vêm, mas a leitura confiável é de alcance/cliques.
//
// Sugestão de agendamento: 0 */6 * * *
require_once dirname(__DIR__) . '/includes/cli_guard.php';
exigirLinhaDeComando(__FILE__);
ini_set('display_errors', 0);
set_time_limit(0);
date_default_timezone_set('America/Sao_Paulo');

$base = dirname(__DIR__);
require_once $base . '/config/database.php';
require_once $base . '/includes/meta_api.php';
require_once $base . '/includes/sync_alvos.php';
require_once $base . '/includes/publico_coleta.php';

$db    = Database::getInstance();
$api   = new MetaAPI();
$token = $api->getTokenValue();
$ver   = function_exists('metaApiVersion') ? metaApiVersion() : 'v21.0';
if (!$token) { echo "Token da Meta não configurado\n"; exit; }

$eventos = eventosParaSincronizar($db);

$pede = publicoPedeMeta($ver, $token);

$totLinhas = 0; $erros = [];

foreach ($eventos as $ev) {
    $eventId = (int)$ev['id'];

    // uma chamada que falhe descarta o evento inteiro: o perfil anterior fica como está
    try {
        $acumulado = publicoDoEvento($db, $pede, $ev);
        if (!$acumulado) continue;
        $totLinhas += publicoGravar($db, $eventId, $acumulado);
    } catch (Exception $e) {
        $erros[] = "{$ev['name']}: " . $e->getMessage();
        echo "[{$ev['name']}] perfil anterior mantido\n";
        continue;
    }

    echo "[{$ev['name']}] perfil atualizado\n";
}

$msg = "{$totLinhas} linha(s) de perfil em " . count($eventos) . " evento(s)"
     . ($erros ? ' · ' . count($erros) . ' erro(s): ' . implode(' | ', array_slice($erros, 0, 3)) : '');
echo "Perfil: {$msg}\n";
try {
    $db->execute("INSERT INTO sync_log (sync_type, status, message) VALUES ('audience', ?, ?)",
        [$erros ? ($totLinhas ? 'partial' : 'error') : 'ok', $msg]);
} catch (Exception $e) { app_log('error', 'Perfil de público sem registro: ' . $e->getMessage()); }
