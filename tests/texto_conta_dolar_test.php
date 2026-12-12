<?php
// Explicação ao cliente em conta paga em dólar. Dados fictícios. "gravar <pasta>" salva amostras. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/client_report.php';
require __DIR__ . '/../includes/local_report_pdf.php';
require __DIR__ . '/local_report_ficticio.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
function cliente($gasto, $isento, $escopo, $tt = 0) {
    return clientReportData(['name'=>'Evento Exemplo', 'eventDate'=>null, 'dateStart'=>'2026-11-01', 'dateEnd'=>'2026-11-30', 'all'=>false, 'syncedAt'=>null,
        'spend'=>$gasto, 'revenue'=>0, 'purchases'=>0, 'leads'=>0, 'views'=>0, 'addToCart'=>0, 'checkout'=>0, 'impressions'=>10, 'clicks'=>1, 'reachCount'=>5,
        'roas'=>0, 'roi'=>0, 'cpa'=>0, 'cpl'=>0, 'ctr'=>0, 'cpm'=>0, 'freq'=>0, 'show'=>false, 'cmp'=>['revenue'=>null,'spend'=>null,'impressions'=>null],
        'daily'=>[], 'tiktok'=>$tt, 'isento'=>$isento, 'escopo_isento'=>$escopo, 'creatives'=>[], 'assets'=>[]]);
}
$todo = cliente(500, 500, true); $misto = cliente(500, 200, false); $real = cliente(500, 0, false);
vale('só dólar, só real, misto', $todo['textoDolar'] === TEXTO_CONTA_DOLAR && $real['textoDolar'] === '' && $misto['textoDolar'] === TEXTO_CONTA_DOLAR_MISTO);
vale('dólar com TikTok somado: não afirma sobre o total', cliente(500, 400, true, 100)['textoDolar'] === TEXTO_CONTA_DOLAR_MISTO);
vale('frase mista não afirma "não há imposto" sobre o total', strpos(TEXTO_CONTA_DOLAR_MISTO, 'Sobre essa parte') !== false);
$cm = cliente(1500, 1000, false);
vale('cliente misto: dólar, real e imposto separados', array_column($cm['taxCards'], 0) === ['Anúncios em dólar', 'Anúncios em real', 'Valor gasto em imposto', 'Total com impostos']);
vale('cliente real: anúncios e imposto separados', array_slice(array_column(cliente(1500, 0, false)['taxCards'], 0), 0, 2) === ['Valor gasto em anúncios', 'Valor gasto em imposto']);
vale('cliente dólar: só anúncios', array_column(cliente(1500, 1500, true)['taxCards'], 0) === ['Valor gasto em anúncios']);
$com = clientReportData(['name'=>'Evento Exemplo','eventDate'=>null,'dateStart'=>'2026-11-01','dateEnd'=>'2026-11-30','all'=>false,'syncedAt'=>null,'spend'=>5000,'revenue'=>6000,'purchases'=>60,'leads'=>0,'views'=>0,'addToCart'=>0,'checkout'=>0,'impressions'=>10,'clicks'=>1,'reachCount'=>5,'roas'=>1.2,'roi'=>20,'cpa'=>83,'cpl'=>0,'ctr'=>0,'cpm'=>0,'freq'=>0,'show'=>false,'cmp'=>['revenue'=>null,'spend'=>null,'impressions'=>null],'daily'=>[],'tiktok'=>0,'isento'=>0,'escopo_isento'=>false,'creatives'=>[],'assets'=>[]]);
$hc = renderClientReportHtml($com, [], '', '');
vale('link do cliente: ROAS e ROI sem e com imposto', strpos($hc, '>ROAS com imposto<') !== false && strpos($hc, '>ROI sem imposto<') !== false && strpos($hc, 'sem impostos) voltou') === false);
vale('link sem faturamento', strpos(renderClientReportHtml($real, [], '', ''), 'sem faturamento informado') !== false);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/cli-roas.pdf', renderClientReportPdf($com));
vale('sem percentual nem IOF', !preg_match('/IOF|%/', TEXTO_CONTA_DOLAR . TEXTO_CONTA_DOLAR_MISTO));
$html = renderClientReportHtml($todo, [], '', '');
vale('link do cliente mostra uma vez, sem os textos antigos', substr_count($html, h(TEXTO_CONTA_DOLAR)) === 1 && strpos($html, 'Não há imposto da Meta sobre este valor') === false);
vale('conta em real não mostra', strpos(renderClientReportHtml($real, [], '', ''), 'paga em dólar') === false);
vale('textos antigos removidos', strpos(file_get_contents(__DIR__ . '/../includes/client_report.php'), 'sobre parte do investimento') === false);

// mensal
$db = lrBancoFicticio();
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11');
vale('mensal em real: sem texto', $d['texto_dolar'] === '');
vale('mensal em real: imposto separado', $d['imposto'] > 0 && $d['base_imposto'] === null);
$db->execute("INSERT INTO ad_accounts VALUES ('act_1','Conta Exemplo',1)");
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11');
vale('mensal em dólar: texto', $d['texto_dolar'] === TEXTO_CONTA_DOLAR);
vale('mensal em dólar: sem imposto nenhum', $d['imposto'] === null && $d['base_imposto'] === null);
$db->execute("INSERT INTO local_ad_daily VALUES ('act_2','9','2026-11-10',100,10,0,0,0,0,0,0,1)");
$m = lrDadosDoMes($db, ['act_1', 'act_2'], 'Padaria Exemplo', '2026-11');
vale('mensal misto: frase mista', $m['texto_dolar'] === TEXTO_CONTA_DOLAR_MISTO);
vale('mensal misto: imposto só sobre o real', $m['imposto'] > 0 && abs($m['base_imposto'] - 100) < .01 && abs($m['imposto'] - calcMetaTax(100.0)['total']) < .01);
if (($argv[1] ?? '') === 'gravar') {
    file_put_contents($argv[2] . '/mensal-dolar.pdf', renderLocalReportPdf($d));
    file_put_contents($argv[2] . '/mensal-misto.pdf', renderLocalReportPdf($m));
    file_put_contents($argv[2] . '/link-cliente-dolar.pdf', renderClientReportPdf($todo));
}
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
