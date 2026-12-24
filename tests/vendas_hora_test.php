<?php
// Vendas por hora, da coleta à página. A Meta é simulada a partir de uma lista só de vendas: o total e as horas saem dela, como na de verdade.
// Tudo inventado; nada sai para a internet.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$arvore = getenv('PAINEL_ARVORE') ?: dirname(__DIR__);
require $arvore . '/includes/vendas_do_dia.php';
require $arvore . '/includes/vendas_hora_coleta.php';
$p = new PainelFicticio($arvore); $db = $p->db; $p->semPausas();
$dia = function (int $antes): string { return date('Y-m-d', strtotime("-$antes day")); }; $hoje = $dia(0); $ontem = $dia(1);

// ── as tabelas do teste têm as colunas que a coleta cria ──
foreach (VENDAS_HORA_TABELAS as $tabela => $sql) {
    preg_match_all('/^\s+([a-z_]+) (?:VARCHAR|DATE|DATETIME|TINYINT|INT|DECIMAL)\b/m', $sql, $m);
    vale("colunas de $tabela", count($m[1]) > 2 && $m[1] === array_values(array_diff(array_column($db->fetchAll("PRAGMA table_info($tabela)"), 'name'), ['id'])));
}

// ── conta 1 em real, 2 em dólar no fuso da Bahia (mesma hora), 3 no de Manaus (uma hora a menos) ──
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Real','BRL','ACTIVE'),('act_2','Conta Dólar','USD','ACTIVE'),('act_3','Conta Manaus','BRL','ACTIVE'),('act_4','Conta sem evento','BRL','ACTIVE')");
foreach ([1 => ['Festa Exemplo', 'act_1'], 2 => ['Baile Exemplo', 'act_1'], 3 => ['Evento Alheio', 'act_2'], 4 => ['Festa em Manaus', 'act_3']] as $id => [$nome, $conta])
    $db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start, status) VALUES (?,?,?,?,?,'active')", [$id, $nome, $conta, date('Y-m-d', strtotime('+10 days')), $dia(20)]);
foreach ([[1, 'C1'], [1, 'C2'], [2, 'C2'], [3, 'C3'], [4, 'C4']] as [$e, $c]) $db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name) VALUES (?,?,'Vendas')", [$e, $c]);
for ($i = 0; $i <= 33; $i++) $db->execute("INSERT INTO fx_rates (currency, rate_date, rate, source) VALUES ('USD',?,5,'api')", [$dia($i)]);

$p->externoCodigo(<<<'EXT'
return function ($metodo, $caminho, $q) {
    $meta = json_decode(file_get_contents(__DIR__ . '/meta.json'), true);
    if (strpos($caminho, 'pagina-seguinte')) return [400, ['error' => ['code' => 200, 'message' => 'Provide valid app ID']]];   // é o que a URL da Meta responde
    if (!preg_match('#/(act_\d)(/insights)?$#', $caminho, $m)) return null;
    $nivel = empty($m[2]) ? 'fuso' : $q['level']; $de = (int)($q['after'] ?? 0); $semCursor = false;
    foreach ($meta['erros'] as $e) {
        if ($e['conta'] !== $m[1] || ($e['nivel'] ?? 'ad') !== $nivel || ($nivel === 'ad' && ($e['pagina'] ?? 1) !== intdiv($de, 2) + 1)) continue;
        $codigo = $e['codigo'] ?? 100;
        if ($codigo === 'rede') return [502, 'fora do ar'];
        if ($codigo === 'lento') usleep(700000);
        elseif ($codigo === 'sem cursor') $semCursor = true;
        elseif ($codigo === 'vazio') return [200, ['id' => $m[1]]];
        else return [400, ['error' => ['code' => $codigo, 'message' => $e['mensagem'] ?? 'recusado']]];
    }
    if ($nivel === 'fuso') return [200, ['id' => $m[1]] + ($q['fields'] === 'timezone_name' ? ['timezone_name' => ['act_2' => 'America/Bahia', 'act_3' => 'America/Manaus'][$m[1]] ?? 'America/Sao_Paulo'] : [])];
    $t = json_decode($q['time_range'], true); $porDia = ($q['time_increment'] ?? '') === '1';
    $compra = function ($n, $valor) {   // a Meta repete a mesma compra em mais de uma ação
        $acoes = function ($x) { return array_map(function ($a) use ($x) { return ['action_type' => $a, 'value' => "$x"]; }, ['omni_purchase', 'offsite_conversion.fb_pixel_purchase', 'purchase']); };
        return ['actions' => array_merge([['action_type' => 'link_click', 'value' => '30']], $n ? $acoes($n) : [])] + ($valor === null ? [] : ['action_values' => $acoes($valor)]);
    };
    $soma = []; $horas = [];
    foreach ($meta['vendas'] as $v) {
        if ($v['conta'] !== $m[1] || $v['dia'] < $t['since'] || $v['dia'] > $t['until']) continue;
        $camp = ['campaign_id' => $v['campanha'], 'campaign_name' => $v['nome'] ?? "Campanha $v[campanha]"];
        if (empty($v['so_na_hora'])) { $s = &$soma[$v['dia'] . ($nivel === 'campaign' ? $v['campanha'] : '')]; $s = [($s[0] ?? 0) + $v['n'], ($s[1] ?? 0) + $v['valor'], ['date_start' => $v['dia'], 'spend' => '10'] + ($nivel === 'campaign' ? $camp : [])]; unset($s); }
        if (empty($v['so_no_total']))
            $horas[] = $camp + ['ad_id' => $v['anuncio'], 'ad_name' => $v['nome'] ?? "Anúncio $v[anuncio]", 'date_start' => $v['data'] ?? ($porDia ? $v['dia'] : $t['since'])] + ($v['hora'] === null ? [] : ['hourly_stats_aggregated_by_advertiser_time_zone' => sprintf('%02d:00:00 - %02d:59:59', $v['hora'], $v['hora'])]) + $compra($v['n'], $v['valor']);
    }
    if ($nivel !== 'ad') return [200, ['data' => array_map(function ($s) use ($compra) { return $s[2] + $compra($s[0], $s[1]); }, array_values($soma))]];
    if ($semCursor) return [200, ['data' => $horas, 'paging' => ['next' => 'x']]];
    return [200, ['data' => array_slice($horas, $de, 2)] + (count($horas) > $de + 2 ? ['paging' => ['cursors' => ['after' => (string)($de + 2)], 'next' => "http://$_SERVER[HTTP_HOST]/pagina-seguinte"]] : [])];
};
EXT);
$v = function ($conta, $campanha, $anuncio, $antes, $hora, $n, $valor, array $mais = []) use ($dia) { return ['conta' => "act_$conta", 'campanha' => $campanha, 'anuncio' => $anuncio, 'dia' => $dia($antes), 'hora' => $hora, 'n' => $n, 'valor' => $valor] + $mais; };
$vendas = [$v(1, 'C1', 'A1', 0, 9, 2, 100.0), $v(1, 'C1', 'A1', 0, 14, 1, 50.0), $v(1, 'C2', 'A2', 0, 14, 3, 150.0), $v(1, 'C1', 'A5', 0, 11, 1, 70.0), $v(1, 'C9', 'A9', 0, 10, 4, 400.0, ['nome' => str_repeat('ã', 300)]), $v(1, 'C1', 'A6', 0, 3, 0, 0.0),
    $v(2, 'C3', 'A3', 0, 8, 2, 20.0), $v(3, 'C4', 'A4', 0, 13, 1, 30.0), $v(4, 'C8', 'A8', 0, 13, 1, 30.0),
    $v(1, 'C1', 'A1', 1, 9, 1, 50.0), $v(1, 'C1', 'A1', 1, 23, 5, 250.0), $v(1, 'C1', 'A2', 1, 0, 1, 55.5), $v(2, 'C3', 'A3', 1, 23, 1, 10.0), $v(1, 'C2', 'A2', 3, 0, 2, 90.0), $v(1, 'C1', 'A1', 5, 12, 0, 0.0), $v(1, 'C1', 'A1', 7, 12, 1, 50.0), $v(1, 'C1', 'A1', 8, 12, 1, 50.0)];
