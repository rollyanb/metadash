<?php
// includes/local_report_extra.php — blocos extras do relatório mensal: coleta, leitura e páginas do PDF.
// Só o que a Meta devolve; o que falhar ou não vier simplesmente não aparece. Nada é estimado.
require_once __DIR__ . '/local_report_sync.php';

const LR_SEXO = ['female' => 'Mulheres', 'male' => 'Homens', 'unknown' => 'Não informado'];
const LR_PLATAFORMA = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'messenger' => 'Messenger', 'audience_network' => 'Sites e apps parceiros', 'threads' => 'Threads'];
const LR_POSICAO = ['feed' => 'feed', 'instagram_stories' => 'stories', 'facebook_stories' => 'stories', 'instagram_reels' => 'reels',
    'facebook_reels' => 'reels', 'instagram_explore' => 'explorar', 'marketplace' => 'marketplace', 'instagram_search' => 'busca', 'search' => 'busca'];
const LR_APARELHO = ['android_smartphone' => 'Celular Android', 'iphone' => 'iPhone', 'ipad' => 'iPad', 'android_tablet' => 'Tablet Android', 'desktop' => 'Computador'];
const LR_OBJETIVO = ['OUTCOME_ENGAGEMENT' => 'Gerar conversas e interações', 'OUTCOME_AWARENESS' => 'Mostrar a marca a mais gente',
    'OUTCOME_TRAFFIC' => 'Levar pessoas ao perfil ou site', 'OUTCOME_LEADS' => 'Captar contatos', 'OUTCOME_SALES' => 'Vender', 'MESSAGES' => 'Gerar conversas',
    'LINK_CLICKS' => 'Levar pessoas ao perfil ou site', 'POST_ENGAGEMENT' => 'Gerar interações', 'REACH' => 'Mostrar a marca a mais gente'];

function lrTemExtra($db): bool {
    try { $db->fetchAll('SELECT 1 FROM local_month_extra LIMIT 1'); return true; } catch (Throwable $e) { return false; }
}

/**
 * Coleta os extras de uma conta num mês (dia 1 até $ate). Cada pedido é isolado: o que falhar fica fora.
 * $paraBRL(valor, data) devolve o valor em reais, ou [valor, cotaçãoReal], como na coleta diária. Não grava nada se nenhum pedido respondeu.
 */
