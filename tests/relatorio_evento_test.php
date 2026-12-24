<?php
// Relatório de performance do evento: PDF, funil e diagnóstico. Dados fictícios, sem rede.
require __DIR__ . '/../includes/event_report.php';
require __DIR__ . '/../includes/event_report_html.php';
require __DIR__ . '/../includes/event_report_perf_pdf.php';
require __DIR__ . '/pdf_texto.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }

function dados($compras, $leads, $dias, $extra = []) {
    $m = rDerived(['spend' => 5000, 'revenue' => $compras * 100, 'purchases' => $compras, 'leads' => $leads, 'impressions' => 310000, 'clicks' => 5100]);
    $daily = []; for ($i = 0; $i < $dias; $i++) $daily[] = ['date' => date('Y-m-d', strtotime("2026-11-01 +$i day")), 'm' => rDerived(['spend' => 300 + $i, 'revenue' => $compras ? 200 : 0, 'clicks' => 90, 'purchases' => $compras ? 2 : 0, 'leads' => $leads ? 3 : 0])];
    $rev = $m['revenue'] > 0;
    $h = [['Investimento total', 'R$ 5.691,75', 'Tráfego', 'ink']];
    if ($rev) array_push($h, ['Faturamento', 'x', '', 'revenue'], ['ROAS', '1,24x', '', 'ink'], ['Saldo positivo', 'R$ 1,00', '', 'revenue']);
    elseif ($leads) array_push($h, ['Leads', 'x', '', 'ink'], ['Custo por lead', 'R$ 1,00', '', 'ink'], ['Cliques', '1', '', 'ink']);
    else array_push($h, ['Impressões', 'x', '', 'ink'], ['Cliques', '1', '', 'ink'], ['Custo por clique', 'R$ 1,00', '', 'ink']);
    $camp = ['name' => '🔥 ' . str_repeat('Campanha_de_nome_muito_comprido ', 4), 'active' => true, 'm' => $m];
    return $extra + ['type' => 'parcial', 'typeLabel' => 'Resultado parcial', 'name' => '🎉 Festa Exemplo', 'period' => '01/11/2026 a 30/11/2026',
        'eventDate' => '20/12/2026', 'accounts' => ['Conta Exemplo'], 'generated' => '12/12/2026 às 09:00', 'm' => $m, 'hasRevenue' => $rev,
        'tax' => ['sem_imposto' => false, 'total' => 691.75, 'iss' => 145, 'pis_cofins' => 546.75, 'total_geral' => 5691.75], 'textoDolar' => '',
        'budget' => 8000, 'spendAll' => 5000, 'budgetPct' => 62.5, 'headline' => $h, 'summary' => 'Resumo fictício do período.',
        'daily' => $daily, 'phases' => [['label' => 'Vendas', 'm' => $m, 'campaigns' => [$camp, $camp]]], 'glossary' => [['ROAS', 'Faturamento ÷ gasto.']],
        'funil' => ['cliques' => 4200, 'pagina' => 2900, 'conteudo' => 2900, 'carrinho' => 420, 'checkout' => 180, 'compras' => 62], 'diagnostico' => ['etapas' => [], 'perdas' => [], 'frases' => ['Frase sem gargalo.']]];
}
$paginas = function ($pdf) { return preg_match_all('#/Type /Page\b(?!s)#', $pdf); };

