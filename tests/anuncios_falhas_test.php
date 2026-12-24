<?php
// Coleta dos anúncios quando a Meta falha: o que não veio não impede o resto, mas a conta não é dada como coletada. Cada caso roda várias
// vezes, com dias passando no meio, e confere que os dias recentes ficam certos. Dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $p->semPausas();
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$dm = function ($n) use ($dia) { return date('d/m', strtotime($dia($n))); };
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Exemplo','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, status) VALUES (1,'Festa Exemplo','act_1',?,'active')", [$dia(-20)]);
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1')");
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,'c1','Vendas','OUTCOME_SALES','ACTIVE')");

// 4 anúncios (o a4 foi apagado), R$ 10 por dia cada um; páginas de 10 linhas. "erros": o primeiro que servir ao pedido responde no lugar dos
// números (apagados, de/ate = dias pedidos, segunda = só da segunda página em diante, apos = depois de tantos pedidos na rodada).
// "sem": campo que falta nas linhas daquele anúncio. "sem_cursor": onde (ads ou insights) a resposta anuncia outra página sem dizer qual.
// "eco": endereços em que o erro repete dados do pedido. "mais": o que a linha do a1 traz a mais em cada dia.
$meta = <<<'META'
return function ($metodo, $caminho, $q) {
    $c = is_file(__DIR__ . '/combinado.json') ? json_decode(file_get_contents(__DIR__ . '/combinado.json'), true) : [];
    $outra = function (string $onde, $depois = null) use ($c) { return ['next' => 'https://exemplo'] + (($c['sem_cursor'] ?? '') === $onde ? [] : ['cursors' => ['after' => $depois]]); };
    if (!empty($c['eco']) && preg_match($c['eco'], $caminho)) return [400, ['error' => ['code' => 190, 'message' => str_repeat('x', 80) . 'token-ficticio', 'error_user_msg' => 'token-ficticio']]];
    if (preg_match('#/(act_1|c1)/ads$#', $caminho)) return [200, ['data' => array_map(function ($i) { return ['id' => "a$i", 'name' => "Anúncio $i", 'campaign_id' => 'c1', 'creative' => ['id' => "k$i"]]; }, [1, 2, 3])]
        + (($c['sem_cursor'] ?? '') === 'ads' ? ['paging' => $outra('ads')] : [])];
    if (!preg_match('#/(act_1|c1)/insights$#', $caminho)) return [200, ['data' => []]];
    $periodo = json_decode($q['time_range'], true); $apagados = strpos($q['filtering'] ?? '', 'DELETED') !== false; $de = (int)substr($q['after'] ?? 'p0', 1);
    $n = (int)@file_get_contents(__DIR__ . '/pedidos.txt') + 1; file_put_contents(__DIR__ . '/pedidos.txt', $n);
    foreach ($c['erros'] ?? [] as $e) {
        if (isset($e['apagados']) && $e['apagados'] !== $apagados) continue;
        if (isset($e['de']) && ($periodo['until'] < $e['de'] || $periodo['since'] > $e['ate'])) continue;
        if (!empty($e['segunda']) && !$de || $n <= ($e['apos'] ?? 0)) continue;
        return [$e['codigo'] < 3 ? 500 : 400, ['error' => ['code' => $e['codigo'], 'message' => 'falha simulada']]];
    }
    $linhas = [];
    for ($t = strtotime($periodo['until']); $t >= strtotime($periodo['since']); $t = strtotime('-1 day', $t)) foreach ($apagados ? [4] : [1, 2, 3] as $i) {
        $l = ['ad_id' => "a$i", 'ad_name' => "Anúncio $i", 'campaign_id' => 'c1', 'date_start' => date('Y-m-d', $t), 'impressions' => '100', 'reach' => '80', 'clicks' => '5', 'spend' => '10'];
        if ($i === 1) $l += $c['mais'][$l['date_start']] ?? [];
        unset($l[$c['sem'][$i] ?? '']); $linhas[] = $l;
    }
    $r = ['data' => array_slice($linhas, $de, 10)];
    if (count($linhas) > $de + 10) $r['paging'] = $outra('insights', 'p' . ($de + 10));
    return [200, $r];
};
META;
$combinar = function (array $c = []) use ($p) { file_put_contents($p->pasta . '/combinado.json', json_encode($c)); };
$rodar = function () use ($p, $meta) { $p->externoCodigo($meta); @unlink($p->pasta . '/pedidos.txt'); return $p->tarefa('cron/sync_creatives.php'); };
$tem = function (string $anuncios, int $de, int $ate) use ($db, $dia) {   // em quantos desses dias estão exatamente esses anúncios, com o gasto certo
    $por = []; foreach ($db->fetchAll('SELECT snapshot_date d, ad_id FROM ad_creative_snapshots WHERE spend = 10 ORDER BY 1, 2') as $x) $por[$x['d']] = ($por[$x['d']] ?? '') . substr($x['ad_id'], 1);
    $n = 0; for ($i = $de; $i >= $ate; $i--) if (($por[$dia($i)] ?? '') === $anuncios) $n++;
    return $n;
};
$registro = function () use ($db) { return $db->fetch("SELECT status, message FROM sync_log WHERE sync_type='creatives' ORDER BY id DESC LIMIT 1") ?: ['status' => null, 'message' => '']; };
$diz = function (...$trechos) use ($registro) { $m = $registro()['message']; foreach ($trechos as $t) if (strpos($m, $t) === false) { echo "  registro: $m\n"; return false; } return true; };
$emDia = function () use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM creative_sync_accounts WHERE last_synced_at > datetime('now','localtime','-1 day')")['n'] === 1; };
$pedidos = function (string $no = 'act_1') use ($p) {   // [primeiro dia, último dia, apagados?, texto] de cada pedido de números
    return array_map(function ($x) { preg_match('/"since":"([\d-]+)","until":"([\d-]+)"/', $x, $m); return [$m[1] ?? '', $m[2] ?? '', strpos($x, 'DELETED') !== false, $x]; }, $p->pedidosExternos("/$no/insights"));
};
$recomeca = function () use ($db, $dia, $combinar) {   // campanha de 35 dias, nada coletado
    foreach (['ad_creative_snapshots', 'ad_creatives', 'campaign_snapshots', 'sync_log', 'creative_sync_accounts'] as $t) $db->execute("DELETE FROM $t");
    $db->execute('UPDATE events SET date_campaign_start = ?', [$dia(34)]);
    for ($i = 34; $i >= 0; $i--) $db->execute("INSERT INTO campaign_snapshots (campaign_id, account_id, snapshot_date, spend, revenue, purchases, leads) VALUES ('c1','act_1',?,40,0,0,0)", [$dia($i)]);
    $combinar();
};
$passar = function (int $n) use ($db) {   // passam n dias: tudo o que está gravado fica mais velho
    foreach (['ad_creative_snapshots' => 'snapshot_date', 'events' => 'date_campaign_start', 'creative_sync_accounts' => 'last_synced_at'] as $t => $c) {
        $db->execute("UPDATE $t SET $c = 'x' || " . ($c === 'last_synced_at' ? 'datetime' : 'date') . "($c, '-$n days') WHERE $c IS NOT NULL"); $db->execute("UPDATE $t SET $c = substr($c, 2) WHERE $c LIKE 'x%'");
    }
};