/** Uma rodada do cron com estas vendas na Meta. Devolve a saída; o registro de pedidos começa vazio. */
$rodada = function (array $vendas, array $erros = []) use ($p): string { file_put_contents($p->pasta . '/meta.json', json_encode(['vendas' => array_values($vendas), 'erros' => $erros])); $p->externo([]); return $p->tarefa('cron/sync_conversions.php'); };
/** Campanhas em que as horas não dão o total. */
$naoBate = function () use ($db): array {
    return array_column(array_filter($db->fetchAll("SELECT c.campaign_id || ' ' || c.snapshot_date AS onde, c.purchases AS n, c.revenue_original AS valor, SUM(h.purchases) AS hn, SUM(h.revenue_original) AS hvalor FROM campaign_conversion_snapshots c
        LEFT JOIN ad_hourly_sales h ON h.campaign_id=c.campaign_id AND h.snapshot_date=c.snapshot_date WHERE c.account_id IN ('act_1','act_2') GROUP BY c.campaign_id, c.snapshot_date, c.purchases, c.revenue_original"),
        function ($c) { return (int)$c['n'] !== (int)$c['hn'] || abs($c['valor'] - $c['hvalor']) > 0.001; }), 'onde');
};
$horasDe = function (string $conta, string $dia) use ($db): array { return array_column($db->fetchAll("SELECT ad_id || ' ' || sale_hour AS onde, purchases FROM ad_hourly_sales WHERE account_id=? AND snapshot_date=? ORDER BY sale_hour, ad_id", [$conta, $dia]), 'purchases', 'onde'); };
/** Tudo o que está guardado da conta: as vendas e a marca de cada dia lido. */
$foto = function (string $conta = 'act_1') use ($db): array { return [$db->fetchAll('SELECT ad_id, snapshot_date, sale_hour, campaign_id, campaign_name, ad_name, purchases, revenue_original FROM ad_hourly_sales WHERE account_id=? ORDER BY ad_id, snapshot_date, sale_hour', [$conta]), $db->fetchAll('SELECT snapshot_date, read_at FROM ad_hourly_reads WHERE account_id=? ORDER BY snapshot_date', [$conta])]; };
$registro = function () use ($db): array { return $db->fetch("SELECT status, message FROM sync_log WHERE sync_type='sales_hourly' ORDER BY id DESC LIMIT 1") ?: ['status' => '', 'message' => '']; };
$cron = function () use ($db): string { return $db->fetch('SELECT status FROM cron_log ORDER BY id DESC LIMIT 1')['status'] ?? ''; };
/** Quantas vezes a hora desta conta foi pedida, sem contar as páginas seguintes. */
$pediu = function (string $conta) use ($p): int { return count($p->pedidosExternos("/$conta/insights.*level=ad&(?!.*after=)")); };
$totalDe = function (string $campanha, string $dia) use ($db): int { return (int)$db->fetch('SELECT purchases AS n FROM campaign_conversion_snapshots WHERE campaign_id=? AND snapshot_date=?', [$campanha, $dia])['n']; };

/** Contas que tiveram o fuso pedido nesta rodada. */
$pediuFuso = function () use ($p): array { $c = array_map(function ($l) { return preg_replace('#^.*/(act_\d)\?.*$#s', '$1', $l); }, $p->pedidosExternos('/act_\d\?fields=timezone_name')); sort($c); return $c; };
$adm = ['admin' => true, 'uid' => 1, 'contas' => null];

// ── o fuso da conta: perguntado uma vez, e só para as contas de evento ──
$rodada($vendas, [['conta' => 'act_1', 'nivel' => 'fuso']]); $r = $registro(); $h = vddDados($db, $hoje, $adm, null, null, $hoje)['hora'];
vale("fuso recusado: a hora da conta não é pedida e o motivo aparece: {$r['message']}", $pediuFuso() === ['act_1', 'act_2', 'act_3'] && !$pediu('act_1') && $foto() === [[], []] && $r['status'] === 'partial' && strpos($r['message'], 'Conta Real: recusado') !== false);
vale('a outra conta e os totais entram do mesmo jeito', $horasDe('act_2', $hoje) == ['A3 8' => 2] && $totalDe('C1', $hoje) === 4 && $totalDe('C3', $hoje) === 2 && $cron() === 'ok');
vale('e as vendas da conta aparecem sem hora', $h['coletado'] && array_column($h['linhas'], 'anuncio') === ['Anúncio A3'] && $h['sem_hora'] === 8);
$rodada($vendas, [['conta' => 'act_1', 'nivel' => 'fuso', 'codigo' => 'vazio']]);
vale('resposta sem o fuso também não serve', $pediuFuso() === ['act_1'] && !$pediu('act_1') && strpos($registro()['message'], 'Conta Real: a Meta não informou o fuso da conta') !== false);

// ── primeira leitura da conta em real ──
$rodada($vendas); $r = $registro();
vale('a rodada seguinte pergunta o fuso só de quem faltou, e a hora entra nela mesma', $pediuFuso() === ['act_1'] && $pediu('act_1') === 1 && $r['status'] === 'ok');
vale('a soma das horas dá o total de cada campanha, em número e em valor, nos oito dias: ' . json_encode($naoBate()), $naoBate() === ["C1 {$dia(8)}"]);
vale('todas as páginas entram, na hora certa', $horasDe('act_1', $hoje) == ['A1 9' => 2, 'A9 10' => 4, 'A5 11' => 1, 'A1 14' => 1, 'A2 14' => 3]);
vale('nome comprido é cortado no que a coluna aguenta', array_map('mb_strlen', $db->fetch("SELECT campaign_name, ad_name FROM ad_hourly_sales WHERE ad_id='A9'")) === ['campaign_name' => 255, 'ad_name' => 255]);
vale('a página seguinte é pedida pelo cursor, não pela URL da Meta', !$p->pedidosExternos('pagina-seguinte') && $p->pedidosExternos('/act_1/.*level=ad&.*&after=2 $') && $p->pedidosExternos('/act_1/.*level=ad&.*&after=4 $'));
vale('um pedido por conta de evento, com os oito dias e só o que teve compra', $pediu('act_1') === 1 && $pediu('act_2') === 1 && count($p->pedidosExternos('level=ad&time_increment=1&breakdowns=hourly_stats_aggregated_by_advertiser_time_zone&limit=500&time_range=\{"since":"' . $dia(7) . '","until":"' . $hoje . '"\}&filtering=\[\{"field":"actions:offsite_conversion.fb_pixel_purchase","operator":"GREATER_THAN","value":0\}\] $')) === 2);
$ordem = array_map(function ($l) { preg_match('#/(act_\d)/insights.*level=(\w+)#', $l, $m); return "$m[1] $m[2]"; }, $p->pedidosExternos('level='));
vale('a hora vem logo depois do total da mesma conta', preg_match('/act_1 account,act_1 campaign(,act_1 ad)+,act_\d account/', implode(',', $ordem)) && preg_match('/act_2 campaign,act_2 ad/', implode(',', $ordem)));
vale('conta fora de evento não é lida por hora', !$pediu('act_4') && $p->pedidosExternos('/act_4/insights.*level=campaign'));
vale('conta em outro fuso: hora não pedida, nada gravado, e o motivo aparece', !$pediu('act_3') && $foto('act_3') === [[], []] && strpos($r['message'], 'o fuso da conta não é o do painel: Conta Manaus (America/Manaus)') !== false);
vale("rodada certa fica registrada: {$r['status']} {$r['message']}", $r['status'] === 'ok' && strpos($r['message'], '2 conta(s), 8 dias') === 0 && $cron() === 'ok');
$lidos = $foto()[1]; vale('os oito dias ficam marcados como lidos, também os sem venda', array_column($lidos, 'snapshot_date') === array_map($dia, range(7, 0)) && strtotime(min(array_column($lidos, 'read_at'))) > time() - 60);

// ── a Meta atribui depois, tira e troca de anúncio ──
$db->execute("INSERT INTO ad_hourly_sales (ad_id, snapshot_date, sale_hour, account_id, campaign_id, campaign_name, ad_name, purchases, revenue_original) VALUES ('A1',?,12,'act_1','C1','','',1,50)", [$dia(8)]);   // lida quando ainda estava nos oito
$mudou = array_merge(array_slice($vendas, 3), [$v(1, 'C1', 'A7', 0, 9, 1, 50.0), $v(1, 'C2', 'A2', 0, 14, 3, 150.0), $v(1, 'C1', 'A7', 3, 18, 1, null), $v(1, 'C1', 'A1', 7, 13, 1, 10.0)]);
$rodada($mudou);
vale('o fuso guardado não é perguntado de novo', $pediuFuso() === []);
vale('venda atribuída depois entra na hora dela, em qualquer dos oito dias', $horasDe('act_1', $dia(3)) == ['A2 0' => 2, 'A7 18' => 1] && $horasDe('act_1', $dia(7)) == ['A1 12' => 1, 'A1 13' => 1]);
vale('o dia corrigido pela Meta troca o antigo inteiro', $horasDe('act_1', $hoje) == ['A7 9' => 1, 'A9 10' => 4, 'A5 11' => 1, 'A2 14' => 3] && $naoBate() === []);
vale('o dia que saiu dos oito fica como estava', $horasDe('act_1', $dia(8)) == ['A1 12' => 1]);
vale('compra que veio sem valor fica sem valor, não com zero', $db->fetch("SELECT revenue_original AS v FROM ad_hourly_sales WHERE ad_id='A7' AND sale_hour=18") === ['v' => null]);

// ── falhas: o que havia continua, o total segue e o motivo fica registrado ──
$antes = $foto(); $mais = array_merge($mudou, [$v(1, 'C1', 'A1', 0, 15, 2, 100.0), $v(1, 'C1', 'A1', 2, 10, 1, 40.0), $v(2, 'C3', 'A3', 3, 22, 1, 10.0)]);
$rodada($mais, [['conta' => 'act_1', 'pagina' => 2, 'mensagem' => 'recusado ' . str_repeat('.', 145) . 'token-ficticio']]); $r = $registro();
vale('falha no meio da paginação não grava a conta pela metade', $foto() === $antes);
vale('e o total da conta entra do mesmo jeito', $totalDe('C1', $hoje) === 4 && $cron() === 'ok');
vale("a falha fica registrada, sem o token nem um pedaço dele: {$r['message']}", $r['status'] === 'partial' && strpos($r['message'], 'Conta Real: recusado') !== false && strpos($r['message'], 'token') === false);
vale('a falha de uma conta não impede a outra', $horasDe('act_2', $dia(3)) == ['A3 22' => 1]);
$limpa = function (string $contas) use ($db) { foreach (['campaign_conversion_snapshots', 'ad_hourly_sales', 'ad_hourly_reads'] as $t) $db->execute("DELETE FROM $t WHERE account_id IN ($contas)"); };
$fuso3 = function (string $fuso) use ($db) { $db->execute("REPLACE INTO system_settings (`key`, `value`) VALUES ('fuso_act_3',?)", [$fuso]); };
$fuso3('America/Sao_Paulo');   // só aqui: a conta que cai e mais duas com a hora pedida
$db->execute("UPDATE ad_hourly_reads SET read_at=? WHERE account_id='act_1'", ["$ontem 12:00:00"]); $antes = $foto();   // a marca é em segundos: com ela antiga, qualquer avanço aparece
foreach (['BEGIN' => '/^BEGIN/', 'DELETE' => '/DELETE FROM ad_hourly_sales/', 'INSERT' => '/INTO ad_hourly_sales/', 'marca da leitura' => '/INTO ad_hourly_reads/', 'COMMIT' => '/^COMMIT/'] as $onde => $regra) {
    $limpa("'act_2','act_3'"); $p->bancoCaiEm($regra); $rodada($mais); $r = $registro();
    vale("banco cai na gravação ($onde): o que havia continua", $foto() === $antes && $r['status'] === 'partial' && strpos($r['message'], 'gone away') !== false && $cron() === 'ok');
    $t = $db->fetchAll("SELECT purchases, revenue, currency, fx_rate FROM campaign_conversion_snapshots WHERE account_id IN ('act_2','act_3') AND snapshot_date=? ORDER BY account_id", [$hoje]);
    vale("banco cai na gravação ($onde): as duas contas seguintes gravam o total, cada uma na sua moeda, e a hora: " . json_encode($t), $horasDe('act_2', $hoje) == ['A3 8' => 2] && $horasDe('act_3', $hoje) == ['A4 13' => 1]
        && $t == [['purchases' => 2, 'revenue' => 100, 'currency' => 'USD', 'fx_rate' => 5], ['purchases' => 1, 'revenue' => 30, 'currency' => 'BRL', 'fx_rate' => 1]]);
}
$fuso3('America/Manaus'); $limpa("'act_3'");
$rodada($mais, [['conta' => 'act_1', 'codigo' => 'sem cursor']]);
vale('a Meta anuncia outra página sem dizer qual: a parte que veio não é gravada', $foto() === $antes && $registro()['status'] === 'partial');
$rodada(array_map(function ($x) { return ['hora' => null] + $x; }, $mais));
vale('nenhuma linha com hora: o que havia continua', $foto() === $antes && $registro()['status'] === 'error');
$rodada($mais, [['conta' => 'act_1', 'nivel' => 'campaign']]);
vale('sem o total da conta, a hora dela nem é pedida', $foto() === $antes && !$pediu('act_1') && $pediu('act_2') === 1 && $registro()['status'] === 'ok');
$rodada($mais, [['conta' => 'act_1', 'codigo' => 'rede']]);
vale('Meta sem resposta para uma conta: tenta mais uma vez e segue para a outra', $foto() === $antes && $pediu('act_1') === 2 && $pediu('act_2') === 1 && $registro()['status'] === 'partial' && $cron() === 'ok');
$rodada($mais);
vale('na rodada seguinte, tudo certo', isset($horasDe('act_1', $hoje)['A1 15']) && $horasDe('act_1', $dia(2)) == ['A1 10' => 1] && $registro()['status'] === 'ok' && $naoBate() === []);
$certo = $foto()[0];
foreach (['sem hora' => ['hora' => null], 'com hora que não existe' => ['hora' => 24], 'sem dia' => ['data' => ''], 'de um dia antes dos pedidos' => ['data' => $dia(8)], 'de um dia depois' => ['data' => $dia(-1)], 'sem anúncio' => ['anuncio' => ''], 'sem campanha' => ['campanha' => '']] as $nome => $estranha) {
    $db->execute("DELETE FROM ad_hourly_sales WHERE ad_id='A5'"); $rodada(array_merge([$estranha + $v(1, 'C1', 'A1', 0, 16, 1, 10.0)], $mais));
    vale("uma linha $nome fica de fora e não impede as outras", $foto()[0] === $certo && $registro()['status'] === 'ok');
}

// ── a Meta para de informar a hora, sem dar erro ──
$semHora = function (string $menos = '') use ($mais): array { return array_map(function ($x) use ($menos) { return $x['conta'] !== 'act_1' || $x['anuncio'] === $menos ? $x : $x + ['so_no_total' => 1]; }, $mais); };
$antes = $foto(); $rodada($semHora()); $r = $registro(); $n = array_sum(array_column($antes[0], 'purchases')) - 1;   // menos a do dia que saiu dos oito
vale("hora que deixa de vir não apaga a que havia: {$r['message']}", $foto() === $antes && $r['status'] === 'partial' && strpos($r['message'], "Conta Real: a Meta não informou a hora de nenhuma das $n compras") !== false);
$rodada($semHora('A9')); $h = vddDados($db, $hoje, $adm, null, null, $hoje)['hora'];
vale('se vem de uma parte das vendas, vale o que veio e o resto fica sem hora', $horasDe('act_1', $hoje) == ['A9 10' => 4] && !$horasDe('act_1', $ontem) && $registro()['status'] === 'ok' && $h['sem_hora'] === 8 && array_column($h['linhas'], 'anuncio') === ['Anúncio A3']);
$rodada(array_merge(array_filter($mais, function ($x) { return $x['conta'] !== 'act_2'; }), [$v(2, 'C3', 'A3', 0, 8, 0, 0.0, ['so_no_total' => 1]), $v(2, 'C3', 'A3', 1, 8, 0, 0.0, ['so_no_total' => 1]), $v(2, 'C3', 'A3', 3, 8, 0, 0.0, ['so_no_total' => 1])]));
vale('a Meta tirou todas as vendas da conta: as horas saem junto', $foto('act_2')[0] === [] && count($foto('act_2')[1]) === 8 && $registro()['status'] === 'ok' && $naoBate() === []);

// ── limite de uso e fim do tempo da rodada: as horas param e os totais seguem ──
$rodada($mais); $antes = $foto(); $novas = array_merge($mais, [$v(1, 'C1', 'A1', 0, 17, 1, 10.0), $v(2, 'C3', 'A3', 0, 17, 1, 10.0)]);
$troca = function (string $arq, string $de, string $para) use ($p): bool { $f = "{$p->pasta}/public_html/$arq"; $c = str_replace($de, $para, file_get_contents($f), $n); file_put_contents($f, $c); return $n === 1; };
$fez = $troca('includes/conv_insights.php', '[20, 40]', '[0, 0]'); $rodada($novas, [['conta' => 'act_1', 'codigo' => 17]]); $r = $registro();
vale("limite de uso da Meta: nenhuma outra conta pede a hora nesta rodada: {$r['message']}", $fez && $foto() === $antes && !$pediu('act_2') && $p->pedidosExternos('/act_4/insights.*level=campaign') && $cron() === 'ok' && strpos($r['message'], 'as outras contas ficam para a próxima rodada') !== false);
$hora = '    if ($totalCerto && in_array($accountId'; $fez = $troca('cron/sync_conversions.php', $hora, "    \$GLOBALS['CONV_PRAZO'] = time() - 1;\n$hora"); $rodada($novas); $r = $registro();
vale("fim do tempo da rodada: a hora não é pedida e o que havia continua: {$r['message']}", $fez && $foto() === $antes && !$p->pedidosExternos('level=ad&') && strpos($r['message'], 'Conta Real: tempo da execução esgotado') !== false);
$troca('cron/sync_conversions.php', "    \$GLOBALS['CONV_PRAZO'] = time() - 1;\n$hora", $hora); $rodada($mais);

// ── conta que muda de horário no meio dos oito dias: ora marca a hora do painel, ora não ──
$db->execute("REPLACE INTO system_settings (`key`, `value`) VALUES ('fuso_act_9','America/Halifax')"); $x = new VendasPorHora($db, 'v0', 'x'); $x->coletar('act_9', 'Sai do horário de verão', '2026-11-05'); $x->coletar('act_9', 'Entra nele', '2026-03-12');
vale('conta que muda de horário no meio dos oito dias não tem a hora usada', strpos($x->registrar(), '0 conta(s), 8 dias · Hora não mostrada, o fuso da conta não é o do painel: Sai do horário de verão (America/Halifax), Entra nele (America/Halifax)') === 0);

// ── a página: linhas + sem hora = total, no dia e em cada evento, para qualquer pessoa e filtro ──
/** Confere a conta e devolve as linhas em texto curto. false se não fechar. */
$fecha = function (array $v) {
    $h = $v['hora']; $eventos = array_column($v['eventos'], 'vendas', 'nome'); $soma = 0; $txt = [];
    foreach ($h['linhas'] as $l) { $soma += $l['vendas']; $txt[] = "$l[hora]h $l[evento] $l[anuncio] $l[vendas]"; foreach (explode(' + ', $l['evento']) as $e) if (($eventos[$e] = ($eventos[$e] ?? 0) - $l['vendas']) < 0) return false; }
    return $h['sem_hora'] >= 0 && $soma === array_sum($h['horas']) && $soma + $h['sem_hora'] === $v['total']['vendas'] ? $txt : false;
};
$tudo = vddDados($db, $hoje, $adm, null, null, $hoje);
vale('quem administra vê tudo: campanha em dois eventos numa linha só, sem a que não é de evento', $fecha($tudo) === ['15h Festa Exemplo Anúncio A1 2', '14h Festa Exemplo + Baile Exemplo Anúncio A2 3', '11h Festa Exemplo Anúncio A5 1', '9h Festa Exemplo Anúncio A7 1', '8h Evento Alheio Anúncio A3 2']);
vale('conta em outro fuso: a venda fica no total, sem hora', $tudo['hora']['sem_hora'] === 1 && $tudo['total']['vendas'] === 10 && $tudo['hora']['lido'] === $db->fetch('SELECT MIN(read_at) AS m FROM ad_hourly_reads WHERE snapshot_date=?', [$hoje])['m']);
vale('valor da conta em dólar em real, pela cotação do total', array_column($tudo['hora']['linhas'], 'valor') === [100.0, 150.0, 70.0, 50.0, 100.0] && abs(array_sum(array_column($tudo['hora']['linhas'], 'valor')) + 30 - $tudo['total']['valor']) < 0.001);
$id = $p->pessoa('comum', 'user', [1], ['act_1']); $p->pessoa('dona', 'admin'); $p->entrar('comum'); $p->entrar('dona'); $so1 = ['admin' => false, 'uid' => $id, 'contas' => ['act_1']];
vale('pessoa comum vê só o evento dela, sem o nome do outro', $fecha(vddDados($db, $hoje, $so1, null, null, $hoje)) === ['15h Festa Exemplo Anúncio A1 2', '14h Festa Exemplo Anúncio A2 3', '11h Festa Exemplo Anúncio A5 1', '9h Festa Exemplo Anúncio A7 1']);
foreach (['evento alheio no filtro' => [$so1, 3, null], 'conta alheia no filtro' => [$so1, null, 'act_2'], 'evento liberado, conta não' => [['contas' => []] + $so1, 1, null]] as $nome => [$quem, $e, $c]) {
    $x = vddDados($db, $hoje, $quem, $e, $c, $hoje); vale("$nome: nenhuma linha", $x['hora']['linhas'] === [] && $x['hora']['sem_hora'] === 0 && array_sum($x['hora']['horas']) === 0 && !$x['hora']['coletado']);
}
vale('filtro de evento e de conta', $fecha(vddDados($db, $hoje, $adm, 2, null, $hoje)) === ['14h Baile Exemplo Anúncio A2 3'] && $fecha(vddDados($db, $hoje, $adm, null, 'act_2', $hoje)) === ['8h Evento Alheio Anúncio A3 2']);
$tela = function (string $quem, string $q = '') use ($p): string { return html_entity_decode(preg_replace('/\s+/u', ' ', strip_tags(preg_replace(['/<span class="tag">Nova<\/span>/', '/<(?=[a-z\/])/i'], ['', ' <'], explode('</style>', $p->ver($quem, "vendas-do-dia.php$q")['corpo'], 2)[1] ?? ''))), ENT_QUOTES); };   // o selo depende do relógio
$t = $tela('dona'); $c = $tela('comum');
vale('página de quem administra', strpos($t, 'Compras por hora') !== false && strpos($t, '14h hoje Festa Exemplo + Baile Exemplo Campanha C2 · Anúncio: Anúncio A2 R$ 150,00 3 vendas') !== false && strpos($t, '1 venda deste dia ainda está sem hora.') !== false && strpos($t, 'A9') === false);
vale('página da pessoa comum', strpos($c, '14h hoje Festa Exemplo Campanha C2 · Anúncio: Anúncio A2 R$ 150,00 3 vendas') !== false && !preg_match('/Baile|Alheio|A3|C3|Manaus|A9|sem hora/', $c));
$x = $tela('dona', '?d=' . $dia(4));
vale('dia passado já lido em que a Meta não informou nada: o total diz "ainda", as horas não', strpos($x, 'Ainda não coletado O painel ainda não recebeu as compras deste dia.') !== false && strpos($x, 'Melhor hora não coletado') !== false && strpos($x, 'A hora de cada compra deste dia não foi coletada.') !== false);
$x = $tela('comum', '?e=3') . $tela('comum', '?c=act_2');
vale('nem pelo endereço a pessoa chega ao evento ou à conta dos outros', !preg_match('/Alheio|A3|C3|Dólar/', $x) && strpos($x, 'Festa Exemplo') !== false);

// ── a venda entra entre o pedido do total e o da hora: espera o total ──
$db->execute("DELETE FROM ad_hourly_sales WHERE ad_id='A5'"); $p->bancoDerrubaApos(0.5); $rodada($mais, [['conta' => 'act_1', 'pagina' => 2, 'codigo' => 'lento']]); unlink($p->pasta . '/banco_derruba');
vale('a Meta demora e o banco derruba a conexão parada: a leitura é gravada do mesmo jeito', isset($horasDe('act_1', $hoje)['A5 11']) && $registro()['status'] === 'ok');
$rodada(array_merge([$v(1, 'C1', 'A1', 0, 16, 1, 50.0, ['so_na_hora' => 1])], $mais)); $x = $fecha(vddDados($db, $hoje, $adm, 1, null, $hoje));
vale('hora mais nova que o total não aparece antes dele', isset($horasDe('act_1', $hoje)['A1 16']) && $x && $x[0] === '15h Festa Exemplo Anúncio A1 2');
$rodada(array_merge(array_filter($mais, function ($x) { return $x['conta'] !== 'act_2'; }), [$v(2, 'C3', 'A3', 0, 8, 0, 0.0), $v(2, 'C3', 'A3', 0, 9, 1, 5.0, ['so_na_hora' => 1])])); $x = vddDados($db, $hoje, $adm, 3, null, $hoje);
vale('evento sem venda no total nunca tem linha embaixo', $horasDe('act_2', $hoje) == ['A3 9' => 1] && $x['eventos'][0]['vendas'] === 0 && $fecha($x) === [] && $x['hora']['coletado']);

// ── a leitura num dia fixo, sem depender do relógio ──
$db->execute("INSERT INTO events (id, name, status) VALUES (11,'Show A','active'),(12,'Show B','active')"); $db->execute("INSERT INTO event_campaigns (event_id, campaign_id) VALUES (11,'K1'),(12,'K3')");
$D = '2026-06-10'; $O = '2026-06-09';
$total = function (string $camp, string $dia, int $n, float $valor, float $cambio = 1.0) use ($db) { $db->execute('REPLACE INTO campaign_conversion_snapshots (campaign_id, account_id, snapshot_date, purchases, revenue, revenue_original, fx_rate, synced_at) VALUES (?,?,?,?,?,?,?,?)', [$camp, $camp === 'K1' ? 'act_11' : 'act_12', $dia, $n, $valor * $cambio, $valor, $cambio, "$dia 15:43:00"]); };
$hora = function (string $camp, string $dia, int $h, int $n, ?float $valor, string $ad = '1') use ($db) { $db->execute('REPLACE INTO ad_hourly_sales (ad_id, snapshot_date, sale_hour, account_id, campaign_id, campaign_name, ad_name, purchases, revenue_original) VALUES (?,?,?,?,?,?,?,?,?)', ["$camp$ad", $dia, $h, $camp === 'K1' ? 'act_11' : 'act_12', $camp, $camp, "$camp$ad", $n, $valor]); };
$leu = function (string $conta, string $dia, string $quando) use ($db) { $db->execute('REPLACE INTO ad_hourly_reads (account_id, snapshot_date, read_at) VALUES (?,?,?)', [$conta, $dia, $quando]); };
$le = function (?string $dia = null, ?int $e = null) use ($db, $adm, $D): array { return vddDados($db, $dia ?? $D, $adm, $e, null, $D)['hora']; };
$total('K1', $D, 6, 560); $hora('K1', $D, 9, 3, 300); $hora('K1', $D, 14, 2, 200); $hora('K1', $D, 15, 1, 60); $total('K3', $D, 1, 50, 5); $hora('K3', $D, 14, 1, 50);
$total('K1', $O, 6, 600); $hora('K1', $O, 8, 2, 200); $hora('K1', $O, 15, 1, 100); $hora('K1', $O, 20, 3, 300); $total('K3', $O, 1, 10, 5); $hora('K3', $O, 14, 1, 10); $leu('act_11', $O, "$D 00:10:00"); $leu('act_12', $O, "$D 00:10:00");
vale('dia sem leitura: não coletado, e tudo sem hora', $le() === ['coletado' => false, 'lido' => null, 'horas' => array_fill(0, 24, 0), 'melhor' => null, 'linhas' => [], 'sem_hora' => 7, 'ate' => null]);
$leu('act_11', $D, "$D 15:42:00"); $leu('act_12', $D, "$D 15:40:00"); $h = $le(); $com = [9 => 3, 14 => 3, 15 => 1];
vale('horas do dia e a leitura mais antiga entre as contas', $h['horas'] === array_replace(array_fill(0, 24, 0), $com) && $h['lido'] === "$D 15:40:00" && $h['sem_hora'] === 0 && $h['coletado']);
vale('melhor hora: no empate, a de maior valor', $h['melhor'] === ['hora' => 14, 'vendas' => 3]);
$linha = function ($h, $evento, $camp, $n, $valor, $nova = false) { return ['hora' => $h, 'evento' => $evento, 'campanha' => $camp, 'anuncio' => "{$camp}1", 'vendas' => $n, 'valor' => $valor, 'nova' => $nova]; };
vale('da mais recente para a mais antiga; na mesma hora, a de maior valor antes', $h['linhas'] === [$linha(15, 'Show A', 'K1', 1, 60.0, true), $linha(14, 'Show B', 'K3', 1, 250.0), $linha(14, 'Show A', 'K1', 2, 200.0), $linha(9, 'Show A', 'K1', 3, 300.0)]);
vale('comparação só com as horas completas dos dois dias', $h['ate'] === ['hora' => 15, 'hoje' => 6, 'ontem' => 3]);
$leu('act_11', $D, "$D 15:59:58"); $leu('act_12', $D, "$D 16:00:10"); $total('K1', $D, 7, 660); $hora('K1', $D, 16, 1, 100); $h = $le();
vale('venda nova: a da hora em que a conta dela foi lida, ou a que virou a hora durante a leitura', array_column($h['linhas'], 'nova', 'hora') == [16 => true, 15 => true, 14 => false, 9 => false] && $h['ate']['hora'] === 15);
$leu('act_11', $D, "$D 16:00:10"); $leu('act_12', $D, "$D 15:59:58"); vale('uma conta lida depois da outra: cada venda conta pela leitura da conta dela', array_column($le()['linhas'], 'nova', 'hora') == [16 => true, 15 => false, 14 => false, 9 => false]);
foreach (["$D 00:59:00" => null, "$D 01:00:00" => ['hora' => 1, 'hoje' => 0, 'ontem' => 0], "$D 23:10:00" => ['hora' => 23, 'hoje' => 8, 'ontem' => 7]] as $q => $quer) { $leu('act_11', $D, $q); $leu('act_12', $D, $q); vale("comparação com a leitura às $q", $le()['ate'] === $quer); }
$total('K1', '2026-06-08', 1, 10); $hora('K1', '2026-06-08', 3, 1, 10); $leu('act_11', $O, "$D 05:10:00"); $leu('act_12', $O, "$D 05:10:00");
vale('dia passado não compara e não tem venda nova', $le($O)['ate'] === null && !array_filter(array_column($le($O)['linhas'], 'nova')) && count($le($O)['linhas']) === 4);
$total('K3', $O, 2, 20, 5); vale('ontem com venda sem hora: não compara', $le()['ate'] === null && $le($O)['sem_hora'] === 1); $total('K3', $O, 1, 10, 5);
$total('K3', $D, 3, 150, 5); vale('hoje com venda sem hora: conta certa e não compara', $le()['sem_hora'] === 2 && $le()['ate'] === null && array_sum($le()['horas']) === 8);
$total('K3', $D, 1, 50, 5.2); vale('cotação corrigida no dia seguinte vale também para a hora', array_column($le(null, 12)['linhas'], 'valor') === [260.0]);
$db->execute("UPDATE campaign_conversion_snapshots SET fx_rate=NULL WHERE campaign_id='K1' AND snapshot_date=?", [$D]); vale('total sem cotação guardada: o valor sai como veio', array_column($le(null, 11)['linhas'], 'valor') === [100.0, 60.0, 200.0, 300.0]);
$hora('K3', $D, 14, 1, null); vale('venda sem valor: vazio, nunca zero', $le(null, 12)['linhas'][0]['valor'] === null && $le(null, 12)['melhor'] === ['hora' => 14, 'vendas' => 1]);
$db->execute("DELETE FROM campaign_conversion_snapshots WHERE campaign_id='K3' AND snapshot_date=?", [$O]); vale('sem o total de ontem não há com o que comparar', $le(null, 12)['ate'] === null && $le(null, 11)['ate'] !== null);
$total('K3', $D, 0, 0, 5); $h = $le(null, 12); vale('dia lido sem venda é zero de verdade', $h['coletado'] && $h['linhas'] === [] && $h['melhor'] === null && $h['sem_hora'] === 0);

// ── a leitura quando falta conta, sobra venda ou a maior parte está sem hora ──
/** O dia fixo só com isto. Cada lado, hoje e ontem: [total, [hora => vendas]] da conta 11. $doze: [dia => vendas] da conta 12, com a hora (10h) só no dia em que foi lida; dia que não está ali fica sem linha no total. As contas lidas hoje, às 15h40. */
$monta = function (array $hj, array $on, array $lidas = ['act_11'], array $doze = []) use ($db, $D, $O, $total, $hora, $leu, $le, $limpa): array {
    $limpa("'act_11','act_12'");
    foreach ([[$D, $hj], [$O, $on]] as [$dia, [$n, $horas]]) { $total('K1', $dia, $n, $n * 10); foreach ($horas as $h => $x) $hora('K1', $dia, $h, $x, $x * 10, (string)$h); }
    foreach ($doze as $dia => $n) { $total('K3', $dia, $n, $n * 10); if ($n && ($dia === $O || in_array('act_12', $lidas, true))) $hora('K3', $dia, 10, $n, $n * 10); }
    foreach (['act_11', 'act_12'] as $c) { $leu($c, $O, "$D 00:10:00"); if (in_array($c, $lidas, true)) $leu($c, $D, "$D 15:40:00"); }
    $h = $le(); $h['com'] = array_filter($h['horas']);
    return $h;
};
vale('conta que vendeu ontem e ainda não foi lida hoje: não compara', ($h = $monta([5, [9 => 5]], [4, [9 => 4]], ['act_11'], [$O => 10]))['ate'] === null && $h['coletado'] && $h['com'] === [9 => 5]);
vale('lida hoje e sem venda: compara, com o zero dela', $monta([5, [9 => 5]], [4, [9 => 4]], ['act_11', 'act_12'], [$O => 10])['ate'] === ['hora' => 15, 'hoje' => 5, 'ontem' => 14]);
// a hora só é lida em conta de evento em andamento, mas o total grava linha de toda campanha que entregou, mesmo sem venda
foreach (['zerada hoje e ontem: compara, com os números das outras' => [[$D => 0, $O => 0], true], 'zerada hoje e sem linha ontem: também' => [[$D => 0], true], 'com 1 venda ontem: não compara' => [[$D => 0, $O => 1], false],
    'com 1 venda hoje: não compara' => [[$D => 1, $O => 0], false], 'zerada ontem e sem linha hoje: não compara, porque o total dela pode não ter chegado' => [[$O => 0], false]] as $nome => [$doze, $compara]) {
    $h = $monta([5, [9 => 5]], [4, [9 => 4]], ['act_11'], $doze); vale("conta sem leitura por hora, $nome", $h['ate'] === ($compara ? ['hora' => 15, 'hoje' => 5, 'ontem' => 4] : null) && $h['sem_hora'] === ($doze[$D] ?? 0));
}
foreach (['uma venda a mais não tira a hora cheia' => [10, [1 => 1, 9 => 2, 14 => 8], [9 => 2, 14 => 8]], 'no empate fica a hora mais cedo' => [5, [9 => 3, 14 => 3], [9 => 3]],
    'a que não cabe é pulada, e as menores entram' => [10, [8 => 6, 12 => 5, 13 => 1, 14 => 1, 15 => 1], [8 => 6, 13 => 1, 14 => 1, 15 => 1]], 'também quando a maior de todas não cabe' => [4, [8 => 5, 12 => 1, 13 => 1, 14 => 1], [12 => 1, 13 => 1, 14 => 1]]] as $nome => [$n, $horas, $quer]) {
    $h = $monta([$n, $horas], [0, []]); vale("horas que passam do total: $nome", $h['com'] === $quer && $h['sem_hora'] === $n - array_sum($quer) && array_sum(array_column($h['linhas'], 'vendas')) === array_sum($quer));
}
$h = $monta([4, [9 => 1, 14 => 1, 15 => 3]], [2, [9 => 2]]); $o = $monta([2, [9 => 2]], [4, [9 => 1, 11 => 1, 15 => 3, 20 => 1]]);   // de fora: hoje as 14h; ontem as 11h e as 20h
vale('hora completa deixada de fora, hoje ou ontem: não compara, mesmo com todas as vendas do total já com hora', $h['sem_hora'] === 0 && $h['com'] === [9 => 1, 15 => 3] && $h['ate'] === null && $o['ate'] === null && $monta([2, [9 => 2]], [5, [9 => 1, 11 => 1, 15 => 3]])['ate'] === ['hora' => 15, 'hoje' => 2, 'ontem' => 2]);
$h = $monta([5, [9 => 2, 14 => 3, 15 => 1]], [4, [9 => 4, 20 => 1]]);
vale('de fora só a venda nova da hora corrente, ou de ontem mais tarde: compara, porque as horas completas estão todas', $h['com'] === [9 => 2, 14 => 3] && $h['ate'] === ['hora' => 15, 'hoje' => 5, 'ontem' => 4]);
foreach (['14h: 5, 9h: 4, 2 sem hora' => [11, [9 => 4, 14 => 5], null], '14h: 4, 9h: 3, 2 sem hora' => [9, [9 => 3, 14 => 4], null], '14h: 5, 9h: 4, 1 sem hora, que pode empatar' => [10, [9 => 4, 14 => 5], null],
    '14h: 5, 9h: 2, 2 sem hora' => [9, [9 => 2, 14 => 5], 14], '9h: 3, 3 sem hora' => [6, [9 => 3], null], '9h: 3, 2 sem hora' => [5, [9 => 3], 9], '9h: 1, 10 sem hora' => [11, [9 => 1], null],
    '14h: 5, 9h: 2, 11h: 1, 2 sem hora: a terceira não entra na conta' => [10, [9 => 2, 11 => 1, 14 => 5], 14]] as $nome => [$n, $horas, $quer]) {
    $h = $monta([$n, $horas], [0, []]); vale("melhor hora, $nome", $h['melhor'] === ($quer ? ['hora' => $quer, 'vendas' => $horas[$quer]] : null) && $h['com'] === $horas && $h['sem_hora'] === $n - array_sum($horas));
}
$monta([8, [9 => 4, 14 => 4]], [0, []]); $hora('K1', $D, 14, 4, 50, '14'); $h = $le(); $hora('K1', $D, 9, 4, 60, '9'); $o = $le();
vale('melhor hora, 14h: 4, 9h: 4, nenhuma sem hora: a de maior valor', $h['sem_hora'] === 0 && $h['melhor'] === ['hora' => 14, 'vendas' => 4] && $o['melhor'] === ['hora' => 9, 'vendas' => 4]);

// ── antes da primeira coleta as tabelas não existem ──
foreach (array_keys(VENDAS_HORA_TABELAS) as $tabela) $db->getConnection()->exec("DROP TABLE $tabela");
vale('sem as tabelas a página abre com o total e diz que a hora não foi coletada', strpos($t = $tela('dona'), 'A hora de cada compra deste dia ainda não foi coletada.') !== false && strpos($t, 'Total do dia R$') !== false);
vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
$db->getConnection()->exec('CREATE TABLE ad_hourly_reads (account_id, snapshot_date, read_at)'); $db->execute('INSERT INTO ad_hourly_reads VALUES (?,?,?)', ['act_1', $hoje, "$hoje 00:00:00"]); $t = $tela('dona');
vale('se a leitura das horas falhar, o total continua na tela e o erro fica no registro', strpos($t, 'Total do dia R$') !== false && strpos($t, 'ainda não foi coletada.') !== false && preg_grep('/vendas por hora: .*ad_hourly_sales/', $p->erros()));
$db->execute("UPDATE events SET status='finished', date_event='2026-01-10'"); $db->execute('DELETE FROM sync_log'); $rodada($mais);
vale('sem evento em andamento, nenhuma hora é pedida nem registrada', !$p->pedidosExternos('level=ad&') && $p->pedidosExternos('level=campaign') && $registro()['status'] === '');

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
