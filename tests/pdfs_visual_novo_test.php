<?php
// PDFs do link do cliente, de cobranças e do financeiro: nenhum dado some, nada se sobrepõe e as cores dizem o que a legenda promete.
// Dados fictícios, sem rede. "gravar <pasta>" salva os PDFs para conferência visual. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('error_log', '/dev/null'); date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/pdfs_ficticios.php';
require_once __DIR__ . '/../includes/event_report_pdf.php';
require __DIR__ . '/pdf_texto.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
$mede = new ReportPdf(['typeLabel' => '', 'name' => '']); $mede->AddPage();

/** Uma linha de tabela na ordem em que sai no papel: nome, detalhes (os 20 primeiros), valores; os outros detalhes vêm depois. */
function linhaPdf(array $r): array {
    $s = $r['subs'] ?? [];
    return array_merge([implode(' ', array_merge([$r['cells'][0]], array_slice($s, 0, 20), array_filter(array_slice($r['cells'], 1), 'strlen')))], array_slice($s, 20));
}
/** Tudo o que cada relatório recebe e o cliente tem de ler. */
function textosDoCliente(array $d): array {
    [$grande, $frase, $usado] = evLinkResposta($d); $t = [$grande, $frase]; $cartoes = [];
    foreach (array_merge($d['main'], $d['extra']) as $c) if ($c[0] !== $usado) $cartoes[] = $c;
    if ($d['has']['spend']) { $cartoes = array_merge($cartoes, $d['taxCards']); $t[] = $d['textoDolar']; $t[] = $d['dolarFrase'] ?? ''; }
    if ($d['retorno']) { $cartoes = array_merge($cartoes, $d['retorno']['cartoes'] ?: []); $t[] = $d['retorno']['nota']; }
    foreach (array_merge($cartoes, $d['delivery']) as $c) array_push($t, $c[0], $c[1], $c[2]);
    foreach (array_merge($d['funnel'] ?: [], $d['captacao'] ?: []) as $s) $t[] = "$s[0] " . rInt($s[1]) . ' ' . ($s[2] ?: '—');
    foreach ($d['fases'] ?: [] as $f) foreach ($f['campaigns'] as $c) $t[] = $c['name'] . ' ' . $f['label'] . ' ' . rMoney($c['m']['spend']);
    foreach (array_slice($d['creatives'] ?: [], 0, 10) as $i => $c) $t[] = ($i + 1) . 'º ' . $c['ad_name'];
    foreach ($d['daily'] as $r) $t[] = rDate($r['date']) . ' ' . rMoney($r['m']['spend']) . (semQuadroImposto($d['tax']) ? '' : ' ' . rMoney(crComImposto($r['m'])));
    return $t;
}
function textosDeCobrancas(array $d): array {
    $t = [$d['summary'], $d['truncado'] ? BILLING_TRUNCADO : '', $d['obs']];
    foreach (array_merge($d['headline'], $d['cards4']) as $c) array_push($t, $c[0], $c[1], $c[2]);
    foreach ($d['info'] as $i) if (strpos($i[0], 'Período') !== 0 && $i[0] !== 'Gerado em') $t[] = "$i[0]: $i[1]";
    foreach (billingTables($d) as $b) { array_push($t, $b[0], $b[1]); foreach ($b[3] as $r) $t = array_merge($t, linhaPdf($r)); }
    return $t;
}
function textosDoFinanceiro(array $d): array {
    $t = [$d['summary']];
    foreach ($d['headline'] as $c) array_push($t, $c[0], $c[1], $c[2]);
    foreach ($d['cats'] as $k => $v) $t[] = "$k " . rMoney($v) . ' ' . rPct($v / $d['totalOut'] * 100);
    foreach (array_merge($d['in'], $d['out']) as $e) $t[] = "$e[desc] $e[cat] $e[date] " . rMoney($e['amount']);
    if ($d['in']) $t[] = 'Total de entradas ' . rMoney($d['totalIn']);
    if ($d['out']) $t[] = 'Total de despesas ' . rMoney($d['totalOut']);
    return $t;
}