$recomeca(); $rodar();
vale('sem falha: os 35 dias, com os quatro anúncios, e a conta em dia', $tem('1234', 34, 0) === 35 && $emDia() && $registro()['status'] === 'success');

// ── o pedido dos apagados falha em toda rodada ──
foreach ([1, 100] as $codigo) {
    $recomeca(); $rodar(); $combinar(['erros' => [['apagados' => true, 'codigo' => $codigo]]]); $certos = [];
    for ($i = 1; $i <= 4; $i++) { $passar(4); $rodar(); $certos[] = $tem('123', 4 * $i - 1, 0) === 4 * $i && !$emDia(); }
    vale("apagados falham há 16 dias (erro $codigo): os outros anúncios ficam certos em todas as rodadas, e o que havia continua", $certos === [true, true, true, true] && $tem('1234', 50, 16) === 35);
    vale("... o registro diz o que faltou e de quando a quando (erro $codigo)", $registro()['status'] === 'error' && $diz("anúncios apagados: Graph API erro $codigo: falha simulada ({$dm(23)} a {$dm(0)})"));
    $normais = array_filter($pedidos(), function ($x) { return !$x[2]; });
    vale("... e o alcance continua sendo pedido nos outros (erro $codigo)", count($normais) > 3 && count(array_filter($normais, function ($x) { return strpos($x[3], 'reach') !== false; })) === count($normais));
    $combinar(); $rodar();
    vale("... quando os apagados voltam, entram todos os dias (erro $codigo)", $tem('1234', 50, 0) === 51 && $emDia());
}

