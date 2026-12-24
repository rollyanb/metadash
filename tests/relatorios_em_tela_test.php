<?php
// Relatórios em tela (evento, cobranças, financeiro e link da conta): nenhum dado some, nada entra sem escape,
// o "Salvar HTML" abre sozinho e as abas e a janela do anúncio têm o que o script procura. Dados fictícios, sem rede. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('error_log', '/dev/null'); date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/evento_ficticio.php';
require_once __DIR__ . '/../includes/event_report_html.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

/** O que se lê na página: sem CSS nem script, uma palavra por espaço. */
function lido(string $html): string { return arruma(html_entity_decode(preg_replace(['~<(style|script|title)\b.*?</\1>~s', '~<[^>]+>~'], ' ', $html), ENT_QUOTES, 'UTF-8')); }
function arruma($s): string { return trim(preg_replace('/[\s\x{A0}]+/u', ' ', (string)$s)); }
/** Linha de tabela na ordem da página: nome, detalhes, valores. */
function linha(array $r): string { return implode(' ', array_filter(array_merge([$r['cells'][0], $r['sub'] ?? ''], $r['subs'] ?? [], array_slice($r['cells'], 1)), 'strlen')); }
/** Cartão: rótulo, valor e explicação, juntos. */
function cartoes(array $l): array { return array_map(function ($c) { return "$c[0] $c[1] $c[2]"; }, $l); }

/** Por relatório: [dados, página com botões, página salva, textos que têm de aparecer]. */
$paginas = []; $semBotao = function ($d, $f) { return [$d, $f($d, '/r?a=1&b=2', '/r?a=1&salvar=1'), $f($d)]; };
foreach (casosEvento() as $n => $d) {
    [, $f1, $f2, $usado] = evFraseGrande($d); $t = [$d['name'], $d['period'], $f1, $f2, $d['summary'], $d['textoDolar'] ?? '', $d['dolarFrase'] ?? '', $d['retorno']['nota'] ?? ''];
    foreach ($d['headline'] as $c) $t[] = $c[0] === $usado ? $c[1] : "$c[0] $c[1] $c[2]";
    foreach ($d['phases'] as $p) foreach ($p['campaigns'] as $c) array_push($t, $c['name'], rMoney($c['m']['spend']));
    foreach ($d['daily'] as $r) $t[] = rDate($r['date']) . ' ' . rMoney($r['m']['spend']);
    $paginas["evento $n"] = array_merge($semBotao($d, 'renderEventReportHtml'), [array_merge($t, cartoes($d['retorno']['cartoes'] ?? []))]);
}
foreach (pfCobrancas() as $n => $d) {
    $h = $d['headline']; $t = array_merge([$h[0][1] . ' ' . $h[0][0] . ' ' . $h[0][2], $d['summary'], $d['obs'], $d['truncado'] ? BILLING_TRUNCADO : ''], cartoes(array_slice($h, 1)), $d['cards4'] !== $h ? cartoes($d['cards4']) : []);
    foreach (billingTables($d) as $b) { $t[] = $b[0]; foreach ($b[3] as $r) $t[] = linha($r); }
    $paginas["cobranças $n"] = array_merge($semBotao($d, 'renderBillingReportHtml'), [$t]);
}
foreach (pfFinanceiros() as $n => $d) {
    $h = $d['headline']; $t = array_merge([$h[2][1] . ' ' . $h[2][0] . ' ' . $h[2][2], $d['summary']], cartoes([$h[0], $h[1], $h[3]]));
    foreach ($d['cats'] as $k => $v) $t[] = $k . ' ' . rMoney($v);
    foreach (array_merge($d['in'], $d['out']) as $e) $t[] = "$e[desc] $e[cat] $e[date] " . rMoney($e['amount']);
    $paginas["financeiro $n"] = array_merge($semBotao($d, 'renderFinancialReportHtml'), [$t]);
}
$periodos = [['Tudo', '?p=all&x=1', false], ['7 dias', '?p=7', true]];
foreach (pfClientes() as $n => $d) if (empty($d['tela'])) {
    $html = renderClientReportHtml($d, $periodos, '7', '/r?a=1&b=2'); $t = ['Tudo 7 dias'];
    if ($n !== 'sem-dados') {
        [$grande, $frase, $usado] = evLinkResposta($d); array_push($t, "$grande $frase", $d['textoDolar'], $d['dolarFrase'] ?? '', $d['fases'] ? $d['notaFases'] ?? '' : '');   // sem fases, a nota delas também não aparece no PDF
        $t = array_merge($t, cartoes(array_filter(array_merge($d['main'], $d['extra']), function ($c) use ($usado) { return $c[0] !== $usado; })), cartoes($d['delivery']), $d['has']['spend'] ? cartoes($d['taxCards']) : []);
        foreach (array_merge($d['funnel'] ?: [], $d['captacao'] ?: []) as $s) $t[] = "$s[0] $s[2] " . rInt($s[1]);
        foreach ($d['fases'] ?: [] as $f) foreach ($f['campaigns'] as $c) $t[] = $c['name'];
        foreach ($d['creatives'] ?: [] as $i => $c) $t[] = $c['ad_name'] . ' ' . $c['campaign_name'] . ' ' . implode(' ', array_map(function ($m) { return "$m[0] $m[1]"; }, array_slice(crCreativeMetrics($c), 0, 4)));
        if ($d['daily']) foreach (crDailyTable($d)[1] as $r) $t[] = linha($r);
    }
    $paginas["conta $n"] = [$d, $html, null, $t];
}

