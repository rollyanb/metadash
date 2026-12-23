<?php
// "7 dias" são 7 e "30 dias" são 30, contando hoje: na tela Contas e no link de conta. Dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Exemplo','BRL','ACTIVE')");
$db->execute("INSERT INTO report_tokens (token, account_id, active) VALUES ('link-ficticio','act_1',1)");
// cada dia tem um valor que só ele tem: a soma diz quais dias entraram
foreach ([0 => 1, 6 => 10, 7 => 100, 29 => 1000, 30 => 10000] as $n => $v) {
    $db->execute("INSERT INTO spend_snapshots (account_id, snapshot_date, spend, impressions, clicks) VALUES ('act_1',?,?,100,1)", [$dia($n), $v]);
    $db->execute("INSERT INTO conversion_snapshots (account_id, snapshot_date, views, add_to_cart, checkout, purchases, leads, revenue, spend) VALUES ('act_1',?,0,0,0,1,0,?,?)", [$dia($n), $v * 2, $v]);
}
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$tem = function ($corpo, $valor) { return preg_match('/(?<![\d.])' . preg_quote($valor, '/') . '(?!\d)/', $corpo) === 1; };

$h = $p->ver('dona', 'accounts.php')['corpo'];
vale('Contas: 7 dias somam hoje e os 6 anteriores', $tem($h, '11,00') && !$tem($h, '111,00'));
vale('Contas: 30 dias somam hoje e os 29 anteriores', $tem($h, '1.111,00') && !$tem($h, '11.111,00'));

$h = $p->ver('cliente', 'report.php?token=link-ficticio&period=7')['corpo'];
vale('link da conta, 7 dias', $tem($h, '11,00') && !$tem($h, '111,00'));
$h = $p->ver('cliente', 'report.php?token=link-ficticio&period=30')['corpo'];
vale('link da conta, 30 dias', $tem($h, '1.111,00') && !$tem($h, '11.111,00'));

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