$base = ['dias' => 10, 'gasto' => 1477.89];
$diag = eventDiagnostico([4200, 2900, 420, 180, 62], $base);
$semDiag = ['etapas' => [], 'perdas' => [], 'frases' => ['Frase sem gargalo.']];
$duas = eventDiagnostico([1000, 800, 320, 140, 75], $base);
$casos = [
    'compras' => dados(62, 0, 10), 'leads' => dados(0, 40, 10), 'nada' => dados(0, 0, 3),
    'compras e leads, 45 dias' => dados(62, 40, 45), 'sem orçamento' => dados(62, 0, 5, ['budget' => 0]),
    'sem campanhas' => dados(0, 0, 0, ['phases' => []]), 'sem coleta' => dados(62, 0, 10, ['funil' => []]),
    'com diagnóstico' => dados(62, 0, 10, ['diagnostico' => $diag]), 'final' => dados(62, 0, 10, ['typeLabel' => 'Relatório final']),
    'quedas parecidas' => dados(62, 0, 10, ['diagnostico' => $duas]),
    // conta em dólar: quatro investimentos, aviso, ROAS e leads na mesma página
    'dólar cheio' => dados(62, 40, 10, ['textoDolar' => str_repeat('Aviso fictício sobre a conta em dólar deste evento. ', 4), 'dolarFrase' => str_repeat('Cotação fictícia usada na conversão. ', 4),
        'retorno' => ['nota' => str_repeat('Nota fictícia do retorno. ', 8), 'cartoes' => array_fill(0, 6, ['ROAS', '1,24x', 'faturamento ÷ gasto'])]]),
];
foreach ($casos as $nome => $d) {
    $pdf = renderEventPerfPdf($d);
    vale("$nome: gera PDF", strncmp($pdf, '%PDF', 4) === 0 && $paginas($pdf) >= 3);
    vale("$nome: nada em cima do rodapé", count(pdfAlturas($pdf)) === $paginas($pdf) && pdfSobreRodape($pdf) === []);
    if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/' . str_replace([' ', ','], ['-', ''], $nome) . '.pdf', $pdf);
}
vale('sem campanhas não sai dia a dia nem fases', $paginas(renderEventPerfPdf($casos['sem campanhas'])) === 4);
vale('45 dias abre páginas de continuação', $paginas(renderEventPerfPdf($casos['compras e leads, 45 dias'])) > $paginas(renderEventPerfPdf($casos['compras'])));

vale('cinco etapas, sem "viu o conteúdo"', evFunilCinco($casos['compras']['funil']) === [4200, 2900, 420, 180, 62]);
vale('sem coleta vira null, não zero', evFunilCinco([]) === [null, null, null, null, null]);
// regras do diagnóstico
$anl = eventDiagnostico([2292, 1853, 682, 289, 137], $base);
vale('ANL: página → carrinho, uma só', $anl['etapas'] === [2] && $anl['perdas'][0]['titulo'] === 'Abriu a página → Carrinho');
vale('quatro textos e sem base', array_column($anl['perdas'][0]['blocos'], 0) === ['Fato', 'Pode ser', 'O que conferir', 'O que melhorar']
    && strpos($anl['perdas'][0]['blocos'][0][1][0], ' 37 colocaram') !== false && strpos($anl['perdas'][0]['blocos'][0][1][1], 'Sem base de comparação') === 0);
vale('quedas parecidas: as duas', $duas['etapas'] === [2, 3]);
vale('dados incompletos param antes do mínimo', eventDiagnostico([1, 1, 1, 1, 1], ['incompleto' => true])['frases'] === ['Dados incompletos neste período. Sem diagnóstico.']);
vale('poucos dias', !eventDiagnostico([4200, 2900, 420, 180, 62], ['dias' => 2, 'gasto' => 900])['etapas']);
vale('pouco gasto', !eventDiagnostico([4200, 2900, 420, 180, 62], ['dias' => 5, 'gasto' => 49])['etapas']);
vale('menos de 10 compras e checkouts', !eventDiagnostico([4200, 2900, 420, 9, 3], $base)['etapas']);
$fora = eventDiagnostico([1000, 900, 100, 400, 50], $base);
vale('etapa fora do caminho: nem chega nem sai', !array_intersect([2, 3], $fora['etapas']) && strpos(implode(' ', $fora['frases']), 'não segue o caminho') !== false);
$z = eventDiagnostico([1000, 900, 0, 300, 100], $base);
vale('carrinho zerado não acusa a página', !array_intersect([2, 3], $z['etapas']));
vale('passagem descartada: título avisa', $fora['parcial'] && strpos(evTitulo($fora), '(entre as avaliadas)') !== false && strpos(implode(' ', $fora['frases']), 'fora do cálculo') !== false);
vale('tudo avaliado: sem ressalva', !$anl['parcial'] && strpos(evTitulo($anl), 'avaliadas') === false);
vale('anterior abaixo de 100 não conta', eventDiagnostico([99, 20, 15, 12, 11], $base)['etapas'] === []);
foreach (['sem clique e página' => [null, null, 682, 289, 137], 'sem clique' => [null, 900, 682, 289, 137], 'sem página' => [2292, null, 682, 289, 137]] as $nome => $v) {
    $r = eventDiagnostico($v, $base);
    vale("$nome: dados incompletos, sem apontar", !$r['etapas'] && $r['frases'] === ['Dados incompletos neste período. Sem diagnóstico.']);
}
$r = eventDiagnostico([1000, 900, 800, 700, 100], $base + ['bilheteria' => 500]);
vale('ingressos lançados não descartam o pagamento, só viram nota', $r['etapas'] === [4] && strpos(end($r['perdas'][0]['blocos'][2][1]), '500 vendas lançadas') !== false
    && strpos(json_encode($r, JSON_UNESCAPED_UNICODE), 'incompleta') === false);
