<?php
// Números por anúncio: nenhum dia pode se perder. A Meta simulada age como a real: o "after" vale por posição, então uma segunda página
// pedida com outro período pula linhas sem dar erro; e a lista por anúncio não traz os apagados se eles não forem pedidos. Dados inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $p->semPausas();
$dia = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Exemplo','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start, status) VALUES (1,'Festa Exemplo','act_1',?,?,'active')", [$dia(-10), $dia(40)]);
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1')");
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,'c1','Vendas','OUTCOME_SALES','ACTIVE')");

// 5 anúncios (o a5 foi apagado), cada um com R$ 10, 1 compra de R$ 30 e 2 cadastros por dia, nos últimos 41 dias; páginas de 7 linhas
$meta = <<<'META'
return function ($metodo, $caminho, $q) {
    $c = is_file(__DIR__ . '/combinado.json') ? json_decode(file_get_contents(__DIR__ . '/combinado.json'), true) : [];
    if (strpos($caminho, '/act_2/') !== false) return [200, ['data' => []]];   // segunda conta, sem anúncio no período
    if (preg_match('#/(act_1|c1)/ads$#', $caminho) && !empty($c['lista_cai'])) return [400, ['error' => ['code' => 190, 'message' => 'lista indisponível']]];
    if (preg_match('#/(act_1|c1)/ads$#', $caminho)) return [200, ['data' => array_map(function ($i) { return ['id' => "a$i", 'name' => "Anúncio $i", 'campaign_id' => 'c1', 'creative' => ['id' => "k$i"]]; }, [1, 2, 3, 4])]];
    if (preg_match('#/(a\d)/insights$#', $caminho, $a)) {   // peças: só o a1 é dinâmico
        if (!empty($c['pecas_caem'])) return [400, ['error' => ['code' => 100, 'message' => 'peças recusadas']]];
        return [200, ['data' => $a[1] === 'a1' && strpos(json_encode($q), 'image_asset') !== false
            ? [['image_asset' => ['hash' => 'h1', 'name' => 'Peça 1', 'url' => 'https://exemplo/1.jpg'], 'impressions' => '10', 'clicks' => '1', 'spend' => '4']] : []]];
    }
    if (!preg_match('#/(act_1|c1)/insights$#', $caminho) || ($q['level'] ?? '') !== 'ad') return null;
    $periodo = json_decode($q['time_range'], true);
    if (!empty($c['recusa']) && preg_match('/\b' . $c['recusa'] . '\b/', $q['fields'])) return [400, ['error' => ['code' => 100, 'message' => 'Invalid parameter']]];
    $apagados = strpos($q['filtering'] ?? '', 'DELETED') !== false; $anuncios = $apagados ? ($c['apagados'] ?? [5]) : [1, 2, 3, 4];
    $erro = function ($codigo, $msg) { return [400, ['error' => ['code' => $codigo, 'message' => $msg]]]; };
    if (!empty($c['cai_em']) && $periodo['since'] <= $c['cai_em'] && $c['cai_em'] <= $periodo['until']) return $erro(190, 'queda simulada');
    if (!empty($c['limite']) && !is_file(__DIR__ . '/limite.txt')) { touch(__DIR__ . '/limite.txt'); return $erro($c['limite'], 'muitos pedidos'); }   // só na primeira vez
    if ($apagados && !empty($c['apagados_caem']) && (empty($c['so_depois']) || isset($q['after']))) return $erro($c['apagados_caem'], 'apagados indisponíveis');
    $linhas = [];
    for ($t = strtotime($periodo['until']); $t >= strtotime($periodo['since']); $t = strtotime('-1 day', $t)) {
        if ($t < strtotime('-40 days', strtotime(date('Y-m-d'))) || $t > time()) continue;
        foreach ($anuncios as $i) {
            $l = ['ad_id' => "a$i", 'date_start' => date('Y-m-d', $t), 'impressions' => '100', 'clicks' => '5', 'spend' => '10'];
            if (!empty($c['sem_gasto']) && $i === 3) unset($l['spend']);
            if (strpos($q['fields'], 'ad_name') !== false) $l += ['ad_name' => "Anúncio $i", 'campaign_id' => 'c1'];
            if (strpos($q['fields'], 'reach') !== false) $l['reach'] = '80';
            if (strpos($q['fields'], 'actions') !== false) $l += ['actions' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '1'], ['action_type' => 'lead', 'value' => '2']],
                'action_values' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '30']]];
            $linhas[] = $l;
        }
    }
    $de = (int)substr($q['after'] ?? 'p0', 1);
    if ($de && $de >= count($linhas)) return [400, ['error' => ['code' => 100, 'message' => 'Invalid cursor for this query']]];
    if ($de && !empty($c['cai_na_pagina']) && $de >= $c['cai_na_pagina'] * 7) return [500, ['error' => ['code' => 190, 'message' => 'queda simulada']]];
    $r = ['data' => array_slice($linhas, $de, 7)];
    if (count($linhas) > $de + 7) $r['paging'] = ['cursors' => ['after' => 'p' . ($de + 7)], 'next' => 'https://exemplo'];
    return [200, $r];
};
META;
$combinar = function (array $c = []) use ($p) { file_put_contents($p->pasta . '/combinado.json', json_encode($c)); };
$combinar(); $p->externoCodigo($meta);
$gravado = function () use ($db) {   // dia => [gasto, compras, faturamento, cadastros]
    $o = []; foreach ($db->fetchAll('SELECT snapshot_date d, SUM(spend) s, SUM(purchases) p, SUM(revenue) r, SUM(leads) l FROM ad_creative_snapshots GROUP BY snapshot_date') as $x) $o[$x['d']] = [(float)$x['s'], (int)$x['p'], (float)$x['r'], (int)$x['l']];
    return $o;
};
$certos = function ($de, $ate, $anuncios = 5) use ($gravado, $dia) { $g = $gravado(); $n = 0; for ($i = $de; $i >= $ate; $i--) if (($g[$dia($i)] ?? null) === [10.0 * $anuncios, $anuncios, 30.0 * $anuncios, 2 * $anuncios]) $n++; return $n; };
$rodar = function () use ($p) { return $p->tarefa('cron/sync_creatives.php'); };
$vencer = function ($diasAtras) use ($db) { $db->execute("UPDATE creative_sync_accounts SET last_synced_at = datetime('now','localtime','-$diasAtras days')"); };
$apagar = function ($de, $ate) use ($db, $dia) { $db->execute('DELETE FROM ad_creative_snapshots WHERE snapshot_date BETWEEN ? AND ?', [$dia($de), $dia($ate)]); };
$registro = function () use ($db) { return $db->fetch("SELECT status, message FROM sync_log WHERE sync_type='creatives' ORDER BY id DESC LIMIT 1") ?: ['status' => null, 'message' => '']; };
$emDia = function () use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM creative_sync_accounts WHERE last_synced_at > datetime('now','localtime','-1 day')")['n'] === 1; };