// ── uma linha que não dá para gravar ──
foreach (['spend' => 'sem o gasto', 'date_start' => 'sem a data', 'ad_id' => 'sem o anúncio'] as $campo => $nome) {
    $recomeca(); $rodar(); $combinar(['sem' => [2 => $campo]]); $certos = [];
    for ($i = 1; $i <= 3; $i++) { $passar(4); $rodar(); $certos[] = $tem('134', 4 * $i - 1, 0) === 4 * $i && !$emDia(); }
    vale("linha $nome em toda rodada: só ela fica de fora, e o que havia continua", $certos === [true, true, true] && $tem('1234', 46, 12) === 35);
    vale("... e o registro avisa ($nome)", $registro()['status'] === 'error' && $diz('linha sem anúncio, gasto ou data'));
    $combinar(); $rodar();
    vale("... quando a linha vem certa, ela entra ($nome)", $tem('1234', 46, 0) === 47 && $emDia());
}
foreach (['ad_creative_snapshots' => ['a2', '134'], 'ad_creatives' => ['a4', '123']] as $tabela => list($anuncio, $ficam)) {
    $recomeca(); $db->getConnection()->exec("CREATE TRIGGER recusa BEFORE INSERT ON $tabela WHEN NEW.ad_id = '$anuncio' BEGIN SELECT RAISE(ABORT, 'valor fora do limite'); END");
    $rodar(); $passar(4); $rodar();
    vale("o banco recusa um anúncio ($tabela): os outros entram, e o registro avisa", $tem($ficam, 38, 0) === 39 && !$emDia() && $diz('valor fora do limite'));
    $db->getConnection()->exec('DROP TRIGGER recusa'); $rodar();
    vale("... e ele entra quando o banco aceita ($tabela)", $tem('1234', 38, 0) === 39 && $emDia());
}

$recomeca(); $combinar(['sem' => [3 => 'spend']]); $rodar();
vale('página gravada em parte não conta como falha: a conta nova recebe todas as semanas', $tem('124', 34, 0) === 35 && !$emDia());

// ── a Meta anuncia outra página e não diz qual: o resto entra, mas a conta não fica em dia ──
$recomeca(); $combinar(['sem_cursor' => 'insights']); $rodar();
vale('outra página sem dizer qual, nos números', $diz("snapshots: a Meta anunciou outra página sem dizer qual ({$dm(34)} a {$dm(0)})") && !$emDia() && count($db->fetchAll('SELECT DISTINCT snapshot_date FROM ad_creative_snapshots')) === 35);
$recomeca(); $combinar(['sem_cursor' => 'ads']); $rodar();
vale('outra página sem dizer qual, na lista de anúncios', $diz('ads: a Meta anunciou outra página sem dizer qual') && !$emDia() && $tem('1234', 34, 0) === 35);

// ── sem resposta: o motivo é igual em todos os pedidos, e os períodos vizinhos viram um só ──
$arquivo = $p->pasta . '/public_html/includes/creative_coleta.php'; $codigo = file_get_contents($arquivo);
file_put_contents($arquivo, str_replace($p->urlExterna, 'http://127.0.0.1:9', $codigo)); $recomeca(); $rodar(); file_put_contents($arquivo, $codigo);
vale('sem resposta: um motivo só, sem os detalhes da conexão', $diz('snapshots: Graph API erro 0: sem resposta da Meta: ', "({$dm(20)} a {$dm(0)}); anúncios apagados: ") && strpos($registro()['message'], '127.0.0.1') === false);