$css = file_get_contents(__DIR__ . '/../includes/report_html.css');
preg_match_all('/var\((--[a-z]+)\)/', $css, $usadas);
$semCor = array_diff(array_unique($usadas[1]), array_map(function ($k) { return "--$k"; }, array_keys(REPORT_COLORS)), ['--n', '--m', '--w']);
vale('toda cor usada no CSS existe em REPORT_COLORS: ' . implode(' ', $semCor), !$semCor);

foreach ($paginas as $n => [$d, $html, $salvo, $textos]) {
    $lido = lido($html); $faltam = array_filter(array_map('arruma', $textos), function ($t) use ($lido) { return $t !== '' && strpos($lido, $t) === false; });
    vale("$n: nenhum dado some da tela: " . implode(' | ', array_slice($faltam, 0, 3)), !$faltam);
    vale("$n: visual novo e um só quadro de leitura", strpos($html, $css) !== false && substr_count($html, '<header class="hero">') === 1 && substr_count($html, 'Como ler este relatório') === 1);
    vale("$n: baixar o PDF com o endereço escapado", strpos($html, 'href="/r?a=1&amp;b=2"') !== false && strpos($html, 'Baixar PDF') !== false);
    vale("$n: nenhum aviso do PHP na página", !preg_match('/(Warning|Notice|Deprecated|Fatal error): /', $html));
    if ($salvo === null) continue;
    vale("$n: botão Salvar HTML", strpos($html, 'href="/r?a=1&amp;salvar=1">Salvar HTML') !== false);
    preg_match_all('/(?:src|href)="([^"]+)"/', $salvo, $m);
    vale("$n: o arquivo salvo não tem botões e só busca a fonte fora", strpos($salvo, 'class="acoes"') === false && !array_filter($m[1], function ($u) { return strpos($u, 'https://fonts.googleapis.com/') !== 0; }));
}

// ── link da conta: abas, janela do anúncio e período vazio ──
foreach (['conta conta-7-dias', 'conta dolar', 'conta misto-cartao-tiktok'] as $n) {
    [$d, $html] = $paginas[$n]; preg_match_all('/data-tab="(\w+)"( class="on")?/', $html, $abas); preg_match_all('/class="pane( on)?" data-pane="(\w+)"/', $html, $q);
    vale("$n: cada aba tem o seu gráfico e só a primeira abre", $abas[1] && $abas[1] === $q[2] && array_keys(array_filter($abas[2])) === [0] && array_keys(array_filter($q[1])) === [0]);
    preg_match_all('/class="cr" data-cr="([^"]*)"/', $html, $crs); $c = array_map(function ($x) { return json_decode(html_entity_decode($x, ENT_QUOTES, 'UTF-8'), true); }, $crs[1]);
    vale("$n: os dados da janela batem com os anúncios", $c && array_column($c, 'name') === array_column($d['creatives'], 'ad_name') && !array_filter($c, function ($x) { return empty($x['metrics']) || !isset($x['img'], $x['assets'], $x['camp']); }));
    vale("$n: uma janela só", substr_count($html, 'id="modal"') === 1 && strpos($html, '<div class="box"></div>') !== false);
}
$vazio = $paginas['conta sem-dados'][1];
vale('conta sem dados: diz que não há dados, sem número grande, faixa nem zeros', strpos($vazio, 'Ainda não há dados neste período.') !== false && !preg_match('/class="(num|kp|nums|tabs|crs)\b/', $vazio));
vale('período escolhido marcado uma vez', substr_count($paginas['conta conta-7-dias'][1], 'aria-current="true"') === 1 && strpos($paginas['conta conta-7-dias'][1], 'href="?p=all&amp;x=1"') !== false);
vale('financeiro: prejuízo em aviso vermelho, lucro não', strpos($paginas['financeiro prejuizo'][1], 'class="note alert"') !== false && strpos($paginas['financeiro lucro'][1], 'class="note alert"') === false);

// ── nada escrito por alguém (nome, campanha, anúncio, lançamento, observação) vira HTML ──
$mau = '"><img src=x onerror=alert(1)>\'';
$suja = function ($v, $k = '') use (&$suja, $mau) {
    if (is_array($v)) { foreach ($v as $i => $x) $v[$i] = $suja($x, is_int($i) ? $k : $i); return $v; }
    return is_string($v) && in_array($k, ['name', 'accounts', 'ad_name', 'campaign_name', 'desc', 'cat', 'obs', 'summary', 'label', 'conta', 'evento', 'status', 'cartao', 'image_url'], true) ? $v . $mau : $v;
};
foreach (['evento compras' => 'renderEventReportHtml', 'cobranças incompleto-com-observacoes' => 'renderBillingReportHtml', 'financeiro lucro' => 'renderFinancialReportHtml', 'conta conta-7-dias' => null] as $n => $f) {
    $d = $suja($paginas[$n][0]); $html = $f ? $f($d, '/p', '/h') : renderClientReportHtml($d, $periodos, '7', '/p');
    vale("$n: texto com HTML dentro aparece escapado", strpos($html, '<img src=x') === false && substr_count($html, '&lt;img src=x onerror=alert(1)&gt;') > 2);
}

echo "\n$ok passou, $falhou falhou\n"; exit($falhou ? 1 : 0);
