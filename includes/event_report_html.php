<?php
// includes/event_report_html.php — relatórios em tela (evento e financeiro) e as peças que
// cobranças e o link da conta também usam. Desenho em report_html.css; cores em report_theme.php.
require_once __DIR__ . '/report_theme.php';
require_once __DIR__ . '/funil_view.php';
require_once __DIR__ . '/event_diagnostico.php';

/** Bloco do funil na tela, com as cores do tema claro do painel (o relatório não carrega o tema). */
function rhFunil(array $d): string {
    preg_match('/html\.theme-light\s*\{([^}]*)\}/', (string)file_get_contents(__DIR__ . '/theme.php'), $tema);
    $diag = $d['diagnostico'] ?? [];
    $opc = ['titulo' => 'Do anúncio até a compra', 'periodo' => $d['period'] . ' · campanhas de vendas'];
    if ($g = evGargaloTela($diag)) $opc['gargalo'] = $g;
    ob_start();
    echo '<style>.fn-tema{' . ($tema[1] ?? '') . '}'
        . '.fn-diag ul{list-style:disc;margin:2px 0 0;padding:0 0 0 18px}</style><div class="fn-tema">';
    funil_view(array_values($d['funil'] ?? []), $opc);
    echo '</div>';
    foreach ($diag['frases'] ?? [] as $f) echo '<p class="sub">' . h($f) . '</p>';
    return ob_get_clean();
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
/** Texto corrido: o "R$" não fica sozinho no fim da linha. */
function rhTexto($s) { return h(str_replace('R$ ', "R$\u{A0}", (string)$s)); }

/** Números lado a lado: [rótulo, valor, explicação, cor]. */
function rhCards(array $items) {
    $o = '<div class="nums' . (count($items) === 4 ? ' c4' : '') . '">';
    foreach ($items as $c) $o .= '<div><span>' . h($c[0]) . '</span><b class="c-' . h($c[3] ?? 'ink') . '">' . h($c[1]) . '</b><small>' . rhTexto($c[2]) . '</small></div>';
    return $o . '</div>';
}
function rhSection($title, $explain, $body) {
    return '<section class="sec"><h2>' . h($title) . '</h2><p>' . h($explain) . '</p>' . $body . '</section>';
}
/** Texto num quadro. $alerta: notícia ruim, em vermelho, como no PDF. */
function rhNota($texto, $alerta = false, $titulo = '') {
    return '<div class="note' . ($alerta ? ' alert' : '') . '">' . ($titulo !== '' ? '<b>' . h($titulo) . '</b>' : '') . rhTexto($texto) . '</div>';
}
/**
 * $cols: títulos; [título, 'L'] alinha a coluna à esquerda.
 * $rows: ['cells'=>[], 'sub'=>?, 'subs'=>[], 'colors'=>[], 'barra'=>0 a 1, 'total'=>bool]
 */
function rhTable(array $cols, array $rows, $class = '') {
    $nome = array_map(function ($c) { return is_array($c) ? $c[0] : $c; }, $cols);
    $o = '<div class="tb' . ($class !== '' ? ' ' . $class : '') . (count($cols) > 7 && $class === '' ? ' larga' : '') . '"><table><thead><tr>';
    foreach ($cols as $i => $c) $o .= '<th' . (is_array($c) ? ' class="t"' : '') . '>' . h($nome[$i]) . '</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $o .= '<tr' . (!empty($r['total']) ? ' class="total"' : '') . '>';
        foreach ($r['cells'] as $i => $v) {
            $cl = trim((is_array($cols[$i]) ? 't' : '') . (isset($r['colors'][$i]) ? ' c-' . $r['colors'][$i] : ''));
            $o .= '<td' . ($cl !== '' ? ' class="' . h($cl) . '"' : '') . ' data-l="' . h($nome[$i]) . '">' . h($v);
            if ($i === 0 && isset($r['sub'])) $o .= '<small>' . h($r['sub']) . '</small>';
            if ($i === 0) foreach ($r['subs'] ?? [] as $s) $o .= '<small>' . h($s) . '</small>';
            if ($i === 0 && isset($r['barra'])) $o .= '<span class="fatia"><i style="width:' . round(min(1, max(0, $r['barra'])) * 100, 1) . '%"></i></span>';
            $o .= '</td>';
        }
        $o .= '</tr>';
    }
    return $o . '</tbody></table></div>';
}
/** Uma coluna por dia, com o valor em cima. Muitos dias: valor em pé, como no PDF, e a tela rola de lado. */
function rhBars(array $daily, $key, $title, $color, $money = true) {
    $vals = array_map(function ($r) use ($key) { return $r['m'][$key]; }, $daily);
    $max = max($vals); $pico = $daily[array_search($max, $vals)]['date']; $n = count($daily);
    $fmt = function ($v) use ($money) { return $money ? 'R$ ' . number_format($v, 2, ',', '.') : rInt($v); };
    $dia = function ($data) { return date('d/m', strtotime($data)); };
    $o = '<div class="box"><div class="gt"><h3>' . h($title) . '</h3>' . ($max > 0 ? '<span>Maior dia: ' . h($fmt($max)) . ' em ' . $dia($pico) . '</span>' : '')
       . '</div><div class="bscroll"><div class="bars' . ($n > 12 ? ' muitos' : ($n > 4 ? ' alguns' : '')) . '">';
    foreach ($daily as $i => $r) {
        $v = $vals[$i]; $txt = $fmt($v);
        $o .= '<div class="col" title="' . h($dia($r['date']) . ': ' . $txt) . '"><b' . ($v > 0 ? '' : ' class="zero"') . '>' . h($txt) . '</b><i class="bg-' . $color . '" style="height:' . ($v > 0 ? max(2, round($v / $max * 130)) : 0) . 'px"></i><em>' . $dia($r['date']) . '</em></div>';
    }
    return $o . '</div></div></div>';
}

