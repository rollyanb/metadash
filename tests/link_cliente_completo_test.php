<?php
// Link do cliente de evento completo: captação sem entrega coletada e evento de vendas. Dados fictícios.
require __DIR__ . '/../includes/client_report.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/link_cliente_ficticio.php';

$texto = function ($h) { return html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $h)), ENT_QUOTES, 'UTF-8'); };

[$d, $ex] = lcDados('captacao');
vale('captação: entrega marcada como não coletada', $ex['sem_entrega'] === true);
vale('captação: fases por objetivo', array_column(array_values($ex['fases']), 'label') === ['Captação de leads', 'Engajamento', 'Alcance']);
vale('captação: funil clique, página, cadastro', array_column($ex['captacao'], 0) === ['Cliques no link', 'Abriu a página', 'Cadastro']);
vale('captação: sem funil de vendas', $ex['funil'] === [] && $d['funilEvento'] === []);
$html = renderClientReportHtml($d, [], 'tudo', '#'); $t = $texto($html);
vale('captação: sem zeros de entrega', strpos($t, 'Impressões') === false && strpos($t, 'CTR') === false && strpos($t, 'CPM') === false);
vale('captação: leads, custo por lead e fases na tela', strpos($t, 'Custo por lead') !== false && strpos($t, 'Fases e campanhas') !== false && strpos($t, 'Caminho até o cadastro') !== false);
vale('captação: criativos e dia a dia', strpos($t, 'Criativos em destaque') !== false && strpos($t, 'Dia a dia') !== false);
vale('captação: PDF', strncmp(renderClientReportPdf($d), '%PDF', 4) === 0);

[$d, $ex] = lcDados('vendas');
vale('vendas: entrega coletada', $ex['sem_entrega'] === false);
vale('vendas: funil com cinco etapas e gargalo', count($d['funnel']) === 5 && !empty($d['funilEvento']['diagnostico']['perdas']));
$html = renderClientReportHtml($d, [], 'tudo', '#'); $t = $texto($html);
vale('vendas: caixa do gargalo e coluna da direita', strpos($html, '"gargalo":') !== false && strpos($html, '.cr-funil .fn:has(>.fn-diag)') !== false);
vale('vendas: impressões, ROAS e fases', strpos($t, 'Impressões') !== false && strpos($t, 'ROAS e ROI') !== false && strpos($t, 'Fases e campanhas') !== false);
vale('vendas: PDF', strncmp(renderClientReportPdf($d), '%PDF', 4) === 0);

// uma campanha com gasto e sem entrega: os totais não saem pela metade
$b = lcBanco('vendas'); $b->execute("DELETE FROM campaign_snapshots WHERE campaign_id='c2'");
vale('entrega parcial conta como não coletada', crEventoExtras($b, 1, ['c1', 'c2'], '2026-12-01', '2026-12-10')['sem_entrega']);
// um dia sem coleta de clique: a etapa sai, não vira soma pela metade
$b = lcBanco('captacao'); $b->execute("UPDATE campaign_conversion_snapshots SET link_clicks=NULL WHERE snapshot_date='2026-12-03'");
$e = crEventoExtras($b, 1, ['l1', 'e1', 'a1'], '2026-12-01', '2026-12-10');
vale('dia sem coleta tira a etapa', array_column($e['captacao'], 0) === ['Abriu a página', 'Cadastro']);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
