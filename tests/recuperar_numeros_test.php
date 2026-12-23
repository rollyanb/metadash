<?php
// Comando de recuperação: a simulação não grava nada, a gravação só mexe no que foi pedido e rodar de novo não repete trabalho. Dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $p->semPausas();
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$rodar = function (...$a) use ($p) { return $p->tarefa('tools/recuperar_numeros.php', $a); };
$tem = function ($texto, $trecho) { return strpos($texto, $trecho) !== false; };
$foto = function () use ($db) { $o = []; foreach ($db->fetchAll("SELECT name FROM sqlite_master WHERE type='table'") as $t) $o[$t['name']] = $db->fetchAll("SELECT * FROM \"{$t['name']}\""); return md5(json_encode($o)); };

$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Exemplo','BRL','ACTIVE'),('act_us','Conta US','USD','ACTIVE')");
// 1: em andamento; 2: encerrado com link do cliente; 3: encerrado sem link
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start, date_campaign_end, status) VALUES
    (1,'Festa A','act_1',?,?,NULL,'active'),(2,'Festa B','act_1',?,?,?,'finished'),(3,'Festa C','act_1',?,?,?,'finished')",
    [$dia(-10), $dia(20), $dia(19), $dia(40), $dia(20), $dia(19), $dia(40), $dia(20)]);
$db->execute("INSERT INTO report_tokens (token, event_id, active) VALUES ('link-b',2,1),('link-c',3,0)");
foreach ([1 => [20, 1], 2 => [40, 20], 3 => [40, 20]] as $e => list($de, $ate)) {
    $db->execute('INSERT INTO event_accounts (event_id, account_id) VALUES (?,?)', [$e, 'act_1']);
    $db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (?,?,'Vendas','OUTCOME_SALES','ACTIVE')", [$e, "c$e"]);
    for ($n = $de; $n >= $ate; $n--) {   // a campanha: R$ 20, 2 compras de R$ 30 e 4 cadastros por dia; metade em cada um dos 2 anúncios
        $db->execute("INSERT INTO campaign_snapshots (campaign_id, account_id, snapshot_date, spend, purchases, leads, revenue) VALUES (?,'act_1',?,20,2,4,60)", ["c$e", $dia($n)]);
        $db->execute("INSERT INTO campaign_conversion_snapshots (campaign_id, account_id, snapshot_date, spend, purchases, leads, revenue) VALUES (?,'act_1',?,20,2,4,60)", ["c$e", $dia($n)]);
        if ($e !== 3) foreach (['a', 'b'] as $x) $db->execute("INSERT INTO ad_creative_snapshots (ad_id, account_id, snapshot_date, spend, purchases, leads, revenue, roas, reach) VALUES (?,'act_1',?,10,1,2,30,3,777)", ["c$e$x", $dia($n)]);
    }
    foreach (['a', 'b'] as $x) $db->execute("INSERT INTO ad_creatives (account_id, ad_id, campaign_id, ad_name) VALUES ('act_1',?,?,'Anúncio')", ["c$e$x", "c$e"]);
}
// o que está errado nos anúncios
$db->execute("DELETE FROM ad_creative_snapshots WHERE ad_id='c1a' AND snapshot_date=?", [$dia(15)]);            // falta um anúncio
$db->execute("DELETE FROM ad_creative_snapshots WHERE ad_id LIKE 'c1%' AND snapshot_date=?", [$dia(14)]);       // falta o dia
$db->execute("UPDATE ad_creative_snapshots SET leads = leads * 3 WHERE ad_id LIKE 'c1%' AND snapshot_date=?", [$dia(5)]);   // cadastro contado três vezes
$db->execute("UPDATE ad_creative_snapshots SET revenue = 6 WHERE ad_id='c2a' AND snapshot_date=?", [$dia(38)]);
$db->execute("UPDATE ad_creative_snapshots SET purchases = 0 WHERE ad_id='c2a' AND snapshot_date=?", [$dia(30)]);
$db->execute("UPDATE ad_creative_snapshots SET spend = 1 WHERE ad_id='c2a' AND snapshot_date=?", [$dia(20)]);
// público: o perfil gravado contou cada compra duas vezes
$db->execute("INSERT INTO event_audience (event_id, tipo, valor, purchases) VALUES (2,'age','25-34',84),(3,'age','25-34',84),(1,'age','25-34',80)");

