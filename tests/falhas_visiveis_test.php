<?php
// A falha de verdade tem de aparecer: conta sem permissão fora de evento não suja a rodada, e Configurações não esconde o erro no meio da rotina.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta do evento','BRL','ACTIVE'),('act_2','Conta emprestada','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start) VALUES (1,'Festa Exemplo','act_1',?,?)", [$dia(-10), $dia(5)]);
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1')");
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,'901','Vendas','OUTCOME_SALES','ACTIVE')");
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-02-01 00:00:00')");
$p->pessoa('dona', 'admin'); $p->entrar('dona');

$linha = ['data' => [['date_start' => $dia(1), 'spend' => '10', 'impressions' => '5', 'clicks' => '1']]];
$negada = ['error' => ['message' => '(#200) Ad account owner has NOT grant ads_management or ads_read permission', 'type' => 'OAuthException', 'code' => 200]];
$sumiu = ['error' => ['message' => "Unsupported get request. Object with ID 'act_2' does not exist, cannot be loaded due to missing permissions, or does not support this operation", 'code' => 100, 'error_subcode' => 33]];
$outra = ['error' => ['message' => 'Invalid parameter', 'code' => 100]];
$gasto = function ($r1, $r2) use ($p, $db) {
    $p->externo([['/act_1/insights', isset($r1['error']) ? 400 : 200, $r1], ['/act_2/insights', isset($r2['error']) ? 400 : 200, $r2]]);
    $db->execute('DELETE FROM sync_log');
    $r = $p->api('dona', 'api/sync.php', ['type' => 'spend'])['json'];
    return [$db->fetch("SELECT status, message FROM sync_log WHERE sync_type='spend' ORDER BY id DESC LIMIT 1") ?: ['status' => null, 'message' => ''], $r];
};

// ── coleta de gasto ──
list($log, $r) = $gasto($linha, $negada);
vale('conta sem permissão e sem evento não vira rodada parcial', $log['status'] === 'success' && !empty($r['success']));
vale('mas ela é citada pelo nome', strpos($log['message'], 'sem permissão na Meta') !== false && strpos($log['message'], 'Conta emprestada') !== false);
list($log) = $gasto($linha, $sumiu);
vale('conta que deixou de ser visível é o mesmo caso', $log['status'] === 'success' && strpos($log['message'], 'Conta emprestada') !== false);
list($log, $r) = $gasto($negada, $linha);
vale('conta de evento em andamento sem permissão continua sendo falha', $log['status'] === 'partial' && empty($r['success']) && strpos($log['message'], 'act_1') !== false);
list($log) = $gasto($linha, $outra);
vale('outro erro, mesmo fora de evento, continua sendo falha', $log['status'] === 'partial');
$db->execute("UPDATE events SET status='archived' WHERE id=1");
list($log, $r) = $gasto($negada, $negada);
vale('nenhuma conta respondeu: é erro, não sucesso', $log['status'] === 'error' && empty($r['success']));
$db->execute("UPDATE events SET status='active' WHERE id=1");

// ── coleta de vendas (Status do cron) ──
$vendas = function ($r1, $r2) use ($p, $db) {
    $p->externo([['/act_1/insights', isset($r1['error']) ? 400 : 200, $r1], ['/act_2/insights', isset($r2['error']) ? 400 : 200, $r2]]);
    $db->execute('DELETE FROM cron_log'); $p->tarefa('cron/sync_conversions.php');
    return $db->fetch('SELECT status, notes FROM cron_log ORDER BY id DESC LIMIT 1') ?: ['status' => null, 'notes' => ''];
};
$v = $vendas(['data' => []], $negada);
vale('vendas: conta sem permissão e sem evento não vira rodada parcial', $v['status'] === 'ok');
vale('vendas: ela é citada na observação', strpos($v['notes'], 'Sem permissão na Meta') !== false && strpos($v['notes'], 'Conta emprestada') !== false);
$v = $vendas($negada, ['data' => []]);
vale('vendas: conta de evento sem permissão continua sendo falha', $v['status'] === 'partial' && strpos($v['notes'], 'Conta do evento') !== false);

// ── Configurações ──
$db->execute('DELETE FROM sync_log'); $db->execute('DELETE FROM app_errors');
$quando = function ($minutos) { return date('Y-m-d H:i:s', time() - $minutos * 60); };
$anota = function ($tipo, $status, $msg, $min) use ($db, $quando) { $db->execute('INSERT INTO sync_log (sync_type, status, message, accounts_synced, created_at) VALUES (?,?,?,0,?)', [$tipo, $status, $msg, $quando($min)]); };
$anota('creatives', 'error', 'A Meta recusou os anúncios de ontem', 600);
$anota('fx', 'ok', 'Câmbio em dia', 500);
$anota('audience', 'error', 'Público não gravou', 400); $anota('audience', 'ok', 'Público em dia', 30);
$anota('billing', 'error', 'Cobrança antiga falhou', 60 * 24 * 9); $anota('billing', 'success', 'Cobranças em dia', 45);
for ($i = 0; $i < 30; $i++) $anota('campaigns', 'success', "Rodada de campanhas $i", $i + 1);
$erro = function ($nivel, $msg, $min) use ($db, $quando) { $db->execute('INSERT INTO app_errors (level, message, script, created_at) VALUES (?,?,?,?)', [$nivel, $msg, 'cron/x.php', $quando($min)]); };
$erro('error', 'Gravação de verdade falhou', 300);
for ($i = 0; $i < 20; $i++) $erro('info', "Rotina terminou $i", $i + 1);
for ($i = 0; $i < 20; $i++) $erro('warning', "Aviso repetido $i", 100 + $i);
$t = $p->ver('dona', 'settings.php')['corpo'];
$trecho = function ($texto) use ($t) { $i = strpos($t, $texto); return $i === false ? '' : substr($t, strrpos(substr($t, 0, $i), '<tr>'), $i - strrpos(substr($t, 0, $i), '<tr>')); };
vale('a tela abre', strpos($t, 'Log de Sincronizações') !== false);
vale('falha da madrugada aparece mesmo com 30 rodadas de campanha depois', strpos($t, 'A Meta recusou os anúncios de ontem') !== false && strpos($trecho('A Meta recusou os anúncios de ontem'), 'badge-error') !== false);
vale('rotina que terminou bem fica verde', strpos($trecho('Câmbio em dia'), 'badge-success') !== false);
vale('rotina que falhou e se recuperou mostra as duas', strpos($t, 'Público não gravou') !== false && strpos($t, 'Público em dia') !== false);
vale('falha de mais de uma semana sai da lista', strpos($t, 'Cobranças em dia') !== false && strpos($t, 'Cobrança antiga falhou') === false);
vale('de cada rotina só a última rodada', strpos($t, 'Rodada de campanhas 0<') !== false && strpos($t, 'Rodada de campanhas 5<') === false);
vale('o erro de verdade aparece mesmo com avisos e rotina depois', strpos($t, 'Gravação de verdade falhou') !== false);
vale('registro de rotina não entra na lista de erros', strpos($t, 'Rotina terminou') === false);
vale('aviso não aparece como sucesso', strpos($t, 'Aviso repetido 0<') !== false && strpos($trecho('Aviso repetido 0<'), 'badge-success') === false);

$p->fechar();
echo "$ok passou, $falhou falhou\n"; exit($falhou ? 1 : 0);
