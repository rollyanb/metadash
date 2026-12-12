<?php
// Faturamento por fase no relatório do evento, com banco simulado e dados fictícios. Só CLI.
// Com argumento "gravar <pasta>" salva o HTML e o PDF para conferência visual.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/event_report.php';
require __DIR__ . '/../includes/event_report_html.php';

// [dia, campanha, gasto, compras, faturamento, leads]
$SNAP = [
    ['2026-12-01', '1', 800.00, 40, 6200.50, 0], ['2026-12-02', '1', 400.00, 12, 1900.00, 0],
    ['2026-12-02', '2', 300.00, 15, 2105.50, 8], ['2026-12-02', '3', 150.00, 0, 0, 0], ['2026-12-03', '4', 90.00, 0, 0, 0],
];
$CAMP = [['1', '[TESTE] Vendas Abertas - Publico Frio', 'OUTCOME_SALES'], ['2', '[TESTE] Vendas Abertas - Quente/Morno', 'OUTCOME_SALES'],
         ['3', '[TESTE] Alcance', 'OUTCOME_AWARENESS'], ['4', '[TESTE] Engajamento', 'OUTCOME_ENGAGEMENT']];

class Banco {
    function soma($linhas) { $t = ['spend'=>0,'purchases'=>0,'leads'=>0,'revenue'=>0,'impressions'=>0,'clicks'=>0];
        foreach ($linhas as $l) { $t['spend'] += $l[2]; $t['purchases'] += $l[3]; $t['revenue'] += $l[4]; $t['leads'] += $l[5]; $t['impressions'] += 10000; $t['clicks'] += 200; }
        return $t; }
    function grupo($i, $chave) { global $SNAP; $g = [];
        foreach ($SNAP as $l) $g[$l[$i]][] = $l;
        return array_map(function ($k, $v) use ($chave) { return [$chave => (string)$k] + $this->soma($v); }, array_keys($g), $g); }
    function fetch($sql) { global $SNAP; return strpos($sql, 'campaign_snapshots') !== false ? $this->soma($SNAP) : false; }
    function fetchAll($sql) { global $CAMP;
        if (strpos($sql, 'FROM event_campaigns') !== false) return array_map(function ($c) { return ['campaign_id'=>$c[0], 'campaign_name'=>$c[1], 'objective'=>$c[2], 'status'=>'ACTIVE']; }, $CAMP);
        if (strpos($sql, 'GROUP BY snapshot_date') !== false) return $this->grupo(0, 'snapshot_date');
        if (strpos($sql, 'GROUP BY campaign_id') !== false) return $this->grupo(1, 'campaign_id');
        return [];
    }
}

$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

$d = eventReportData(new Banco, ['id'=>1, 'name'=>'EVENTO TESTE', 'date_event'=>'2026-12-03', 'date_campaign_start'=>'2026-12-01',
    'date_campaign_end'=>'2026-12-03', 'budget'=>5000, 'created_at'=>'2026-11-01', 'account_id'=>'act_ficticia'], 'final');
$fases = array_column($d['phases'], null, 'label');
$porFase = array_sum(array_map(function ($p) { return $p['m']['revenue']; }, $d['phases']));
$porDia  = array_sum(array_map(function ($r) { return $r['m']['revenue']; }, $d['daily']));
vale('soma por fase = soma dos dias = total', abs($porFase - 10206) < 0.01 && abs($porDia - 10206) < 0.01 && abs($d['m']['revenue'] - 10206) < 0.01);
vale('campanhas somam o total da fase', abs(array_sum(array_map(function ($c) { return $c['m']['revenue']; }, $fases['Vendas']['campaigns'])) - $fases['Vendas']['m']['revenue']) < 0.01);
vale('topo já traz o faturamento total', in_array(['Faturamento', rMoney(10206)], array_map(function ($h) { return [$h[0], $h[1]]; }, $d['headline']), true));

$html = renderEventReportHtml($d);
$sec = substr($html, strpos($html, 'Fases e campanhas'));
$bloco = function ($rotulo) use ($sec) { $i = strpos($sec, "<h3>$rotulo</h3>"); $f = strpos($sec, '</table>', $i); return substr($sec, $i, $f - $i); };
$v = $bloco('Vendas');
vale('coluna Faturamento na fase de vendas', strpos($v, 'Faturamento') !== false);
vale('valor por campanha e total da fase', strpos($v, rMoney(8100.50)) !== false && strpos($v, rMoney(2105.50)) !== false && strpos($v, rMoney(10206)) !== false);
foreach (['Alcance', 'Engajamento'] as $f) vale("$f sem coluna nova", strpos($bloco($f), 'Faturamento') === false && strpos($bloco($f), 'Compras') === false);

require_once __DIR__ . '/../includes/event_report_perf_pdf.php';
if (($argv[1] ?? '') === 'gravar') {
    file_put_contents($argv[2] . '/index.html', $html);
    file_put_contents($argv[2] . '/relatorio.pdf', renderEventPerfPdf($d));
}
$fonte = file_get_contents(__DIR__ . '/../includes/event_report_perf_pdf.php');
vale('PDF tem coluna e valor de faturamento', strpos($fonte, "['Faturamento', 22, 'R']") !== false && strpos($fonte, "lrInt(\$x['purchases']), rMoney(\$x['revenue'])") !== false);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