// ── texto do erro ──
foreach (['#/ads$#' => 'ads: x', '#/act_1/insights$#' => 'Graph API erro 190: x', '#/a\d/insights$#' => 'sem assets (x'] as $onde => $trecho) {
    $recomeca(); $combinar(['eco' => $onde]); $rodar();
    vale("o registro não repete dados do pedido ($trecho)", $diz($trecho, '***') && strpos($registro()['message'], 'token') === false);
}

// ── conta nova: uma semana antiga falha sempre ──
$recomeca(); $certos = [];
for ($i = 0; $i < 3; $i++) { if ($i) $passar(4); $combinar(['erros' => [['de' => $dia(20 + 4 * $i), 'ate' => $dia(20 + 4 * $i), 'codigo' => 1]]]); $rodar(); $certos[] = [$tem('1234', 13, 0), $emDia()]; if (!$i) $primeira = [$tem('1234', 34, 0), $diz("Graph API erro 1: falha simulada ({$dm(20)} a {$dm(14)})")]; }
vale('conta nova, uma semana antiga falha: o resto entra já na primeira rodada, e o registro diz qual faltou', $primeira === [28, true]);
vale('... nas seguintes os dias recentes continuam certos, sem dar a conta como coletada', $certos === [[14, false], [14, false], [14, false]]);
$combinar(); $rodar(); vale('... e completa quando a semana responde', $tem('1234', 42, 0) === 43 && $emDia());

// ── a segunda página falha ──
$recomeca(); $combinar(['erros' => [['de' => $dia(3), 'ate' => $dia(3), 'segunda' => true, 'codigo' => 2]]]); $rodar();
vale('a segunda página falha: a primeira fica, e as outras semanas entram', $tem('1234', 34, 7) === 28 && $tem('1234', 6, 0) >= 3 && !$emDia());

// ── três falhas seguidas: para, e o que já veio são os dias novos ──
$recomeca(); $certos = [];
for ($i = 0; $i < 3; $i++) { if ($i) $passar(4); $combinar(['erros' => [['de' => $dia(90), 'ate' => $dia(8), 'codigo' => 1]]]); $rodar(); $certos[] = [$tem('1234', 6, 0), $emDia(), count($pedidos()), min(array_column($pedidos(), 0))]; }
vale('três falhas seguidas: para ali, com os dias novos certos em todas as rodadas', $certos === array_fill(0, 3, [7, false, 14, $dia(27)]));   // semana certa em 4 pedidos; depois, três normais e dois dos apagados, com uma nova tentativa cada
vale('... e o registro diz o que nem foi pedido', $diz("falha simulada ({$dm(27)} a {$dm(7)})", "três falhas seguidas: nada antes de {$dm(27)} foi pedido"));
$recomeca(); $combinar(['erros' => [['de' => $dia(9), 'ate' => $dia(0), 'codigo' => 1]]]); $rodar();
vale('conta nova, e os 10 dias mais novos falham: os outros entram', $tem('1234', 34, 14) === 21 && !$emDia() && $diz("falha simulada ({$dm(13)} a {$dm(0)})"));
$recomeca(); $combinar(['erros' => [['apagados' => false, 'codigo' => 1]]]); $rodar();
vale('só os apagados respondem: não zeram a contagem, e para na terceira semana', count($pedidos()) === 8 && $tem('4', 13, 0) === 14 && !$emDia() && $diz("três falhas seguidas: nada antes de {$dm(20)} foi pedido"));

// ── limite de uso, acesso vencido, sem permissão: para na hora ──
foreach ([17 => 2, 80004 => 2, 190 => 1, 102 => 1, 10 => 1, 3 => 1, 200 => 1] as $codigo => $esperado) {   // o limite tem uma nova tentativa
    $recomeca(); $rodar(); $passar(4); $combinar(['erros' => [['codigo' => $codigo]]]); $rodar();
    vale("erro $codigo: para na hora, em $esperado pedido(s)", count($pedidos()) === $esperado && !$emDia() && $tem('1234', 38, 4) === 35 && $diz("Graph API erro $codigo", "nada antes de {$dm(6)} foi pedido"));
}
$recomeca(); $certos = [];
for ($i = 0; $i < 3; $i++) { if ($i) $passar(4); $combinar(['erros' => [['apos' => 6, 'codigo' => 17]]]); $rodar(); $certos[] = [$tem('1234', 6, 0), $emDia(), count($pedidos())]; }
vale('o limite chega no meio de toda rodada: os dias novos ficam certos em todas', $certos === [[7, false, 8], [7, false, 8], [7, false, 8]]);
$combinar(); $rodar(); vale('... e completa quando o limite passa', $tem('1234', 42, 0) === 43 && $emDia());

