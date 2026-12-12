<?php
// Mês em andamento (parcial): mesmos dias nos dois meses, sem dado dito pelo nome, nunca no automático.
// Dados fictícios; nenhum e-mail. "gravar <pasta>" salva a amostra. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/local_report_mail.php';
require __DIR__ . '/../includes/local_report_pdf.php';
require_once __DIR__ . '/../includes/local_report_sync.php';
require __DIR__ . '/local_report_ficticio.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

$db = lrBancoFicticio();
$dia = function ($data, $conv, $gasto) use ($db) { $db->execute("INSERT INTO local_ad_daily VALUES ('act_1','1',?,?,100,?,0,0,0,0,0,1)", [$data, $gasto, $conv]); };
$dia('2026-12-02', 9, 40); $dia('2026-12-09', 4, 20); $dia('2026-12-12', 7, 30);   // dia 12 é "hoje": fica fora
$dia('2026-11-30', 50, 10);
$db->execute("INSERT INTO local_month_reach VALUES ('act_1','2026-12',999,'2026-12-12 06:30:00')");
$hoje = '2026-12-12';
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-12', [], $hoje);
vale('parcial até ontem, sem o dia de hoje', $d['parcial'] && $d['ate'] === 11 && $d['conversas'] === 13 && !$d['completo']);
vale('compara os mesmos dias de novembro', $d['conversas_ant'] === 36);   // 3, 5 e 10/11; 17/11 em diante e 30/11 ficam fora
vale('semanas só até o dia 11', array_column($d['semanas'], 0) === ['1 a 7 dez', '8 a 11 dez']);
vale('sem tabela de alcance parcial: diz o que falta, não usa o do mês', $d['alcance'] === null && in_array('alcance', $d['sem_dado'], true));
$db->execute('CREATE TABLE local_period_reach (account_id, month, ate_dia, reach)');
$pedidos = [];
$get = function ($u) use (&$pedidos) { parse_str(parse_url($u, PHP_URL_QUERY), $q); $pedidos[] = json_decode($q['time_range'], true); return ['data' => [['reach' => count($pedidos) * 100]]]; };
lrAlcanceParcial($db, $get, function ($c, $q) { return 'https://g/' . $c . '?' . http_build_query($q); }, 'act_1', $hoje);
vale('coleta pede o mesmo período nos dois meses', $pedidos === [['since'=>'2026-12-01','until'=>'2026-12-11'], ['since'=>'2026-11-01','until'=>'2026-11-11']]);
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-12', [], $hoje);
vale('alcance do período', $d['alcance'] === 100 && $d['alcance_ant'] === 200);
vale('coleta atrasada limita os dias', lrUltimoDiaFechado($db, ['act_1'], '2026-12', '2026-12-20') === 11);
vale('dia 1 ou sem coleta: sem dado', lrUltimoDiaFechado($db, ['act_1'], '2026-12', '2026-12-01') === 0 && !lrDadosDoMes($db, ['act_1', 'act_2'], 'X', '2026-12', [], $hoje)['tem_dados']);
$f = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', [], $hoje);
vale('mês passado continua fechado e inteiro', !$f['parcial'] && $f['conversas'] === 136 && $f['completo']);
$pdf = renderLocalReportPdf($d);
vale('PDF gerado', strpos($pdf, '%PDF') === 0);
vale('texto "parcial" no PDF', strpos(file_get_contents(__DIR__ . '/../includes/local_report_pdf.php'), "'Parcial: de 1 a '") !== false);
foreach (['CREATE TABLE local_clients (id INT, name TEXT, status TEXT)', 'CREATE TABLE local_client_accounts (client_id INT, account_id TEXT)',
          'CREATE TABLE local_report_notes (client_id, month, fizemos, proximo, precisamos, vendas)', "INSERT INTO local_clients VALUES (1,'Padaria Exemplo','active')",
          "INSERT INTO local_client_accounts VALUES (1,'act_1')"] as $s) $db->execute($s);
vale('parcial nunca vai no automático', lrImpedimento($db, 1, '2026-12', $hoje) === 'mês em andamento (parcial)');
$s = file_get_contents(__DIR__ . '/../clientes.php');
vale('botão só para admin, na lista', preg_match('/if \(\$isAdmin\): \?>\s*<div[^>]*>\s*<span[^>]*>Relatório PDF:/', $s) === 1);
vale('lista não envia nada', strpos($s, 'lrEnfileirar') === false);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/relatorio-parcial.pdf', $pdf);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
