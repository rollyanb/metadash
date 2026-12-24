<?php
// Da coleta de conversões à página "Vendas do dia": conta sem veiculação não é conta sem coleta. A Meta é simulada, dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$hoje = date('Y-m-d'); $ontem = date('Y-m-d', strtotime('-1 day'));
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta com venda','BRL','ACTIVE'),('act_2','Conta encerrada','BRL','ACTIVE'),('act_3','Conta com falha','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start, status) VALUES (1,'Festa Exemplo','act_1',?,?,'active')", [date('Y-m-d', strtotime('+10 days')), date('Y-m-d', strtotime('-20 days'))]);
foreach ([1, 2, 3] as $n) {
    $db->execute('INSERT INTO event_accounts (event_id, account_id) VALUES (1,?)', ["act_$n"]);
    $db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,?,'Vendas','OUTCOME_SALES','ACTIVE')", ["90$n"]);
}
$p->externoCodigo("\$hoje = '$hoje'; \$ontem = '$ontem';" . <<<'EXT'

return function ($metodo, $caminho, $q) use ($hoje, $ontem) {
    if (!preg_match('#/act_(\d)/insights#', $caminho, $m)) return null;
    $campanha = ($q['level'] ?? '') === 'campaign';
    if ($m[1] === '3' && $campanha && is_file(__DIR__ . '/falha')) return [400, ['error' => ['code' => 200, 'message' => 'sem permissão']]];
    $dia = function ($d) use ($m, $campanha) { return ($campanha ? ['campaign_id' => "90$m[1]", 'campaign_name' => 'Vendas'] : []) + ['date_start' => $d, 'spend' => '10',
        'actions' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '2']], 'action_values' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '80']]]; };
    return [200, ['data' => $m[1] === '2' || ($m[1] === '3' && !is_file(__DIR__ . '/voltou')) ? [$dia($ontem)] : [$dia($ontem), $dia($hoje)]]];
};
EXT);
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$pagina = function () use ($p) { return preg_replace('/\s+/', ' ', strip_tags($p->ver('dona', 'vendas-do-dia.php')['corpo'])); };

// a conta 3 foi lida ontem; hoje a Meta recusa
$db->execute("INSERT INTO campaign_conversion_snapshots (campaign_id, account_id, snapshot_date, purchases, revenue, leads, spend, synced_at) VALUES ('903','act_3',?,1,50,0,10,?)", [$ontem, $ontem . ' 23:40:00']);
touch($p->pasta . '/falha'); $p->tarefa('cron/sync_conversions.php'); $t = $pagina();
vale('o total do dia aparece', strpos($t, 'R$ 80,00') !== false && strpos($t, '2 vendas hoje') !== false);
vale('conta que a Meta recusou é avisada', strpos($t, 'Coleta incompleta') !== false && strpos($t, 'Ainda sem dado de Conta com falha.') !== false);
unlink($p->pasta . '/falha'); $p->tarefa('cron/sync_conversions.php'); $t = $pagina();
vale('todas lidas: conta sem veiculação hoje não vira coleta incompleta', strpos($t, 'R$ 80,00') !== false && strpos($t, 'Coleta incompleta') === false);
touch($p->pasta . '/voltou'); $p->tarefa('cron/sync_conversions.php');
vale('quando a venda aparece, entra no total', strpos($pagina(), 'R$ 160,00') !== false);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