$sem = function ($car) { return ['v' => [1000, 900, $car, 100, 50], 'dias' => 7, 'gasto' => 500]; };
$txt = function ($d) { return $d['perdas'][0]['blocos'][0][1][1]; };
vale('abaixo do histórico', strpos($txt(eventDiagnostico([4200, 2900, 420, 180, 62], $base + ['semana' => $sem(200), 'anterior' => $sem(400)])), 'abaixo do seu histórico') !== false);
vale('subiu muito é acima', strpos($txt(eventDiagnostico([4200, 2900, 420, 180, 62], $base + ['semana' => $sem(600), 'anterior' => $sem(300)])), 'acima do seu histórico') !== false);
vale('janela com dia faltando não compara', strpos($txt(eventDiagnostico([4200, 2900, 420, 180, 62], $base + ['semana' => $sem(200) + [], 'anterior' => ['incompleto' => true] + $sem(400)])), 'Sem base') === 0);
vale('parecido com o histórico', strpos($txt(eventDiagnostico([4200, 2900, 420, 180, 62], $base + ['semana' => $sem(390), 'anterior' => $sem(400)])), 'parecido') !== false);
vale('texto não diz problema nem desistiram', !preg_match('/problema|ruim|desist|abaixo do normal/iu', json_encode($anl, JSON_UNESCAPED_UNICODE)));

$html = renderEventReportHtml($casos['com diagnóstico']);
// só o primeiro render do processo leva o CSS/JS do funil (uma página por pedido)
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/tela.html', $html);
vale('tela: funil com o gargalo', strpos($html, 'mdFunil(') !== false && strpos($html, '"gargalo":{"etapa":2') !== false && strpos($html, '.fn-tema{') !== false && strpos($html, '--rd:') !== false);
$html = renderEventReportHtml($casos['compras']);
vale('tela: sem diagnóstico não pinta e explica', strpos($html, '"gargalo"') === false && strpos($html, 'Frase sem gargalo.') !== false);

// caminho real: banco → eventReportData → funil → PDF
class BancoEvento {
    private $p;
    public function __construct() {
        $this->p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        foreach (['CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT, currency TEXT, sem_imposto_meta INT)',
            'CREATE TABLE event_accounts (id INTEGER PRIMARY KEY, event_id INT, account_id TEXT)',
            'CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT, campaign_name TEXT, objective TEXT, status TEXT)',
            'CREATE TABLE campaign_snapshots (campaign_id TEXT, account_id TEXT, snapshot_date TEXT, spend REAL, purchases INT, leads INT, revenue REAL, impressions INT, clicks INT)',
            'CREATE TABLE campaign_conversion_snapshots (campaign_id TEXT, snapshot_date TEXT, views INT, add_to_cart INT, checkout INT, purchases INT, link_clicks INT, landing_views INT)',
            'CREATE TABLE conversion_snapshots (link_clicks INT, landing_views INT)',
            'CREATE TABLE event_daily_sales (event_id INT, sale_date TEXT, total_sales INT)',
            "INSERT INTO ad_accounts VALUES ('1','Conta Exemplo','BRL',0)",
            "INSERT INTO event_accounts VALUES (1,1,'1')",
            "INSERT INTO event_campaigns VALUES (1,'c1','Vendas · público aberto','OUTCOME_SALES','ACTIVE')"] as $sql) $this->p->exec($sql);
        for ($i = 1; $i <= 10; $i++) {
            $dia = sprintf('2026-12-%02d', $i);
            $this->execute("INSERT INTO campaign_snapshots VALUES ('c1','1',?,500,6,0,600,31000,510)", [$dia]);
            $this->execute("INSERT INTO campaign_conversion_snapshots VALUES ('c1',?,290,42,18,6,420,290)", [$dia]);
        }
    }
    public function execute($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); return $q; }
    public function fetch($s, $a = []) { return $this->execute($s, $a)->fetch(); }
    public function fetchAll($s, $a = []) { return $this->execute($s, $a)->fetchAll(); }
}
$real = eventReportData(new BancoEvento, ['id' => 1, 'name' => 'Festa Exemplo', 'account_id' => '1', 'date_event' => '2026-12-20', 'budget' => 8000,
    'status' => 'active', 'created_at' => '2026-12-01', 'date_campaign_start' => '2026-12-01', 'date_campaign_end' => '2026-12-10'], 'parcial', '2026-12-01', '2026-12-10');
