<?php
// Peças (imagens e vídeos) de um anúncio: cada coleta grava o total desde o início, então só a linha mais nova de cada peça vale. Dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Exemplo','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start, status) VALUES (1,'Festa Exemplo','act_1',?,?,'active')", [$dia(-10), $dia(30)]);
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1')");
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,'c1','Vendas','OUTCOME_SALES','ACTIVE')");
$db->execute("INSERT INTO report_tokens (token, account_id, event_id, active) VALUES ('link-ficticio',NULL,1,1)");
$db->execute("INSERT INTO ad_creatives (account_id, ad_id, campaign_id, ad_name, is_dynamic) VALUES ('act_1','a1','c1','Anúncio 1',1)");
$db->execute("INSERT INTO campaign_conversion_snapshots (account_id, campaign_id, snapshot_date, purchases, revenue, spend) VALUES ('act_1','c1',?,20,2000,400)", [$dia(1)]);
$db->execute("INSERT INTO ad_creative_snapshots (ad_id, account_id, snapshot_date, impressions, clicks, spend, purchases, revenue) VALUES ('a1','act_1',?,9000,90,400,20,2000)", [$dia(1)]);

// a peça h1 foi lida três vezes (o endereço da miniatura muda a cada leitura), a h2 só na primeira
$ler = function ($peca, $nome, $de, $ate, $gasto, $compras, $foto) use ($db, $dia) {
    $db->execute("INSERT INTO ad_creative_assets (ad_id, account_id, asset_id, asset_type, asset_name, thumbnail_url, date_start, date_end, impressions, reach, clicks, spend, leads, purchases, revenue)
                  VALUES ('a1','act_1',?,'image',?,?,?,?,?,?,?,?,0,?,?)", [$peca, $nome, "https://exemplo/$foto.jpg", $dia($de), $dia($ate), $gasto * 10, $gasto * 5, $compras, $gasto, $compras, $gasto * 5]);
};
$ler('h1', 'Foto do palco', 30, 9, 100, 5, 'f1'); $ler('h1', 'Foto do palco', 30, 5, 150, 8, 'f2');
$ler('h1', 'Foto do palco', 20, 1, 180, 9, 'f3'); $ler('h1', 'Foto do palco', 30, 1, 200, 10, 'f4');   // mesma data final: vale a que começa antes
$ler('h2', 'Foto do público', 30, 9, 40, 1, 'g1');

$p->pessoa('dona', 'admin'); $p->entrar('dona');
$esperado = [['h1', 200.0, 10, 'https://exemplo/f4.jpg', 5.0], ['h2', 40.0, 1, 'https://exemplo/g1.jpg', 5.0]];
$resumo = function ($r) { return array_map(function ($a) { return [$a['asset_id'], (float)$a['spend'], (int)$a['purchases'], $a['thumbnail_url'], (float)$a['roas']]; }, $r['json']['assets'] ?? []); };
vale('evento: cada peça aparece uma vez, com o total da última leitura', $resumo($p->api('dona', 'api/event_performance.php', ['action' => 'get_creative_assets', 'event_id' => 1, 'ad_id' => 'a1'])) === $esperado);
vale('consulta por conta: igual', $resumo($p->api('dona', 'api/creatives.php', ['action' => 'assets', 'account_id' => 'act_1', 'ad_id' => 'a1'])) === $esperado);

$h = $p->ver('cliente', 'report.php?token=link-ficticio')['corpo'];
vale('link do evento: gasto e compras da peça sem somar as leituras', strpos($h, '200,00 investidos · 10 compras') !== false && strpos($h, '630,00') === false && substr_count($h, 'Foto do palco') === 1);
vale('link do evento: peça que só foi lida antes continua aparecendo', strpos($h, '40,00 investidos · 1 compras') !== false);
vale('nada é apagado', (int)$db->fetch('SELECT COUNT(*) n FROM ad_creative_assets')['n'] === 5);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
