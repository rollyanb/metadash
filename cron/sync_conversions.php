<?php
// cron/sync_conversions.php
// Sincroniza conversões da Meta em três níveis:
//   1. por conta           -> conversion_snapshots
//   2. por campanha        -> campaign_conversion_snapshots
//   3. por anúncio e hora  -> ad_hourly_sales (só as compras, nas contas dos eventos em andamento)
//
// As duas primeiras etapas viviam no cron/sync.php antigo e foram perdidas em
// 11/11/2026, quando o primeiro deploy automático do GitHub substituiu o
// public_html por uma versão do repositório que só tinha contas e gastos.
// Desde então as duas tabelas pararam de receber dados e a aba Conversões
// dos eventos passou a mostrar "Ainda sem conversões sincronizadas".
//
// Agendar separado do cron/sync.php (que roda em 0,30) para não concorrer
// pela mesma janela de API. Sugestão: 10,40 * * * *

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Acesso negado');
}

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/config/database.php';
require_once ROOT_PATH . '/includes/logger.php';
require_once ROOT_PATH . '/includes/meta_api.php';
require_once ROOT_PATH . '/includes/fx.php';
require_once ROOT_PATH . '/includes/sync_alvos.php';
require_once ROOT_PATH . '/includes/conv_insights.php';
require_once ROOT_PATH . '/includes/funil.php';
require_once ROOT_PATH . '/includes/meta_leads.php';
require_once ROOT_PATH . '/includes/vendas_hora_coleta.php';

date_default_timezone_set('America/Sao_Paulo');
ini_set('memory_limit', '256M');
set_time_limit(0);

const MAX_RUNTIME  = 1500;   // 25 min — abaixo do intervalo de 30 min do agendador
const DIAS         = 32;

$db  = Database::getInstance();
$api = new MetaAPI();

$startTime = time();
$notes     = [];
function log_msg($msg) {
    global $notes;
    $notes[] = date('H:i:s') . ' ' . $msg;
    echo $msg . "\n";
}

// Um worker por vez: a execução passa de 10 min e o agendador dispara a cada 30.
$lock = $db->fetch("SELECT GET_LOCK('metadash_conv_sync', 0) AS got");
if (!$lock || empty($lock['got'])) {
    echo "Outro sync de conversões em execução — saindo.\n";
    exit(0);
}
register_shutdown_function(function () use ($db) {
    try { $db->execute("SELECT RELEASE_LOCK('metadash_conv_sync')"); } catch (Throwable $e) {}
});

if (!$api->hasToken()) {
    $db->execute("INSERT INTO cron_log (status, notes) VALUES ('skip', 'Token nao configurado')");
    app_log('error', 'sync_conversions: token da Meta não configurado');
    exit(1);
}

$token     = $api->getTokenValue();
$ver       = metaApiVersion();
$dateStart = date('Y-m-d', strtotime('-' . DIAS . ' days'));
$dateEnd   = date('Y-m-d');

$accounts = contasParaConversoes($db);
$temFunil = funilTemColunas($db);       // sem a migração, o resto sincroniza igual
$GLOBALS['CONV_PRAZO'] = $startTime + MAX_RUNTIME;
log_msg('Iniciando conversões: ' . count($accounts) . ' conta(s), ' . $dateStart . ' a ' . $dateEnd);

/**
 * Soma as ações do pixel de um dia devolvido pela Graph API.
 */
function somarAcoes(array $day) {
    $t = ['views'=>0,'cart'=>0,'checkout'=>0,'purchases'=>0,'leads'=>0,'revenue'=>0.0];
    foreach ($day['actions'] ?? [] as $a) {
        $v = (int)($a['value'] ?? 0);
        switch ($a['action_type'] ?? '') {
            case 'offsite_conversion.fb_pixel_view_content':      $t['views']     += $v; break;
            case 'offsite_conversion.fb_pixel_add_to_cart':       $t['cart']      += $v; break;
            case 'offsite_conversion.fb_pixel_initiate_checkout': $t['checkout']  += $v; break;
            case 'offsite_conversion.fb_pixel_purchase':          $t['purchases'] += $v; break;
        }
    }
    $t['leads'] = metaLeads($day['actions'] ?? []);
    foreach ($day['action_values'] ?? [] as $a) {
        if (($a['action_type'] ?? '') === 'offsite_conversion.fb_pixel_purchase') {
            $t['revenue'] += (float)($a['value'] ?? 0);
        }
    }
    return $t;
}