function lrColetarExtra($db, callable $get, callable $paraBRL, string $base, string $token, string $conta, string $mes, string $ate, array &$erros = []): bool {
    $periodo = json_encode(['since' => "$mes-01", 'until' => $ate]);
    $pede = function (string $nome, string $caminho, array $q) use ($get, $base, $token, &$erros) {
        try { return lrPaginas($get, $base . '/' . $caminho . '?' . http_build_query($q + ['access_token' => $token])); }
        catch (Throwable $e) { $erros[] = "$nome: " . lrSemToken($e->getMessage()); return null; }
    };
    $ins = function (string $nome, array $q) use ($pede, $conta, $periodo) {
        return $pede($nome, "$conta/insights", $q + ['time_range' => $periodo, 'limit' => 300, 'use_unified_attribution_setting' => 'true']);
    };
    $conv = function (array $r) { return lrAcao($r['actions'] ?? [], ['onsite_conversion.messaging_conversation_started_7d']); };
    $d = [];

    $r = $ins('geral', ['level' => 'account', 'fields' => 'spend,reach,impressions,inline_link_clicks,actions,video_play_actions,video_p25_watched_actions,video_p50_watched_actions,video_p75_watched_actions,video_p100_watched_actions,video_thruplay_watched_actions']);
    if ($r) {
        $g = $r[0]; $a = $g['actions'] ?? [];
        $video = function ($c) use ($g) { return isset($g[$c]) ? lrAcao($g[$c], ['video_view']) : null; };
        $d['geral'] = ['alcance' => (int)($g['reach'] ?? 0), 'impressoes' => (int)($g['impressions'] ?? 0),
            'cliques_link' => isset($g['inline_link_clicks']) ? (int)$g['inline_link_clicks'] : null,
            'reacoes' => lrAcao($a, ['post_reaction']), 'comentarios' => lrAcao($a, ['comment']), 'envios' => lrAcao($a, ['post']),
            'salvos' => lrAcao($a, ['onsite_conversion.post_save']), 'curtidas_pagina' => lrAcao($a, ['like']),
            'video' => ['tocou' => $video('video_play_actions'), 'p25' => $video('video_p25_watched_actions'), 'p50' => $video('video_p50_watched_actions'),
                        'p75' => $video('video_p75_watched_actions'), 'p100' => $video('video_p100_watched_actions')]];
    }
    foreach (['publico' => 'age,gender', 'posicao' => 'publisher_platform,platform_position', 'aparelho' => 'impression_device', 'estado' => 'region'] as $nome => $quebra) {
        $r = $ins($nome, ['level' => 'account', 'breakdowns' => $quebra, 'fields' => 'spend,impressions,actions']);
        if ($r === null) continue;
        foreach ($r as $l) $d[$nome][] = ['k' => array_values(array_map(function ($c) use ($l) { return (string)($l[$c] ?? ''); }, explode(',', $quebra))),
            'impressoes' => (int)($l['impressions'] ?? 0), 'conversas' => $conv($l)];
    }
    // Objetivos: só o que teve gasto no período. Nome de campanha é interno e não é guardado.
    $r = $ins('campanhas', ['level' => 'campaign', 'time_increment' => 1, 'fields' => 'campaign_id,objective,spend,actions']);
    if ($r !== null) {
        $obj = []; $semCotacao = false;
        foreach ($r as $l) {
            if ((float)($l['spend'] ?? 0) <= 0) continue;
            $v = $paraBRL((float)$l['spend'], (string)($l['date_start'] ?? $ate));
            list($valor, $real) = is_array($v) ? $v : [$v, true];
            if (!$real) $semCotacao = true;
            $k = (string)($l['objective'] ?? '');
            if (!isset($obj[$k])) $obj[$k] = ['objetivo' => $k, 'gasto' => 0.0, 'conversas' => 0];
            $obj[$k]['gasto'] += $valor; $obj[$k]['conversas'] += $conv($l);
        }
        // Sem cotação real em algum dia, o objetivo aparece sem valor em reais.
        foreach ($obj as $o) $d['campanhas'][] = ['gasto' => $semCotacao ? null : round($o['gasto'], 2)] + $o;
    }
    // Público pedido no anúncio (configuração), só dos conjuntos que rodaram no período.
    $rodou = $ins('conjuntos', ['level' => 'adset', 'fields' => 'adset_id']);
    $ids = $rodou ? array_values(array_unique(array_column($rodou, 'adset_id'))) : [];
    $cidades = []; $pontos = []; $outroLocal = false; $min = null; $max = null;
    foreach (array_chunk($ids, 50) as $lote) {
        $r = $get($base . '/?' . http_build_query(['ids' => implode(',', $lote), 'fields' => 'targeting', 'access_token' => $token]));
        if (!is_array($r) || isset($r['error'])) { $erros[] = 'público pedido: sem resposta'; $cidades = []; $pontos = []; $min = null; break; }
        foreach ($r as $s) {
            $t = $s['targeting'] ?? [];
            $geo = $t['geo_locations'] ?? [];
            foreach (['regions', 'zips', 'countries', 'geo_markets', 'places', 'neighborhoods', 'subcities'] as $tipo) if (!empty($geo[$tipo])) $outroLocal = true;
            foreach ($geo['custom_locations'] ?? [] as $c) {
                if (empty($c['radius'])) { $outroLocal = true; continue; }
                $raio = (int)$c['radius'] . (($c['distance_unit'] ?? 'kilometer') === 'mile' ? ' milhas' : ' km');
                $pontos[$raio . ($c['latitude'] ?? '') . ($c['longitude'] ?? '')] = $raio;     // coordenada não é guardada
            }
            foreach ($geo['cities'] ?? [] as $c)
                $cidades[$c['name'] . '|' . ($c['region'] ?? '')] = ['nome' => (string)$c['name'], 'estado' => (string)($c['region'] ?? ''),
                    'raio' => isset($c['radius']) && ($c['distance_unit'] ?? 'kilometer') === 'kilometer' ? (int)$c['radius'] : null];
            if (isset($t['age_min'])) $min = $min === null ? (int)$t['age_min'] : min($min, (int)$t['age_min']);
            if (isset($t['age_max'])) $max = $max === null ? (int)$t['age_max'] : max($max, (int)$t['age_max']);
        }
    }
    // Lista pela metade pareceria completa: com outro tipo de local configurado, não mostra nenhum.
    if (!$outroLocal) {
        if ($cidades) $d['cidades'] = array_values($cidades);
        if ($pontos) $d['pontos'] = array_values($pontos);
    }
    if ($min !== null && $max !== null) $d['idade_pedida'] = [$min, $max];

    if (!$d) return false;
    $db->execute('DELETE FROM local_month_extra WHERE account_id=? AND month=?', [$conta, $mes]);
    $db->execute('INSERT INTO local_month_extra (account_id,month,ate,dados,synced_at) VALUES (?,?,?,?,?)',
        [$conta, $mes, $ate, json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]);
    return true;
}

