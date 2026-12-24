<?php
// includes/client_event_view.php — tela do link do cliente de EVENTO (desenho do UI/UX, celular primeiro).
// Bloco sem dado some; número isolado que devia existir diz "sem dado". Nunca zero inventado.
require_once __DIR__ . '/publico_fases.php';

/** Fases, séries por dia, público e alcance do período. $tudo: público e alcance só valem na campanha inteira. */
function evLinkDados($db, int $eventId, array $ids, string $de, string $ate, bool $tudo): array {
    $o = ['blocos' => [], 'publico' => [], 'alcance' => []];
    if (!$ids) return $o;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $camps = [];
    foreach ($db->fetchAll("SELECT campaign_id, objective FROM event_campaigns WHERE event_id=?", [$eventId]) as $c)
        $camps[$c['campaign_id']] = faseDoObjetivo($c['objective'] ?? '');
    $linhas = $db->fetchAll("SELECT campaign_id, snapshot_date, spend, purchases, leads, revenue FROM campaign_conversion_snapshots
                             WHERE campaign_id IN ($ph) AND snapshot_date BETWEEN ? AND ? ORDER BY snapshot_date", array_merge($ids, [$de, $ate]));

    $soma = ['purchases' => 0, 'leads' => 0]; $comGasto = [];
    foreach ($linhas as $r) {
        $soma['purchases'] += $r['purchases']; $soma['leads'] += $r['leads'];
        if ($r['spend'] > 0 && ($f = $camps[$r['campaign_id']] ?? '')) $comGasto[$f] = true;
    }
    $duas = count($comGasto) === 2;                 // venda e captação separadas pelo objetivo
    // alcance ou engajamento que trouxe cadastro entra no bloco de captação, como no caminho até o cadastro
    foreach ($linhas as $r) if ($r['leads'] > 0 && ($camps[$r['campaign_id']] ?? '') === '') $camps[$r['campaign_id']] = 'c';
    $fases = $duas ? ['v', 'c'] : ($soma['purchases'] > 0 || isset($comGasto['v']) ? ['v'] : ($soma['leads'] > 0 || isset($comGasto['c']) ? ['c'] : []));
    foreach ($fases as $f) {
        $b = ['spend' => 0.0, 'n' => 0, 'revenue' => 0.0, 'dias' => [], 'campanhas' => $duas ? array_keys($camps, $f) : $ids];
        $col = $f === 'v' ? 'purchases' : 'leads';
        foreach ($linhas as $r) {
            if ($duas && ($camps[$r['campaign_id']] ?? '') !== $f) continue;
            $b['spend'] += $r['spend']; $b['revenue'] += $r['revenue']; $b['n'] += (int)$r[$col];
            $b['dias'][$r['snapshot_date']] = ($b['dias'][$r['snapshot_date']] ?? 0) + (int)$r[$col];
        }
        $o['blocos'][$f] = $b;
    }
    if (!$tudo) return $o;
    try {
        foreach ($db->fetchAll("SELECT tipo, valor, reach, purchases, leads FROM event_audience WHERE event_id=?", [$eventId]) as $r) {
            if ($r['tipo'] === 'alcance') { $o['alcance'][$r['valor']] = (int)$r['reach']; continue; }
            $p = strpos($r['tipo'], ':') === 1 ? $r['tipo'][0] : '';
            $o['publico'][$p][$p === '' ? $r['tipo'] : substr($r['tipo'], 2)][$r['valor']] = $r;
        }
    } catch (Exception $e) {}                       // tabela ausente: sem público
    return $o;
}

/** Linhas [nome, número] de um corte do público, da maior para a menor; as demais viram "Outros". */
function evLinkCorte(array $valores, string $corte, string $metrica): array {
    $nomes = ['female' => 'Mulheres', 'male' => 'Homens', 'unknown' => 'Não informado'];
    $l = [];
    foreach ($valores as $valor => $r) {
        if ((int)$r[$metrica] <= 0) continue;
        $n = $corte === 'gender' ? ($nomes[$valor] ?? $valor) : (string)$valor;
        if ($corte === 'age') $n = $valor === '65+' ? '65 ou mais' : ($valor === 'unknown' || $valor === 'Unknown' ? 'Não informada' : str_replace('-', ' a ', $valor));
        // a Meta repete a rede no posicionamento (instagram · instagram_stories)
        if ($corte === 'platform') $n = ucwords(str_replace('_', ' ', preg_replace('/· (instagram|facebook)_/', '· ', $n)));
        // a Meta devolve o estado em inglês: "São Paulo (state)", "Federal District"
        if ($corte === 'region') $n = $n === 'Federal District' ? 'Distrito Federal' : preg_replace('/ \(state\)$/', '', $n);
        if ($n === 'Unknown' || $n === 'unknown') $n = 'Não informado';
        $l[] = [$n, (int)$r[$metrica]];
    }
    if ($corte !== 'age') usort($l, function ($a, $b) { return $b[1] <=> $a[1]; });
    else usort($l, function ($a, $b) { return strcmp($a[0], $b[0]); });
    if ($corte !== 'age' && count($l) > 5) $l = array_merge(array_slice($l, 0, 4), [['Outros', array_sum(array_column(array_slice($l, 4), 1))]]);
    return $l;
}

function evLinkPublico(array $cortes, string $fase): string {
    $metrica = $fase === 'v' ? 'purchases' : 'leads';
    $titulos = ['age' => 'Idade', 'gender' => 'Gênero', 'platform' => 'Onde o anúncio apareceu', 'region' => 'Estado'];
    $o = '';
    foreach ($titulos as $corte => $titulo) {
        if (empty($cortes[$corte])) continue;
        $l = evLinkCorte($cortes[$corte], $corte, $metrica); $unidade = $fase === 'v' ? 'Compras' : 'Cadastros';
        if (!$l) { $l = evLinkCorte($cortes[$corte], $corte, 'reach'); $unidade = 'Pessoas alcançadas'; }
        if (!$l) continue;
        $max = max(array_column($l, 1));
        $o .= '<div class="box"><h3>' . h($titulo) . '</h3><div class="ap">' . h($unidade . ($corte === 'region' ? ' · a Meta não informa cidade' : '')) . '</div>';
        foreach ($l as $x) $o .= '<div class="bl"><span>' . h($x[0]) . '</span><span><i style="width:' . round($x[1] / $max * 100) . '%"></i></span><b>' . h(rInt($x[1])) . '</b></div>';
        $o .= '</div>';
    }
    return $o ? '<div class="duo">' . $o . '</div>' : '';
}

function evLinkColunas(string $titulo, array $porDia, bool $dinheiro = false): string {
    if (!$porDia || max($porDia) <= 0) return '';
    $fmt = function ($v) use ($dinheiro) { return $dinheiro ? rMoney($v) : rInt($v); };
    $max = max($porDia); $pico = array_search($max, $porDia); $datas = array_keys($porDia);
    // perto da ponta o texto do maior dia cresce para dentro, senão sai da tela do celular
    $lugar = array_search($pico, $datas) / max(1, count($datas) - 1);
    $lado = $lugar < 1/3 ? ' ini' : ($lugar > 2/3 ? ' fim' : '');
    $o = '<div class="box"><h3>' . h($titulo) . '</h3><div class="cols" role="img" aria-label="' . h($titulo . ', maior dia ' . $fmt($max)) . '">';
    foreach ($porDia as $d => $v) $o .= '<i style="height:' . ($v > 0 ? max(2, round($v / $max * 100)) : 0) . '%"' . ($d === $pico ? ' class="p' . $lado . '" data-v="maior dia: ' . h($fmt($v)) . '"' : '') . '></i>';
    $eixo = count($datas) > 2 ? [$datas[0], $datas[intdiv(count($datas), 2)], end($datas)] : $datas;
    $o .= '</div><div class="eixo">';
    foreach ($eixo as $d) $o .= '<span>' . date('d/m', strtotime($d)) . '</span>';
    return $o . '</div></div>';
}

/** $etapas: [nome, número|null]. $maior: índice da etapa que recebeu a maior perda. */
function evLinkFunil(array $etapas, ?int $maior = null): string {
    $conhecidos = array_filter(array_column($etapas, 1), function ($v) { return $v !== null; });
    if (!$conhecidos) return '';
    $topo = max($conhecidos) ?: 1; $ant = null; $o = '<div class="fun">';
    foreach ($etapas as $i => [$nome, $v]) {
        $g = $i === $maior ? ' g' : '';
        if ($i && $ant !== null && $v !== null && $ant > 0 && $v <= $ant)
            $o .= '<div class="pass' . $g . '">↓ ' . number_format($v / $ant * 100, 1, ',', '.') . '% seguiram' . ($g ? ' · maior perda' : '') . '</div>';
        else $o .= '<div class="pass"></div>';
        $o .= '<div class="et' . $g . '"><div class="t"><span>' . h($nome) . '</span><b>' . ($v === null ? 'sem dado' : h(rInt($v))) . '</b></div>'
            . ($v === null ? '' : '<div class="b"><i style="width:' . max(1, round($v / $topo * 100, 1)) . '%"></i></div>') . '</div>';
        $ant = $v;
    }
    return $o . '</div>';
}

function evLinkAnuncios(array $d, array $campanhas, string $fase): string {
    $col = $fase === 'v' ? 'purchases' : 'leads'; $un = $fase === 'v' ? 'compras' : 'cadastros';
    $l = array_values(array_filter($d['creatives'], function ($c) use ($campanhas) { return !isset($c['campaign_id']) || in_array($c['campaign_id'], $campanhas); }));
    $l = array_values(array_filter($l, function ($c) use ($col) { return $c[$col] > 0; }));
    usort($l, function ($a, $b) use ($col) { return [$b[$col], $b['spend']] <=> [$a[$col], $a['spend']]; });
    if (!$l) return '';
    $o = '<div class="ads">';
    foreach (array_slice($l, 0, 3) as $i => $c) {
        $img = $c['image_url'] ?: $c['thumbnail_url']; $assets = $d['assets'][$c['ad_id']] ?? []; $n = (int)$c[$col];
        $video = in_array('video', array_column($assets, 'type'), true);
        $payload = ['name' => $c['ad_name'], 'camp' => $c['campaign_name'] ?? '', 'img' => (string)$img, 'metrics' => crCreativeMetrics($c),
            'assets' => array_map(function ($a) { return ['name' => $a['name'], 'thumb' => (string)$a['thumb'], 'line' => rMoney($a['spend']) . ' investidos' . ($a['purch'] > 0 ? ' · ' . rInt($a['purch']) . ' compras' : ($a['leads'] > 0 ? ' · ' . rInt($a['leads']) . ' cadastros' : ''))]; }, $assets)];
        $o .= '<button type="button" class="cr ad" data-cr="' . h(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '">'
            . '<span class="im"><em>' . ($i + 1) . 'º</em>Sem imagem' . ($img ? '<img src="' . h($img) . '" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">' : '') . ($video ? '<span class="play">▶ Vídeo</span>' : '') . '</span>'
            . '<span class="tx"><span class="nm">' . h($c['ad_name']) . '</span>';
        $o .= '<span class="big">' . h(rInt($n)) . '<small>' . $un . '</small></span><span class="l"><span>Cada um custou</span><b>' . h(rMoney($c['spend'] / $n)) . '</b></span>';
        $o .= '<span class="l"><span>Investido</span><b>' . h(rMoney($c['spend'])) . '</b></span></span></button>';
    }
    return $o . '</div>';
}

/** ROI negativo fica em vermelho, na tela e no PDF. */
function evLinkNegativo(string $rotulo, string $valor): bool { return strpos($rotulo, 'ROI') === 0 && strpos($valor, '-') === 0; }

function evLinkValor(string $rotulo, string $valor): string {
    return '<b' . (evLinkNegativo($rotulo, $valor) ? ' class="neg"' : '') . '>' . h($valor) . '</b>';
}

/** A resposta no alto do link e do PDF: [número, frase, cartão que ele representa]. */
function evLinkResposta(array $d): array {
    $tot = $d['totals']; $duas = count($d['tela']['blocos'] ?? []) === 2;
    if ($tot['purchases'] > 0) return [rInt($tot['purchases']),
        ($tot['purchases'] == 1 ? 'compra' : 'compras') . ($duas && $tot['leads'] > 0 ? ' e ' . rInt($tot['leads']) . ($tot['leads'] == 1 ? ' cadastro' : ' cadastros') . ' vieram' : ($tot['purchases'] == 1 ? ' veio' : ' vieram')) . ' dos seus anúncios', 'Vendas'];
    if ($tot['leads'] > 0) return [rInt($tot['leads']), $tot['leads'] == 1 ? 'pessoa se cadastrou pelos seus anúncios' : 'pessoas se cadastraram pelos seus anúncios', 'Leads'];
    return [rMoney($tot['spend']), 'investidos nos seus anúncios', 'Investimento'];
}

function evLinkSecao(string $titulo, string $texto, string $corpo): string {
    return $corpo === '' ? '' : '<section class="sec"><h2>' . h($titulo) . '</h2>' . ($texto ? '<p>' . h($texto) . '</p>' : '') . $corpo . '</section>';
}

function evLinkBloco(array $d, string $fase, array $b, bool $duas): string {
    $t = $d['tela']; $v = $fase === 'v';
    $dias = $b['dias']; $lista = '';
    if ($dias && max($dias) > 0) {
        $lista = '<details><summary>Ver número por número, dia a dia</summary>';
        foreach (array_reverse($dias, true) as $data => $n) $lista .= '<div class="lin"><span>' . date('d/m', strtotime($data)) . '</span><b>' . h(rInt($n)) . ($v ? ' compras' : ' cadastros') . '</b></div>';
        $lista .= '</details>';
    }
    $titulo = $v ? 'Compras por dia' : 'Cadastros por dia';
    $colunas = evLinkColunas($titulo, $dias);
    $o = evLinkSecao($titulo, '', $colunas === '' ? '' : $colunas . $lista);
    $o .= evLinkSecao($v ? 'Anúncios que mais venderam' : 'Anúncios que mais trouxeram cadastros', 'Toque no anúncio para ver maior.', evLinkAnuncios($d, $b['campanhas'], $fase));
    if ($v && $d['funilEvento']) {
        $valores = evFunilCinco($d['funilEvento']['funil']); $etapas = [];
        foreach (EV_ETAPAS as $i => $e) $etapas[] = [$e[0], $valores[$i]];
        $diag = $d['funilEvento']['diagnostico']; $perdas = $diag['perdas'] ?? [];
        $f = evLinkFunil($etapas, $perdas ? $perdas[0]['etapa'] : null);
        if ($f && $perdas) {
            $caixa = '<aside class="garg"><h3>' . h(evTitulo($diag)) . '</h3>';
            foreach ($perdas as $p) foreach ($p['blocos'] as $bl) foreach ($bl[1] as $frase) if (strpos($frase, 'Sem base de comparação') !== 0) $caixa .= '<p>' . h($frase) . '</p>';
            $f = '<div class="funwrap">' . $f . $caixa . '</aside></div>';
        }
        $o .= evLinkSecao('Do clique à compra', '', $f);
    }
    if (!$v && $d['captacao']) $o .= evLinkSecao('Do clique ao cadastro', '', evLinkFunil(array_map(function ($e) { return [$e[0], $e[1]]; }, $d['captacao'])));
    $separado = $duas && !empty($t['publico'][$fase]);
    $publico = $separado ? $t['publico'][$fase] : ($t['publico'][''] ?? []);
    if (!$duas || $separado) $o .= evLinkSecao($v ? 'Quem comprou' : 'Quem se cadastrou', 'Público da campanha, desde o início.', evLinkPublico($publico, $fase));
    elseif ($v) $o .= evLinkSecao('Público da campanha', 'Desde o início.', evLinkPublico($publico, $fase));
    return $o;
}

function renderClientEventHtml(array $d, array $periods, $current, $pdfUrl): string {
    $t = $d['tela']; $blocos = $t['blocos']; $duas = count($blocos) === 2; $tot = $d['totals'];
    // uma linha só no topo: período, data do evento e atualização, sem o ano
    $curta = function ($s) { return preg_replace('#/\d{4}#', '', (string)$s); };
    $quando = [$curta(preg_replace('/^Campanha completa: /', '', $d['period']))];
    if ($d['eventDate'] !== '—') $quando[] = 'evento em ' . $curta($d['eventDate']);
    if ($d['updated'] && $d['updated'] !== '—') $quando[] = 'atualizado ' . $curta($d['updated']);

    [$grande, $frase] = evLinkResposta($d);

    $kp = [];
    if ($tot['revenue'] > 0) {
        $kp[] = ['Faturamento', rMoney($tot['revenue']), 'Compras do pixel'];
        if ($tot['roas'] > 0) $kp[] = ['ROAS', rX($tot['roas']), 'Faturamento ÷ gasto, sem imposto'];
        $kp[] = ['Investido', rMoney($tot['spend']), 'Sem o imposto'];
        if (!$duas && $tot['purchases'] > 0) $kp[] = ['Cada compra custou', rMoney($tot['spend'] / $tot['purchases']), 'Gasto ÷ compras'];
        else $kp[] = ['ROI', number_format(($tot['revenue'] - $tot['spend']) / max(0.01, $tot['spend']) * 100, 1, ',', '.') . '%', 'Sobre o gasto, sem imposto'];
    } else {
        if ($tot['leads'] > 0) $kp[] = ['Cada cadastro custou', rMoney($tot['spend'] / $tot['leads']), 'Gasto ÷ cadastros'];
        $kp[] = ['Investido', rMoney($tot['spend']), 'Sem o imposto'];
        if (!empty($t['alcance']['total'])) $kp[] = ['Pessoas alcançadas', rInt($t['alcance']['total']), 'Desde o início'];
        if (!empty($t['cliques'])) $kp[] = ['Cliques no link', rInt($t['cliques']), 'Todas as campanhas'];
    }

    $o = '<header class="hero"><div class="marca"><b><i>M</i>MetaDash</b><span>Relatório ao vivo</span></div><h1>' . h($d['name']) . '</h1>'
       . '<div class="num' . (strlen($grande) > 5 ? ' r' : '') . '">' . h($grande) . '</div><div class="frase">' . h($frase) . '</div><div class="quando">' . h(implode(' · ', $quando)) . '</div></header><nav class="per">';
    foreach ($periods as $p) $o .= '<a href="' . h($p[1]) . '"' . ($p[2] ? ' class="on"' : '') . '>' . h($p[0]) . '</a>';
    $o .= '</nav><div class="kp">';
    foreach ($kp as $i => $x) $o .= '<div' . (count($kp) % 2 && $i === count($kp) - 1 ? ' class="w"' : '') . '><span>' . h($x[0]) . '</span>' . evLinkValor($x[0], $x[1]) . '<small>' . h($x[2]) . '</small></div>';
    $o .= '</div>';

    if (!$d['daily'] && $tot['spend'] <= 0) $o .= '<section class="sec"><p>Ainda não há dados neste período. Escolha outro período acima ou volte mais tarde.</p></section>';
    foreach ($blocos as $f => $b) {
        if ($duas) {
            $custo = $b['n'] > 0 ? ' · ' . rMoney($b['spend'] / $b['n']) . ' por ' . ($f === 'v' ? 'compra' : 'cadastro') : '';
            $o .= '<div class="fase">' . ($f === 'v' ? 'Vendas' : 'Captação') . '<small>' . h(rMoney($b['spend']) . ' investidos' . $custo) . '</small></div>';
        }
        $o .= evLinkBloco($d, $f, $b, $duas);
    }

    if ($d['delivery']) {
        $linhas = '';
        if (!empty($t['alcance']['total'])) $linhas .= '<div class="lin"><span>Pessoas alcançadas<small>Desde o início</small></span><b>' . h(rInt($t['alcance']['total'])) . '</b></div>';
        foreach ($d['delivery'] as $c) if ($c[1] !== '—') $linhas .= '<div class="lin"><span>' . h($c[0]) . '<small>' . h($c[2]) . '</small></span><b>' . h($c[1]) . '</b></div>';
        if ($d['has']['impressions'] && !($tot['revenue'] > 0)) foreach ([['Vezes que os anúncios apareceram', 'impressions'], ['Cliques nos anúncios', 'clicks']] as [$rot, $k])
            $linhas .= '<div class="lin"><span>' . $rot . '</span><b>' . h(rInt(array_sum(array_map(function ($r) use ($k) { return $r['m'][$k]; }, $d['daily'])))) . '</b></div>';
        if ($linhas) $o .= evLinkSecao('Quantas pessoas viram', '', '<div class="box">' . $linhas . '</div>');
    }

    if ($d['has']['spend']) {
        $linhas = '<div class="box">';
        foreach ($d['taxCards'] as $c) $linhas .= '<div class="lin"><span>' . h($c[0]) . '<small>' . h($c[2]) . '</small></span><b>' . h($c[1]) . '</b></div>';
        foreach (($d['retorno']['cartoes'] ?? []) as $c) $linhas .= '<div class="lin"><span>' . h($c[0]) . '<small>' . h($c[2]) . '</small></span>' . evLinkValor($c[0], $c[1]) . '</div>';
        $linhas .= '</div>';
        $gasto = []; foreach ($d['daily'] as $r) $gasto[$r['date']] = $r['m']['spend'];
        $notas = '';
        foreach ([$d['textoDolar'], $d['dolarFrase'], $d['retorno']['nota'] ?? ''] as $n) if ($n) $notas .= '<p class="nota">' . h($n) . '</p>';
        $o .= evLinkSecao('Investimento', 'Quanto foi para os anúncios.', '<div class="duo">' . $linhas . evLinkColunas('Investido por dia', $gasto, true) . '</div>' . $notas);
    }

    if ($d['fases']) {
        $x = '<div class="box">';
        foreach ($d['fases'] as $p) {
            $n = count($p['campaigns']); $ativas = count(array_filter($p['campaigns'], function ($c) { return $c['active']; }));
            $info = $n . ' campanha' . ($n > 1 ? 's' : '') . ' · ' . ($ativas ? ($ativas === $n ? ($n > 1 ? 'ativas' : 'ativa') : "$ativas ativa(s)") : ($n > 1 ? 'pausadas' : 'pausada'));
            if ($p['m']['purchases'] > 0) $info .= ' · ' . rInt($p['m']['purchases']) . ' compras';
            if ($p['m']['leads'] > 0) $info .= ' · ' . rInt($p['m']['leads']) . ' cadastros';
            $x .= '<div class="lin"><span>' . h($p['label']) . '<small>' . h($info) . '</small></span><b>' . h(rMoney($p['m']['spend'])) . '</b></div>';
        }
        $o .= evLinkSecao('Fases das campanhas', '', $x . '</div>' . ($d['notaFases'] ? '<p class="nota">' . h($d['notaFases']) . '</p>' : ''));
    }

    $o .= '<section class="sec"><details><summary>Como ler este relatório</summary>';
    foreach ($d['glossary'] as $g) $o .= '<div class="lin"><span><strong>' . h($g[0]) . '</strong><small>' . h($g[1]) . '</small></span></div>';
    $o .= '</details></section>' . ($pdfUrl ? '<a class="pdf" href="' . h($pdfUrl) . '">Baixar PDF</a>' : '<div style="height:30px"></div>');

    return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . h($d['name']) . ' — MetaDash</title><link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet">'
        . '<style>' . file_get_contents(__DIR__ . '/client_event.css') . '</style></head><body><div class="pg">' . $o . '</div>' . crScript() . '</body></html>';
}