// ── botão do evento: segue como a tela, pelo next_cursor ──
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$clicar = function (int $ate = 300) use ($p, $meta) {
    $p->externoCodigo($meta); @unlink($p->pasta . '/pedidos.txt'); $faltou = []; $r = [];
    for ($n = 0; $n < $ate && (!$n || !empty($r['next_cursor'])); $n++) {
        $r = $p->api('dona', 'api/sync_creatives.php', ['action' => 'sync_one', 'phase' => 'snapshots', 'event_id' => 1, 'campaign_id' => 'c1', 'account_id' => 'act_1'] + ($n ? ['cursor' => $r['next_cursor']] : []))['json'] ?? [];
        if (empty($r['success'])) $faltou[] = [$r['requested_since'] ?? '', $r['requested_until'] ?? '', !empty($r['parar'])];
    }
    return $faltou;
};
$desde = function () use ($pedidos) { return min(array_column($pedidos('c1'), 0)); };
$periodos = function () use ($pedidos, $dia) {   // há quantos dias foi o último dia de cada período pedido
    return array_map(function ($d) use ($dia) { return (int)round((strtotime($dia(0)) - strtotime($d)) / 86400); }, array_values(array_unique(array_column($pedidos('c1'), 1))));
};
$gasto = function (float $valor, int ...$dias) use ($db, $dia) { foreach ($dias as $n) $db->execute('UPDATE campaign_snapshots SET spend = ? WHERE snapshot_date = ?', [$valor, $dia($n)]); };   // o da campanha
$recomeca(); $combinar(['erros' => [['de' => $dia(20), 'ate' => $dia(20), 'codigo' => 1]]]); $f = $clicar();
vale('botão: os três dias que falham não impedem os outros, e a resposta diz quais foram', $tem('1234', 34, 0) === 32 && $f === [[$dia(20), $dia(18), false], [$dia(20), $dia(18), false]]);
$combinar(); $f = $clicar(); vale('... e o clique seguinte volta neles, sem reler os que já estão certos', $tem('1234', 34, 0) === 35 && $f === [] && $periodos() === [0, 3, 6, 18] && $desde() === $dia(20));
$clicar(); vale('... depois disso, só relê os 7 dias de sempre', $desde() === $dia(7));
$recomeca(); $combinar(['erros' => [['de' => $dia(20), 'ate' => $dia(20), 'apagados' => true, 'codigo' => 100]]]); $clicar();
$parcial = [$tem('1234', 34, 0), $tem('123', 20, 18)]; $combinar(); $clicar();
vale('botão: faltaram só os apagados de três dias, e o clique seguinte os traz', $parcial === [32, 3] && $tem('1234', 34, 0) === 35 && $desde() === $dia(20));
$recomeca(); $clicar(3); $parcial = $tem('1234', 34, 0); $clicar();
vale('botão: página fechada no meio, o clique seguinte traz o resto', $parcial === 3 && $tem('1234', 34, 0) === 35);
$recomeca(); $certos = []; for ($i = 0; $i < 5; $i++) { $clicar(10); $certos[] = $tem('1234', 34, 0); }
vale('... fechada no meio de todo clique: cada um continua de onde o outro parou', $certos === [15, 21, 27, 33, 35]);
$recomeca(); $combinar(['erros' => [['apos' => 9, 'codigo' => 17]]]); $certos = []; for ($i = 0; $i < 3; $i++) { $clicar(); $certos[] = $tem('1234', 34, 0); }
vale('... e o mesmo quando o limite de uso chega no meio de todo clique', $certos === [12, 15, 18]);
$recomeca(); $combinar(['erros' => [['codigo' => 17]]]); $f = $clicar();
vale('botão: limite de uso para na hora, e a resposta manda parar', $f === [[$dia(2), $dia(0), true]] && count($pedidos('c1')) === 2);