$p->externoCodigo(<<<'META'
return function ($metodo, $caminho, $q) {
    $c = is_file(__DIR__ . '/combinado.json') ? json_decode(file_get_contents(__DIR__ . '/combinado.json'), true) : [];
    $periodo = json_decode($q['time_range'] ?? '{}', true);
    if (preg_match('#/(c\d)/insights$#', $caminho, $m)) {
        if (($c['cai'] ?? '') === $m[1]) return [400, ['error' => ['code' => 190, 'message' => 'queda simulada']]];
        $linhas = [];
        if (strpos($q['filtering'] ?? '', 'DELETED') === false) for ($t = strtotime($periodo['since']); $t <= strtotime($periodo['until']); $t = strtotime('+1 day', $t)) foreach (['a', 'b'] as $x)
            $linhas[] = ['ad_id' => $m[1] . $x, 'ad_name' => 'Anúncio', 'campaign_id' => $m[1], 'date_start' => date('Y-m-d', $t), 'spend' => '10', 'impressions' => '100', 'reach' => '80', 'clicks' => '5', 'ctr' => '5',
                'actions' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '1'], ['action_type' => 'lead', 'value' => '2']], 'action_values' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '30']]];
        $de = (int)substr($q['after'] ?? 'p0', 1); $r = ['data' => array_slice($linhas, $de, 5)];
        if (count($linhas) > $de + 5) $r['paging'] = ['cursors' => ['after' => 'p' . ($de + 5)], 'next' => 'https://exemplo'];
        return [200, $r];
    }
    if (preg_match('#/act_1/insights$#', $caminho)) return [200, ['data' => ($q['breakdowns'] ?? '') === 'age' && isset($c['publico']) ? [['age' => '25-34', 'spend' => '420', 'impressions' => '100', 'reach' => '80', 'clicks' => '5',
        'actions' => [['action_type' => 'purchase', 'value' => $c['publico']], ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => $c['publico']]]]] : []]];
    return null;
};
META);
$combinar = function (array $c = []) use ($p) { file_put_contents($p->pasta . '/combinado.json', json_encode($c)); file_put_contents($p->pasta . '/externo.log', ''); };
$errados = function ($c) use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM campaign_snapshots k LEFT JOIN (SELECT substr(ad_id,1,2) c, snapshot_date d, SUM(spend) s, SUM(purchases) p, SUM(leads) l, SUM(revenue) r FROM ad_creative_snapshots GROUP BY 1, 2) a
    ON a.c = k.campaign_id AND a.d = k.snapshot_date WHERE k.campaign_id = ? AND NOT (COALESCE(a.s,0) = 20 AND COALESCE(a.p,0) = 2 AND COALESCE(a.l,0) = 4 AND COALESCE(a.r,0) = 60)", [$c])['n']; };

// ── cuidados ──
$combinar(); $um = $foto();
vale('pela internet não existe', $p->ver('ninguem', 'tools/recuperar_numeros.php?x=anuncios')['status'] === 404);
vale('gravar sem dizer o evento: recusa', $tem($rodar('anuncios', '--gravar'), 'diga quais eventos') && $tem($rodar('publico', '--gravar'), 'diga quais eventos'));
vale('parâmetro errado: recusa', $tem($rodar('anuncios', '--eventos=1', '--grava'), 'Parâmetro desconhecido: --grava') && $tem($rodar('anuncios', '--eventos=1;2', '--gravar'), 'Parâmetro desconhecido'));
vale('evento que não existe: recusa', $tem($rodar('anuncios', '--eventos=1,99', '--gravar'), 'Evento não encontrado: 99'));
vale('sem ação: ensina o uso', $tem($rodar(), 'Uso: php tools/recuperar_numeros.php'));

// ── anúncios: simulação ──
$s = $rodar('anuncios');
vale('simulação: conta os dias, as semanas e a diferença do evento em andamento', $tem($s, 'SIMULAÇÃO') && $tem($s, 'Evento 1 (Festa A): 3 dia(s) não batem, de ' . date('d/m', strtotime($dia(15))) . ' a ' . date('d/m', strtotime($dia(5))) . ' (3 dia(s) de campanha, 2 semana(s) a reler)')
    && $tem($s, 'gasto R$ 60,00 nas campanhas e R$ 30,00 nos anúncios; compras 6 e 3; cadastros 12 e 14; faturamento R$ 180,00 e R$ 90,00'));
vale('inclui o encerrado com link do cliente e deixa de fora o que não tem', $tem($s, 'Evento 2 (Festa B): 3 dia(s) não batem') && !$tem($s, 'Festa C'));
vale('total no fim', $tem($s, 'Total: 6 dia(s) de campanha não batem, 5 semana(s) a reler'));
vale('simulação não consulta a Meta nem grava', $p->pedidosExternos() === [] && $foto() === $um);

