<?php
// Conta paga em dólar não leva imposto da Meta. Banco SQLite em memória, dados fictícios. Só CLI.
// "gravar <pasta>" salva HTML e PDFs para conferência visual.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/event_report.php';
require __DIR__ . '/../includes/client_report.php';

class Banco {
    public $pdo;
    function __construct($comColuna = true) {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        foreach ([
            'CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT' . ($comColuna ? ', sem_imposto_meta INT DEFAULT 0' : '') . ')',
            'CREATE TABLE event_accounts (id INTEGER PRIMARY KEY, event_id INT, account_id TEXT)',
            'CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT, campaign_name TEXT, objective TEXT, status TEXT)',
            'CREATE TABLE campaign_snapshots (campaign_id TEXT, account_id TEXT, snapshot_date TEXT, spend REAL, purchases INT, leads INT, revenue REAL, impressions INT, clicks INT)',
            'CREATE TABLE event_financial_entries (id INTEGER PRIMARY KEY, event_id INT, category_id INT, type TEXT, description TEXT, amount REAL, entry_date TEXT)',
            'CREATE TABLE financial_categories (id INT, name TEXT)',
            'CREATE TABLE events (id INT, account_id TEXT)',
            "INSERT INTO ad_accounts (account_id, account_name) VALUES ('usd','Conta Dolar Ficticia'), ('brl','Conta Real Ficticia')",
        ] as $s) $this->pdo->exec($s);
    }
    function fetchAll($s, $p = []) { $q = $this->pdo->prepare($s); $q->execute($p); return $q->fetchAll(); }
    function fetch($s, $p = []) { $r = $this->fetchAll($s, $p); return $r[0] ?? false; }
    function execute($s, $p = []) { $this->pdo->prepare($s)->execute($p); }
    function evento(array $linhas) {          // [campanha, conta, gasto, faturamento]
        foreach ($linhas as $l) {
            $this->execute("INSERT INTO event_campaigns VALUES (1,?,?,'OUTCOME_SALES','ACTIVE')", [$l[0], 'Campanha ' . $l[0]]);
            $this->execute("INSERT INTO campaign_snapshots VALUES (?,?,'2026-12-01',?,10,0,?,1000,50)", $l);
        }
        return $this;
    }
}

$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
$igual = function ($a, $b) { return abs($a - $b) < 0.005; };
$EV = ['id'=>1, 'name'=>'EVENTO FICTICIO', 'date_event'=>'2026-12-02', 'date_campaign_start'=>'2026-12-01', 'date_campaign_end'=>'2026-12-02',
       'budget'=>0, 'created_at'=>'2026-11-01', 'account_id'=>'usd'];

// só conta em dólar (números do exemplo)
$db = (new Banco)->evento([['1', 'usd', 3390.62, 4469.65]]);
$antes = eventReportData($db, $EV, 'final');
vale('sem marcação: imposto como hoje (R$468,94)', $igual($antes['tax']['total'], 468.94) && $antes['tax']['total_geral'] === calcMetaTax(3390.62)['total_geral']);
salvarContasSemImposto($db, ['usd']);
$d = eventReportData($db, $EV, 'final');
vale('marcada: imposto zero, investimento = tráfego, saldo 1.079,03', $igual($d['tax']['total'], 0) && $igual($d['tax']['total_geral'], 3390.62) && $igual($d['balance'], 1079.03));
$html = renderEventReportHtml($d);
vale('relatório sem card nem texto de imposto', strpos($html, 'Impostos da Meta') === false && strpos($html, 'impostos da Meta') === false && strpos($html, 'PIS') === false && strpos($html, 'COFINS') === false && strpos($html, 'em impostos') === false);
$f = eventFinancialData($db, $EV);
vale('financeiro sem linha de imposto', $igual($f['totalOut'], 3390.62) && !preg_grep('/Impostos/', array_column($f['out'], 'desc')));

// evento misto
$db = (new Banco)->evento([['1', 'usd', 1000, 0], ['2', 'brl', 500, 3000]]);
salvarContasSemImposto($db, ['usd']);
$m = eventReportData($db, $EV, 'final');
vale('misto: imposto só sobre o real', $igual($m['tax']['total'], calcMetaTax(500)['total']) && $igual($m['tax']['total_geral'], 1000 + calcMetaTax(500)['total_geral']));
vale('misto: card aparece e explica', strpos(renderEventReportHtml($m), 'Valor gasto em imposto') !== false && substr_count(renderEventReportHtml($m), h(TEXTO_CONTA_DOLAR_MISTO)) === 1);