vale('funil do banco, no período', evFunilCinco($real['funil']) === [4200, 2900, 420, 180, 60]);
vale('diagnóstico do banco: página → carrinho', $real['diagnostico']['etapas'] === [2]);
$b = new BancoEvento;
$b->execute("INSERT INTO event_campaigns VALUES (1,'x','Alcance','OUTCOME_AWARENESS','ACTIVE')");
$b->execute("INSERT INTO campaign_conversion_snapshots VALUES ('x','2026-12-01',0,0,0,0,9999,9999)");
vale('alcance não entra no funil', evFunilEvento($b, 1, '2026-12-01', '2026-12-10')[0]['cliques'] === 4200);
$b->execute("DELETE FROM campaign_conversion_snapshots WHERE campaign_id='c1' AND snapshot_date='2026-12-04'");
$h = new BancoEvento;
$h->execute("UPDATE event_campaigns SET status='PAUSED'");
$h->execute("INSERT INTO campaign_snapshots VALUES ('c1','1',?,500,6,0,600,31000,510)", [date('Y-m-d')]);
vale('hoje sem conversão ainda não é buraco', !evContexto($h, 1, '2026-12-01', date('Y-m-d'))['incompleto']);
$ontem = date('Y-m-d', strtotime('-1 day'));
$o = new BancoEvento;
vale('ativa sem gasto ontem não é incompleto', !evContexto($o, 1, '2026-12-01', date('Y-m-d'))['incompleto']);
$o->execute("INSERT INTO campaign_snapshots VALUES ('c1','1',?,500,6,0,600,31000,510)", [$ontem]);
$o->execute("DELETE FROM campaign_conversion_snapshots WHERE snapshot_date=?", [$ontem]);
vale('gasto ontem sem registro é incompleto', evContexto($o, 1, '2026-12-01', date('Y-m-d'))['incompleto']);
foreach (['CONVERSIONS', 'PRODUCT_CATALOG_SALES'] as $obj) {
    $x = new BancoEvento; $x->execute('UPDATE event_campaigns SET objective=?', [$obj]);
    [$f, $dg] = evFunilEvento($x, 1, '2026-12-01', '2026-12-10');
    vale("$obj conta como venda", $f['cliques'] === 4200 && $dg['etapas'] === [2]);
}
vale('dia com gasto sem registro: incompleto', evContexto($b, 1, '2026-12-01', '2026-12-10')['incompleto']);
$amostra = renderEventPerfPdf($real, ['rodape' => 'AMOSTRA · dados fictícios']);
vale('PDF do caminho real', strncmp($amostra, '%PDF', 4) === 0);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/amostra.pdf', $amostra);

if (($argv[1] ?? '') === 'gravar') {
    $v = [2292, 1853, 682, 289, 137]; $g = 1477.89;
    $m = rDerived(['spend' => $g, 'purchases' => 137]);
    $tax = ['sem_imposto' => true, 'total' => 0, 'iss' => 0, 'pis_cofins' => 0, 'total_geral' => $g];
    $anlD = dados(0, 0, 0, ['name' => 'ANL Belém', 'period' => '03/12/2026 a 11/12/2026', 'eventDate' => '—', 'accounts' => ['ANL'], 'budget' => 0, 'phases' => [], 'm' => $m, 'tax' => $tax,
        'headline' => [['Gasto em vendas', rMoney($g), 'Só as 2 campanhas de vendas, sem impostos', 'ink'], ['Compras', '137', 'Atribuídas pela Meta', 'ink'], ['Custo por compra', rMoney($g / 137), 'Gasto ÷ compras', 'ink']],
        'summary' => 'Amostra com os agregados de 03/12 a 11/12 lidos na API da Meta, somente campanhas de vendas. Os números não foram conferidos no painel.',
        'funil' => ['cliques' => 2292, 'pagina' => 1853, 'carrinho' => 682, 'checkout' => 289, 'compras' => 137],
        'diagnostico' => eventDiagnostico($v, ['dias' => 9, 'gasto' => $g])]);
    file_put_contents($argv[2] . '/anl.pdf', renderEventPerfPdf($anlD, ['rodape' => 'amostra, números da Meta API, não conferidos no painel', 'soFunil' => true]));
}

