<?php
// O relógio do banco pode andar em outro fuso: datas gravadas pelo PHP são comparadas com o PHP, as gravadas pelo banco com o banco.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $p->bancoEmUtc();
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-02-01 00:00:00')");
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };

// aviso de sincronização parada
$sync = function ($minutos) use ($db) { $db->execute('DELETE FROM sync_log'); $db->execute("INSERT INTO sync_log (sync_type, status, message, created_at) VALUES ('spend','ok','x',?)", [gmdate('Y-m-d H:i:s', time() - $minutos * 60)]); };
$sync(120); $h = $p->ver('dona', 'index.php')['corpo'];
vale('parada há 2 horas aparece, com a hora de Brasília', strpos($h, 'Sincronização parada desde ' . date('d/m H:', time() - 7200)) !== false);
$db->execute("INSERT INTO sync_log (sync_type, status, message, created_at) VALUES ('sales_hourly','ok','x',?)", [gmdate('Y-m-d H:i:s')]);
vale('... mesmo com as vendas por hora em dia, que são de outro cron', strpos($p->ver('dona', 'index.php')['corpo'], 'Sincronização parada desde ' . date('d/m H:', time() - 7200)) !== false);
$sync(10); vale('sincronizado há 10 minutos não gera aviso', strpos($p->ver('dona', 'index.php')['corpo'], 'Sincronização parada') === false);
$cob = function ($horas) use ($db) { $db->execute('DELETE FROM paid_transactions'); $db->execute("INSERT INTO paid_transactions (transaction_id, status, total, paid_at) VALUES ('F1','Falha',50,?)", [date('Y-m-d H:i:s', time() - $horas * 3600)]); };
$cob(46); vale('cobrança recusada há 46 horas ainda aparece', strpos($p->ver('dona', 'index.php')['corpo'], 'nas últimas 48h') !== false);
$cob(50); vale('há 50 horas não aparece mais', strpos($p->ver('dona', 'index.php')['corpo'], 'nas últimas 48h') === false);

// 7 e 30 dias contam hoje
$db->execute("INSERT INTO ad_accounts (account_id, account_name, status) VALUES ('act_1','Conta Exemplo','ACTIVE')");
foreach ([0 => 1, 6 => 10, 7 => 100, 29 => 1000, 30 => 10000] as $n => $v) $db->execute("INSERT INTO spend_snapshots (account_id, snapshot_date, spend) VALUES ('act_1',?,?)", [$dia($n), $v]);
$h = $p->ver('dona', 'accounts.php')['corpo'];
vale('gasto de 7 dias soma 7 dias e o de 30 soma 30', strpos($h, '11,00') !== false && strpos($h, '1.111,00') !== false && strpos($h, '11.111,00') === false);

// limpeza noturna não apaga login que ainda vale
$db->execute("INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (1,'vale',?),(1,'venceu',?)", [date('Y-m-d H:i:s', time() + 3600), date('Y-m-d H:i:s', time() - 60)]);
$p->tarefa('cron/housekeeping.php');
vale('limpeza apaga só o login vencido', array_column($db->fetchAll("SELECT token FROM remember_tokens WHERE token IN ('vale','venceu')"), 'token') === ['vale']);

// evento de hoje continua ativo o dia inteiro; o de ontem encerra
$db->execute("INSERT INTO events (id, name, date_event, status) VALUES (1,'Hoje',?,'active'),(2,'Ontem',?,'active'),(3,'Amanhã',?,'active')", [$dia(0), $dia(1), $dia(-1)]);
$r = $p->ver('dona', 'api/events.php?action=list_events');
$st = array_column($db->fetchAll('SELECT id, status FROM events'), 'status', 'id');
vale('evento encerra no dia seguinte', $r['status'] === 200 && $st[1] === 'active' && $st[2] === 'finished' && $st[3] === 'active');

// coleta de criativos a cada 3 dias
if (is_file(__DIR__ . '/../includes/sync_alvos.php')) require_once __DIR__ . '/../includes/sync_alvos.php';
if (function_exists('precisaColetarCriativos')) {
    vale('nunca coletou ou pediram para forçar: coleta', precisaColetarCriativos(null)[0] && precisaColetarCriativos(5, true)[0]);
    vale('antes de 3 dias não coleta e diz há quanto tempo', precisaColetarCriativos(4320) === [false, 'sync há 72h'] && precisaColetarCriativos(90)[1] === 'sync há 1.5h');
    vale('passou de 3 dias: coleta', precisaColetarCriativos(4321)[0]);
}
$db->execute("UPDATE ad_accounts SET status='ACTIVE'"); $db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (3,'act_1')");
$db->execute("UPDATE events SET date_campaign_start=?, account_id='act_1' WHERE id=3", [$dia(5)]);
$precisa = function ($minutos) use ($p, $db) {
    $db->execute('DELETE FROM creative_sync_accounts'); $db->execute("INSERT INTO creative_sync_accounts (account_id, last_synced_at) VALUES ('act_1',?)", [gmdate('Y-m-d H:i:s', time() - $minutos * 60)]);
    return $p->api('dona', 'api/sync_creatives.php', ['action' => 'get_accounts'])['json']['accounts'][0]['needs_sync'] ?? null;
};
vale('conta coletada há 71 horas espera; há 73 horas entra', $precisa(71 * 60) === false && $precisa(73 * 60) === true);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
