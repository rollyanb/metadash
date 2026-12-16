<?php
// includes/event_report_html.php — versão em tela dos relatórios. Mesma paleta do PDF.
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
        // as regras de lista do relatório não valem para a caixa do funil
        . '.fn-diag ul{display:block;list-style:disc;margin:2px 0 0;padding:0 0 0 18px;border:0;color:inherit}</style><div class="fn-tema">';
    funil_view(array_values($d['funil'] ?? []), $opc);
    echo '</div>';
    foreach ($diag['frases'] ?? [] as $f) echo '<p class="sub">' . h($f) . '</p>';
    return ob_get_clean();
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function rhCards(array $items) {
    $o = '<div class="cards">';
    foreach ($items as $c) $o .= '<div class="card"><span class="lbl">' . h($c[0]) . '</span><b class="c-' . h($c[3] ?? 'ink') . '">' . h($c[1]) . '</b><small>' . h($c[2]) . '</small></div>';
    return $o . '</div>';
}
function rhSection($n, $title, $explain, $body) {
    return '<section><header><i>' . sprintf('%02d', $n) . '</i><div><h2>' . h($title) . '</h2><p>' . h($explain) . '</p></div></header>' . $body . '</section>';
}
// $cols: títulos. $rows: ['cells'=>[], 'sub'=>?, 'colors'=>[], 'total'=>bool]
function rhTable(array $cols, array $rows, $class = '') {
    $o = '<div class="scroll ' . $class . '"><table><thead><tr>';
    foreach ($cols as $c) $o .= '<th>' . h($c) . '</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $o .= '<tr' . (!empty($r['total']) ? ' class="total"' : '') . '>';
        foreach ($r['cells'] as $i => $v) {
            $o .= '<td' . (isset($r['colors'][$i]) ? ' class="c-' . h($r['colors'][$i]) . '"' : '') . ' data-l="' . h($cols[$i]) . '">' . h($v);
            if ($i === 0 && isset($r['sub'])) $o .= '<small>' . h($r['sub']) . '</small>';
            if ($i === 0) foreach ($r['subs'] ?? [] as $s) $o .= '<small>' . h($s) . '</small>';
            $o .= '</td>';
        }
        $o .= '</tr>';
    }
    return $o . '</tbody></table></div>';
}
function rhBars(array $daily, $key, $title, $color, $money = true) {
    $max = 0; foreach ($daily as $r) $max = max($max, $r['m'][$key]);
    $max = $max ?: 1;
    $o = '<div class="chart"><div class="ct"><span class="dot bg-' . $color . '"></span>' . h($title) . '</div><div class="bscroll"><div class="bars">';
    foreach ($daily as $r) {
        $v = $r['m'][$key]; $date = date('d/m', strtotime($r['date']));
        $txt = $money ? 'R$ ' . number_format($v, 2, ',', '.') : rInt($v);
        $o .= '<div class="col" title="' . h($date . ': ' . $txt) . '"><div class="track"><b class="' . ($v > 0 ? '' : 'zero') . '">' . h($txt) . '</b><span class="bg-' . $color . '" style="height:' . ($v > 0 ? max(2, round($v / $max * 130)) : 0) . 'px"></span></div><em>' . $date . '</em></div>';
    }
    return $o . '</div></div></div>';
}