// ── anúncios: gravação ──
$s = $rodar('anuncios', '--eventos=1', '--gravar');
$periodos = array_values(array_unique(array_map(function ($x) { preg_match('/time_range=(\{.*?\})/', $x, $m); return $m[1]; }, $p->pedidosExternos('/c1/insights'))));
vale('gravação: os dias do evento pedido ficam certos', $errados('c1') === 0 && $tem($s, 'GRAVANDO') && $tem($s, 'Tudo confere'));
vale('só relê as semanas com problema, contadas do início da campanha', $periodos === ['{"since":"' . $dia(20) . '","until":"' . $dia(14) . '"}', '{"since":"' . $dia(6) . '","until":"' . $dia(0) . '"}']);
vale('a semana que estava certa não é tocada', (int)$db->fetch("SELECT COUNT(*) n FROM ad_creative_snapshots WHERE ad_id LIKE 'c1%' AND reach=777")['n'] === 14);
vale('outro evento não é tocado', $errados('c2') === 3);
$combinar(); $dois = $foto(); $s = $rodar('anuncios', '--eventos=1', '--gravar');
vale('rodar de novo não pede nem muda nada', $tem($s, 'Evento 1 (Festa A): tudo confere') && $p->pedidosExternos() === [] && $foto() === $dois);

$combinar(['cai' => 'c2']); $s = $rodar('anuncios', '--eventos=2', '--gravar');
vale('Meta fora do ar: diz o motivo, para na terceira falha e não muda nada', $tem($s, 'queda simulada') && $tem($s, 'Três falhas seguidas') && $tem($s, 'Falhas: 3') && count($p->pedidosExternos()) === 3 && $foto() === $dois);
$combinar(); $s = $rodar('anuncios', '--eventos=2', '--gravar');
vale('depois da queda, continua de onde parou', $errados('c2') === 0 && $tem($s, 'Tudo confere') && !$tem($s, 'Falhas'));
vale('não passa do fim da campanha', (int)$db->fetch("SELECT COUNT(*) n FROM ad_creative_snapshots WHERE ad_id LIKE 'c2%' AND snapshot_date > ?", [$dia(20)])['n'] === 0);

// ── público ──
$combinar(['publico' => 42]); $um = $foto(); $s = $rodar('publico');
vale('público, simulação: compara com as compras do evento', $tem($s, 'Evento 2 (Festa B): compras no perfil gravado 84, no refeito 42, no evento 42: confere'));
vale('só os encerrados com link do cliente', !$tem($s, 'Festa A') && !$tem($s, 'Festa C'));
vale('público, simulação: não grava', $foto() === $um);
$combinar(['publico' => 40]); vale('diferença aparece', $tem($rodar('publico', '--eventos=2'), 'no refeito 40, no evento 42: NÃO CONFERE') && $foto() === $um);
$combinar(); $s = $rodar('publico', '--eventos=2', '--gravar');
vale('Meta sem resposta: o perfil gravado continua', $tem($s, 'o perfil gravado continua') && $tem($s, 'Falhas: 1') && $foto() === $um);
$combinar(['publico' => 42]); $rodar('publico', '--eventos=2', '--gravar');
vale('público, gravação: só o evento pedido', array_map('intval', array_column($db->fetchAll("SELECT event_id, purchases FROM event_audience WHERE tipo='age' ORDER BY event_id"), 'purchases', 'event_id')) === [1 => 80, 2 => 42, 3 => 84]);

// ── câmbio (5,00 no dia) ──
$d5 = $dia(5); $d6 = $dia(6); $d7 = $dia(7);
$db->execute("INSERT INTO fx_rates (currency, rate_date, rate, source) VALUES ('USD',?,5,'api'),('USD',?,5,'api')", [$d5, $d6]);
$cri = "INSERT INTO ad_creative_snapshots (ad_id, account_id, snapshot_date, spend, spend_original, revenue, roas, currency) VALUES (?,?,?,?,?,?,?,?)";
foreach ([['nunca', 'act_us', $d5, 10, null, 40, 4, null], ['metade', 'act_us', $d5, 50, 10, 40, 4, 'USD'], ['prejuizo', 'act_us', $d5, 50, 10, 1, 0.1, 'USD'], ['certa', 'act_us', $d5, 50, 10, 200, 4, 'USD'],
    ['semgasto', 'act_us', $d5, 0, 0, 30, 0, 'USD'], ['semtaxa', 'act_us', $d7, 10, null, 40, 4, null], ['emreal', 'act_1', $d5, 50, 50, 40, 0.8, 'BRL']] as $l) $db->execute($cri, $l);