/**
 * A página inteira, num arquivo só (o "Salvar HTML" abre sem o painel).
 * $capa: [número grande ('' = sem número), [frases], [números da faixa]], na mesma ordem da capa do PDF.
 * $mais: 'periodos' => [[nome, endereço, escolhido]] e 'fim' => HTML depois da página.
 */
function rhPage(array $d, array $capa, $body, $pdfUrl, $htmlUrl = null, array $mais = []) {
    list($grande, $frases, $nums) = $capa;
    $css = ''; foreach (REPORT_COLORS as $k => $v) $css .= "--$k:$v;";
    $css = ":root{{$css}}" . file_get_contents(__DIR__ . '/report_html.css');
    foreach (['ink', 'revenue', 'alert', 'accent', 'spend', 'muted'] as $k) $css .= ".c-$k{color:var(--$k)}.bg-$k{background:var(--$k)}";
    $n = mb_strlen($grande);
    ob_start(); ?>
<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($d['name'] . ' — ' . $d['typeLabel']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet">
<style><?= $css ?></style></head><body><div class="pg">
<header class="hero"><div class="marca"><b><i aria-hidden="true">M</i>MetaDash</b><span><?= h($d['typeLabel']) ?></span></div>
<h1><?= h($d['name']) ?></h1>
<?php if ($n): ?><div class="num<?= $n > 5 ? ' r' : '' ?>" style="--n:<?= $n ?>"><?= h($grande) ?></div><?php endif; ?>
<?php foreach ($frases as $f): ?><div class="frase"><?= rhTexto($f) ?></div><?php endforeach; ?>
<div class="pes"><dl class="info">
<?php foreach ($d['info'] ?? [['Período analisado', $d['period']], ['Data do evento', $d['eventDate']], ['Contas de anúncio', $d['accounts'] ? implode(' · ', $d['accounts']) : 'Meta Ads'], ['Gerado em', $d['generated']]] as $i): ?>
<div><dt><?= h($i[0]) ?></dt><dd><?= h($i[1]) ?></dd></div>
<?php endforeach; ?>
</dl>
<?php if ($pdfUrl): ?><div class="acoes"><a class="main" href="<?= h($pdfUrl) ?>"<?= $htmlUrl ? ' target="_blank" rel="noopener"' : '' ?>>Baixar PDF</a><?php if ($htmlUrl): ?><a href="<?= h($htmlUrl) ?>">Salvar HTML</a><?php endif; ?></div><?php endif; ?></div>
</header>
<?php if (!empty($mais['periodos'])): ?><nav class="per" aria-label="Período"><?php foreach ($mais['periodos'] as $p): ?><a href="<?= h($p[1]) ?>"<?= $p[2] ? ' class="on" aria-current="true"' : '' ?>><?= h($p[0]) ?></a><?php endforeach; ?></nav><?php endif; ?>
<?php if ($nums): ?><div class="kp<?= count($nums) === 3 ? ' c3' : '' ?>" style="--n:<?= max(array_map('mb_strlen', array_column($nums, 1))) ?>">
<?php foreach ($nums as $i => $c): ?><div<?= count($nums) % 2 && $i === count($nums) - 1 ? ' class="w"' : '' ?>><span><?= h($c[0]) ?></span><b class="c-<?= h($c[3] ?? 'ink') ?>"><?= h($c[1]) ?></b><small><?= rhTexto($c[2]) ?></small></div><?php endforeach; ?>
</div><?php endif; ?>
<?= $body ?>
<section class="sec"><h2>Como ler este relatório</h2><p>Significado de cada número e de cada cor.</p>
<dl class="ler"><?php foreach ($d['glossary'] as $g): ?><div><dt><?= h($g[0]) ?></dt><dd><?= h($g[1]) ?></dd></div><?php endforeach; ?></dl>
<ul class="cores"><?php foreach ($d['colorLegend'] ?? REPORT_COLOR_LEGEND as $l): ?><li><i class="bg-<?= $l[0] ?>"></i><b><?= h($l[1]) ?></b> <?= h($l[2]) ?></li><?php endforeach; ?></ul></section>
<footer>MetaDash · Next Management · gerado em <?= h($d['generated']) ?></footer>
</div><?= $mais['fim'] ?? '' ?></body></html>
<?php
    return ob_get_clean();
}

/** Tabelas das fases. Sem impressões nem cliques coletados, as colunas de entrega saem. */
function rhFases(array $phases): string {
    $x = '';
    foreach ($phases as $p) {
        $s = $p['m']; $hasP = $s['purchases'] > 0; $hasL = $s['leads'] > 0; $hasE = $s['impressions'] > 0 || $s['clicks'] > 0;
        $cols = ['Campanha','Gasto'];
        if ($hasE) array_push($cols, 'Cliques', 'CTR', 'CPC');
        if ($hasP) array_push($cols, 'Compras', 'Faturamento', 'Custo/compra', 'ROAS');
        if ($hasL) array_push($cols, 'Leads', 'Custo/lead');
        $line = function ($name, $y) use ($hasP, $hasL, $hasE) {
            $c = [$name, rMoney($y['spend'])];
            if ($hasE) array_push($c, $y['impressions'] > 0 ? rInt($y['clicks']) : '—', $y['impressions'] > 0 ? rPct($y['ctr']) : '—', $y['clicks'] ? rMoney($y['cpc']) : '—');
            if ($hasP) array_push($c, rInt($y['purchases']), rMoney($y['revenue']), $y['purchases'] ? rMoney($y['cpa']) : '—', $y['revenue'] > 0 ? rX($y['roas']) : '—');
            if ($hasL) array_push($c, rInt($y['leads']), $y['leads'] ? rMoney($y['cpl']) : '—');
            return $c;
        };
        $rows = [];
        foreach ($p['campaigns'] as $c) $rows[] = ['cells'=>$line($c['name'], $c['m']), 'sub'=>$c['active'] ? 'Ativa' : 'Pausada'];
        if (count($rows) > 1) $rows[] = ['total'=>true, 'cells'=>$line('Total da fase', $s)];
        $x .= '<h3>' . h($p['label']) . '</h3><div class="sub">' . count($p['campaigns']) . ' campanha(s) · gasto ' . h(rMoney($s['spend']))
            . ($hasE ? ' · ' . h(rInt($s['impressions'])) . ' impressões' : '') . '</div>' . rhTable($cols, $rows);
    }
    return $x;
}

function renderEventReportHtml(array $d, $pdfUrl = null, $htmlUrl = null) {
    $m = $d['m'];
    list($grande, $f1, $f2, $usado) = evFraseGrande($d);      // o número que a frase já diz não se repete na faixa
    $capa = [rInt($grande), array_filter([$f1, $f2]), array_values(array_filter($d['headline'], function ($c) use ($usado) { return $c[0] !== $usado; }))];
    $abre = rhNota($d['summary']);
    if (!empty($d['diagnostico']['perdas'])) $abre .= rhNota('A explicação está junto do funil, logo abaixo.', true, evTitulo($d['diagnostico']));
    $b = rhSection('Resumo executivo', 'Quanto foi investido e o que voltou no período.', $abre);
    $b .= rhSection('Funil', 'Do clique no anúncio até a compra.', rhFunil($d));

    $semImp = semQuadroImposto($d['tax']);
    $cartoes = [['Valor gasto em anúncios', rMoney($m['spend']), 'Tráfego pago', 'ink']];
    if (!$semImp) array_push($cartoes,
        ['Valor gasto em imposto', rMoney($d['tax']['total']), 'ISS ' . rMoney($d['tax']['iss']) . ' · PIS e COFINS ' . rMoney($d['tax']['pis_cofins']), 'ink'],
        ['Investimento total', rMoney($d['tax']['total_geral']), 'Anúncios + imposto', 'ink']);
    if ($partes = partesContaMista($d['tax'], $m['spend'])) $cartoes = [
        ['Anúncios em dólar', rMoney($partes['dolar']), 'Sem imposto da Meta', 'ink'],
        ['Anúncios em real', rMoney($partes['real']), 'Parte com imposto', 'ink'],
        ['Valor gasto em imposto', rMoney($partes['imposto']), 'Só sobre a parte em real: ISS ' . rMoney($d['tax']['iss']) . ' · PIS e COFINS ' . rMoney($d['tax']['pis_cofins']), 'ink'],
        ['Investimento total', rMoney($d['tax']['total_geral']), 'Dólar + real + imposto', 'ink'],
    ];
    if (!empty($d['tax']['cartao'])) $cartoes = array_map(function ($c) { return [$c[0], $c[1], $c[2], 'ink']; }, cartoesImpostoCartao($d['tax'], (float)$m['spend']));
    $inv = rhCards($cartoes);
    if (!empty($d['textoDolar'])) $inv .= rhNota($d['textoDolar']);
    if (!empty($d['dolarFrase'])) $inv .= rhNota($d['dolarFrase']);
    if (!empty($d['retorno'])) {
        $r = $d['retorno'];
        if ($r['cartoes']) $inv .= rhCards(array_map(function ($c) { return [$c[0], $c[1], $c[2], 'ink']; }, $r['cartoes']));
        $inv .= rhNota($r['nota']);
    }
    if ($d['budget'] > 0) {
        $pct = $d['budgetPct']; $col = $pct >= 90 ? 'alert' : 'accent'; $left = $d['budget'] - $d['spendAll'];
        $inv .= '<div class="box verba"><div><b>Orçamento do evento (todo o período' . ($semImp ? '' : ', tráfego sem imposto') . ')</b><b class="c-' . $col . '">' . number_format($pct, 1, ',', '.') . '% utilizado</b></div>'
              . '<span class="regua"><i class="bg-' . $col . '" style="width:' . round(min(100, $pct), 1) . '%"></i></span>'
              . '<div><span class="c-muted">Usado ' . h(rMoney($d['spendAll'])) . ' de ' . h(rMoney($d['budget'])) . '</span><b class="c-' . ($left >= 0 ? 'ink' : 'alert') . '">' . ($left >= 0 ? 'Restam ' : 'Excedido em ') . h(rMoney(abs($left))) . '</b></div></div>';
    }
    $b .= rhSection('Investimento e orçamento', $semImp ? 'Anúncios e uso do orçamento do evento.' : 'Anúncios, impostos e uso do orçamento do evento.', $inv);

    $b .= rhSection('Alcance e entrega', 'Como os anúncios foram vistos e quanto custou essa entrega.', rhCards([
        ['Impressões', rInt($m['impressions']), 'Exibições dos anúncios', 'ink'],
        ['Cliques', rInt($m['clicks']), 'Cliques nos anúncios', 'ink'],
        ['CTR', rPct($m['ctr']), 'Cliques a cada 100 exibições', 'ink'],
        ['CPC médio', rMoney($m['cpc']), 'Custo por clique', 'ink'],
        ['CPM médio', rMoney($m['cpm']), 'Custo por mil exibições', 'ink'],
    ]));

    if ($m['purchases'] > 0 || $m['leads'] > 0) {
        $x = '';
        if ($m['purchases'] > 0) $x .= rhCards([
            ['Compras', rInt($m['purchases']), 'Compras atribuídas', 'ink'],
            ['Faturamento', rMoney($m['revenue']), 'Valor das compras', $m['revenue'] > 0 ? 'revenue' : 'ink'],
            ['Custo por compra', rMoney($m['cpa']), 'Tráfego ÷ compras', 'ink'],
            ['Ticket médio', rMoney($m['ticket']), 'Faturamento ÷ compras', 'ink'],
        ]);
        if ($m['leads'] > 0) $x .= rhCards([['Leads', rInt($m['leads']), 'Cadastros captados', 'ink'], ['Custo por lead', rMoney($m['cpl']), 'Tráfego ÷ leads', 'ink']]);
        $b .= rhSection('Conversões', 'Compras e cadastros atribuídos pela Meta.', $x);
    }

    if ($d['daily']) {
        $x = rhBars($d['daily'], 'spend', 'Gasto em tráfego por dia', 'spend');
        if ($d['hasRevenue']) $x .= rhBars($d['daily'], 'revenue', 'Faturamento por dia', 'revenue');
        elseif ($m['leads'] > 0) $x .= rhBars($d['daily'], 'leads', 'Leads por dia', 'accent', false);
        $rows = [];
        foreach ($d['daily'] as $r) { $y = $r['m'];
            $rows[] = ['cells'=>[rDate($r['date']), rMoney($y['spend']), rInt($y['clicks']), rInt($y['purchases']), rMoney($y['revenue']), rInt($y['leads']), $y['revenue'] > 0 && $y['spend'] > 0 ? rX($y['roas']) : '—'], 'colors'=>[4=>$y['revenue'] > 0 ? 'revenue' : 'muted']];
        }
        $rows[] = ['total'=>true, 'cells'=>['Total', rMoney($m['spend']), rInt($m['clicks']), rInt($m['purchases']), rMoney($m['revenue']), rInt($m['leads']), $d['hasRevenue'] ? rX($m['roas']) : '—'], 'colors'=>[4=>$d['hasRevenue'] ? 'revenue' : 'muted']];
        $b .= rhSection('Evolução dia a dia', 'Tendência no gráfico, valor exato na tabela.', $x . rhTable(['Data','Gasto','Cliques','Compras','Faturamento','Leads','ROAS'], $rows, 'compact'));
    }

    if ($d['phases']) {
        $b .= rhSection('Fases e campanhas', 'Agrupadas pelo objetivo na Meta, da maior para a menor em investimento.', rhFases($d['phases']));
    } else {
        $b .= '<section class="sec">' . rhNota('Este evento não tem campanhas vinculadas.') . '</section>';
    }
    return rhPage($d, $capa, $b, $pdfUrl, $htmlUrl);
}

function renderFinancialReportHtml(array $d, $pdfUrl = null, $htmlUrl = null) {
    $h = $d['headline'];   // entradas, despesas, resultado e margem
    $b = rhSection('Resumo financeiro', 'O que entrou, o que saiu e o que sobrou.', rhNota($d['summary'], $d['in'] && $d['result'] < 0));
    if ($d['cats']) {
        $rows = [];
        foreach ($d['cats'] as $k => $v) $rows[] = ['cells'=>[$k, rMoney($v), $d['totalOut'] > 0 ? rPct($v / $d['totalOut'] * 100) : '—'], 'barra'=>$d['totalOut'] > 0 ? $v / $d['totalOut'] : 0];
        $b .= rhSection('Para onde foi o dinheiro', 'Despesas por categoria.', rhTable(['Categoria','Valor','Participação'], $rows));
    }
    foreach ([['Entradas','Receitas lançadas no evento.','in','totalIn','revenue'], ['Despesas',!empty($d['sem_imposto']) ? 'Custos lançados, incluindo anúncios.' : 'Custos lançados, incluindo anúncios e impostos.','out','totalOut','ink']] as $s) {
        if (!$d[$s[2]]) { $b .= rhSection($s[0], $s[1], rhNota('Nenhum lançamento registrado.')); continue; }
        $rows = [];
        foreach ($d[$s[2]] as $e) $rows[] = ['cells'=>[$e['desc'], $e['cat'], $e['date'], rMoney($e['amount'])], 'colors'=>[3=>$s[4]]];
        $rows[] = ['total'=>true, 'cells'=>['Total', '', '', rMoney($d[$s[3]])], 'colors'=>[3=>$s[4]]];
        $b .= rhSection($s[0], $s[1], rhTable(['Descrição', ['Categoria','L'], ['Data','L'], 'Valor'], $rows));
    }
    return rhPage($d + ['colorLegend' => FINANCE_COLOR_LEGEND], $h ? [$h[2][1], [$h[2][0], $h[2][2]], [$h[0], $h[1], $h[3]]] : ['', [], []], $b, $pdfUrl, $htmlUrl);
}

/** Envia o relatório no formato pedido: ?format=pdf | html (&download=1). */
function sendReport(array $d, $kind, array $query) {
    $format = ($query['format'] ?? '') === 'pdf' ? 'pdf' : 'html';
    $download = !empty($query['download']);
    $file = ($kind === 'fin' ? 'financeiro-' : 'relatorio-') . rSlug($d['name']) . '-' . date('Y-m-d');
    header('Cache-Control: private, no-store');
    if ($format === 'pdf') {
        require_once __DIR__ . '/event_report_pdf.php';
        if ($kind !== 'fin') require_once __DIR__ . '/event_report_perf_pdf.php';
        $pdf = $kind === 'fin' ? renderFinancialReportPdf($d) : renderEventPerfPdf($d);
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $file . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    $base = array_intersect_key($query, array_flip(['event_id','type','date_start','date_end']));
    $pdfUrl = $download ? null : '?' . http_build_query($base + ['format'=>'pdf']);
    $htmlUrl = $download ? null : '?' . http_build_query($base + ['format'=>'html', 'download'=>1]);
    if ($download) header('Content-Disposition: attachment; filename="' . $file . '.html"');
    echo $kind === 'fin' ? renderFinancialReportHtml($d, $pdfUrl, $htmlUrl) : renderEventReportHtml($d, $pdfUrl, $htmlUrl);
}
