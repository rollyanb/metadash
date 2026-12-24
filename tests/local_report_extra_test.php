<?php
// Blocos extras do relatório mensal. Meta simulada, dados fictícios. "gravar <pasta>" salva o PDF de exemplo. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/local_report_mail.php';
require __DIR__ . '/../includes/local_report_pdf.php';
require __DIR__ . '/local_report_ficticio.php';
require __DIR__ . '/pdf_texto.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

$c = function ($n) { return [['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => (string)$n]]; };
$v = function ($n) { return [['action_type' => 'video_view', 'value' => (string)$n]]; };
$meta = function (string $falha = '') use ($c, $v) {
    return function ($u) use ($falha, $c, $v) {
        parse_str((string)parse_url($u, PHP_URL_QUERY), $q);
        $b = $q['breakdowns'] ?? ''; $nivel = $q['level'] ?? '';
        if ($falha !== '' && ($falha === $b || $falha === $nivel)) return ['error' => ['message' => 'falha em https://x?access_token=SEGREDO']];
        if (isset($q['ids'])) return ['9' => ['targeting' => ['age_min' => 18, 'age_max' => 65, 'geo_locations' => ['cities' => [['name' => 'Alfenas', 'region' => 'Minas Gerais']]]]]];
        $l = function ($k, $imp, $n) use ($c) { return $k + ['impressions' => (string)$imp, 'spend' => '100', 'actions' => $c($n)]; };
        if ($b === 'age,gender') return ['data' => [$l(['age'=>'18-24','gender'=>'female'], 9000, 12), $l(['age'=>'25-34','gender'=>'female'], 15000, 31), $l(['age'=>'25-34','gender'=>'male'], 8000, 14), $l(['age'=>'35-44','gender'=>'female'], 7000, 18), $l(['age'=>'45-54','gender'=>'unknown'], 3000, 11)]];
        if ($b === 'publisher_platform,platform_position') return ['data' => [$l(['publisher_platform'=>'instagram','platform_position'=>'feed'], 20000, 40), $l(['publisher_platform'=>'instagram','platform_position'=>'instagram_reels'], 15000, 25), $l(['publisher_platform'=>'instagram','platform_position'=>'instagram_stories'], 8000, 13), $l(['publisher_platform'=>'facebook','platform_position'=>'feed'], 4000, 8)]];
        if ($b === 'impression_device') return ['data' => [$l(['impression_device'=>'android_smartphone'], 30000, 60), $l(['impression_device'=>'iphone'], 15000, 26)]];
        if ($b === 'hourly_stats_aggregated_by_advertiser_time_zone') return ['data' => [$l(['hourly_stats_aggregated_by_advertiser_time_zone'=>'08:00:00 - 08:59:59'], 100, 20), $l(['hourly_stats_aggregated_by_advertiser_time_zone'=>'19:00:00 - 19:59:59'], 100, 66)]];        if ($nivel === 'campaign') return ['data' => [['campaign_id'=>'1','objective'=>'OUTCOME_ENGAGEMENT','spend'=>'480','actions'=>$c(86)], ['campaign_id'=>'2','objective'=>'OUTCOME_AWARENESS','spend'=>'120'], ['campaign_id'=>'3','objective'=>'OUTCOME_SALES','spend'=>'0']]];
        if ($nivel === 'adset') return ['data' => [['adset_id'=>'9']]];
        return ['data' => [['spend'=>'600','reach'=>'18400','impressions'=>'46800','inline_link_clicks'=>'646',
            'actions'=>[['action_type'=>'post_reaction','value'=>'727'], ['action_type'=>'post','value'=>'37'], ['action_type'=>'comment','value'=>'79'], ['action_type'=>'onsite_conversion.post_save','value'=>'8']],
            'video_play_actions'=>$v(20000), 'video_p25_watched_actions'=>$v(8000), 'video_p50_watched_actions'=>$v(4700), 'video_p75_watched_actions'=>$v(3500), 'video_p100_watched_actions'=>$v(1920)]]];
    };
};
$igual = function ($x) { return $x; };
$db = lrBancoFicticio();
vale('sem migração: relatório sai como antes', lrLerExtra($db, ['act_1'], '2026-11', '2026-11-30') === null && !isset(lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', [], '2026-12-12')['extra']));
$db->execute('CREATE TABLE local_month_extra (account_id, month, ate, dados, synced_at)');
$erros = [];
vale('coleta grava', lrColetarExtra($db, $meta(), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros) && $erros === []);
lrColetarExtra($db, $meta(), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
vale('rodar de novo não duplica', count($db->fetchAll('SELECT * FROM local_month_extra')) === 1);
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', [], '2026-12-12');
$x = $d['extra'];
$P = lrPaginasExtra($d);
vale('páginas novas na ordem', array_keys($P) === ['Quem conversou e onde viu', 'Do anúncio até a conversa', 'Suas campanhas neste mês', 'Mês a mês']);
$q = array_column($P['Quem conversou e onde viu'][1], 'itens', 'nome');
vale('quebras fecham com o total de conversas', array_sum(array_column($q['Idade'], 1)) === 86 && array_sum(array_column($q['Sexo'], 1)) === 86 && array_sum(array_column($q['Em que horário chamaram'], 1)) === 86);
vale('lugar do anúncio com nome', $q['Onde o anúncio apareceu'][0] === ['Instagram · Feed', 40] && count($q['Onde o anúncio apareceu']) === 4);
$el = function ($dados) { return array_column(lrPaginasExtra($dados)['Do anúncio até a conversa'][1], 'nome'); };
vale('vídeo e interações coerentes saem', in_array('Quanto do vídeo as pessoas assistem', $el($d), true) && in_array('O que as pessoas fizeram no anúncio', $el($d), true));
$outro = ['video' => 60, 'interacoes' => 2000] + $d;
vale('contradiz a página 2: o quadro novo sai, não o número de antes', !in_array('Quanto do vídeo as pessoas assistem', $el($outro), true) && !in_array('O que as pessoas fizeram no anúncio', $el($outro), true));
vale('quatro períodos, mesmo com zero', array_column($q['Em que horário chamaram'], 1) === [0, 20, 0, 66]);
vale('poucas conversas: sem página de quebras', !isset(lrPaginasExtra(['conversas' => 9] + $d)['Quem conversou e onde viu']));
$maior = $d; $maior['extra']['publico'][0]['conversas'] = 500;
vale('quebra que passa do total some', !in_array('Idade', array_column(lrPaginasExtra($maior)['Quem conversou e onde viu'][1], 'nome'), true));
$c = $P['Suas campanhas neste mês'][1][0]['itens'];
vale('campanha com nome genérico e gasto que fecha', array_column($c, 'nome') === ['Campanha de conversas', 'Campanha de alcance'] && $c[0]['gasto'] == 480);
vale('gasto que não fecha com o total fica escondido', lrPaginasExtra(['investido' => 999.0] + $d)['Suas campanhas neste mês'][1][0]['itens'][0]['gasto'] === null);
vale('cidade é a configurada', $x['cidades'][0]['nome'] === 'Alfenas' && $x['idade_pedida'] === [18, 65]);
vale('mês a mês só com meses com dado', array_column($d['historico'], 'mes') === ['2026-10', '2026-11']);
vale('sem extras e um mês só: nenhuma página', lrPaginasExtra(['conversas' => 86, 'investido' => 1, 'historico' => [$d['historico'][0]]]) === []);
vale('período que não bate com a coleta: nada', lrLerExtra($db, ['act_1'], '2026-11', '2026-11-29') === null);
vale('duas contas com uma sem coleta: nada', lrLerExtra($db, ['act_1', 'act_2'], '2026-11', '2026-11-30') === null);
$db2 = lrBancoFicticio(); $db2->execute('CREATE TABLE local_month_extra (account_id, month, ate, dados, synced_at)');
$erros = [];
lrColetarExtra($db2, $meta('age,gender'), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
$y = lrLerExtra($db2, ['act_1'], '2026-11', '2026-11-30');
vale('pedido que falha some sozinho', !isset($y['publico']) && isset($y['posicao'], $y['geral']) && count($erros) === 1);
vale('token fora dos erros', strpos(implode($erros), 'SEGREDO') === false);
$db3 = lrBancoFicticio(); $db3->execute('CREATE TABLE local_month_extra (account_id, month, ate, dados, synced_at)');
$usd = function ($v, $data) { return [$v * 5, false]; };
lrColetarExtra($db3, $meta(), $usd, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
$z = lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30');
vale('sem cotação real: campanha sem valor em reais', $z['campanhas'][0]['gasto'] === null);
lrColetarExtra($db3, $meta(), function ($v) { return [$v * 5, true]; }, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
vale('com cotação real converte', lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30')['campanhas'][0]['gasto'] == 2400);
$geo = function (array $g) use ($meta) { $m = $meta(); return function ($u) use ($m, $g) { return strpos($u, 'ids=') ? ['9' => ['targeting' => ['geo_locations' => $g]]] : $m($u); }; };
lrColetarExtra($db3, $geo(['custom_locations' => [['latitude' => -21.4, 'longitude' => -45.9, 'radius' => 5, 'distance_unit' => 'kilometer']]]), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
$z = lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30');
vale('endereço com raio', $z['pontos'] === ['5 km'] && strpos(json_encode($z), '45.9') === false);
lrColetarExtra($db3, $geo(['cities' => [['name' => 'Alfenas']], 'zips' => [['key' => '1']]]), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
vale('outro tipo de local: não mostra lista pela metade', !isset(lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30')['cidades']));
$pdf = renderLocalReportPdf($d);
preg_match_all('/\/Type \/Page\b/', $pdf, $m);
vale('PDF com as páginas novas', count($m[0]) === 6);
vale('nada em cima do rodapé', count(pdfAlturas($pdf)) === 6 && pdfSobreRodape($pdf) === []);
// tudo preenchido: cinco interações e as três faixas de conversa, como nos clientes reais
$cheio = $d; $cheio['interacoes'] = null;
$cheio['extra']['geral'] = ['envios' => 120, 'curtidas_pagina' => 33, 'engajamento' => 9100, 'thruplay' => 2100, 'msg2' => 60, 'msg3' => 41, 'msg5' => 22] + $d['extra']['geral'];
$pdfCheio = renderLocalReportPdf($cheio);
vale('tudo preenchido: ainda seis páginas, nada em cima do rodapé', count(pdfAlturas($pdfCheio)) === 6 && pdfSobreRodape($pdfCheio) === []);
$P5 = lrPaginasExtra($cheio); $bloco = ['tipo' => 'numeros', 'nome' => 'Bloco a mais', 'itens' => [['10', 'rótulo comprido que quebra em duas linhas', 'apoio']]];
$P5['Do anúncio até a conversa'][1][] = $bloco; $P5['Do anúncio até a conversa'][1][] = $bloco;
$q5 = new LocalReportPdf(['typeLabel' => '', 'name' => '', 'mes' => '', 'paginas' => 0]); lrDesenharExtra($q5, $P5, '');
$fora5 = $q5->Output('S');
vale('bloco que não cabe abre continuação', count(pdfAlturas($fora5)) === 5 && pdfSobreRodape($fora5) === []);
if (($argv[1] ?? '') === 'gravar') {
    file_put_contents($argv[2] . '/relatorio-completo-exemplo.pdf', $pdf);
    $sem = $d; unset($sem['extra']); $sem['historico'] = [end($d['historico'])];
    file_put_contents($argv[2] . '/relatorio-completo-sem-dado.pdf', renderLocalReportPdf($sem));
    $pouco = $d; $pouco['conversas'] = 7; $pouco['canais'] = []; $pouco['semanas'] = [];
    $pouco['custo'] = null; $pouco['primeiras'] = null; $pouco['anuncios'] = []; $pouco['conversas_ant'] = null;
    file_put_contents($argv[2] . '/relatorio-completo-poucas-conversas.pdf', renderLocalReportPdf($pouco));
}
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