// sem a migração
$velho = (new Banco(false))->evento([['1', 'usd', 3390.62, 0]]);
vale('sem a coluna: tudo tributado', contasSemImposto($velho) === [] && $igual(eventReportData($velho, $EV, 'final')['tax']['total'], 468.94));

// marcar e desmarcar
salvarContasSemImposto($db, ['usd', 'brl']); salvarContasSemImposto($db, []);
vale('lista vazia desmarca todas', contasSemImposto($db) === []);

// link do cliente
function cliente($spend, $isento, $tiktok = 0, $escopo = null) {
    if ($escopo === null) $escopo = $isento > 0 && $isento >= $spend - $tiktok;
    return clientReportData(['spend'=>$spend,'revenue'=>4469.65,'purchases'=>10,'leads'=>0,'views'=>0,'addToCart'=>0,'checkout'=>0,'impressions'=>1000,'clicks'=>50,'reachCount'=>0,
        'roas'=>1.3,'roi'=>30,'cpa'=>1,'cpl'=>0,'ctr'=>5,'cpm'=>1,'freq'=>0,'show'=>false,'cmp'=>['revenue'=>null,'spend'=>null,'impressions'=>null],
        'name'=>'EVENTO FICTICIO','eventDate'=>null,'dateStart'=>'2026-12-01','dateEnd'=>'2026-12-01','all'=>false,'syncedAt'=>null,'tiktok'=>$tiktok,'isento'=>$isento,'escopo_isento'=>$escopo,'creatives'=>[],'assets'=>[],
        'daily'=>[['snapshot_date'=>'2026-12-01','spend'=>$spend,'revenue'=>4469.65,'purchases'=>10,'leads'=>0,'impressions'=>1000,'clicks'=>50,'add_to_cart'=>0,'tiktok'=>$tiktok,'isento'=>$isento]]]);
}
$c = cliente(3390.62, 3390.62);
list($cols, $rows) = crDailyTable($c);
$ch = renderClientReportHtml($c, [], 'tudo', '#');
vale('cliente marcado: sem imposto em cards, tabela e textos', count($c['taxCards']) === 1 && !in_array('Com impostos', $cols) && count($cols) === count($rows[0]['cells'])
    && strpos($ch, 'Impostos da Meta') === false && strpos($ch, 'Com impostos') === false && strpos($ch, 'COFINS') === false);
$n = cliente(3390.62, 0);
vale('cliente não marcado: nada muda', count($n['taxCards']) === 3 && $igual($n['tax']['total'], 468.94) && in_array('Com impostos', crDailyTable($n)[0]));
$x = cliente(1600, 1000, 100);
vale('cliente misto com TikTok', $igual($x['tax']['total_geral'], 1000 + 100 + calcMetaTax(500)['total_geral']) && $igual(crComImposto($x['daily'][0]['m']), $x['tax']['total_geral']));

// 1) só coluna inexistente é tolerada
class BancoQuebrado extends Banco {
    function fetchAll($s, $p = []) {
        if (strpos($s, 'sem_imposto_meta') !== false) throw new PDOException('server has gone away');
        return parent::fetchAll($s, $p);
    }
}
ini_set('error_log', '/dev/null');
$lancou = function ($f) { try { $f(); return false; } catch (PDOException $e) { return true; } };
$q = (new BancoQuebrado)->evento([['1', 'usd', 100, 0]]);
vale('outro erro de banco sobe (não vira imposto)', $lancou(function () use ($q) { contasSemImposto($q); }) && $lancou(function () use ($q, $EV) { eventReportData($q, $EV, 'final'); }));
preg_match('/^function billingSyncAccount\(.*?^}/ms', file_get_contents(__DIR__ . '/../includes/billing_sync.php'), $fn);
function billingEventos() { return [['event_type'=>'ad_account_billing_charge', 'event_time'=>'2026-12-01T10:00:00+0000', 'extra_data'=>'{"transaction_id":"T1","currency":"BRL","new_value":10000}']]; }
eval(str_replace('__DIR__', var_export(realpath(__DIR__ . '/../includes'), true), $fn[0]));
$q->execute('CREATE TABLE transactions (id INTEGER PRIMARY KEY, account_id TEXT, transaction_id TEXT, amount REAL, transaction_date TEXT)');
vale('billing_sync não grava cobrança nesse caso', $lancou(function () use ($q) { billingSyncAccount($q, 'x', 'usd', 30, false); }) && $q->fetchAll('SELECT * FROM transactions') === []);

