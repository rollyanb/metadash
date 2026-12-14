<?php
// Imposto do cartão sobre o gasto em dólar (percentual informado pela agência). Dados fictícios.
require __DIR__ . '/../includes/event_report.php';
require __DIR__ . '/../includes/client_report.php';
require __DIR__ . '/../includes/event_report_perf_pdf.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }

// mesmo banco fictício do teste do relatório do evento, com a tabela de configurações
preg_match('/^class BancoEvento \{.*?^\}/ms', file_get_contents(__DIR__ . '/relatorio_evento_test.php'), $classe);
eval($classe[0]);
function banco($moeda, $pct = null, $misto = false) {
    $b = new BancoEvento;
    $b->execute('CREATE TABLE system_settings (`key` TEXT PRIMARY KEY, `value` TEXT)');
    $b->execute('UPDATE ad_accounts SET currency=?', [$moeda]);
    if ($misto) {   // segunda conta, em real, no mesmo evento
        $b->execute("INSERT INTO ad_accounts VALUES ('2','Conta em real','BRL',0)");
        $b->execute("INSERT INTO campaign_snapshots VALUES ('c1','2','2026-12-05',1000,0,0,0,100,10)");
    }
    if ($pct !== null) salvarPct($b, 'pct_dolar_evento_1', $pct);
    return $b;
}
$ev = ['id' => 1, 'name' => 'Festa Exemplo', 'account_id' => '1', 'date_event' => '2026-12-20', 'budget' => 8000,
    'status' => 'active', 'created_at' => '2026-12-01', 'date_campaign_start' => '2026-12-01', 'date_campaign_end' => '2026-12-10'];
$rel = function ($b) use ($ev) { $d = eventReportData($b, $ev, 'parcial', '2026-12-01', '2026-12-10'); unset($d['generated']); return $d; };
$texto = function ($d) {
    $h = renderEventReportHtml($d + ['generated' => 'x']);
    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $h)), ENT_QUOTES, 'UTF-8'));
};
$metaErrada = '/\bISS\b|PIS|COFINS|impostos cobrados|Imposto da Meta|imposto pela Meta/u';

foreach (['15' => 15.0, '15,5' => 15.5, '15.5' => 15.5, '' => 0.0, '0' => 0.0, '100' => 100.0] as $t => $v)
    vale("aceita '$t'", lerPercentual((string)$t) === $v);
foreach (['101', '100,01', '-1', '15%', 'abc', '1e2', '15,555'] as $t) vale("recusa '$t'", lerPercentual($t) === null);

$base = calcMetaTaxParcial(5000.0, 5000.0, true);
vale('0% não muda nada', aplicarImpostoCartao($base, 0) === $base);
vale('sem gasto em dólar o % não muda nada', aplicarImpostoCartao(calcMetaTaxParcial(5000.0, 0.0), 15) === calcMetaTaxParcial(5000.0, 0.0));
vale('vazio = igual a hoje (dólar)', serialize($rel(banco('USD'))) === serialize($rel(banco('USD', 0.0))));
vale('conta em real não muda com % gravado', serialize($rel(banco('BRL'))) === serialize($rel(banco('BRL', 15.0))));

$d = $rel(banco('USD', 15.0));
vale('dólar 15%: imposto sobre o gasto', $d['tax']['cartao'] === 750.0 && $d['tax']['total_geral'] == 5750.0 && $d['tax']['total'] == 0);
vale('dólar 15%: saldo com imposto', $d['balance'] == 6000 - 5750);
vale('dólar 15%: ROAS e ROI sem e com', array_column($d['retorno']['cartoes'], 1) === ['1,20x', '1,04x', '20,0%', '4,3%']);
$t = $texto($d);
vale('tela 15%: dois valores', strpos($t, 'Valor gasto em anúncios') !== false && strpos($t, 'Valor gasto em anúncios + imposto') !== false && strpos($t, '5.750,00') !== false);
vale('tela 15%: diz que é do cartão e não da Meta', strpos($t, 'informado pela agência') !== false && strpos($t, 'não é uma cobrança da Meta') !== false);
vale('tela 15%: nenhum texto de imposto da Meta', !preg_match($metaErrada, $t));
vale('tela 15%: resumo, saldo', strpos($t, 'com imposto, R$ 5.750,00') !== false && strpos($t, 'R$ 250,00') !== false);
vale('PDF 15% gera', strncmp(renderEventPerfPdf($d + ['generated' => 'x']), '%PDF', 4) === 0);

$m = $rel(banco('USD', 15.0, true));   // 5000 em dólar + 1000 em real
vale('misto: cartão só no dólar', $m['tax']['cartao'] === 750.0);
vale('misto: Meta só no real', $m['tax']['total'] == calcMetaTax(1000.0)['total']);
vale('misto: total soma os dois', abs($m['tax']['total_geral'] - (6000 + 750 + $m['tax']['total'])) < 0.01);
vale('misto: ROAS com imposto', strpos($m['retorno']['nota'], 'e o da Meta sobre a parte em real') !== false);