// ── primeira coleta: vários dias e várias páginas ──
$rodar();
vale('conta nova: os 41 dias desde o início da campanha, cada um com os 5 anúncios (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41);
vale('anúncio apagado entra, com nome e campanha', $db->fetch("SELECT campaign_id, ad_name FROM ad_creatives WHERE ad_id='a5'") == ['campaign_id' => 'c1', 'ad_name' => 'Anúncio 5']);
vale('a rodada fica registrada', $registro()['status'] === 'success' && strpos($registro()['message'], '1 conta(s) sincronizada(s), 0 com erro') !== false && $emDia());

// ── rodada seguinte, três dias depois ──
$apagar(3, 0); $vencer(4); $p->externoCodigo($meta); $rodar();
vale('três dias depois: nenhum número do intervalo se perde (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41);
$pedidos = array_map(function ($x) { preg_match('/time_range=(\{.*?\}).*?(?:&after=(\w+))?/', $x, $m); return [$m[1], strpos($x, '&after=') !== false, strpos($x, 'DELETED') !== false]; }, $p->pedidosExternos('/act_1/insights'));
$normais = array_values(array_filter($pedidos, function ($x) { return !$x[2]; }));
vale('começa pelos dias novos e vai até 7 dias antes da última coleta', strpos($normais[0][0] ?? '', '"until":"' . $dia(0) . '"') !== false && strpos(end($normais)[0] ?? '', '"since":"' . $dia(11) . '"') !== false);
$iguais = true; foreach ($normais as $i => $x) if ($x[1] && $x[0] !== $normais[$i - 1][0]) $iguais = false;
vale('a segunda página pede o mesmo período da primeira', count(array_filter($normais, function ($x) { return $x[1]; })) > 3 && $iguais);

// ── mais de 7 dias entre coletas ──
$apagar(14, 0); $vencer(15); $rodar();
vale('15 dias sem coleta: todos voltam (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41);

// ── queda no meio e recuperação ──
$apagar(3, 0); $vencer(4); $combinar(['cai_na_pagina' => 1]); $rodar(); $r = $registro();
vale('queda na segunda página: a conta não fica em dia e o motivo aparece', $r['status'] === 'error' && strpos($r['message'], 'queda simulada') !== false && !$emDia());
$combinar(); $rodar();
vale('na rodada seguinte os dias voltam (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41 && $emDia());
$db->execute('DELETE FROM ad_creative_snapshots WHERE snapshot_date BETWEEN ? AND ?', [$dia(3), $dia(1)]); $vencer(4); $rodar();
vale('dia gravado pelo botão do evento não esconde os anteriores', $certos(40, 0) === 41);

// ── o que é antigo não muda sozinho ──
$db->execute('UPDATE ad_creative_snapshots SET leads = leads * 3 WHERE snapshot_date < ?', [$dia(12)]); $vencer(4); $rodar();
vale('dia antigo só muda pelo comando de recuperação', $certos(40, 13) === 0 && $certos(12, 0) === 13);

// ── a primeira coleta de uma conta para no meio ──
$db->execute('DELETE FROM ad_creative_snapshots'); $db->execute('UPDATE creative_sync_accounts SET last_synced_at = NULL');
$combinar(['cai_em' => $dia(33)]); $rodar(); $parte = [$certos(27, 0), count($gravado()), $emDia()]; $combinar(); $rodar();
vale('os dias novos já entraram, e a rodada seguinte vai até o início da campanha (' . $certos(40, 0) . ' de 41)', $parte === [28, 28, false] && $certos(40, 0) === 41 && $emDia());

// ── a Meta recusa parte do pedido ──
$apagar(3, 0); $vencer(4); $combinar(['apagados_caem' => 190]); $rodar(); $r = $registro();
vale('queda no pedido dos apagados: a conta não fica em dia e o motivo aparece', $r['status'] === 'error' && strpos($r['message'], 'apagados indisponíveis') !== false && !$emDia());
$combinar(); $rodar(); vale('e na rodada seguinte eles voltam (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41 && $emDia());
$vencer(4); $combinar(['apagados' => [5, 6], 'apagados_caem' => 100, 'so_depois' => 1]); $rodar();
vale('recusa só na segunda página dos apagados também é falha', $registro()['status'] === 'error' && !$emDia());
$db->execute("DELETE FROM ad_creative_snapshots WHERE ad_id = 'a6'");
$apagar(3, 0); $vencer(4); $combinar(['limite' => 80004]); $rodar();
vale('limite de uso da conta de anúncios: tenta mais uma vez (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41 && $emDia());
$vencer(4); $combinar(['sem_gasto' => 1]); $rodar(); $r = $registro();
vale('linha sem o gasto: falha em vez de gravar zero (' . $certos(40, 0) . ' de 41)', $certos(40, 0) === 41 && $r['status'] === 'error' && strpos($r['message'], 'linha sem anúncio, gasto ou data') !== false);
$vencer(4); $combinar(['recusa' => 'reach']); $rodar();
vale('sem alcance na resposta, o alcance gravado continua', $certos(40, 0) === 41 && (int)$db->fetch('SELECT MIN(reach) m FROM ad_creative_snapshots')['m'] === 80);
$vencer(4); $combinar(['recusa' => 'actions']); $rodar();
vale('sem compras na resposta, falha em vez de gravar zero', $certos(40, 0) === 41 && $registro()['status'] === 'error');
$apagar(3, 0); $vencer(4); $combinar(['lista_cai' => 1]); $rodar(); $r = $registro();
vale('lista de anúncios fora do ar: os números entram e a falha aparece', $certos(40, 0) === 41 && $r['status'] === 'error' && strpos($r['message'], 'lista indisponível') !== false);
$combinar();

// ── peças (imagens e vídeos): vêm depois dos números de todas as contas ──
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_2','Outra Conta','BRL','ACTIVE')");
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_2')");
$db->execute('DELETE FROM ad_creative_assets'); $vencer(4); $p->externoCodigo($meta); $rodar();
$pedidos = $p->pedidosExternos('/insights'); $numeros = preg_grep('#/act_[12]/insights#', $pedidos); $pecas = preg_grep('#/a\d/insights#', $pedidos);
vale('as peças só são pedidas depois dos números das duas contas', preg_grep('#/act_1/#', $numeros) && preg_grep('#/act_2/#', $numeros) && $pecas && max(array_keys($numeros)) < min(array_keys($pecas)));
$db->execute("DELETE FROM event_accounts WHERE account_id='act_2'"); $db->execute("DELETE FROM creative_sync_accounts WHERE account_id='act_2'");
vale('a tarefa traz as peças dos anúncios', $db->fetchAll('SELECT ad_id, asset_id FROM ad_creative_assets') == [['ad_id' => 'a1', 'asset_id' => 'h1']]);
$vencer(4); $combinar(['pecas_caem' => 1]); $rodar(); $r = $registro();
vale('peças recusadas aparecem no registro, e a conta continua em dia', $r['status'] === 'partial' && strpos($r['message'], 'peças recusadas') !== false && $emDia());
$combinar();

// ── pelo botão do evento, por campanha ──
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$pedir = function (array $mais = []) use ($p) { return $p->api('dona', 'api/sync_creatives.php', ['action' => 'sync_one', 'phase' => 'snapshots', 'event_id' => 1, 'campaign_id' => 'c1', 'account_id' => 'act_1'] + $mais)['json']; };
$tela = function () use ($pedir) { $r = $pedir(); for ($n = 0; !empty($r['success']) && !empty($r['has_more']) && $n < 200; $n++) $r = $pedir(['cursor' => $r['next_cursor']]); return $r; };
$db->execute('DELETE FROM ad_creative_snapshots'); $r = $tela();
vale('botão, sem nada gravado: campanha inteira (' . $certos(40, 0) . ' de 41)', !empty($r['success']) && $certos(40, 0) === 41);
$apagar(3, 0); $p->externoCodigo($meta); $tela(); $pedidos = $p->pedidosExternos('/c1/insights');
vale('botão, com dados: até 7 dias antes do último gravado, sem perder nada', $certos(40, 0) === 41 && strpos(end($pedidos), '"since":"' . $dia(11) . '"') !== false);
$r = $pedir(['cursor' => 'JANELA:' . $dia(3) . '|abc']);
vale('cursor do formato antigo é recusado com aviso', empty($r['success']) && strpos($r['message'] ?? '', 'Inicie uma nova sincronização') !== false);
$db->execute("UPDATE events SET status='finished', date_event=?, date_campaign_end=? WHERE id=1", [$dia(15), $dia(16)]); $apagar(20, 16); $p->externoCodigo($meta); $tela();
vale('botão num evento encerrado: começa pelo fim da campanha', $certos(40, 16) === 25 && strpos($p->pedidosExternos('/c1/insights')[0], '"until":"' . $dia(16) . '"') !== false);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