$convSynced = $convErrors = 0;
$fatiadas   = 0;
$campSynced = $campErrors = 0;
$falhas     = $semAcesso = [];
$estourou   = false;
$emEvento   = contasDeEventosEmAndamento($db);
$porHora    = new VendasPorHora($db, $ver, $token);

foreach ($accounts as $account) {
    if ((time() - $startTime) >= MAX_RUNTIME) { $estourou = true; break; }

    $accountId = $account['account_id'];
    $moeda     = FX::moedaDaConta($db, $accountId);

    // ---------- 1. por conta ----------
    try {
        $erro = null; $fatiado = false;
        $dias = buscarInsights(function ($a, $b) use ($ver, $accountId, $token) {
            return "https://graph.facebook.com/{$ver}/{$accountId}/insights"
                 . "?fields=spend,actions,action_values"
                 . "&time_range=" . urlencode('{"since":"' . $a . '","until":"' . $b . '"}')
                 . "&time_increment=1&level=account&limit=500&access_token={$token}";
        }, $dateStart, $dateEnd, $erro, $fatiado);
        // conta fechada para este acesso só é falha se um evento em andamento depende dela
        if ($erro !== null && !in_array($accountId, $emEvento, true) && metaNegouAcesso($erro)) {
            $semAcesso[] = $account['account_name'] ?: $accountId;
            continue;
        }
        if ($erro !== null) {
            $convErrors++;
            $falhas[] = $account['account_name'] . ' [conta: ' . mb_substr($erro, 0, 70) . ']';
        }

        foreach ($dias as $day) {
            $date = $day['date_start'];
            $t    = somarAcoes($day);
            $spendOrig = (float)($day['spend'] ?? 0);
            $revOrig   = $t['revenue'];
            $spend = $spendOrig; $revenue = $revOrig; $taxa = 1.0;
            if ($moeda !== 'BRL') {
                list($spend, $taxa) = FX::paraBRL($db, $spendOrig, $moeda, $date);
                list($revenue, )    = FX::paraBRL($db, $revOrig,   $moeda, $date);
            }

            $db->execute(
                "INSERT INTO conversion_snapshots
                    (account_id,snapshot_date,views,add_to_cart,checkout,purchases,leads,revenue,spend,
                     cpv,cpa_cart,cpa_checkout,cpa,cpl,roas,spend_original,revenue_original,currency,fx_rate)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    views=VALUES(views),add_to_cart=VALUES(add_to_cart),checkout=VALUES(checkout),
                    purchases=VALUES(purchases),leads=VALUES(leads),revenue=VALUES(revenue),spend=VALUES(spend),
                    cpv=VALUES(cpv),cpa_cart=VALUES(cpa_cart),cpa_checkout=VALUES(cpa_checkout),
                    cpa=VALUES(cpa),cpl=VALUES(cpl),roas=VALUES(roas),
                    spend_original=VALUES(spend_original),revenue_original=VALUES(revenue_original),
                    currency=VALUES(currency),fx_rate=VALUES(fx_rate),synced_at=NOW()",
                [
                    $accountId, $date, $t['views'], $t['cart'], $t['checkout'], $t['purchases'], $t['leads'],
                    $revenue, $spend,
                    $t['views']     > 0 ? round($spend / $t['views'], 4)     : 0,
                    $t['cart']      > 0 ? round($spend / $t['cart'], 2)      : 0,
                    $t['checkout']  > 0 ? round($spend / $t['checkout'], 2)  : 0,
                    $t['purchases'] > 0 ? round($spend / $t['purchases'], 2) : 0,
                    $t['leads']     > 0 ? round($spend / $t['leads'], 2)     : 0,
                    $spend          > 0 ? round($revenue / $spend, 2)        : 0,
                    $spendOrig, $revOrig, $moeda, $taxa,
                ]
            );
            if ($temFunil) funilGravar($db, false, $accountId, $day);
            $convSynced++;
        }
    } catch (Throwable $e) {
        $convErrors++;
        $falhas[] = $account['account_name'] . ' [conta: ' . mb_substr($e->getMessage(), 0, 70) . ']';
    }

    // ---------- 2. por campanha ----------
    $totalCerto = false;
    try {
        $erro = null; $fatiado = false;
        $dias = buscarInsights(function ($a, $b) use ($ver, $accountId, $token) {
            return "https://graph.facebook.com/{$ver}/{$accountId}/insights"
                 . "?fields=campaign_id,campaign_name,spend,actions,action_values"
                 . "&time_range=" . urlencode('{"since":"' . $a . '","until":"' . $b . '"}')
                 . "&time_increment=1&level=campaign&limit=500&access_token={$token}";
        }, $dateStart, $dateEnd, $erro, $fatiado);
        if ($fatiado) $fatiadas++;
        if ($erro !== null) {
            $campErrors++;
            $falhas[] = $account['account_name'] . ' [campanha: ' . mb_substr($erro, 0, 70) . ']';
        }

        foreach ($dias as $day) {
            if (empty($day['campaign_id'])) continue;
            $date = $day['date_start'];
            $t    = somarAcoes($day);
            $spendOrig = (float)($day['spend'] ?? 0);
            $revOrig   = $t['revenue'];
            $spend = $spendOrig; $revenue = $revOrig; $taxa = 1.0;
            if ($moeda !== 'BRL') {
                list($spend, $taxa) = FX::paraBRL($db, $spendOrig, $moeda, $date);
                list($revenue, )    = FX::paraBRL($db, $revOrig,   $moeda, $date);
            }

            $db->execute(
                "INSERT INTO campaign_conversion_snapshots
                    (campaign_id,account_id,snapshot_date,campaign_name,views,add_to_cart,checkout,
                     purchases,leads,revenue,revenue_original,spend,spend_original,currency,fx_rate)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    account_id=VALUES(account_id),campaign_name=VALUES(campaign_name),
                    views=VALUES(views),add_to_cart=VALUES(add_to_cart),checkout=VALUES(checkout),
                    purchases=VALUES(purchases),leads=VALUES(leads),
                    revenue=VALUES(revenue),revenue_original=VALUES(revenue_original),
                    spend=VALUES(spend),spend_original=VALUES(spend_original),
                    currency=VALUES(currency),fx_rate=VALUES(fx_rate),synced_at=NOW()",
                [
                    $day['campaign_id'], $accountId, $date, $day['campaign_name'] ?? '',
                    $t['views'], $t['cart'], $t['checkout'], $t['purchases'], $t['leads'],
                    $revenue, $revOrig, $spend, $spendOrig, $moeda, $taxa,
                ]
            );
            if ($temFunil) funilGravar($db, true, (string)$day['campaign_id'], $day);
            $campSynced++;
        }
        if ($erro === null) { anotarContaEmDia($db, $accountId); $totalCerto = true; }
    } catch (Throwable $e) {
        $campErrors++;
        $falhas[] = $account['account_name'] . ' [campanha: ' . mb_substr($e->getMessage(), 0, 70) . ']';
    }

    // ---------- 3. por anúncio e hora: logo depois do total da conta, para os dois saírem da mesma rodada ----------
    if ($totalCerto && in_array($accountId, $emEvento, true)) $porHora->coletar($accountId, (string)$account['account_name'], $dateEnd);

    usleep(150000);
}