// contas mistas e conta toda em dólar, pelo caminho real e pelo renderizador novo
$evMisto = ['id' => 1, 'name' => 'Festa Exemplo', 'account_id' => '1', 'date_event' => '2026-12-20', 'budget' => 0,
    'status' => 'active', 'created_at' => '2026-12-01', 'date_campaign_start' => '2026-12-01', 'date_campaign_end' => '2026-12-10'];
$rel = function (array $dolar) use ($evMisto) {
    $b = new BancoEvento;
    $b->execute("INSERT INTO ad_accounts VALUES ('2','Conta Dólar','USD',0)");
    $b->execute("INSERT INTO campaign_snapshots VALUES ('c1','2','2026-12-01',1000,0,0,0,0,0)");
    foreach ($dolar as $id) $b->execute("UPDATE ad_accounts SET sem_imposto_meta=1 WHERE account_id=?", [$id]);
    return eventReportData($b, $evMisto, 'parcial', '2026-12-01', '2026-12-10');
};
// texto do PDF: as fontes vão em UTF-16, então a conferência é no fonte do desenho
$m = $rel(['2']);
$p = partesContaMista($m['tax'], $m['m']['spend']);
vale('misto: três partes', $p['dolar'] === 1000.0 && $p['real'] === 5000.0 && $p['imposto'] > 0 && abs($m['tax']['total_geral'] - 6000 - $p['imposto']) < 0.01);
foreach (['summary', 'headline', 'glossary'] as $k) vale("misto: $k não diz imposto sobre tudo", strpos(json_encode($m[$k], JSON_UNESCAPED_UNICODE), 'pago + impostos') === false
    && preg_match('/dólar|real/u', json_encode($m[$k], JSON_UNESCAPED_UNICODE)));
$h = renderEventReportHtml($m);
vale('misto na tela: cartões separados', strpos($h, '>Anúncios em dólar<') !== false && strpos($h, '>Anúncios em real<') !== false && strpos($h, '>Valor gasto em imposto<') !== false && strpos($h, 'Só sobre a parte em real') !== false && strpos($h, h(TEXTO_CONTA_DOLAR_MISTO)) !== false);
vale('misto no PDF', strncmp(renderEventPerfPdf($m), '%PDF', 4) === 0);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/misto.pdf', renderEventPerfPdf($m));
$u = $rel(['1', '2']);
vale('tudo em dólar: tráfego pago e texto do dono', $u['headline'][0][2] === 'Tráfego pago' && $u['textoDolar'] === TEXTO_CONTA_DOLAR && partesContaMista($u['tax'], $u['m']['spend']) === null);
vale('tudo em dólar no PDF novo', strncmp(renderEventPerfPdf($u), '%PDF', 4) === 0);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/dolar.pdf', renderEventPerfPdf($u));
$fonte = file_get_contents(__DIR__ . '/../includes/event_report_perf_pdf.php');
vale('PDF novo imprime textoDolar e separa o misto', strpos($fonte, "\$d['textoDolar'] ?? '', \$d['dolarFrase'] ?? ''") !== false && strpos($fonte, "'sem imposto da Meta'],") !== false);

