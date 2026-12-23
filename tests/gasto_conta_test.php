<?php
// Gasto por conta: todos os dias do período, em real e com os cliques. A Meta simulada manda 25 dias por página, como a real. Dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_br','Conta BR','BRL','ACTIVE'),('act_us','Conta US','USD','ACTIVE')");
for ($i = 0; $i < 60; $i++) $db->execute("INSERT INTO fx_rates (currency, rate_date, rate, source) VALUES ('USD',?,?,'api')", [$dia($i), $i === 3 ? 6 : 5]);   // 5,00; há 3 dias, 6,00

// cada conta gasta 10 por dia, com 100 impressões e 7 cliques; do mais antigo ao mais novo
$meta = <<<'META'
return function ($metodo, $caminho, $q) {
    $c = is_file(__DIR__ . '/combinado.json') ? json_decode(file_get_contents(__DIR__ . '/combinado.json'), true) : [];
    if (preg_match('#/me/adaccounts$#', $caminho)) return [200, ['data' => [
        ['id' => 'act_br', 'name' => 'Conta BR', 'currency' => 'BRL', 'account_status' => 1, 'funding_source_details' => ['type' => 1, 'display_string' => 'Visa 0000']],
        ['id' => 'act_us', 'name' => 'Conta US', 'currency' => 'USD', 'account_status' => 1, 'funding_source_details' => ['type' => 1, 'display_string' => 'Visa 0000']]]]];
    if (!preg_match('#/(act_\w+)/insights$#', $caminho, $m)) return null;
    $periodo = is_array($q['time_range']) ? $q['time_range'] : json_decode($q['time_range'], true);
    $dias = [];
    for ($t = strtotime($periodo['since']); $t <= strtotime($periodo['until']); $t = strtotime('+1 day', $t))
        $dias[] = ['date_start' => date('Y-m-d', $t), 'date_stop' => date('Y-m-d', $t), 'spend' => '10', 'impressions' => '100', 'clicks' => '7'];
    $de = (int)substr($q['after'] ?? 'p0', 1);
    if ($de && ($c['cai'] ?? '') === $m[1]) return [400, ['error' => ['code' => 190, 'message' => 'queda simulada']]];
    $r = ['data' => array_slice($dias, $de, 25)];
    if (count($dias) > $de + 25) $r['paging'] = ['cursors' => ['after' => 'p' . ($de + 25)], 'next' => 'https://exemplo'];
    return [200, $r];
};
META;
$combinar = function (array $c = []) use ($p) { file_put_contents($p->pasta . '/combinado.json', json_encode($c)); };
$combinar(); $p->externoCodigo($meta);
$soma = function ($conta) use ($db) { $l = $db->fetch('SELECT COUNT(*) n, MIN(snapshot_date) de, MAX(snapshot_date) ate, SUM(spend) s, SUM(clicks) c FROM spend_snapshots WHERE account_id=?', [$conta]); return [(int)$l['n'], $l['de'], $l['ate'], (float)$l['s'], (int)$l['c']]; };

$saida = $p->tarefa('cron/sync.php');
$br = $soma('act_br'); $us = $soma('act_us');
vale("31 dias em duas páginas: os 31 gravados, até hoje ({$br[0]}, de {$br[1]} a {$br[2]})", $br[0] === 31 && $br[1] === $dia(30) && $br[2] === $dia(0));
vale("conta em real: gasto igual ao da Meta ({$br[3]})", $br[3] === 310.0);
vale("conta em dólar: gasto em real, pela cotação de cada dia ({$us[3]})", $us[0] === 31 && $us[3] === 1560.0);   // 30 × 10 × 5 + 10 × 6
vale("os cliques entram ({$br[4]})", $br[4] === 217);
vale('a rodada fica registrada como completa', ($db->fetch("SELECT status s FROM sync_log WHERE sync_type='spend' ORDER BY id DESC LIMIT 1")['s'] ?? '') === 'success');

$antes = $db->fetchAll('SELECT account_id, snapshot_date, spend, clicks FROM spend_snapshots ORDER BY account_id, snapshot_date');
$p->tarefa('cron/sync.php');
vale('rodar de novo não muda nem duplica', $antes == $db->fetchAll('SELECT account_id, snapshot_date, spend, clicks FROM spend_snapshots ORDER BY account_id, snapshot_date'));

// ── mais dias, pela linha de comando ──
$p->externoCodigo($meta); $errado = $p->tarefa('cron/sync.php', ['45dias']);
vale('número de dias errado: recusa sem pedir nada', strpos($errado, 'Uso: php cron/sync.php') !== false && $p->pedidosExternos() === []);
$p->tarefa('cron/sync.php', ['45']); $br = $soma('act_br');
vale("com 45: relê desde 45 dias atrás ({$br[0]}, de {$br[1]})", $br[0] === 46 && $br[1] === $dia(45) && $br[4] === 322 && $soma('act_us')[3] === 2310.0);

// ── a segunda página cai ──
$db->execute('DELETE FROM spend_snapshots'); $combinar(['cai' => 'act_us']); $p->tarefa('cron/sync.php');
$r = $db->fetch("SELECT status, message FROM sync_log WHERE sync_type='spend' ORDER BY id DESC LIMIT 1");
vale('queda na segunda página: a conta não fica pela metade e a falha aparece', $soma('act_us')[0] === 0 && $soma('act_br')[0] === 31 && $r['status'] === 'partial' && strpos($r['message'], 'queda simulada') !== false);

// ── pelo botão Sincronizar ──
$combinar(); $db->execute('DELETE FROM spend_snapshots'); $p->pessoa('dona', 'admin'); $p->entrar('dona');
$r = $p->api('dona', 'api/sync.php', ['type' => 'spend'])['json'];
vale('pela tela, os 33 dias em real', !empty($r['success']) && $soma('act_br')[0] === 33 && $soma('act_us')[3] === 1660.0);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