$x = ['name' => 'Festa', 'eventDate' => '2026-12-20', 'start' => '2026-12-01', 'end' => '2026-12-02', 'updated' => '2026-12-02', 'spend' => 1000, 'revenue' => 2000,
    'purchases' => 4, 'leads' => 0, 'impressions' => 1000, 'clicks' => 50, 'reach' => 900, 'addToCart' => 0, 'checkout' => 0, 'roas' => 2,
    'daily' => [['snapshot_date' => '2026-12-01', 'add_to_cart' => 0, 'checkout' => 0, 'spend' => 1000, 'revenue' => 2000, 'purchases' => 4, 'leads' => 0, 'impressions' => 1000, 'clicks' => 50, 'isento' => 1000]],
    'creatives' => [], 'assets' => [], 'tiktok' => 0, 'isento' => 1000, 'escopo_isento' => true];
$c0 = clientReportData($x); $c = clientReportData($x + ['pct_cartao' => 15]);
vale('link: vazio = igual a hoje', serialize(clientReportData($x + ['pct_cartao' => 0])) === serialize($c0));
vale('link 15%: cartões', array_column($c['taxCards'], 1) === ['R$ 1.000,00', 'R$ 1.150,00']);
vale('link 15%: dia com imposto', crComImposto($c['daily'][0]['m']) == 1150.0);
vale('link 15%: texto', strpos($c['textoDolar'], 'informado pela agência') !== false);
$ch = html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', ' ', renderClientReportHtml($c, [], '', '#'))), ENT_QUOTES, 'UTF-8');
vale('link 15%: nenhum texto de imposto da Meta', !preg_match($metaErrada, $ch));
vale('link 15%: PDF', strncmp(renderClientReportPdf($c), '%PDF', 4) === 0);

require_once __DIR__ . '/local_report_ficticio.php';
$l = lrBancoFicticio(); $l->execute("INSERT INTO ad_accounts VALUES ('act_1','Conta','1')");
$l0 = lrDadosDoMes($l, ['act_1'], 'Padaria', '2026-11', [], '2026-12-05');
$l15 = lrDadosDoMes($l, ['act_1'], 'Padaria', '2026-11', ['pct_cartao' => 15], '2026-12-05');
vale('mensal: vazio = igual a hoje', lrDadosDoMes($l, ['act_1'], 'Padaria', '2026-11', ['pct_cartao' => 0], '2026-12-05') === $l0);
vale('mensal 15%', $l15['cartao'] === round($l15['investido'] * .15, 2) && abs($l15['com_imposto'] - $l15['investido'] * 1.15) < 0.01 && $l15['imposto'] === null);
vale('mensal 15%: texto', strpos($l15['texto_dolar'], 'informado pela agência') !== false);
vale('mensal 15%: PDF', strncmp(renderLocalReportPdf($l15), '%PDF', 4) === 0);

// revisão: legenda do misto, meses, TikTok e upsert
$xm = ['spend' => 1500, 'isento' => 1000, 'escopo_isento' => false] + $x;
$cm = clientReportData($xm + ['pct_cartao' => 15]);
vale('misto: legenda separa cartão e Meta', strpos($cm['main'][2][2], 'cartão R$ 150,00 (dólar)') !== false && strpos($cm['main'][2][2], '(real)') !== false && strpos($cm['main'][2][2], 'só sobre o real') === false);
$ct = clientReportData(['spend' => 1800, 'tiktok' => 300] + $xm + ['pct_cartao' => 15]);
vale('misto com TikTok: 6 cartões e legenda', count($ct['taxCards']) === 6 && end($ct['taxCards'])[2] === 'Dólar + real + TikTok + impostos');

require_once __DIR__ . '/../includes/local_report_mail.php';
$s = new BancoEvento; $s->execute('CREATE TABLE system_settings (`key` TEXT PRIMARY KEY, `value` TEXT)');
lrSalvarPct($s, 7, '2026-12', 15.0, '2026-12-14');
salvarPct($s, 'pct_dolar_local_7', 15.0);
vale('upsert: uma linha por chave', count($s->fetchAll("SELECT * FROM system_settings WHERE `key`='pct_dolar_local_7'")) === 1);
lrSalvarPct($s, 7, '2026-08', 5.0, '2026-12-14');
vale('mês antigo não troca o último', pctSalvo($s, 'pct_dolar_local_7') === 15.0 && lrPct($s, 7, '2026-08') === 5.0);
vale('mês sem registro não herda', lrPct($s, 7, '2026-09') === 0.0 && lrPctCampo($s, 7, '2026-09') === 15.0);
lrFixarPct($s, 7, '2026-09'); lrFixarPct($s, 7, '2026-08');
vale('gerar fixa o usado e não troca o gravado', lrPctCampo($s, 7, '2026-09') === 0.0 && lrPct($s, 7, '2026-08') === 5.0);
vale('chaves cabem em 50 letras', strlen('pct_dolar_local_2147483647_2026-12') <= 50);
vale('tela só grava se o campo mudou', strpos(file_get_contents(__DIR__ . '/../event.php'), 'campo.value === campo.defaultValue') !== false);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
