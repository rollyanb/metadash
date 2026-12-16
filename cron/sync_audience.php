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
ini_set('display_errors', 0);
set_time_limit(0);
date_default_timezone_set('America/Sao_Paulo');

$base = dirname(__DIR__);
require_once $base . '/config/database.php';
require_once $base . '/includes/meta_api.php';
require_once $base . '/includes/meta_leads.php';
require_once $base . '/includes/sync_alvos.php';
require_once $base . '/includes/publico_coleta.php';

$db    = Database::getInstance();
$api   = new MetaAPI();
$token = $api->getTokenValue();
$ver   = function_exists('metaApiVersion') ? metaApiVersion() : 'v21.0';
if (!$token) { echo "Token da Meta não configurado\n"; exit; }

$eventos = eventosParaSincronizar($db);

$pede = function (string $caminho) use ($ver, $token) {
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => "https://graph.facebook.com/{$ver}/{$caminho}&access_token={$token}",
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_SSL_VERIFYPEER => true]);
    $raw = curl_exec($ch);
    $errC = curl_error($ch);
    curl_close($ch);
    usleep(400000);
    $r = $raw !== false ? json_decode($raw, true) : null;
    if (!$r || isset($r['error'])) throw new RuntimeException($r['error']['message'] ?? ($errC ?: 'resposta inválida da Meta'));
    return $r;
};

$totLinhas = 0; $erros = [];

foreach ($eventos as $ev) {
    $eventId = (int)$ev['id'];

    $contas = array_column($db->fetchAll("SELECT account_id FROM event_accounts WHERE event_id=?", [$eventId]), 'account_id');
    if (!$contas && !empty($ev['account_id'])) $contas = [$ev['account_id']];
    if (!$contas) continue;

    $linhas = $db->fetchAll("SELECT campaign_id, objective FROM event_campaigns WHERE event_id=?", [$eventId]);
    $campaignIds = array_column($linhas, 'campaign_id');
    if (!$campaignIds) continue;

    $desde = $ev['date_campaign_start'] ?: date('Y-m-d', strtotime('-60 days'));
    $ate   = date('Y-m-d');

    // uma chamada que falhe descarta o evento inteiro: o perfil anterior fica como está
    try {
        $acumulado = publicoColetar($pede, $contas, $linhas, $campaignIds, $desde, $ate);
        if ($acumulado) $totLinhas += publicoGravar($db, $eventId, $acumulado);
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
        [$erros ? 'partial' : 'ok', $msg]);
} catch (Exception $e) {}