$db->execute("INSERT INTO ad_creative_assets (ad_id, account_id, asset_id, asset_type, date_start, date_end, spend, spend_original, revenue, roas, currency) VALUES ('metade','act_us','h','image',?,?,50,10,40,4,'USD'),('metade','act_us','n','image',?,?,10,NULL,40,4,NULL)", [$d6, $d5, $d6, $d5]);
$db->execute("INSERT INTO conversion_snapshots (account_id, snapshot_date, spend, spend_original, revenue, currency) VALUES ('act_us',?,50,10,0,'USD'),('act_us',?,50,10,0,'USD'),('act_1',?,10,10,0,'BRL')", [$d5, $d6, $d5]);
$db->execute("INSERT INTO spend_snapshots (account_id, snapshot_date, spend) VALUES ('act_us',?,10),('act_us',?,50),('act_us',?,10),('act_1',?,10)", [$d5, $d6, $d7, $d5]);
$combinar(); $um = $foto(); $s = $rodar('cambio');
vale('câmbio, simulação: linhas e valores por conta e por tabela', $tem($s, 'Conta US (USD)') && !$tem($s, 'Conta Exemplo')
    && $tem($s, 'ad_creative_snapshots, nunca convertido: 1 linha(s), gasto de R$ 10,00 para R$ 50,00; faturamento de R$ 40,00 para R$ 200,00') && $tem($s, 'ad_creative_snapshots, faturamento sem converter: 2 linha(s), faturamento de R$ 41,00 para R$ 205,00')
    && $tem($s, 'ad_creative_assets, nunca convertido: 1 linha(s)') && $tem($s, 'ad_creative_assets, faturamento sem converter: 1 linha(s), faturamento de R$ 40,00 para R$ 200,00') && $tem($s, 'spend_snapshots, gasto sem converter: 1 linha(s), gasto de R$ 10,00 para R$ 50,00'));
vale('diz o que não dá para converter', $tem($s, 'ad_creative_snapshots sem cotação do dia, 1 linha(s), R$ 10,00') && $tem($s, 'com faturamento e sem gasto, não dá para saber em que moeda está, 1 linha(s), R$ 30,00') && $tem($s, 'spend_snapshots sem o mesmo dia em conversion_snapshots, não dá para saber em que moeda está, 1 linha(s)'));
vale('câmbio, simulação: não grava nem consulta fora', $foto() === $um && $p->pedidosExternos() === []);
$s = $rodar('cambio', '--gravar');
$par = array_map(function ($l) { return [(float)$l['spend'], (float)$l['revenue']]; }, array_column($db->fetchAll("SELECT ad_id, spend, revenue FROM ad_creative_snapshots WHERE ad_id NOT LIKE 'c_%'"), null, 'ad_id'));
vale('câmbio, gravação: converte o que faltava', $tem($s, 'Gravado: 6 linha(s)') && $par['nunca'] === [50.0, 200.0] && $par['metade'] === [50.0, 200.0] && $par['prejuizo'] === [50.0, 5.0]);
vale('guarda o valor original e a moeda', $db->fetch("SELECT spend_original, currency FROM ad_creative_snapshots WHERE ad_id='nunca'") == ['spend_original' => 10, 'currency' => 'USD']);
$certa = $db->fetch("SELECT spend, revenue FROM ad_creative_snapshots WHERE ad_id='certa'");
vale('o que já estava certo, o que não dá para saber e a conta em real não mudam', [(float)$certa['spend'], (float)$certa['revenue']] === [50.0, 200.0] && $par['semgasto'] === [0.0, 30.0] && $par['semtaxa'] === [10.0, 40.0] && $par['emreal'] === [50.0, 40.0]);
vale('peças e gasto por conta', array_map('floatval', array_column($db->fetchAll('SELECT revenue FROM ad_creative_assets ORDER BY asset_id'), 'revenue')) === [200.0, 200.0]
    && array_map('floatval', array_column($db->fetchAll('SELECT spend FROM spend_snapshots ORDER BY account_id, snapshot_date'), 'spend')) === [10.0, 10.0, 50.0, 50.0]);
$um = $foto(); vale('rodar de novo não converte duas vezes', $tem($rodar('cambio', '--gravar'), 'Gravado: 0 linha(s)') && $foto() === $um);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
