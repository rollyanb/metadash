<?php
// Blocos extras do relatório mensal. Meta simulada, dados fictícios. "gravar <pasta>" salva o PDF de exemplo. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/local_report_mail.php';
require __DIR__ . '/../includes/local_report_pdf.php';
require __DIR__ . '/local_report_ficticio.php';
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
        if ($b === 'region') return ['data' => [['region'=>'Minas Gerais','impressions'=>'46000','spend'=>'500'], ['region'=>'São Paulo','impressions'=>'800','spend'=>'8']]];
        if ($nivel === 'campaign') return ['data' => [['campaign_id'=>'1','objective'=>'OUTCOME_ENGAGEMENT','spend'=>'480','actions'=>$c(86)], ['campaign_id'=>'2','objective'=>'OUTCOME_AWARENESS','spend'=>'120'], ['campaign_id'=>'3','objective'=>'OUTCOME_SALES','spend'=>'0']]];
        if ($nivel === 'adset') return ['data' => [['adset_id'=>'9']]];
        return ['data' => [['spend'=>'600','reach'=>'18400','impressions'=>'46800','inline_link_clicks'=>'646',
            'actions'=>[['action_type'=>'post_reaction','value'=>'727'], ['action_type'=>'post','value'=>'37'], ['action_type'=>'onsite_conversion.post_save','value'=>'8']],
            'video_play_actions'=>$v(20000), 'video_p25_watched_actions'=>$v(8000), 'video_p50_watched_actions'=>$v(4700), 'video_p75_watched_actions'=>$v(3500), 'video_p100_watched_actions'=>$v(2500)]]];
    };
};
$igual = function ($x) { return $x; };
$db = lrBancoFicticio();
vale('sem migração: relatório sai como antes', lrLerExtra($db, ['act_1'], '2026-11', '2026-11-30') === null && !isset(lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', [], '2026-12-12')['extra']['idade']));
$db->execute('CREATE TABLE local_month_extra (account_id, month, ate, dados, synced_at)');
$erros = [];
vale('coleta grava', lrColetarExtra($db, $meta(), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros) && $erros === []);
lrColetarExtra($db, $meta(), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
vale('rodar de novo não duplica', count($db->fetchAll('SELECT * FROM local_month_extra')) === 1);
$d = lrDadosDoMes($db, ['act_1'], 'Padaria Exemplo', '2026-11', [], '2026-12-12');
$x = $d['extra'];
vale('quebras somadas por idade e sexo', array_column($x['idade'], 'conversas', 'nome')['25-34'] === 45 && $x['sexo'][0]['nome'] === 'Mulheres' && $x['sexo'][0]['conversas'] === 61);
vale('objetivo em palavras leigas e só com gasto', array_column($x['objetivos'], 'nome') === ['Gerar conversas e interações', 'Mostrar a marca a mais gente']);
vale('cidade é a configurada', $x['cidades'][0]['nome'] === 'Alfenas' && $x['idade_pedida'] === [18, 65]);
vale('estado sem conversas', array_sum(array_column($x['estado'], 'conversas')) === 0);
$p = lrPaginasExtra($x);
vale('três páginas novas', array_keys($p) === ['Quem chamou', 'Quanto foi visto', 'O que foi anunciado']);
vale('período que não bate com a coleta: nada', lrLerExtra($db, ['act_1'], '2026-11', '2026-11-29') === null);
vale('duas contas com uma sem coleta: nada', lrLerExtra($db, ['act_1', 'act_2'], '2026-11', '2026-11-30') === null);
$db2 = lrBancoFicticio(); $db2->execute('CREATE TABLE local_month_extra (account_id, month, ate, dados, synced_at)');
$erros = [];
lrColetarExtra($db2, $meta('age,gender'), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
$y = lrLerExtra($db2, ['act_1'], '2026-11', '2026-11-30');
vale('pedido que falha some sozinho', !isset($y['idade']) && isset($y['posicao'], $y['geral']) && count($erros) === 1);
vale('token fora dos erros', strpos(implode($erros), 'SEGREDO') === false);
$nomes = [];
foreach ($p['Quanto foi visto'] as $b) if ($b[0] === 'numeros') $nomes = array_merge($nomes, array_column($b[3], 1));
vale('página nova não repete pessoas, interações nem seguidores', !preg_grep('/pessoas viram|curtidas e reações|envios|salvaram|coment|seguidor/', $nomes));
$db3 = lrBancoFicticio(); $db3->execute('CREATE TABLE local_month_extra (account_id, month, ate, dados, synced_at)');
$usd = function ($v, $data) { return [$v * 5, false]; };
lrColetarExtra($db3, $meta(), $usd, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
$z = lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30');
vale('sem cotação real: objetivo sem valor em reais', $z['objetivos'][0]['gasto'] === null && strpos(json_encode(lrPaginasExtra($z)), 'R$') === false);
lrColetarExtra($db3, $meta(), function ($v) { return [$v * 5, true]; }, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
vale('com cotação real converte', lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30')['objetivos'][0]['gasto'] == 2400);
$geo = function (array $g) use ($meta) { $m = $meta(); return function ($u) use ($m, $g) { return strpos($u, 'ids=') ? ['9' => ['targeting' => ['geo_locations' => $g]]] : $m($u); }; };
lrColetarExtra($db3, $geo(['custom_locations' => [['latitude' => -21.4, 'longitude' => -45.9, 'radius' => 5, 'distance_unit' => 'kilometer']]]), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
$z = lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30');
vale('endereço com raio', $z['pontos'] === ['5 km'] && strpos(json_encode($z), '45.9') === false);
lrColetarExtra($db3, $geo(['cities' => [['name' => 'Alfenas']], 'zips' => [['key' => '1']]]), $igual, 'https://g', 'T', 'act_1', '2026-11', '2026-11-30', $erros);
vale('outro tipo de local: não mostra lista pela metade', !isset(lrLerExtra($db3, ['act_1'], '2026-11', '2026-11-30')['cidades']));
vale('sem extras: nenhuma página', lrPaginasExtra(null) === []);
$pdf = renderLocalReportPdf($d);
preg_match_all('/\/Type \/Page\b/', $pdf, $m);
vale('PDF com as páginas novas', count($m[0]) >= 5);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/relatorio-completo-exemplo.pdf', $pdf);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