/**
 * Extras de um mês para o PDF. Só entra quando todas as contas foram coletadas até o mesmo dia do relatório ($ate),
 * senão os números das páginas não fechariam entre si. Alcance só com uma conta.
 */
function lrLerExtra($db, array $contas, string $mes, string $ate): ?array {
    if (!$contas || !lrTemExtra($db)) return null;
    $todos = [];
    foreach ($contas as $c) {
        $r = $db->fetchAll('SELECT ate, dados FROM local_month_extra WHERE account_id=? AND month=?', [$c, $mes]);
        if (!$r || substr($r[0]['ate'], 0, 10) !== $ate || !is_array($j = json_decode($r[0]['dados'], true))) return null;
        $todos[] = $j;
    }
    // Um bloco só vale se veio de todas as contas.
    $tem = function ($k) use ($todos) { return count(array_filter($todos, function ($t) use ($k) { return isset($t[$k]); })) === count($todos); };
    $out = [];
    if ($tem('geral')) {
        $g = $todos[0]['geral'];
        foreach (array_slice($todos, 1) as $t) {
            foreach ($t['geral'] as $k => $v) if ($k !== 'video') $g[$k] = $g[$k] === null || $v === null ? null : $g[$k] + $v;
            foreach ($t['geral']['video'] as $k => $v) $g['video'][$k] = $g['video'][$k] === null || $v === null ? null : $g['video'][$k] + $v;
        }
        if (count($todos) > 1) $g['alcance'] = 0;
        $out['geral'] = $g;
    }
    $soma = function (string $bloco, callable $rotulo) use ($todos) {
        $r = [];
        foreach ($todos as $t) foreach ($t[$bloco] ?? [] as $l) {
            $k = $rotulo($l);
            if (!isset($r[$k])) $r[$k] = ['nome' => $k, 'conversas' => 0, 'impressoes' => 0, 'gasto' => 0.0];
            $r[$k]['conversas'] += $l['conversas'];
            $r[$k]['gasto'] = $r[$k]['gasto'] === null || (array_key_exists('gasto', $l) && $l['gasto'] === null) ? null : $r[$k]['gasto'] + ($l['gasto'] ?? 0); $r[$k]['impressoes'] += $l['impressoes'] ?? 0;
        }
        return array_values($r);
    };
    $ordena = function (array $l) { usort($l, function ($a, $b) { return [$b['conversas'], $b['impressoes']] <=> [$a['conversas'], $a['impressoes']]; }); return $l; };
    if ($tem('publico')) {
        $idade = $soma('publico', function ($l) { return $l['k'][0]; });
        usort($idade, function ($a, $b) { return strcmp($a['nome'], $b['nome']); });
        $out['idade'] = $idade;
        $out['sexo'] = $ordena($soma('publico', function ($l) { return LR_SEXO[$l['k'][1]] ?? 'Não informado'; }));
    }
    if ($tem('posicao')) $out['posicao'] = array_slice($ordena($soma('posicao', function ($l) {
        return (LR_PLATAFORMA[$l['k'][0]] ?? 'Outros') . ' · ' . (LR_POSICAO[$l['k'][1]] ?? 'outros formatos');
    })), 0, 7);
    if ($tem('aparelho')) $out['aparelho'] = array_slice($ordena($soma('aparelho', function ($l) { return LR_APARELHO[$l['k'][0]] ?? 'Outros'; })), 0, 5);
    if ($tem('estado')) $out['estado'] = array_slice($ordena($soma('estado', function ($l) { return $l['k'][0] === 'Unknown' || $l['k'][0] === '' ? 'Não informado' : $l['k'][0]; })), 0, 4);
    if ($tem('campanhas')) {
        $c = $soma('campanhas', function ($l) { return LR_OBJETIVO[$l['objetivo']] ?? 'Outros objetivos'; });
        usort($c, function ($a, $b) { return $b['gasto'] <=> $a['gasto']; });
        $out['objetivos'] = $c;
    }
    $cid = []; $idades = []; $pontos = [];
    foreach ($todos as $t) {
        foreach ($t['cidades'] ?? [] as $c) $cid[$c['nome'] . '|' . $c['estado']] = $c;
        foreach ($t['pontos'] ?? [] as $r) $pontos[] = $r;
        if (isset($t['idade_pedida'])) $idades[] = $t['idade_pedida'];
    }
    if ($cid) $out['cidades'] = array_values($cid);
    if ($pontos) $out['pontos'] = array_values(array_unique($pontos));
    if ($idades) $out['idade_pedida'] = [min(array_column($idades, 0)), max(array_column($idades, 1))];
    return array_filter($out) ?: null;
}

