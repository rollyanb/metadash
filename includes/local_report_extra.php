<?php
// includes/local_report_extra.php — blocos extras do relatório mensal: coleta, leitura e páginas do PDF.
// Só o que a Meta devolve; o que falhar ou não vier simplesmente não aparece. Nada é estimado.
require_once __DIR__ . '/local_report_sync.php';

const LR_SEXO = ['female' => 'Mulheres', 'male' => 'Homens', 'unknown' => 'Não informado'];
const LR_MOSTRAR_GASTO = true;     // gasto por campanha: aguarda o dono; false esconde
const LR_MIN_QUEBRA = 10;           // abaixo disso não separa por idade, sexo, lugar ou aparelho
// objetivo => [para quê, nome genérico]; nome de campanha é interno e nunca aparece
const LR_OBJETIVO = ['OUTCOME_ENGAGEMENT' => ['Para gerar conversas e interações', 'Campanha de conversas'], 'MESSAGES' => ['Para chamar conversa', 'Campanha de conversas'],
    'OUTCOME_AWARENESS' => ['Para ficar conhecido', 'Campanha de alcance'], 'REACH' => ['Para ficar conhecido', 'Campanha de alcance'],
    'OUTCOME_TRAFFIC' => ['Para visitar o perfil ou site', 'Campanha de visitas'], 'LINK_CLICKS' => ['Para visitar o perfil ou site', 'Campanha de visitas'],
    'OUTCOME_LEADS' => ['Para captar contatos', 'Campanha de contatos'], 'OUTCOME_SALES' => ['Para vender', 'Campanha de vendas'],
    'POST_ENGAGEMENT' => ['Para gerar interações', 'Campanha de interações']];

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
            'engajamento' => lrAcao($a, ['post_engagement']), 'thruplay' => isset($g['video_thruplay_watched_actions']) ? lrAcao($g['video_thruplay_watched_actions'], ['video_view']) : null,
            // Profundidade da conversa: só existe se a Meta devolver (não confirmado no painel).
            'msg2' => lrAcao($a, ['onsite_conversion.messaging_user_depth_2_message_send']), 'msg3' => lrAcao($a, ['onsite_conversion.messaging_user_depth_3_message_send']),
            'msg5' => lrAcao($a, ['onsite_conversion.messaging_user_depth_5_message_send']),
            'video' => ['tocou' => $video('video_play_actions'), 'p25' => $video('video_p25_watched_actions'), 'p50' => $video('video_p50_watched_actions'),
                        'p75' => $video('video_p75_watched_actions'), 'p100' => $video('video_p100_watched_actions')]];
    }
    foreach (['publico' => 'age,gender', 'posicao' => 'publisher_platform,platform_position', 'aparelho' => 'impression_device', 'horario' => 'hourly_stats_aggregated_by_advertiser_time_zone'] as $nome => $quebra) {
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
    $cidades = []; $pontos = []; $outroLocal = false; $min = null; $max = null; $sexos = []; $sugerido = false;
    foreach (array_chunk($ids, 50) as $lote) {
        $r = $get($base . '/?' . http_build_query(['ids' => implode(',', $lote), 'fields' => 'targeting', 'access_token' => $token]));
        if (!is_array($r) || isset($r['error'])) { $erros[] = 'público pedido: sem resposta'; $cidades = []; $pontos = []; $min = null; break; }
        foreach ($r as $s) {
            $t = $s['targeting'] ?? [];
            $sexos[implode(',', (array)($t['genders'] ?? [])) ?: '0'] = true;
            if (!empty($t['targeting_automation']['advantage_audience'])) $sugerido = true;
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
    if ($sexos) $d['publico_pedido'] = ['sexo' => count($sexos) === 1 ? (['1' => 'Homens', '2' => 'Mulheres'][key($sexos)] ?? 'Todos') : 'Todos', 'sugerido' => $sugerido];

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
    // Quebras: linhas cruas, agrupadas na hora de montar as páginas.
    foreach (['publico', 'posicao', 'aparelho', 'horario', 'campanhas'] as $k)
        if ($tem($k)) foreach ($todos as $t) foreach ($t[$k] ?? [] as $l) $out[$k][] = $l;
    $cid = []; $idades = []; $pontos = []; $sexos = []; $sug = false;
    foreach ($todos as $t) {
        foreach ($t['cidades'] ?? [] as $c) $cid[$c['nome'] . '|' . $c['estado']] = $c;
        foreach ($t['pontos'] ?? [] as $r) $pontos[] = $r;
        if (isset($t['idade_pedida'])) $idades[] = $t['idade_pedida'];
        if (isset($t['publico_pedido'])) { $sexos[$t['publico_pedido']['sexo']] = true; $sug = $sug || $t['publico_pedido']['sugerido']; }
    }
    if ($cid) $out['cidades'] = array_values($cid);
    if ($pontos) $out['pontos'] = array_values(array_unique($pontos));
    if ($idades) $out['idade_pedida'] = [min(array_column($idades, 0)), max(array_column($idades, 1))];
    if ($sexos) $out['publico_pedido'] = ['sexo' => count($sexos) === 1 ? key($sexos) : 'Todos', 'sugerido' => $sug];
    return array_filter($out) ?: null;
}

/** Até 6 meses até o do relatório, só os que têm dado. Custo por conversa: só anúncios de conversa. */
function lrHistorico($db, array $contas, string $mes, string $ate, bool $parcial): array {
    if (!$contas) return [];
    $ph = implode(',', array_fill(0, count($contas), '?'));
    $de = date('Y-m-01', strtotime("$mes-01 -5 months"));
    $m = [];
    foreach ($db->fetchAll("SELECT d.snapshot_date, d.spend, d.fx_ok, d.conversations, a.conv_goal FROM local_ad_daily d
        LEFT JOIN local_ads a ON a.account_id=d.account_id AND a.ad_id=d.ad_id WHERE d.account_id IN ($ph) AND d.snapshot_date BETWEEN ? AND ?",
        array_merge($contas, [$de, $ate])) as $l) {
        $k = substr($l['snapshot_date'], 0, 7);
        if (!isset($m[$k])) $m[$k] = ['mes' => $k, 'conversas' => 0, 'gasto' => 0.0, 'cc' => 0, 'fx' => true, 'parcial' => $parcial && $k === $mes];
        $m[$k]['conversas'] += $l['conversations'];
        if (!$l['fx_ok']) $m[$k]['fx'] = false;
        if (!empty($l['conv_goal'])) { $m[$k]['gasto'] += $l['spend']; $m[$k]['cc'] += $l['conversations']; }
    }
    ksort($m);
    return array_values(array_map(function ($x) { $x['custo'] = $x['fx'] && $x['cc'] > 0 ? round($x['gasto'] / $x['cc'], 2) : null; return $x; }, $m));
}

/** Barras de uma quebra: soma por rótulo e fecha com o total das conversas. Passou do total = bloco não sai. */
function lrQuebra(array $linhas, callable $rotulo, array $ordem, string $resto, int $total, bool $comZero = false): array {
    $s = array_fill_keys($ordem, 0);
    foreach ($linhas as $l) { $k = $rotulo($l); if (!isset($s[$k])) $k = $resto; $s[$k] = ($s[$k] ?? 0) + $l['conversas']; }
    $soma = array_sum($s);
    if (!$linhas || $soma > $total || $soma === 0) return [];
    if ($soma < $total) $s[$resto] = ($s[$resto] ?? 0) + $total - $soma;
    $out = [];
    foreach ($s as $k => $v) if ($v > 0 || ($comZero && in_array($k, $ordem, true))) $out[] = [(string)$k, $v];
    return $out;
}

/**
 * Páginas novas: título => [subtítulo, elementos]. Elemento sem número não existe e página sem elemento não sai.
 * Cada elemento: ['tipo' => quadro|numeros|barras|campanhas|colunas, ...].
 */
function lrPaginasExtra(array $d): array {
    $x = $d['extra'] ?? null; $pags = [];
    $total = (int)$d['conversas'];

    // quem conversou
    if ($x && $total >= LR_MIN_QUEBRA) {
        $q = [];
        $idade = lrQuebra($x['publico'] ?? [], function ($l) { $i = $l['k'][0]; if ($i === '55-64' || $i === '65+') return '55 anos ou mais';
            return preg_match('/^(\d+)-(\d+)$/', $i, $m) ? $m[1] . ' a ' . $m[2] . ' anos' : 'Não informado'; },
            ['18 a 24 anos', '25 a 34 anos', '35 a 44 anos', '45 a 54 anos', '55 anos ou mais'], 'Não informado', $total);
        $sexo = lrQuebra($x['publico'] ?? [], function ($l) { return ['female' => 'Mulheres', 'male' => 'Homens'][$l['k'][1]] ?? 'Não informado'; },
            ['Mulheres', 'Homens'], 'Não informado', $total);
        $lugar = lrQuebra($x['posicao'] ?? [], function ($l) {
            $p = ['instagram instagram_stories' => 'Instagram · Stories', 'instagram instagram_reels' => 'Instagram · Reels', 'instagram feed' => 'Instagram · Feed', 'facebook feed' => 'Facebook · Feed'];
            return $p[$l['k'][0] . ' ' . $l['k'][1]] ?? 'Outros lugares'; }, ['Instagram · Stories', 'Instagram · Reels', 'Instagram · Feed', 'Facebook · Feed'], 'Outros lugares', $total);
        usort($lugar, function ($a, $b) { return [$a[0] === 'Outros lugares', -$a[1]] <=> [$b[0] === 'Outros lugares', -$b[1]]; });
        $ap = lrQuebra($x['aparelho'] ?? [], function ($l) { $k = $l['k'][0];
            return $k === 'android_smartphone' ? 'Celular Android' : ($k === 'iphone' ? 'iPhone' : (in_array($k, ['desktop', 'ipad', 'android_tablet'], true) ? 'Computador e tablet' : 'Não informado')); },
            ['Celular Android', 'iPhone', 'Computador e tablet'], 'Não informado', $total);
        $hora = lrQuebra($x['horario'] ?? [], function ($l) { $h = (int)substr($l['k'][0], 0, 2);
            return ['Madrugada (0h às 6h)', 'Manhã (6h às 12h)', 'Tarde (12h às 18h)', 'Noite (18h às 24h)'][intdiv(min(23, $h), 6)]; },
            ['Madrugada (0h às 6h)', 'Manhã (6h às 12h)', 'Tarde (12h às 18h)', 'Noite (18h às 24h)'], 'Não informado', $total, true);
        foreach ([['Idade', 'Faixa de idade de quem chamou.', $idade], ['Sexo', 'Como está no cadastro da pessoa na Meta.', $sexo],
                  ['Onde o anúncio apareceu', 'O lugar do aplicativo em que a pessoa viu.', $lugar], ['Aparelho', 'Onde a pessoa estava olhando.', $ap],
                  ['Em que horário chamaram', 'Ajuda a saber quando ter alguém para responder.', $hora]] as $b)
            if ($b[2]) $q[] = ['tipo' => 'quadro', 'nome' => $b[0], 'leigo' => $b[1], 'itens' => $b[2]];
        if ($q) $pags['Quem conversou e onde viu'] = ['Os ' . lrInt($total) . ' que começaram uma conversa pelo anúncio, separados de várias formas.', $q];
    }

    // do anúncio até a conversa
    $gasto = null;                                    // total das campanhas em reais, só se fechar com "Você investiu"
    if (!empty($x['campanhas']) && $d['investido'] > 0) {
        $v = array_column($x['campanhas'], 'gasto');
        if (!in_array(null, $v, true) && abs(array_sum($v) - $d['investido']) <= 0.5) $gasto = array_sum($v);
    }
    if ($g = $x['geral'] ?? null) {
        $el = []; $n = [];
        $alc = $d['alcance'] ?? ($g['alcance'] ?: null);
        if ($alc) $n[] = [lrInt($alc), 'pessoas viram', 'cada pessoa conta uma vez'];
        if ($g['impressoes'] > 0) $n[] = [lrInt($g['impressoes']), 'vezes na tela', 'o total de aparições'];
        if ($alc && $g['impressoes'] > 0) $n[] = [number_format($g['impressoes'] / $alc, 1, ',', '.'), 'vezes por pessoa', 'em média, quantas vezes cada uma viu'];
        if (($g['cliques_link'] ?? 0) > 0) $n[] = [lrInt($g['cliques_link']), 'toques no link', 'para abrir a conversa ou o perfil'];
        if ($n) $el[] = ['tipo' => 'numeros', 'itens' => $n];
        $n = [];
        if ($gasto && $g['impressoes'] > 0) $n[] = [lrReais($gasto / $g['impressoes'] * 1000), 'a cada mil vezes na tela', 'quanto custa aparecer'];
        if ($gasto && ($g['cliques_link'] ?? 0) > 0) $n[] = [lrReais($gasto / $g['cliques_link']), 'por toque no link', 'gasto total ÷ toques'];
        if (($g['cliques_link'] ?? 0) > 0 && $g['impressoes'] > 0) $n[] = [number_format($g['cliques_link'] / $g['impressoes'] * 100, 1, ',', '.') . '%', 'viraram toque no link', 'das vezes na tela'];
        if ($n) $el[] = ['tipo' => 'numeros', 'itens' => $n];
        $v = $g['video'];
        // A página 2 manda: se este vídeo disser outra coisa, o quadro não sai (folga de 1 ponto de arredondamento).
        $fim = ($v['p25'] ?? 0) > 0 ? (int)min(100, round($v['p100'] / $v['p25'] * 100)) : null;
        $p2 = $d['video'] ?? null;
        if ($fim !== null && ($p2 === null || abs($fim - $p2) <= 1)) {
            $b = [];
            foreach (['p25' => 'Um quarto', 'p50' => 'Metade', 'p75' => 'Três quartos', 'p100' => 'Até o fim'] as $k => $r)
                if ($v[$k] !== null) $b[] = [$r, $k === 'p100' && $p2 !== null ? $p2 : (int)min(100, round($v[$k] / $v['p25'] * 100))];
            $leigo = 'De cada 100 que passaram do primeiro quarto, quantos chegaram a cada ponto.';
            $mais = array_filter([($v['tocou'] ?? 0) > 0 ? lrInt($v['tocou']) . ' vezes o vídeo começou a tocar' : '', ($g['thruplay'] ?? 0) > 0 ? lrInt($g['thruplay']) . ' viram 15 segundos ou o vídeo todo' : '']);
            $el[] = ['tipo' => 'barras', 'nome' => 'Quanto do vídeo as pessoas assistem', 'leigo' => $leigo, 'itens' => $b, 'rodape' => implode(' · ', $mais)];
        }
        $n = [];
        foreach (['reacoes' => ['curtidas e reações', ''], 'comentarios' => ['comentários', ''], 'envios' => ['envios para alguém', ''], 'salvos' => ['salvos', 'guardaram para ver depois'],
                  'curtidas_pagina' => ['curtiram a página', '']] as $k => $r) if (($g[$k] ?? 0) > 0) $n[] = [lrInt($g[$k]), $r[0], $r[1]];
        $soma = $g['reacoes'] + $g['comentarios'] + $g['envios'] + $g['salvos'];
        if (($d['interacoes'] ?? null) !== null && abs($soma - $d['interacoes']) > $d['interacoes'] * 0.01) $n = [];   // não bate com a página 2
        if ($n) $el[] = ['tipo' => 'numeros', 'nome' => 'O que as pessoas fizeram no anúncio', 'itens' => $n, 'colunas' => max(4, count($n)),
                         'rodape' => ($g['engajamento'] ?? 0) > 0 ? lrInt($g['engajamento']) . ' interações ao todo, contando quem parou para ver o vídeo.' : ''];
        $n = [];
        foreach (['msg2' => 'trocaram 2 mensagens ou mais', 'msg3' => 'trocaram 3 ou mais', 'msg5' => 'trocaram 5 ou mais'] as $k => $r)
            if (($g[$k] ?? 0) > 0) $n[] = [lrInt($g[$k]), $r, ''];
        if ($n) $el[] = ['tipo' => 'numeros', 'nome' => 'Como a conversa andou', 'itens' => $n];
        if ($el) $pags['Do anúncio até a conversa'] = ['Cada número conta uma coisa diferente; por isso não se somam.', $el];
    }

    // campanhas e público
    if ($x) {
        $el = []; $c = [];
        foreach ($x['campanhas'] ?? [] as $l) {
            $o = LR_OBJETIVO[$l['objetivo']] ?? ['Outro objetivo', 'Outras campanhas'];
            if (!isset($c[$o[1]])) $c[$o[1]] = ['para' => $o[0], 'nome' => $o[1], 'gasto' => 0.0, 'conversas' => 0];
            $c[$o[1]]['gasto'] += (float)$l['gasto']; $c[$o[1]]['conversas'] += $l['conversas'];
        }
        $c = array_values($c);
        usort($c, function ($a, $b) { return [$b['gasto'], $b['conversas']] <=> [$a['gasto'], $a['conversas']]; });
        foreach ($c as &$l) if (!LR_MOSTRAR_GASTO || $gasto === null) $l['gasto'] = null;
        unset($l);
        if (count($c) > 5) {
            $resto = array_slice($c, 4); $c = array_slice($c, 0, 4);
            $c[] = ['para' => 'Demais objetivos', 'nome' => 'Outras', 'gasto' => $resto[0]['gasto'] === null ? null : array_sum(array_column($resto, 'gasto')), 'conversas' => array_sum(array_column($resto, 'conversas'))];
        }
        if ($c) $el[] = ['tipo' => 'campanhas', 'itens' => $c];
        $p = []; $pp = $x['publico_pedido'] ?? null; $sug = $pp && $pp['sugerido'];
        $cid = $x['cidades'] ?? [];
        if ($cid) $p[] = [count($cid) === 1 ? $cid[0]['nome'] : count($cid) . ' cidades', count($cid) === 1 ? 'cidade escolhida' : 'cidades escolhidas',
                          count($cid) === 1 ? ($cid[0]['raio'] ? 'raio de ' . $cid[0]['raio'] . ' km' : 'cidade inteira' . ($cid[0]['estado'] !== '' ? ' · ' . $cid[0]['estado'] : '')) : implode(', ', array_slice(array_column($cid, 'nome'), 0, 4))];
        elseif (!empty($x['pontos'])) $p[] = [$x['pontos'][0], 'raio em volta de um endereço', ''];
        if (!empty($x['idade_pedida'])) $p[] = [$x['idade_pedida'][0] . ' a ' . $x['idade_pedida'][1] . ($x['idade_pedida'][1] >= 65 ? '+' : ''), $sug ? 'idade sugerida' : 'idade escolhida', ''];
        if ($pp) $p[] = [$pp['sexo'], $sug ? 'sexo sugerido' : 'sexo escolhido', ''];
        if ($p) $el[] = ['tipo' => 'numeros', 'nome' => 'Para quem os anúncios foram mostrados', 'itens' => $p,
                         'leigo' => 'É o público que pedimos à Meta.' . ($sug ? ' Ela pode mostrar também a pessoas parecidas.' : '')];
        if ($el) $pags['Suas campanhas neste mês'] = ['Campanha é um grupo de anúncios com o mesmo objetivo.', $el];
    }

    // mês a mês
    $h = $d['historico'] ?? [];
    if (count($h) > 1) {
        $rot = function ($m) { return mb_substr(LR_MESES[(int)substr($m['mes'], 5, 2)], 0, 3) . ($m['parcial'] ? ' (parcial)' : ''); };
        $el = [['tipo' => 'colunas', 'nome' => 'Conversas', 'leigo' => 'Quantas começaram pelos anúncios em cada mês.', 'itens' => array_map(function ($m) use ($rot) { return [$rot($m), $m['conversas']]; }, $h)]];
        $n = [];
        foreach ($h as $m) if ($m['custo'] !== null) $n[] = [lrReais($m['custo']), $rot($m), ''];
        if ($n) $el[] = ['tipo' => 'numeros', 'nome' => 'Quanto custou cada conversa', 'leigo' => 'Quanto menor, melhor.', 'itens' => $n, 'colunas' => 6];
        $pags['Mês a mês'] = ['Para ver se está melhorando. Só entram os meses em que há dado.', $el];
    }
    return $pags;
}

/** Quanto o elemento ocupa até o último texto. O que não cabe abre outra página, em vez de sair em cima do rodapé. */
function lrAlturaExtra(LocalReportPdf $pdf, array $e): float {
    $h = !empty($e['nome']) && $e['tipo'] !== 'colunas' ? (empty($e['leigo']) ? 10 : 17) : 0;
    if ($e['tipo'] === 'barras') return $h + 7 + 7.6 * count($e['itens']) + (!empty($e['rodape']) ? 6 : 0);
    if ($e['tipo'] === 'campanhas') return $h + 21 * count($e['itens']);
    if ($e['tipo'] === 'colunas') return 80;
    $cols = $e['colunas'] ?? 4;
    foreach (array_chunk($e['itens'], $cols) as $linha) {
        $w = (184 - 4 * ($cols - 1)) / $cols; $fim = 19;
        foreach ($linha as $it) {
            $yy = 17 + 4 * count($pdf->lines($it[1], $w, 'bold', $cols > 4 ? 8 : 9));
            if ($it[2] !== '') $yy += .5 + 3.6 * count($pdf->lines($it[2], $w, '', 8));
            $fim = max($fim, $yy);
        }
        $h += $fim + 3;
    }
    return $h - 3 + (!empty($e['rodape']) ? 5 : 0);
}

/** Desenha as páginas novas com as mesmas peças das duas primeiras. */
function lrDesenharExtra(LocalReportPdf $pdf, array $paginas, string $cabecalho): void {
    $A = LocalReportPdf::AZUL; $T = LocalReportPdf::TINTA; $C = LocalReportPdf::CINZA; $F = LocalReportPdf::FUNDO; $L = LocalReportPdf::LINHA;
    foreach ($paginas as $titulo => $pag) {
        list($sub, $elementos) = $pag;
        $nova = function ($titulo, $sub) use ($pdf, $cabecalho, $A, $T, $C, $L) {
            $pdf->AddPage();
            $pdf->marca(13, 12, $A, '#FFFFFF', $T);
            $pdf->fit(97, 17, 100, $cabecalho, '', 9, $C, 'R');
            $pdf->rule(13, 23, 184, $L);
            $pdf->at(13, 37.5, $titulo, 'bold', 21, $T);
            $pdf->at(13, 47, $sub, '', 10.5, $C);
            return 53;
        };
        $y = $nova($titulo, $sub);
        $quadros = array_values(array_filter($elementos, function ($e) { return $e['tipo'] === 'quadro'; }));
        foreach (array_chunk($quadros, 2) as $par) {
            $alt = 20 + 6.6 * max(array_map(function ($e) { return count($e['itens']); }, $par));
            foreach ($par as $i => $e) {
                $w = count($par) === 2 ? 90 : 184; $x = 13 + $i * 94;
                $pdf->box($x, $y, $w, $alt, 5, $F);
                $pdf->at($x + 5, $y + 9, $e['nome'], 'bold', 11.5, $T);
                $pdf->at($x + 5, $y + 14.5, $e['leigo'], '', 8, $C);
                $max = max(1, max(array_column($e['itens'], 1)));
                foreach ($e['itens'] as $k => $it) {
                    $yy = $y + 21.5 + $k * 6.6;
                    $pdf->at($x + 5, $yy, $it[0], '', 9, $T);
                    $pdf->box($x + 43, $yy - 2.9, max(1.5, ($w - 60) * $it[1] / $max), 3.6, 1, $A);
                    $pdf->at($x + $w - 19, $yy, lrInt($it[1]), 'bold', 9, $T, 'R', 14);
                }
            }
            $y += $alt + 5;
        }
        foreach ($elementos as $e) {
            if ($e['tipo'] === 'quadro') continue;
            if ($y + lrAlturaExtra($pdf, $e) > 284) $y = $nova($titulo . ' (continuação)', $sub);
            if (!empty($e['nome']) && $e['tipo'] !== 'colunas') {
                $pdf->at(13, $y + 6, $e['nome'], 'bold', 13, $T); $y += 10;
                if (!empty($e['leigo'])) { $pdf->at(13, $y + 2.5, $e['leigo'], '', 9.5, $C); $y += 7; }
            }
            if ($e['tipo'] === 'numeros') {
                $cols = $e['colunas'] ?? 4;
                foreach (array_chunk($e['itens'], $cols) as $linha) {
                    $n = max($cols, count($linha)); $w = (184 - 4 * ($n - 1)) / $n; $fim = $y + 19;
                    foreach ($linha as $i => $it) {
                        $x = 13 + $i * ($w + 4);
                        $pdf->rule($x, $y + 2, $w, $A, .8);
                        $pdf->fit($x, $y + 11.5, $w, $it[0], 'bold', $cols > 4 ? 15 : 19, $T);
                        $yy = $pdf->para($x, $y + 17, $w, $it[1], $cols > 4 ? 8 : 9, $T, 4, 'bold');
                        if ($it[2] !== '') $yy = $pdf->para($x, $yy + .5, $w, $it[2], 8, $C, 3.6);
                        $fim = max($fim, $yy);
                    }
                    $y = $fim + 3;
                }
                if (!empty($e['rodape'])) { $pdf->at(13, $y + 2, $e['rodape'], '', 8.5, $C); $y += 6; }
                $y += 3;
            } elseif ($e['tipo'] === 'barras') {
                $alt = 7 + 7.6 * count($e['itens']) + (!empty($e['rodape']) ? 6 : 0);
                $pdf->box(13, $y, 184, $alt, 5, $F);
                foreach ($e['itens'] as $i => $it) {
                    $yy = $y + 8 + $i * 7.6;
                    $pdf->at(18, $yy, $it[0], '', 9.5, $T);
                    $pdf->box(53, $yy - 3.2, max(1.5, 126 * $it[1] / 100), 4, 1, $A);
                    $pdf->at(178, $yy, lrInt($it[1]), 'bold', 9.5, $T, 'R', 14);
                }
                if (!empty($e['rodape'])) $pdf->at(18, $y + $alt - 4, $e['rodape'], '', 8.5, $C);
                $y += $alt + 6;
            } elseif ($e['tipo'] === 'campanhas') {
                foreach ($e['itens'] as $it) {
                    $pdf->at(13, $y + 6, $it['para'], 'bold', 9, $A);
                    $pdf->at(13, $y + 13, $it['nome'], 'bold', 13, $T);
                    if ($it['gasto'] !== null) { $pdf->at(108, $y + 5, 'Gasto', 'bold', 9, $C); $pdf->at(108, $y + 13, lrReais($it['gasto']), 'bold', 17, $T); }
                    if ($it['conversas'] > 0) { $pdf->at(152, $y + 5, $it['conversas'] == 1 ? 'conversa' : 'conversas', 'bold', 9, $C); $pdf->at(152, $y + 13, lrInt($it['conversas']), 'bold', 17, $T); }
                    $pdf->rule(13, $y + 18.5, 184, $L);
                    $y += 21;
                }
                $y += 4;
            } elseif ($e['tipo'] === 'colunas') {
                $pdf->box(13, $y, 184, 80, 5, $F);
                $pdf->at(18, $y + 9, $e['nome'], 'bold', 11.5, $T);
                $pdf->at(18, $y + 14.5, $e['leigo'], '', 8, $C);
                $max = max(1, max(array_column($e['itens'], 1)));
                $w = (174 - 3 * 5) / 6;
                foreach ($e['itens'] as $i => $it) {
                    $x = 18 + $i * ($w + 3); $h = 48 * $it[1] / $max;
                    if ($h > 0) $pdf->box($x, $y + 70 - $h, $w, $h, 2, $A);
                    $pdf->at($x, $y + 68 - $h, lrInt($it[1]), 'bold', 11, $T, 'C', $w);
                    $pdf->at($x, $y + 75, $it[0], '', 8, $C, 'C', $w);
                }
                $y += 86;
            }
        }
    }
}
