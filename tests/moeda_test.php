<?php
// Contas em outra moeda: tudo que o painel soma tem de estar gravado em real. Meta simulada, cotações inventadas.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $p->semPausas();
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_us','Conta US','USD','ACTIVE'),('act_br','Conta BR','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start) VALUES (1,'Festa Exemplo','act_us',?,?)", [$dia(-10), $dia(20)]);
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_us'),(1,'act_br')");
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,'c1','Vendas','OUTCOME_SALES','ACTIVE'),(1,'c2','Vendas BR','OUTCOME_SALES','ACTIVE')");
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-02-01 00:00:00')");
for ($i = 0; $i < 60; $i++) $db->execute("INSERT INTO fx_rates (currency, rate_date, rate, source) VALUES ('USD',?,?,'api')", [$dia($i), $i === 3 ? 6 : 5]);   // 5,00; há 3 dias, 6,00
$compra = function ($dia, $gasto, $n, $valor, $mais = []) { return $mais + ['date_start' => $dia, 'date_stop' => $dia, 'spend' => (string)$gasto, 'impressions' => '100', 'reach' => '80', 'clicks' => '9', 'ctr' => '1.5',
    'actions' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => (string)$n]], 'action_values' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => (string)$valor]]]; };

// ── anúncios: gasto e faturamento, pela mesma cotação ──
$p->externo([
    ['/act_us/ads', 200, ['data' => [['id' => 'a1', 'name' => 'Anúncio US', 'campaign_id' => 'c1', 'creative' => ['id' => 'k1']]]]],
    ['/act_br/ads', 200, ['data' => [['id' => 'b1', 'name' => 'Anúncio BR', 'campaign_id' => 'c2', 'creative' => ['id' => 'k2']]]]],
    ['/(act_us|c1)/insights.*level=ad&(?!.*DELETED)', 200, ['data' => [$compra($dia(3), 10, 1, 40, ['ad_id' => 'a1']), $compra($dia(2), 20, 1, 100, ['ad_id' => 'a1'])]]],
    ['/act_br/insights.*level=ad&(?!.*DELETED)', 200, ['data' => [$compra($dia(2), 30, 1, 60, ['ad_id' => 'b1'])]]],
    ['/a1/insights.*image_asset', 200, ['data' => [$compra($dia(3), 30, 2, 140, ['image_asset' => ['hash' => 'h1', 'name' => 'Peça 1']])]]],
    ['/insights', 200, ['data' => []]]]);
$linha = function ($ad, $d) use ($db) { $l = $db->fetch('SELECT spend, revenue, roas, spend_original FROM ad_creative_snapshots WHERE ad_id=? AND snapshot_date=?', [$ad, $d]); return $l ? array_map('floatval', array_values($l)) : null; };
$saida = $p->tarefa('cron/sync_creatives.php');
vale('a coleta termina sem erro: ' . trim($saida), strpos($saida, '2 conta(s) sincronizada(s), 0 com erro') !== false);
vale('conta em dólar: gasto e faturamento em real pela cotação do dia', $linha('a1', $dia(3)) === [60.0, 240.0, 4.0, 10.0] && $linha('a1', $dia(2)) === [100.0, 500.0, 5.0, 20.0]);
vale('conta em real fica igual', $linha('b1', $dia(2)) === [30.0, 60.0, 2.0, 30.0]);
$antes = $db->fetchAll('SELECT ad_id, snapshot_date, spend, revenue, roas FROM ad_creative_snapshots ORDER BY id');
$db->execute('UPDATE creative_sync_accounts SET last_synced_at = NULL'); $p->tarefa('cron/sync_creatives.php');
vale('coletar de novo não muda nem duplica os dias', count($antes) === 3 && $antes == $db->fetchAll('SELECT ad_id, snapshot_date, spend, revenue, roas FROM ad_creative_snapshots ORDER BY id'));

// a coleta pela tela grava igual
$p->pessoa('dona', 'admin'); $p->entrar('dona'); $db->execute('DELETE FROM ad_creative_snapshots');
$r = $p->api('dona', 'api/sync_creatives.php', ['action' => 'sync_one', 'phase' => 'snapshots', 'event_id' => 1, 'campaign_id' => 'c1', 'account_id' => 'act_us'])['json'];
vale('pela tela, os mesmos valores', !empty($r['success']) && $linha('a1', $dia(3)) === [60.0, 240.0, 4.0, 10.0]);
$r = $p->api('dona', 'api/sync_creatives.php', ['action' => 'sync_one', 'phase' => 'assets', 'account_id' => 'act_us', 'ad_id' => 'a1', 'breakdown' => 'image_asset'])['json'];
$peca = $db->fetch('SELECT spend, revenue, spend_original, cpa, roas, currency FROM ad_creative_assets') ?: [];
vale('peça de anúncio em real, com o original ao lado', !empty($r['success']) && array_map('floatval', array_slice(array_values($peca), 0, 5)) === [150.0, 700.0, 30.0, 75.0, 4.67] && $peca['currency'] === 'USD');

// ── perfil de público: média da cotação do gasto já convertido dia a dia ──
$db->execute("INSERT INTO campaign_snapshots (campaign_id, account_id, snapshot_date, spend, spend_original, currency) VALUES ('c1','act_us',?,60,10,'USD'),('c1','act_us',?,100,20,'USD')", [$dia(3), $dia(2)]);
$p->externo([['/act_us/insights.*breakdowns=age', 200, ['data' => [['age' => '25-34', 'spend' => '30', 'impressions' => '10', 'reach' => '8', 'clicks' => '2']]]],
    ['/act_br/insights.*breakdowns=age', 200, ['data' => [['age' => '25-34', 'spend' => '7', 'impressions' => '10', 'reach' => '8', 'clicks' => '2']]]], ['/insights', 200, ['data' => []]]]);
$p->tarefa('cron/sync_audience.php');
$a = $db->fetch("SELECT spend FROM event_audience WHERE event_id=1 AND tipo='age' AND valor='25-34'");
vale('perfil soma as contas em real (deu ' . ($a['spend'] ?? 'nada') . ')', round((float)($a['spend'] ?? 0), 2) === 167.0);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
