<?php
// Filtro de período (telas e PDF) e total de seguidores. Dados fictícios, sem rede. "gravar <pasta>" salva PDFs. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/local_report_mail.php';
require __DIR__ . '/../includes/local_report_pdf.php';
require __DIR__ . '/../includes/local_followers.php';
require __DIR__ . '/local_report_ficticio.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
$h = '2026-12-12';
$p = function ($q) use ($h) { return lrPeriodo($q, $h); };
$faixa = function ($x) { return [$x['de'], $x['ate'], $x['ant_de'], $x['ant_ate'], $x['parcial']]; };

vale('padrão: mês atual parcial, mesmos dias do anterior', $faixa($p([])) === ['2026-12-01','2026-12-11','2026-11-01','2026-11-11',true]);
vale('mês fechado inteiro', $faixa($p(['p'=>'mes','m'=>'2026-11'])) === ['2026-11-01','2026-11-30','2026-10-01','2026-10-31',false]);
vale('ano em andamento', $faixa($p(['p'=>'ano','a'=>'2026'])) === ['2026-01-01','2026-12-11','2025-01-01','2025-12-11',true]);
vale('ano fechado', $faixa($p(['p'=>'ano','a'=>'2025'])) === ['2025-01-01','2025-12-31','2024-01-01','2024-12-31',false]);
vale('último dia', $faixa($p(['p'=>'1'])) === ['2026-12-11','2026-12-11','2026-12-10','2026-12-10',false]);
vale('7 dias', $faixa($p(['p'=>'7'])) === ['2026-12-05','2026-12-11','2026-11-28','2026-12-04',false]);
vale('datas: anterior do mesmo tamanho', $faixa($p(['p'=>'datas','de'=>'2026-11-10','ate'=>'2026-11-19'])) === ['2026-11-10','2026-11-19','2026-10-31','2026-11-09',false]);
vale('datas inválidas caem no mês', $p(['p'=>'datas','de'=>'2026-13-40','ate'=>'x'])['tipo'] === 'mes' && $p(['p'=>'datas','de'=>'2026-12-09','ate'=>'2026-12-01'])['tipo'] === 'mes');
vale('dia 1: nenhum dia fechado', lrPeriodo([], '2026-12-01')['vazio']);
vale('link do PDF segue o período', lrLinkPdf(3, $p(['p'=>'7'])) === 'relatorio_local.php?id=3&p=7&previa=1' && strpos(lrLinkPdf(3, $p([])), 'mes=2026-12') !== false);

$db = lrBancoFicticio();
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '', [], $h, $p(['p'=>'datas','de'=>'2026-11-01','ate'=>'2026-11-30']));
$m = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', [], $h);
vale('período igual ao mês: mesmas conversas', $d['conversas'] === $m['conversas'] && $d['periodo'] === 'datas');
vale('alcance não é somado em período livre', $d['alcance'] === null && in_array('alcance (sem consulta para este período)', $d['sem_dado'], true));
$vazio = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '', [], $h, $p(['p'=>'datas','de'=>'2024-01-01','ate'=>'2024-01-31']));
vale('sem dados diz desde quando há, sem zero', !$vazio['tem_dados'] && $vazio['desde'] !== null && $vazio['investido'] === null);
$ano = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '', [], $h, $p(['p'=>'ano','a'=>'2026']));
vale('ano: barras por mês e sem comparação inventada', array_column($ano['semanas'], 0) === ['out', 'nov'] && $ano['conversas_ant'] === null);
vale('dezembro sem coleta é dito, não zerado', (bool)preg_grep('/ainda sem coleta/', $ano['sem_dado']));
$db->execute("INSERT INTO local_ad_daily VALUES ('act_1','1','2025-12-10',5,1,100,1,0,0,0,0,0)");
$db->execute("INSERT INTO local_month_reach VALUES ('act_1','2026-02',0,'2026-03-05 06:00:00')");
$g = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '', [], $h, $p(['p'=>'ano','a'=>'2026']));
vale('mês sem coleta no meio: fora do gráfico e nomeado', !in_array('jan', array_column($g['semanas'], 0), true) && in_array('janeiro de 2026 (sem coleta)', $g['sem_dado'], true) && in_array(['fev', 0], $g['semanas'], true));
vale('ano: a soma das barras bate', array_sum(array_column($ano['semanas'], 1)) === $ano['conversas']);
foreach (['ano' => $ano, 'vazio' => $vazio, '7dias' => lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '', [], '2026-11-20', lrPeriodo(['p'=>'7'], '2026-11-20'))] as $k => $x) {
    $pdf = renderLocalReportPdf($x);
    vale("PDF $k", strpos($pdf, '%PDF') === 0);
    if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . "/periodo-$k.pdf", $pdf);
}

// seguidores
vale('sem migração: telas seguem', !lrTemSeguidores($db));
$db->execute('CREATE TABLE local_followers (client_id, canal, data, origem, total)');
$db->execute('CREATE TABLE local_client_social (client_id, page_id)');
lrGravarSeguidores($db, 1, 'instagram', '2026-12-01', 1000, 'meta');
$r = lrResumoSeguidores($db, 1, '2026-12-01', '2026-12-11');
vale('uma leitura: acompanhando desde, sem crescimento', $r['instagram']['cresceu'] === null && $r['instagram']['desde'] === '2026-12-01' && !isset($r['facebook']));
lrGravarSeguidores($db, 1, 'instagram', '2026-12-10', 1030, 'meta'); lrGravarSeguidores($db, 1, 'instagram', '2026-12-10', 1030, 'meta');
lrGravarSeguidores($db, 1, 'facebook', '2026-12-05', 500, 'manual');
$r = lrResumoSeguidores($db, 1, '2026-12-01', '2026-12-11');
vale('crescimento é a diferença entre leituras', $r['instagram']['total'] === 1030 && $r['instagram']['cresceu'] === 30);
vale('à mão marcado', $r['facebook']['manual'] && $r['facebook']['total'] === 500);
$n = lrColetarSeguidores($db, function () { return ['followers_count'=>700, 'instagram_business_account'=>['followers_count'=>1100]]; }, 'https://g', 'T', 2, '123', $h);
vale('coleta grava as duas redes', $n === 2);
try { lrColetarSeguidores($db, function () { return ['error'=>['message'=>'sem permissão']]; }, 'https://g', 'T', 3, '123', $h); $e = false; } catch (RuntimeException $x) { $e = true; }
vale('sem permissão não grava', $e && lrResumoSeguidores($db, 3, '2026-12-01', $h) === []);
$t = file_get_contents(__DIR__ . '/../clientes.php') . file_get_contents(__DIR__ . '/../cliente.php');
vale('número dos anúncios renomeado', strpos($t, 'Seguidores ganhos') === false && substr_count($t, 'Seguidores vindos dos anúncios') >= 2);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