// US$ e cotação: só o que foi gravado; câmbio pendente não vira número
$bd = new BancoEvento;
foreach (['spend_original REAL','revenue_original REAL','currency TEXT','fx_rate REAL'] as $col) $bd->execute("ALTER TABLE campaign_snapshots ADD COLUMN $col");
$bd->execute('CREATE TABLE fx_rates (currency TEXT, rate_date TEXT, rate REAL, source TEXT)');
$bd->execute("UPDATE ad_accounts SET currency='USD'");
$bd->execute("UPDATE campaign_snapshots SET currency='USD', fx_rate=5, spend_original=spend/5, revenue_original=revenue/5");
$bd->execute("INSERT INTO fx_rates VALUES ('USD','2026-12-01',5,'api')");
$usd = eventReportData($bd, $evMisto, 'parcial', '2026-12-01', '2026-12-10');
vale('dólar: US$, R$, cotação e fonte', strpos($usd['dolarFrase'], 'gasto US$ 1.000,00 = R$ 5.000,00') !== false && strpos($usd['dolarFrase'], 'R$ 5,0000 por US$') !== false
    && strpos($usd['dolarFrase'], 'busca automática de câmbio (API) (1 dia(s))') !== false && strpos($usd['dolarFrase'], 'fonte não registrada (9 dia(s))') !== false);
vale('dólar: frase na tela e sem imposto', strpos(renderEventReportHtml($usd), 'gasto US$ 1.000,00') !== false && semQuadroImposto($usd['tax']));
vale('frase grande na tela', strpos(renderEventReportHtml($usd), 'compras vieram dos seus anúncios') !== false);
$bd->execute("UPDATE campaign_snapshots SET spend_original=NULL WHERE snapshot_date='2026-12-03'");
$pend = eventReportData($bd, $evMisto, 'parcial', '2026-12-01', '2026-12-10')['dolarFrase'];
vale('câmbio pendente: avisa e não mostra US$', strpos($pend, 'Câmbio pendente em 1 dia') !== false && strpos($pend, 'US$') === false);

vale('fonte não registrada: não afirma cotação do dia', strpos($usd['dolarFrase'], 'aquele dia') === false && strpos($usd['dolarFrase'], 'Cotação usada na conversão') !== false);
$so = ['gasto_brl'=>5.4,'gasto_usd'=>1,'receita_brl'=>0,'receita_usd'=>0,'pendentes'=>[],'outra_moeda'=>false,'dias'=>['2026-12-01'=>5.4]];
vale('cotação do dia só com registro', strpos(frasesDolar($so + ['fontes'=>['busca automática de câmbio (API)'=>1]]), 'para aquele dia') !== false
    && strpos(frasesDolar($so + ['fontes'=>['cotação fixa definida nas Configurações'=>1]]), 'aquele dia') === false
    && strpos(frasesDolar($so + ['fontes'=>['última cotação repetida (fim de semana ou feriado)'=>1]]), 'aquele dia') === false);
$ca = new BancoEvento;
$ca->execute("UPDATE ad_accounts SET currency='usd'");
$ca->execute('CREATE TABLE ad_creative_snapshots (account_id TEXT, snapshot_date TEXT, spend REAL, spend_original REAL, currency TEXT)');
$ca->execute("INSERT INTO ad_creative_snapshots VALUES ('1','2026-12-01',50,10,'usd')");
vale('anúncios sem cotação gravada: US$ do gasto', strpos(frasesDolar(dolarValores($ca, 'ad_creative_snapshots', 'account_id=?', ['1'])), 'gasto US$ 10,00 = R$ 50,00. Cotação usada não registrada') !== false);

$bd->execute("UPDATE campaign_snapshots SET spend_original=spend/5 WHERE spend_original IS NULL");
$bd->execute("DELETE FROM fx_rates");
for ($i = 1; $i <= 10; $i++) $bd->execute("INSERT INTO fx_rates VALUES ('USD',?,5,'api')", [sprintf('2026-12-%02d', $i)]);
$bd->execute("INSERT INTO campaign_snapshots SELECT * FROM campaign_snapshots WHERE snapshot_date='2026-12-05'");
$bd->execute("UPDATE campaign_snapshots SET fx_rate=6 WHERE rowid=(SELECT MIN(rowid) FROM campaign_snapshots WHERE snapshot_date='2026-12-05')");
$dois = eventReportData($bd, $evMisto, 'parcial', '2026-12-01', '2026-12-10')['dolarFrase'];
vale('duas taxas no dia: intervalo cobre as duas e não afirma registro', strpos($dois, 'de R$ 5,0000 a R$ 6,0000') !== false
    && strpos($dois, 'aquele dia') === false && strpos($dois, 'fonte não registrada') !== false);
