<?php
// Dados e PDF do relatório mensal, com dados fictícios em SQLite. "gravar <pasta>" salva as amostras.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/local_report_pdf.php';
require __DIR__ . '/local_report_ficticio.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

$db = lrBancoFicticio();
$notas = ['fizemos' => 'Passamos mais verba para o vídeo do forno.', 'proximo' => "Trocar o “bolo do dia”: foi o mais caro.\nTestar um vídeo com o preço logo no começo.",
          'precisamos' => "2 vídeos curtos da produção.\nO número de vendas do mês."];
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', $notas);
vale('total e comparação', $d['conversas'] === 86 && $d['conversas_ant'] === 71);
vale('investido inclui tudo; custo só dos anúncios de conversa', abs($d['investido'] - 600) < .01 && abs($d['custo'] - 5.58) < .001 && $d['conversas_custo'] === 86);
vale('semanas somam o total', array_sum(array_column($d['semanas'], 1)) === 86 && array_column($d['semanas'], 1) === [17, 19, 24, 26]);
vale('canais somam o total', $d['canais'] === [['WhatsApp', 78], ['Direct do Instagram', 6], ['Messenger', 2]]);
vale('três peças, na ordem', array_column($d['anuncios'], 'conversas') === [41, 29, 16]);
vale('peças novas e dias', $d['novas'] === [2, 2]);
vale('alcance do mês (não soma de dias) e completo', $d['alcance'] === 18400 && $d['alcance_ant'] === 16100 && $d['completo']);
$vazio = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-03');
vale('mês sem dado: nada inventado', !$vazio['tem_dados'] && $vazio['investido'] === null && !$vazio['completo'] && strlen(renderLocalReportPdf($vazio)) > 1000);
$db->execute("UPDATE local_ads SET destination=NULL, conv_goal=0"); $db->execute("UPDATE local_ad_daily SET ig_follows=NULL, first_replies=0");
$s = lrDadosDoMes($db, ['act_1', 'act_2'], 'Padaria Exemplo', '2026-11');
vale('sem destino, sem custo nem canal; sem campo, sem seguidores', $s['custo'] === null && $s['canais'] === [] && $s['seguidores'] === null && $s['primeiras'] === null);
vale('duas contas: sem alcance somado e incompleto', $s['alcance'] === null && !$s['completo']);
vale('imagem só de servidor da Meta por https', lrBaixarImagem('http://scontent.fbcdn.net/a.jpg') === null && lrBaixarImagem('https://exemplo.com/a.jpg') === null && lrBaixarImagem('https://fbcdn.net.exemplo.com/a.jpg') === null);
$pdf = renderLocalReportPdf($d, ['rodape' => 'AMOSTRA · negócio e números inventados']);
vale('com dois meses de dado: as duas páginas e o mês a mês', strpos($pdf, '%PDF') === 0 && preg_match_all('#/Type /Page\b#', $pdf) === 3);
if (($argv[1] ?? '') === 'gravar') {
    file_put_contents($argv[2] . '/amostra-servidor.pdf', $pdf);
    $queda = ['conversas'=>1234, 'conversas_ant'=>1242, 'vendas'=>12, 'precisamos'=>array_fill(0, 3, 'Item com setenta letras para conferir a quebra dentro da coluna certa.'), 'proximo'=>array_fill(0, 3, 'Item com setenta letras para conferir a quebra dentro da coluna certa.'), 'nome'=>'Padaria e Confeitaria Exemplo do Bairro Novo',
              'canais'=>[], 'canal_unico'=>'WhatsApp', 'anuncios'=>[['nome'=>'Um nome de anúncio comprido demais para caber numa linha só', 'video'=>null, 'conversas'=>9, 'custo'=>5.0]],
              'fizemos'=>array_fill(0, 3, 'Item com setenta letras para conferir a quebra dentro da coluna certa.'), 'seguidores'=>null, 'video'=>null] + $d;
    file_put_contents($argv[2] . '/casos-limite.pdf', renderLocalReportPdf($queda));
    $semAnt = ['conversas_ant'=>null, 'custo_ant'=>null, 'primeiras'=>null, 'vendas'=>0, 'anuncios'=>[], 'fizemos'=>[], 'proximo'=>[], 'precisamos'=>[],
               'novas'=>null, 'alcance_ant'=>null, 'interacoes_ant'=>null] + $d;
    file_put_contents($argv[2] . '/casos-sem-dado.pdf', renderLocalReportPdf($semAnt));
    file_put_contents($argv[2] . '/sem-canal.pdf', renderLocalReportPdf($s, ['rodape' => 'AMOSTRA · negócio e números inventados']));
}
vale('mês com quebra de linha é recusado', lrMesValido('2026-11') && !lrMesValido("2026-11\n") && !lrMesValido('2026-13') && !lrMesValido(null));
vale('frase da 1ª conversa removida', strpos(file_get_contents(__DIR__ . '/../includes/local_report_pdf.php'), 'já tinham conversado') === false);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