/** Os blocos de cada página nova, só os que têm número. Página sem bloco não existe. */
function lrPaginasExtra(?array $x): array {
    if (!$x) return [];
    $comConversa = function ($l) { return array_sum(array_column((array)$l, 'conversas')) > 0; };
    $quem = [];
    if ($comConversa($x['idade'] ?? [])) $quem[] = ['barras', 'Idade de quem chamou', 'Conversas iniciadas por faixa de idade.', array_map(function ($l) { return [$l['nome'] === 'Unknown' || $l['nome'] === 'unknown' ? 'Não informada' : $l['nome'] . ' anos', $l['conversas']]; }, $x['idade'])];
    if ($comConversa($x['sexo'] ?? [])) $quem[] = ['barras', 'Mulheres e homens', 'Conversas iniciadas, como a Meta identifica cada perfil.', array_map(function ($l) { return [$l['nome'], $l['conversas']]; }, $x['sexo'])];
    if ($comConversa($x['posicao'] ?? [])) $quem[] = ['barras', 'Onde o anúncio estava quando chamaram', 'Feed é a linha do tempo; stories e reels são as telas em pé.', array_map(function ($l) { return [$l['nome'], $l['conversas']]; }, $x['posicao'])];
    if ($comConversa($x['aparelho'] ?? [])) $quem[] = ['barras', 'Aparelho usado', 'Conversas por tipo de aparelho.', array_map(function ($l) { return [$l['nome'], $l['conversas']]; }, $x['aparelho'])];

    $visto = []; $g = $x['geral'] ?? null;
    if ($g) {
        // Pessoas alcançadas, interações e seguidores já estão na página 2 (outra consulta): aqui não se repetem.
        $n = [];
        if ($g['impressoes'] > 0) $n[] = [lrInt($g['impressoes']), 'vezes o anúncio apareceu'];
        if ($g['alcance'] > 0 && $g['impressoes'] > 0) $n[] = [number_format($g['impressoes'] / $g['alcance'], 1, ',', '.'), 'vezes por pessoa, em média'];
        foreach (['cliques_link' => 'cliques no link', 'curtidas_pagina' => 'curtiram a página'] as $k => $r) if (($g[$k] ?? 0) > 0) $n[] = [lrInt($g[$k]), $r];
        if ($n) $visto[] = ['numeros', 'Quanto o seu anúncio apareceu', 'Ver o nome várias vezes ajuda a lembrar na hora de comprar.', $n];
        $v = [];
        foreach (['tocou' => 'Começaram a ver', 'p25' => 'Viram um quarto', 'p50' => 'Viram a metade', 'p75' => 'Viram três quartos', 'p100' => 'Viram até o fim'] as $k => $r)
            if (($g['video'][$k] ?? 0) > 0) $v[] = [$r, $g['video'][$k]];
        if (count($v) > 1) $visto[] = ['barras', 'Até onde assistiram os vídeos', 'Quanto mais gente chega ao fim, mais o vídeo prendeu a atenção.', $v];
    }

    $onde = [];
    if (!empty($x['objetivos'])) $onde[] = ['linhas', 'O que pedimos ao anúncio', 'Cada objetivo faz a Meta procurar um tipo de pessoa.',
        array_map(function ($l) { return [$l['nome'], implode(' · ', array_filter([$l['gasto'] !== null ? lrReais($l['gasto']) : '', $l['conversas'] > 0 ? lrInt($l['conversas']) . ($l['conversas'] == 1 ? ' conversa' : ' conversas') : '']))]; }, $x['objetivos'])];
    if (!empty($x['cidades']) || !empty($x['pontos']) || !empty($x['idade_pedida'])) {
        $l = [];
        foreach (array_slice($x['cidades'] ?? [], 0, 6) as $c) $l[] = [$c['nome'] . ($c['estado'] !== '' ? ' · ' . $c['estado'] : ''), $c['raio'] ? 'raio de ' . $c['raio'] . ' km' : 'cidade'];
        foreach (array_slice($x['pontos'] ?? [], 0, 3) as $r) $l[] = ['Em volta de um endereço', 'raio de ' . $r];
        if (!empty($x['idade_pedida'])) $l[] = ['Idade sugerida', $x['idade_pedida'][0] . ' a ' . $x['idade_pedida'][1] . ($x['idade_pedida'][1] >= 65 ? ' anos ou mais' : ' anos')];
        $onde[] = ['linhas', 'Para onde pedimos para mostrar', 'É a configuração do anúncio, não a cidade de quem viu. A Meta pode ir um pouco além.', $l];
    }
    $totalImp = array_sum(array_column($x['estado'] ?? [], 'impressoes'));
    if ($totalImp > 0) $onde[] = ['linhas', 'Em que estado apareceu', 'A Meta informa só o estado, sem dizer quantas conversas vieram de cada um.',
        array_map(function ($l) { return [$l['nome'], lrInt($l['impressoes']) . ' vezes']; }, $x['estado'])];

    return array_filter(['Quem chamou' => $quem, 'Quanto foi visto' => $visto, 'O que foi anunciado' => $onde]);
}