// que dias o clique pula: só os que batem com a campanha e foram lidos mais de 7 dias depois
$recomeca(); $clicar(); $gasto(100, 33); $clicar();
vale('botão: o dia que nunca bate é pedido de novo, sem os outros', $periodos() === [0, 3, 6, 33]);
$lido = function (int $n, string $quando) use ($db, $dia) { $db->execute("UPDATE ad_creative_snapshots SET synced_at = ? WHERE ad_id = 'a4' AND snapshot_date = ?", [$quando, $dia($n)]); };
$lido(12, $dia(5) . ' 01:00:00'); $lido(16, $dia(8) . ' 01:00:00'); $clicar();   // 01:00 em UTC ainda é a noite do dia anterior
vale('... e também o que teve um anúncio lido cedo demais', $periodos() === [0, 3, 6, 12, 33]);
foreach (['spend' => 20, 'revenue' => 5, 'purchases' => 1, 'leads' => 3] as $coluna => $valor) {
    $db->execute("UPDATE ad_creative_snapshots SET $coluna = ? WHERE ad_id = 'a1' AND snapshot_date = ?", [$valor, $dia(16)]); $clicar();
    vale("... e o que soma mais que a campanha ($coluna)", $periodos() === [0, 3, 6, 16, 33]);
}
$db->execute('DELETE FROM campaign_snapshots WHERE snapshot_date = ?', [$dia(24)]); $clicar();
vale('... e o que não tem o número da campanha para comparar', $periodos() === [0, 3, 6, 24, 33]);
$recomeca(); $clicar(); $gasto(40.3, 15, 30); $clicar(); $antes = $desde(); $gasto(40.6, 30);
$db->execute("UPDATE campaign_snapshots SET revenue = 100.9 WHERE snapshot_date = ?", [$dia(15)]); $db->execute("UPDATE ad_creative_snapshots SET revenue = 100 WHERE ad_id = 'a1' AND snapshot_date = ?", [$dia(15)]); $clicar();
vale('botão: até 1% de diferença, no gasto e no faturamento, o dia bate; acima disso, não', $antes === $dia(7) && $periodos() === [0, 3, 6, 30]);
$recomeca(); $db->execute('UPDATE events SET date_campaign_end = ?', [$dia(20)]); $clicar(); $clicar(); $db->execute('UPDATE events SET date_campaign_end = NULL');
vale('botão: campanha encerrada e já certa, só os três últimos dias dela', $tem('1234', 34, 20) === 15 && $periodos() === [20]);
$recomeca(); $clicar(); $db->execute("INSERT INTO ad_creatives (account_id, ad_id, campaign_id, ad_name) VALUES ('act_1','b1','c2','De outra campanha')");
for ($i = 34; $i >= 0; $i--) $db->execute("INSERT INTO ad_creative_snapshots (ad_id, account_id, snapshot_date, spend, synced_at) VALUES ('b1','act_1',?,40,datetime('now','localtime'))", [$dia($i)]);
$db->execute("DELETE FROM ad_creative_snapshots WHERE ad_id <> 'b1' AND snapshot_date IN (?,?)", [$dia(12), $dia(20)]); $clicar();
vale('botão: os anúncios de outra campanha da mesma conta não escondem os dias que faltam', $tem('1234', 34, 0) === 35 && $periodos() === [0, 3, 6, 12, 20]);