// 2) conta marcada sem gasto no período
$db = (new Banco)->evento([['1', 'usd', 100, 0]]);
salvarContasSemImposto($db, ['usd']);
$z = eventReportData($db, $EV, 'parcial', '2026-11-01', '2026-11-02');
$zh = renderEventReportHtml($z);
vale('sem gasto no período: nada de imposto', $z['tax']['sem_imposto'] && strpos($zh, 'Impostos da Meta') === false && strpos($zh, 'COFINS') === false);
$zc = cliente(0, 0, 0, true);
vale('cliente sem gasto: sem cartão nem glossário de imposto', count($zc['taxCards']) === 1 && !preg_grep('/Impostos/', array_column($zc['glossary'], 0)));

// 3) misto no financeiro e no link do cliente
$db = (new Banco)->evento([['1', 'usd', 1000, 0], ['2', 'brl', 500, 0]]);
salvarContasSemImposto($db, ['usd']);
$fm = eventFinancialData($db, $EV);
vale('financeiro misto explica na linha e no glossário', (bool)preg_grep('/só sobre as contas em real/', array_column($fm['out'], 'desc')) && (bool)preg_grep('/só sobre as contas pagas em real/', array_column($fm['glossary'], 1)));
$textos = implode(' ', array_column(cliente(1500, 1000)['glossary'], 1));
vale('cliente misto: frase mista junto ao valor, glossário sem repetir', cliente(1500, 1000)['textoDolar'] === TEXTO_CONTA_DOLAR_MISTO && strpos($textos, 'parte do investimento') === false && !preg_match('/dólar/u', $textos));
vale('cliente isento não fala em dólar', !preg_match('/dólar/u', implode(' ', array_column($c['glossary'], 1))));

// só admin grava
$s = file_get_contents(__DIR__ . '/../settings.php');
vale('settings barra não admin antes de gravar', strpos($s, "if (Auth::getRole() !== 'admin') { header('Location: index.php'); exit; }") < strpos($s, 'save_sem_imposto'));
vale('sync de contas não apaga a marcação', strpos(file_get_contents(__DIR__ . '/../includes/sync_service.php'), 'sem_imposto_meta') === false);

if (($argv[1] ?? '') === 'gravar') {
    require_once __DIR__ . '/../includes/event_report_perf_pdf.php';
    file_put_contents($argv[2] . '/interno.pdf', renderEventPerfPdf($d));
    file_put_contents($argv[2] . '/cliente.pdf', renderClientReportPdf($c));
}

// despesas do financeiro e rótulo do orçamento, com e sem imposto
require_once __DIR__ . '/../includes/event_report_html.php';
$base = ['name'=>'Festa', 'typeLabel'=>'x', 'period'=>'x', 'generated'=>'x', 'eventDate'=>'—', 'accounts'=>[], 'in'=>[], 'out'=>[], 'totalIn'=>0, 'totalOut'=>0,
    'result'=>0, 'cats'=>[], 'headline'=>[], 'summary'=>'', 'glossary'=>[]];
vale('financeiro em dólar não diz impostos', strpos(renderFinancialReportHtml($base + ['sem_imposto'=>true]), 'anúncios e impostos') === false);
vale('financeiro em real diz impostos', strpos(renderFinancialReportHtml($base + ['sem_imposto'=>false]), 'anúncios e impostos') !== false);
$orc = $d; $orc['budget'] = 5000; $orc['budgetPct'] = 10; $orc['spendAll'] = 500;
$orc['tax'] = calcMetaTaxParcial(500, 500, true);
vale('orçamento em dólar sem "sem imposto"', strpos(renderEventReportHtml($orc), 'tráfego sem imposto') === false);
$orc['tax'] = calcMetaTaxParcial(500, 0);
vale('orçamento em real mantém o rótulo', strpos(renderEventReportHtml($orc), 'tráfego sem imposto') !== false);

// gasto todo em dólar com uma conta em real zerada: financeiro sem linha de imposto
$zeroReal = (new Banco)->evento([['1', 'usd', 1000, 0], ['2', 'brl', 0, 0]]);
salvarContasSemImposto($zeroReal, ['usd']);
$z2 = eventFinancialData($zeroReal, $EV);
vale('financeiro: conta BRL com gasto 0 não cria imposto', !preg_grep('/Impostos/', array_column($z2['out'], 'desc')) && $z2['sem_imposto']);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