/** Desenha as páginas novas no mesmo estilo das duas primeiras. */
function lrDesenharExtra(LocalReportPdf $pdf, array $paginas, string $cabecalho): void {
    $A = LocalReportPdf::AZUL; $T = LocalReportPdf::TINTA; $C = LocalReportPdf::CINZA; $F = LocalReportPdf::FUNDO;
    foreach ($paginas as $titulo => $blocos) {
        $y = 0;
        $nova = function (string $t) use ($pdf, $cabecalho, $A, $T, $C, &$y) {
            $pdf->AddPage();
            $pdf->marca(13, 12, $A, '#FFFFFF', $T);
            $pdf->fit(97, 17, 100, $cabecalho, '', 9, $C, 'R');
            $pdf->rule(13, 23, 184, LocalReportPdf::LINHA);
            $pdf->at(13, 37.5, $t, 'bold', 21, $T);
            $y = 45;
        };
        $nova($titulo);
        foreach ($blocos as $b) {
            list($tipo, $nome, $leigo, $itens) = $b;
            $alt = $tipo === 'numeros' ? 20 + 19 * (int)ceil(count($itens) / 3) : 21 + count($itens) * 7.6;
            if ($y + $alt > 280) $nova($titulo . ' (continuação)');
            $pdf->box(13, $y, 184, $alt, 5, $F);
            $pdf->at(19, $y + 9, $nome, 'bold', 12, $T);
            $pdf->at(19, $y + 15, $leigo, '', 8.5, $C);
            if ($tipo === 'barras') {
                $max = max(1, max(array_column($itens, 1)));
                foreach ($itens as $i => $it) {
                    $yy = $y + 23 + $i * 7.6;
                    $pdf->at(19, $yy, lrCorta($it[0], 38), '', 9.5, $T);
                    if ($it[1] > 0) $pdf->box(85, $yy - 3.2, max(1.5, 88 * $it[1] / $max), 4, 1, $A);
                    $pdf->at(174, $yy, lrInt($it[1]), 'bold', 9.5, $T, 'R', 17);
                }
            } elseif ($tipo === 'linhas') {
                foreach ($itens as $i => $it) {
                    $yy = $y + 23 + $i * 7.6;
                    $pdf->at(19, $yy, lrCorta($it[0], 52), '', 9.5, $T);
                    $pdf->at(121, $yy, $it[1], 'bold', 9.5, $T, 'R', 70);
                }
            } else {
                foreach ($itens as $i => $it) {
                    $x = 19 + ($i % 3) * 60; $yy = $y + 27 + intdiv($i, 3) * 19;
                    $pdf->at($x, $yy, $it[0], 'bold', 18, $T);
                    $pdf->at($x, $yy + 6, $it[1], '', 8.5, $C);
                }
            }
            $y += $alt + 5;
        }
    }
}