$paginas = [];      // textos de cada PDF, para as conferências de cor lá embaixo
foreach (['cliente' => [pfClientes(), 'renderClientReportPdf', 'textosDoCliente'], 'cobrancas' => [pfCobrancas(), 'renderBillingReportPdf', 'textosDeCobrancas'],
          'financeiro' => [pfFinanceiros(), 'renderFinancialReportPdf', 'textosDoFinanceiro']] as $tipo => [$casos, $gera, $textos]) foreach ($casos as $nome => $d) {
    $n = "$tipo, $nome"; $pdf = $gera($d); $pags = $paginas["$tipo-$nome"] = pdfTextos($pdf, $mede);
    if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . "/$tipo-$nome.pdf", $pdf);
    vale("$n: todas as páginas lidas", count($pags) >= 2 && count($pags) === preg_match_all('#/Type /Page\b(?!s)#', $pdf));
    vale("$n: nada sobre o rodapé", pdfSobreRodape($pdf) === []);
    vale("$n: nada fora da margem nem em cima de outro texto: " . json_encode(array_slice(pdfColisoes($pdf, $mede), 0, 3), JSON_UNESCAPED_UNICODE), pdfColisoes($pdf, $mede) === []);

    // cada texto inteiro, com as palavras inteiras; só nome comprido sem espaço pode ser partido
    $papel = ''; foreach ($pags as $p) foreach ($p as $t) if (!isset($t[3]) || $t[3] < 285) $papel .= ' ' . $t[0];
    $papel = $mede->clean($papel); $junto = str_replace(' ', '', $papel); $falta = [];
    foreach ($textos($d) as $t) foreach (preg_split('/\R+/u', (string)$t) as $l) { $l = $mede->clean($l);
        if ($l !== '' && (preg_match('/\S{40}/u', $l) ? strpos($junto, str_replace(' ', '', $l)) : strpos($papel, $l)) === false) $falta[] = $l; }
    foreach ($d['glossary'] as $g) if (strpos($papel, $mede->clean($g[0] . ' ' . $g[1])) === false) $falta[] = $g[0];
    if (strpos($papel, 'pelo MetaDash · Next Management') === false) $falta[] = 'quem gerou';
    vale("$n: todo dado no papel; falta " . json_encode(array_slice($falta, 0, 3), JSON_UNESCAPED_UNICODE), !$falta);

    $rodape = $abre = $fecha = $total = $solta = 0; $mm = .92 * 25.4 / 72;
    foreach ($pags as $i => $p) {
        foreach ($p as $t) if (preg_match('/(^| )(R\$|÷|[aeoAEO])$/u', $t[0])) $solta++;
        $p = array_values(array_filter($p, function ($t) { return isset($t[3]); }));
        foreach ($p as $t) if ($t[0] === 'Página ' . ($i + 1) . ' de ' . count($pags)) $rodape++;
        $meio = array_values(array_filter($p, function ($t) { return $t[3] > 24 && $t[3] < 285; }));
        if ($i && ($meio[0][5] - $meio[0][3]) / $mm < 12.9) $abre++;                            // página de dentro começa por um título
        $ultimo = array_reduce($meio, function ($a, $t) { return !$a || $t[5] > $a[5] ? $t : $a; });
        if (($ultimo[5] - $ultimo[3]) / $mm > 12.9) $fecha++;                                   // título nunca sozinho no pé
        $esq = array_values(array_filter($meio, function ($t) { return abs($t[2] - ReportPdf::L) < .1; }));
        if (($meio[1][0] ?? '') === '(continuação)' && strpos($esq[2][0] ?? '', 'Total') === 0) $total++;   // total nunca sozinho na outra página
    }
    vale("$n: páginas numeradas, com título no alto, sem título nem total sozinho", $rodape === count($pags) && !$abre && !$fecha && !$total);
    vale("$n: nenhuma linha termina em R\$, ÷ ou letra sozinha", !$solta);
}

// ── o alto do PDF do link diz o mesmo que a tela ──
$c = pfClientes();
foreach (['vendas', 'captacao', 'duas-fases'] as $k) {
    [$grande, $frase, $usado] = evLinkResposta($c[$k]); $tela = html_entity_decode(strip_tags(renderClientEventHtml($c[$k], [], 'all', '')), ENT_QUOTES, 'UTF-8');
    vale("$k: mesmo número e mesma frase na tela e no PDF", strpos($tela, $grande) !== false && strpos($tela, $frase) !== false && in_array($frase, array_column($paginas["cliente-$k"][0], 0), true));
    vale("$k: o número grande não se repete embaixo", !in_array($usado, array_column($paginas["cliente-$k"][0], 0), true));
}
$frase = function ($compras, $cadastros, $fases) { return implode(' ', array_slice(evLinkResposta(['totals' => ['purchases' => $compras, 'leads' => $cadastros, 'spend' => 5], 'tela' => ['blocos' => array_fill(0, $fases, 1)]]), 0, 2)); };
vale('singular e plural', $frase(1, 0, 1) === '1 compra veio dos seus anúncios' && $frase(2, 9, 1) === '2 compras vieram dos seus anúncios' && $frase(0, 1, 1) === '1 pessoa se cadastrou pelos seus anúncios');
vale('duas fases: compras e cadastros', $frase(2, 1, 2) === '2 compras e 1 cadastro vieram dos seus anúncios' && $frase(1, 3, 2) === '1 compra e 3 cadastros vieram dos seus anúncios');
vale('sem resultado: o investido', $frase(0, 0, 1) === 'R$ 5,00 investidos nos seus anúncios');

// ── cores ──
$cor = function ($pdf, $texto) use ($paginas) { $r = []; foreach ($paginas[$pdf] as $p) foreach ($p as $t) if (strpos($t[0], $texto) === 0) $r[$t[1]] = 1; return array_keys($r); };
$verm = [ReportPdf::VERMELHO];
vale('ROI negativo em vermelho; positivo, não', $cor('cliente-duas-fases', '-10,4%') === $verm && $cor('cliente-duas-fases', '2,0%') === [ReportPdf::TINTA] && $cor('cliente-misto-cartao-tiktok', '-20,0%') === $verm);
vale('maior queda do funil em vermelho', $cor('cliente-vendas', 'Onde a contagem mais cai') === $verm);
vale('faturamento em verde', $cor('cliente-vendas', 'R$ 4.500,00')[0] === ReportPdf::VERDE);
vale('prejuízo em vermelho; lucro e resultado parcial, não', $cor('financeiro-prejuizo', 'O evento registra') === $verm && $cor('financeiro-lucro', 'O evento registra') === [ReportPdf::TINTA] && $cor('financeiro-sem-entrada', 'O evento registra') === [ReportPdf::TINTA]);
vale('aviso de incompleto em vermelho, só quando há', $cor('cobrancas-incompleto-com-observacoes', 'Relatório possivelmente') === $verm && $cor('cobrancas-todas', 'Relatório possivelmente') === []);
vale('a legenda só fala do vermelho que o PDF usa', strpos(json_encode($paginas['cobrancas-todas']), 'Vermelho') === false && strpos(json_encode($paginas['cobrancas-incompleto-com-observacoes']), 'Vermelho') !== false);
vale('valor a cobrar em azul', in_array(ReportPdf::AZUL, $cor('cobrancas-de-um-evento', 'R$ 53.587,47'), true));
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