// as duas coletas de anúncios gravam pelas mesmas funções, que guardam o US$ junto do R$ (contas em moeda_test.php)
vale('gravação de anúncio atualiza o US$ junto do R$', substr_count(preg_replace('/\s+/', '', file_get_contents(__DIR__ . '/../includes/creative_rows.php')), 'spend_original=VALUES(spend_original),currency=VALUES(currency)') === 2);
foreach (['cron/sync_creatives.php', 'api/sync_creatives.php'] as $arq) {
    $fonteSync = file_get_contents(__DIR__ . '/../' . $arq);
    vale("$arq grava pelas funções comuns", strpos($fonteSync, 'coletarDiasDosAnuncios(') !== false && strpos($fonteSync, 'gravarPecasDoAnuncio(') !== false && strpos($fonteSync, 'INSERT INTO ad_creative_') === false);
}

// quadro de investimento nos três casos (tela; o PDF usa a mesma condição)
$quadro = function (array $d) { $h = renderEventReportHtml($d); $i = strpos($h, 'Investimento e orçamento'); return substr($h, $i, strpos($h, 'Alcance e entrega', $i) - $i); };
// tudo em real: a segunda conta também em BRL (moeda USD entra sozinha como isenta)
$br = new BancoEvento; $r = eventReportData($br, $evMisto, 'parcial', '2026-12-01', '2026-12-10'); $q = $quadro($r);
vale('real: anúncios e imposto separados', strpos($q, '>Valor gasto em anúncios<') !== false && strpos($q, '>Valor gasto em imposto<') !== false && strpos($r['headline'][0][2], '+ imposto R$') !== false);
$q = $quadro($u);
vale('dólar: só anúncios, sem linha de imposto', strpos($q, '>Valor gasto em anúncios<') !== false && strpos($q, 'Valor gasto em imposto') === false && strpos($q, 'PIS') === false
    && $u['headline'][0][0] === 'Valor gasto em anúncios' && semQuadroImposto($u['tax']));
vale('quadro ROAS/ROI na tela', strpos($quadro($r), '>ROI com imposto<') !== false && strpos($quadro($u), 'com imposto<') === false && strpos($quadro($u), '>ROAS<') !== false);
vale('glossário não diz que ignora imposto', strpos(json_encode($r['glossary'], JSON_UNESCAPED_UNICODE), 'Não considera') === false);
vale('misto: imposto só sobre o real, dito', strpos($quadro($m), 'Só sobre a parte em real') !== false && strpos($m['headline'][0][2], 'só sobre o real') !== false);
if (($argv[1] ?? '') === 'gravar') {
    $am = ['rodape' => 'AMOSTRA · dados fictícios'];
    file_put_contents($argv[2] . '/amostra-imposto-real.pdf', renderEventPerfPdf($r, $am));
    $b = new BancoEvento; $b->execute('DELETE FROM campaign_snapshots'); $b->execute("UPDATE ad_accounts SET currency='USD'");
    for ($i = 1; $i <= 10; $i++) $b->execute("INSERT INTO campaign_snapshots VALUES ('c1','1',?,?,6,0,600,31000,510)", [sprintf('2026-12-%02d', $i), $i < 10 ? 392.25 : 392.29]);
    file_put_contents($argv[2] . '/amostra-imposto-dolar.pdf', renderEventPerfPdf(eventReportData($b, $evMisto, 'parcial', '2026-12-01', '2026-12-10'), $am));
}

// funil do PDF: a caixa vai na coluna da direita; com duas quedas fica o resumo ali e o texto inteiro depois
require_once __DIR__ . '/../includes/event_report_perf_pdf.php';
$soltas = function (array $perdas) use ($r) {
    $pdf = new EventPerfPdf($r); $pdf->AddPage(); $s = null;
    $pdf->funil(53, evFunilCinco($r['funil']), ['perdas' => $perdas] + $r['diagnostico'], $s);
    return [$s, $pdf->PageNo()];
};
$um = $r['diagnostico']['perdas'][0]; $dois = ['etapa' => 3, 'titulo' => 'Carrinho › Início do checkout'] + $um;
vale('uma queda: caixa inteira na mesma página', $soltas([$um]) === [false, 1]);
vale('duas quedas: texto completo em página própria, funil não quebra', $soltas([$um, $dois]) === [true, 1]);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
