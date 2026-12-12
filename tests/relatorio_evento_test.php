<?php
// Relatório de performance do evento: PDF, funil e diagnóstico. Dados fictícios, sem rede.
require __DIR__ . '/../includes/event_report.php';
require __DIR__ . '/../includes/event_report_html.php';
require __DIR__ . '/../includes/event_report_perf_pdf.php';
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
        'funil' => ['cliques' => 4200, 'pagina' => 2900, 'conteudo' => 2900, 'carrinho' => 420, 'checkout' => 180, 'compras' => 62], 'diagnostico' => null];
}
$paginas = function ($pdf) { return preg_match_all('#/Type /Page\b(?!s)#', $pdf); };

$diag = ['etapa' => 2, 'blocos' => [['O que foi medido', ['Frase de teste.']], ['O que fazer', ['Outra frase de teste.']]]];
$casos = [
    'compras' => dados(62, 0, 10), 'leads' => dados(0, 40, 10), 'nada' => dados(0, 0, 3),
    'compras e leads, 45 dias' => dados(62, 40, 45), 'sem orçamento' => dados(62, 0, 5, ['budget' => 0]),
    'sem campanhas' => dados(0, 0, 0, ['phases' => []]), 'sem coleta' => dados(62, 0, 10, ['funil' => []]),
    'com diagnóstico' => dados(62, 0, 10, ['diagnostico' => $diag]), 'final' => dados(62, 0, 10, ['typeLabel' => 'Relatório final']),
];
foreach ($casos as $nome => $d) {
    $pdf = renderEventPerfPdf($d);
    vale("$nome: gera PDF", strncmp($pdf, '%PDF', 4) === 0 && $paginas($pdf) >= 3);
    if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/' . str_replace([' ', ','], ['-', ''], $nome) . '.pdf', $pdf);
}
vale('sem campanhas não sai dia a dia nem fases', $paginas(renderEventPerfPdf($casos['sem campanhas'])) === 4);
vale('45 dias abre páginas de continuação', $paginas(renderEventPerfPdf($casos['compras e leads, 45 dias'])) > $paginas(renderEventPerfPdf($casos['compras'])));

vale('cinco etapas, sem "viu o conteúdo"', evFunilCinco($casos['compras']['funil']) === [4200, 2900, 420, 180, 62]);
vale('sem coleta vira null, não zero', evFunilCinco([]) === [null, null, null, null, null]);
vale('sem regra do Tráfego não aponta perda', eventDiagnostico([4200, 2900, 420, 180, 62]) === null);
vale('frase distingue falta de coleta', evSemDiagnostico([null, 1, 1, 1, 1]) !== evSemDiagnostico([1, 1, 1, 1, 1]));

$html = renderEventReportHtml($casos['com diagnóstico']);
// só o primeiro render do processo leva o CSS/JS do funil (uma página por pedido)
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/tela.html', $html);
vale('tela: funil com o gargalo', strpos($html, 'mdFunil(') !== false && strpos($html, '"gargalo":{"etapa":2') !== false && strpos($html, '.fn-tema{') !== false && strpos($html, '--rd:') !== false);
$html = renderEventReportHtml($casos['compras']);
vale('tela: sem diagnóstico não pinta e explica', strpos($html, '"gargalo"') === false && strpos($html, evSemDiagnostico([1, 1, 1, 1, 1])) !== false);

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
vale('sem regra, diagnóstico null', $real['diagnostico'] === null);
$amostra = renderEventPerfPdf($real, ['rodape' => 'AMOSTRA · dados fictícios']);
vale('PDF do caminho real', strncmp($amostra, '%PDF', 4) === 0);
if (($argv[1] ?? '') === 'gravar') file_put_contents($argv[2] . '/amostra.pdf', $amostra);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