// de onde o clique parte: do primeiro dia que não bate, qualquer que seja o número
$anuncio = function (string $coluna, $valor, int $n) use ($db, $dia) { $db->execute("UPDATE ad_creative_snapshots SET $coluna = ? WHERE ad_id = 'a1' AND snapshot_date = ?", [$valor, $dia($n)]); };
$campanha = function (string $coluna, $valor, int ...$dias) use ($db, $dia) { foreach ($dias as $n) $db->execute("UPDATE campaign_snapshots SET $coluna = ? WHERE snapshot_date = ?", [$valor, $dia($n)]); };
$gravado = function (string $coluna, int $n) use ($db, $dia) { return (float)$db->fetch("SELECT $coluna v FROM ad_creative_snapshots WHERE ad_id = 'a1' AND snapshot_date = ?", [$dia($n)])['v']; };
foreach (['spend' => 20, 'revenue' => 5, 'purchases' => 1] as $coluna => $valor) {
    $recomeca(); $clicar(); $anuncio($coluna, $valor, 30); $clicar(); $voltou = $periodos(); $clicar();
    vale("botão: volta até o dia em que só isto não bate, conserta, e depois só os 7 dias de sempre ($coluna)", $voltou === [0, 3, 6, 30] && $desde() === $dia(7));
}
$recomeca(); $campanha('leads', 2, 30); $combinar(['mais' => [$dia(30) => ['actions' => array_map(function ($t) { return ['action_type' => $t, 'value' => '2']; }, ['lead', 'onsite_web_lead', 'offsite_conversion.fb_pixel_lead'])]]]);
$clicar(); $anuncio('leads', 6, 30); $clicar(); $voltou = [$periodos(), $gravado('leads', 30)]; $clicar();
vale('botão: cadastro contado três vezes há 30 dias, com o gasto certo: um clique conserta', $voltou === [[0, 3, 6, 30], 2.0] && $desde() === $dia(7) && count($pedidos('c1')) === 6);
$recomeca(); $db->execute("UPDATE ad_accounts SET currency = 'USD'"); for ($i = 40; $i >= 0; $i--) $db->execute("INSERT INTO fx_rates (currency, rate_date, rate, source) VALUES ('USD',?,5,'api')", [$dia($i)]);
$gasto(200, ...range(0, 34)); $campanha('purchases', 1, 30); $campanha('revenue', 500, 30); $compra = 'offsite_conversion.fb_pixel_purchase';
$combinar(['mais' => [$dia(30) => ['actions' => [['action_type' => $compra, 'value' => '1']], 'action_values' => [['action_type' => $compra, 'value' => '100']]]]]);
$clicar(); $anuncio('revenue', 100, 30); $clicar(); $voltou = [$periodos(), $gravado('revenue', 30), $gravado('spend', 30)]; $clicar(); $db->execute("UPDATE ad_accounts SET currency = 'BRL'");
vale('botão: faturamento gravado em dólar há 30 dias, com o gasto em real: um clique conserta', $voltou === [[0, 3, 6, 30], 500.0, 50.0] && $desde() === $dia(7));
$recomeca(); $clicar(); $n = [count($pedidos('c1'))]; $campanha('purchases', 1, 12, 18, 24, 30); for ($i = 0; $i < 2; $i++) { $clicar(); $n[] = count($pedidos('c1')); }
vale('botão: cada dia isolado que nunca bate custa dois pedidos por clique, além dos seis de sempre', $n === [24, 14, 14]);
$recomeca(); $clicar(); $db->execute('DELETE FROM ad_creative_snapshots WHERE snapshot_date = ?', [$dia(30)]); $gasto(0, 30); $clicar(); $volta = [$desde()];
foreach (['purchases', 'leads'] as $coluna) { $campanha($coluna, 1, 30); $clicar(); $volta[] = $desde(); $campanha($coluna, 0, 30); $db->execute('DELETE FROM ad_creative_snapshots WHERE snapshot_date = ?', [$dia(30)]); }
vale('botão: dia em que a campanha não teve gasto, compra nem cadastro não faz voltar; com um deles, faz', $volta === [$dia(7), $dia(30), $dia(30)]);
$recomeca(); $rodar(); $anuncio('leads', 6, 30); $passar(4); $rodar();
vale('a coleta agendada não volta por causa deles: só desde 7 dias antes da última', min(array_column($pedidos(), 0)) === $dia(11) && count($pedidos()) === 7 && $gravado('leads', 34) === 6.0);

$combinar(['eco' => '#.#']);
foreach (['ads', 'snapshots', 'assets'] as $fase) {
    $m = $p->api('dona', 'api/sync_creatives.php', ['action' => 'sync_one', 'phase' => $fase, 'event_id' => 1, 'campaign_id' => 'c1', 'account_id' => 'act_1', 'ad_id' => 'a1'])['json']['message'] ?? '';
    vale("botão: a mensagem não repete dados do pedido ($fase)", strpos($m, '***') !== false && strpos($m, 'token') === false);
}

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