log_msg("Conversoes por conta: {$convSynced} | Erros: {$convErrors}");
log_msg("Conversoes por campanha: {$campSynced} | Erros: {$campErrors} | Contas fatiadas: {$fatiadas}");
if ($resumo = $porHora->registrar()) log_msg("Compras por hora: {$resumo}");
if ($falhas)   log_msg('Contas com erro: ' . implode(' | ', array_slice($falhas, 0, 12)));
if ($semAcesso) log_msg('Sem permissão na Meta e fora dos eventos em andamento: ' . implode(' | ', $semAcesso));
if ($estourou) log_msg('ATENCAO: limite de ' . MAX_RUNTIME . 's atingido, contas restantes ficam para a proxima execucao');

$duration = time() - $startTime;
log_msg("Concluido em {$duration}s");

$totalErros = $convErrors + $campErrors;
$status     = $estourou || $totalErros > 0 || ($semAcesso && count($semAcesso) === count($accounts)) ? 'partial' : 'ok';

$db->execute(
    "INSERT INTO cron_log (duration_sec, accounts_synced, conv_records, status, notes) VALUES (?,?,?,?,?)",
    [$duration, count($accounts), $convSynced + $campSynced, $status, implode("\n", $notes)]
);
app_log('info', "Sync conversões: {$convSynced} por conta, {$campSynced} por campanha, {$totalErros} erro(s) em {$duration}s", [
    'por_conta'    => $convSynced,
    'por_campanha' => $campSynced,
    'erros'        => $totalErros,
    'truncado'     => $estourou,
]);