function rhPage(array $d, $body, $pdfUrl, $htmlUrl, $cover = true) {
    $c = REPORT_COLORS; $vars = '';
    foreach ($c as $k => $v) $vars .= "--$k:$v;";
    $css = '';
    foreach (['ink','revenue','alert','accent','spend','gold','muted'] as $k) $css .= ".c-$k{color:var(--$k)!important}.bg-$k{background:var(--$k)}";
    $legend = '';
    foreach ($d['colorLegend'] ?? REPORT_COLOR_LEGEND as $l) $legend .= '<li><span class="dot bg-' . $l[0] . '"></span><b>' . h($l[1]) . '</b> ' . h($l[2]) . '</li>';
    $gl = '';
    foreach ($d['glossary'] as $g) $gl .= '<dt>' . h($g[0]) . '</dt><dd>' . h($g[1]) . '</dd>';

    ob_start(); ?>
<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($d['name'] . ' — ' . $d['typeLabel']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display&family=Lato:wght@400;700;900&display=swap" rel="stylesheet">
<style>
:root{<?= $vars ?>}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Lato,system-ui,sans-serif;background:var(--paper);color:var(--ink);line-height:1.5;font-size:14px}
.wrap{max-width:960px;margin:0 auto;padding:20px 16px 48px}
.cover{background:var(--brand);color:#fff;border-radius:22px;padding:34px 30px 28px;position:relative;box-shadow:0 18px 40px rgba(22,40,92,.22)}
.cover:before{content:"";position:absolute;inset:9px;border:1px solid var(--gold);border-radius:15px;pointer-events:none;opacity:.7}
.cover>*{position:relative}
.brand{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;font-weight:900;letter-spacing:4px;font-size:12px}
.brand span{color:var(--gold);letter-spacing:2px;text-transform:uppercase}
h1{font-family:'DM Serif Display',serif;font-weight:400;font-size:clamp(28px,6vw,46px);line-height:1.12;margin:30px 0 22px;overflow-wrap:anywhere}
.meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px}
.meta div span{display:block;color:var(--gold);font-size:10px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase}
.actions{display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;margin-bottom:14px}
.actions a{padding:11px 20px;border-radius:999px;font-weight:700;font-size:13px;text-decoration:none;border:1px solid var(--accent);color:var(--accent)}
.actions a.main{background:var(--accent);color:#fff}
section{margin-top:34px}
section header{display:flex;gap:14px;margin-bottom:14px}
section header i{flex:none;width:38px;height:38px;border-radius:11px;background:var(--brand);color:var(--gold);display:grid;place-items:center;font-style:normal;font-weight:700;font-size:12px}
h2{font-family:'DM Serif Display',serif;font-weight:400;font-size:23px;color:var(--accent);line-height:1.2}
section header p{color:var(--muted);font-size:13px}
h3{font-family:'DM Serif Display',serif;font-weight:400;font-size:18px;margin:18px 0 4px}
.sub{color:var(--muted);font-size:12px;margin-bottom:8px}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:12px}
.card,.chart,.panel{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;box-shadow:0 6px 18px rgba(40,35,20,.05)}
.card .lbl{display:block;color:var(--muted);font-weight:700;font-size:12px}
.card b{display:block;font-weight:900;font-size:23px;margin:3px 0;overflow-wrap:anywhere}
.card small{display:block;color:var(--muted);font-size:11px;line-height:1.35}
.note{background:var(--soft);border-radius:12px;padding:14px 18px;border-left:3px solid var(--accent);margin-bottom:12px}
.budget .row{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.track-h{height:10px;background:var(--soft);border-radius:9px;overflow:hidden;margin:10px 0}
.track-h span{display:block;height:100%;border-radius:9px}
.chart{margin-bottom:12px}
.ct{font-weight:700;font-size:13px;margin-bottom:10px}
.dot{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:8px}
.bscroll{overflow-x:auto;padding-bottom:4px}
.bars{display:flex;align-items:flex-end;gap:0;min-width:100%;width:max-content}
.col{flex:1 0 68px;text-align:center}
.col .track{height:215px;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;padding:0 3px;border-bottom:1px solid var(--line);background:repeating-linear-gradient(to top,transparent 0 52px,var(--line) 52px 53px)}
.col .track b{font-size:10.5px;white-space:nowrap;margin-bottom:5px;font-variant-numeric:tabular-nums;background:var(--card);padding:0 2px}
.col .track b.zero{color:var(--muted);font-weight:400}
.col .track span{flex:none;width:100%;max-width:34px;border-radius:5px 5px 0 0}
.col em{display:block;font-style:normal;font-size:9.5px;color:var(--muted);white-space:nowrap;margin-top:5px}
.scroll{background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-bottom:12px}
table{width:100%;border-collapse:collapse;font-size:12.5px}
th{background:var(--soft);color:var(--muted);font-size:11px;text-align:right;padding:10px;text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid var(--line)}
th:first-child,td:first-child{text-align:left}
td{padding:9px 10px;border-bottom:1px solid var(--line);text-align:right;font-variant-numeric:tabular-nums}
td:first-child{overflow-wrap:anywhere}
td small{display:block;color:var(--muted);font-size:10.5px;font-weight:400}
tr.total td{background:var(--soft);font-weight:700;border-bottom:0}
dl{display:grid;grid-template-columns:200px 1fr;gap:8px 16px}
dt{font-weight:700}dd{color:var(--muted)}
ul{list-style:none;margin-top:16px;border-top:1px solid var(--line);padding-top:14px;display:grid;gap:6px;color:var(--muted)}
ul b{color:var(--ink);margin-right:6px}
footer{text-align:center;color:var(--muted);font-size:12px;margin-top:34px;border-top:1px solid var(--line);padding-top:16px}
<?= $css ?>
/* direção A (Papel): hierarquia e leitura */
section header{align-items:center;border-bottom:1px solid var(--line);padding-bottom:12px;margin-bottom:16px}
h2{font-size:24px}
.card b{font-variant-numeric:tabular-nums;letter-spacing:-.01em}
.card small{font-size:11.5px}
td small{font-size:11px}
a:focus-visible,button:focus-visible{outline:3px solid var(--gold);outline-offset:2px}
@media print{.actions{display:none}.card,.chart,.panel,tr{break-inside:avoid}.cover,th,.bars span,.track-h span,section header i{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
@media(max-width:700px){
 .scroll{background:none;border:0;overflow:visible}
 thead{display:none}table,tbody,tr,td{display:block;width:100%}
 tr{background:var(--card);border:1px solid var(--line);border-radius:14px;margin-bottom:10px;overflow:hidden}
 td{display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid var(--line)}
 td:before{content:attr(data-l);color:var(--muted);font-weight:400}
 td:first-child{display:block;font-weight:700;background:var(--soft)}td:first-child:before{content:none}
 dl{grid-template-columns:1fr;gap:2px}dd{margin-bottom:10px}
 /* tabela diária: continua tabela e rola de lado, senão vira dezenas de cartões */
 .scroll.compact{background:var(--card);border:1px solid var(--line);overflow-x:auto}
 .compact table{display:table;min-width:520px;font-size:11.5px}.compact thead{display:table-header-group}.compact tbody{display:table-row-group}
 .compact tr{display:table-row;border:0;background:none}.compact td{display:table-cell;width:auto;white-space:nowrap;padding:8px}
 .compact td:before{content:none}.compact td:first-child{display:table-cell;font-weight:400;background:none}
 .compact tr.total td{background:var(--soft);font-weight:700}
}
</style></head><body><div class="wrap">
<?php if ($pdfUrl): ?><div class="actions"><a href="<?= h($htmlUrl) ?>">Salvar HTML</a><a class="main" href="<?= h($pdfUrl) ?>" target="_blank" rel="noopener">Baixar PDF</a></div><?php endif; ?>
<?php if ($cover): ?><div class="cover">
 <div class="brand">METADASH<span><?= h($d['typeLabel']) ?></span></div>
 <h1><?= h($d['name']) ?></h1>
 <div class="meta">
<?php foreach ($d['info'] ?? [['Período analisado', $d['period']], ['Data do evento', $d['eventDate']], ['Contas de anúncio', $d['accounts'] ? implode(' · ', $d['accounts']) : 'Meta Ads'], ['Gerado em', $d['generated']]] as $i): ?>
  <div><span><?= h($i[0]) ?></span><?= h($i[1]) ?></div>
<?php endforeach; ?>
 </div>
</div><?php endif; ?>
<?= $body ?>
<section><header><i>?</i><div><h2>Como ler este relatório</h2><p>Significado de cada número e de cada cor.</p></div></header>
<div class="panel"><dl><?= $gl ?></dl><ul><?= $legend ?></ul></div></section>
<footer>MetaDash · Next Management · gerado em <?= h($d['generated']) ?></footer>
</div></body></html>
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
    $m = $d['m']; $n = 0;
    list($grande, $f1, $f2) = evFraseGrande($d);
    $abre = '<div class="note"><b>' . h(rInt($grande) . ' ' . $f1 . ($f2 !== '' ? ', ' . $f2 : '') . '.') . '</b><br>' . h($d['summary']) . '</div>';
    if (!empty($d['diagnostico']['perdas'])) $abre .= '<div class="note"><b class="c-alert">' . h(evTitulo($d['diagnostico'])) . '</b><br>A explicação está junto do funil, logo abaixo.</div>';
    $b = rhSection(++$n, 'Resumo executivo', 'Quanto foi investido e o que voltou no período.', $abre . rhCards($d['headline']));
    $b .= rhSection(++$n, 'Funil', 'Do clique no anúncio até a compra.', rhFunil($d));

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
    if (!empty($d['textoDolar'])) $inv .= '<div class="note">' . h($d['textoDolar']) . '</div>';
    if (!empty($d['dolarFrase'])) $inv .= '<div class="note">' . h($d['dolarFrase']) . '</div>';
    if (!empty($d['retorno'])) {
        $r = $d['retorno'];
        if ($r['cartoes']) $inv .= rhCards(array_map(function ($c) { return [$c[0], $c[1], $c[2], 'ink']; }, $r['cartoes']));
        $inv .= '<div class="note">' . h($r['nota']) . '</div>';
    }
    if ($d['budget'] > 0) {
        $pct = $d['budgetPct']; $col = $pct >= 90 ? 'alert' : 'accent'; $left = $d['budget'] - $d['spendAll'];
        $inv .= '<div class="panel budget"><div class="row"><b>Orçamento do evento (todo o período' . ($semImp ? '' : ', tráfego sem imposto') . ')</b><b class="c-' . $col . '">' . number_format($pct, 1, ',', '.') . '% utilizado</b></div>'
              . '<div class="track-h"><span class="bg-' . $col . '" style="width:' . round(min(100, $pct), 1) . '%"></span></div>'
              . '<div class="row"><span class="c-muted">Usado ' . h(rMoney($d['spendAll'])) . ' de ' . h(rMoney($d['budget'])) . '</span><b class="c-' . ($left >= 0 ? 'ink' : 'alert') . '">' . ($left >= 0 ? 'Restam ' : 'Excedido em ') . h(rMoney(abs($left))) . '</b></div></div>';
    }
    $b .= rhSection(++$n, 'Investimento e orçamento', $semImp ? 'Anúncios e uso do orçamento do evento.' : 'Anúncios, impostos e uso do orçamento do evento.', $inv);

    $b .= rhSection(++$n, 'Alcance e entrega', 'Como os anúncios foram vistos e quanto custou essa entrega.', rhCards([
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
        $b .= rhSection(++$n, 'Conversões', 'Compras e cadastros atribuídos pela Meta.', $x);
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
        $b .= rhSection(++$n, 'Evolução dia a dia', 'Tendência no gráfico, valor exato na tabela.', $x . rhTable(['Data','Gasto','Cliques','Compras','Faturamento','Leads','ROAS'], $rows, 'compact'));
    }

    if ($d['phases']) {
        $b .= rhSection(++$n, 'Fases e campanhas', 'Agrupadas pelo objetivo na Meta, da maior para a menor em investimento.', rhFases($d['phases']));
    } else {
        $b .= '<section><div class="note">Este evento não tem campanhas vinculadas.</div></section>';
    }
    return rhPage($d, $b, $pdfUrl, $htmlUrl);
}

function renderFinancialReportHtml(array $d, $pdfUrl = null, $htmlUrl = null) {
    $n = 0;
    $b = rhSection(++$n, 'Resumo financeiro', 'O que entrou, o que saiu e o que sobrou.', '<div class="note">' . h($d['summary']) . '</div>' . rhCards($d['headline']));
    if ($d['cats']) {
        $rows = [];
        foreach ($d['cats'] as $k => $v) $rows[] = ['cells'=>[$k, rMoney($v), $d['totalOut'] > 0 ? rPct($v / $d['totalOut'] * 100) : '—']];
        $b .= rhSection(++$n, 'Para onde foi o dinheiro', 'Despesas por categoria.', rhTable(['Categoria','Valor','Participação'], $rows));
    }
    foreach ([['Entradas','Receitas lançadas no evento.','in','totalIn','revenue'], ['Despesas',!empty($d['sem_imposto']) ? 'Custos lançados, incluindo anúncios.' : 'Custos lançados, incluindo anúncios e impostos.','out','totalOut','ink']] as $s) {
        if (!$d[$s[2]]) { $b .= rhSection(++$n, $s[0], $s[1], '<div class="note">Nenhum lançamento registrado.</div>'); continue; }
        $rows = [];
        foreach ($d[$s[2]] as $e) $rows[] = ['cells'=>[$e['desc'], $e['cat'], $e['date'], rMoney($e['amount'])], 'colors'=>[3=>$s[4]]];
        $rows[] = ['total'=>true, 'cells'=>['Total', '', '', rMoney($d[$s[3]])], 'colors'=>[3=>$s[4]]];
        $b .= rhSection(++$n, $s[0], $s[1], rhTable(['Descrição','Categoria','Data','Valor'], $rows));
    }
    return rhPage($d, $b, $pdfUrl, $htmlUrl);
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
