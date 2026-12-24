<?php
// Dados inventados para os PDFs do link do cliente, de cobranças e do financeiro (teste e amostras).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/client_report.php';
require_once __DIR__ . '/../includes/billing_report.php';
require_once __DIR__ . '/link_cliente_ficticio.php';
// as duas moram em transactions.php, junto da tela: aqui vale o código real delas
foreach (['temCartao', 'statusLabel'] as $f) if (!function_exists($f)) {
    preg_match('/^function ' . $f . '\(.*?^}/ms', file_get_contents(__DIR__ . '/../transactions.php'), $m);
    eval($m[0]);
}

/** Link de conta (sem evento): $dias dias de série, até 10 anúncios. $extra troca o que o caso precisa. */
function pfConta(int $dias, array $extra = []): array {
    $daily = []; $s = ['spend' => 0, 'revenue' => 0, 'purchases' => 0, 'leads' => 0, 'impressions' => 0, 'clicks' => 0, 'add_to_cart' => 0];
    for ($i = 0; $i < $dias; $i++) {
        $l = ['snapshot_date' => date('Y-m-d', strtotime("2026-09-15 +$i day")), 'spend' => 180.45 + ($i * 37) % 260, 'revenue' => $i % 6 === 5 ? 0 : 420.9 + ($i * 91) % 1700,
            'purchases' => $i % 6 === 5 ? 0 : 3 + $i % 9, 'leads' => 4 + ($i * 5) % 17, 'impressions' => 14000 + ($i * 777) % 9000, 'clicks' => 190 + ($i * 13) % 140, 'add_to_cart' => 20 + $i % 11];
        foreach ($s as $k => $v) $s[$k] += $l[$k];
        $daily[] = $l;
    }
    $cr = [];
    for ($i = 1; $i <= 10; $i++) $cr[] = ['ad_id' => "ad$i", 'ad_name' => ($i % 3 ? '' : '🔥 ') . "Anúncio $i · " . ($i % 2 ? 'vídeo da atração principal' : 'arte_do_lote_com_nome_muito_comprido_sem_espaco_nenhum_para_quebrar'),
        'campaign_name' => "[VENDAS] Campanha $i · público aberto · conjunto de cidades da região", 'campaign_id' => "c$i", 'is_dynamic' => 0, 'image_url' => '', 'thumbnail_url' => '', 'impressions' => 9000 * $i,
        'spend' => 1500 / $i, 'purchases' => 40 - 3 * $i, 'leads' => 60 - 5 * $i, 'revenue' => (40 - 3 * $i) * 97.5, 'ctr' => 1.4, 'roas' => (40 - 3 * $i) * 97.5 / (1500 / $i), 'cpa' => 1500 / $i / (40 - 3 * $i)];
    $x = $extra + ['evento' => null, 'name' => 'Conta Exemplo Eventos', 'eventDate' => null, 'dateStart' => '2026-09-15', 'dateEnd' => date('Y-m-d', strtotime('2026-09-15 +' . max(0, $dias - 1) . ' day')), 'all' => false,
        'syncedAt' => '2026-12-11 09:00:00', 'views' => 0, 'addToCart' => $s['add_to_cart'], 'checkout' => (int)($s['add_to_cart'] * .4), 'reachCount' => 184300, 'freq' => 2.4,
        'show' => true, 'cmp' => ['revenue' => 12.34, 'spend' => -4.5, 'impressions' => -8.1], 'daily' => $daily, 'tiktok' => 0, 'isento' => 0, 'escopo_isento' => false,
        'creatives' => $cr, 'assets' => [], 'dolar_frase' => '', 'pct_cartao' => 0] + $s;
    $s = $x['spend']; $p = $x['purchases']; $l = $x['leads']; $i = $x['impressions'];
    return clientReportData($x + ['roas' => $s ? round($x['revenue'] / $s, 2) : 0, 'roi' => $s ? ($x['revenue'] - $s) / $s * 100 : 0, 'cpa' => $p ? $s / $p : 0, 'cpl' => $l ? $s / $l : 0,
        'ctr' => $i ? $x['clicks'] / $i * 100 : 0, 'cpm' => $i ? $s / $i * 1000 : 0]);
}

function pfClientes(): array {
    $zero = ['spend' => 0, 'revenue' => 0, 'purchases' => 0, 'leads' => 0, 'impressions' => 0, 'clicks' => 0, 'addToCart' => 0, 'checkout' => 0, 'reachCount' => 0, 'freq' => 0,
        'creatives' => [], 'show' => false, 'cmp' => ['revenue' => null, 'spend' => null, 'impressions' => null]];
    $casos = ['vendas' => lcDados('vendas')[0], 'captacao' => lcDados('captacao')[0], 'duas-fases' => lcDados('duas')[0],
        'conta-90-dias' => pfConta(90), 'conta-7-dias' => pfConta(7), 'um-dia' => pfConta(1),
        'misto-cartao-tiktok' => pfConta(12, ['spend' => 1234567.89, 'revenue' => 987654.32, 'tiktok' => 123456.78, 'isento' => 654321.09, 'pct_cartao' => 15,
            'dolar_frase' => 'Conta em dólar: gasto US$ 120.000,00 = R$ 654.321,09, pela cotação de cada dia.', 'name' => '🎉 Festival Internacional de Verão da Cidade Histórica com Nome Bem Comprido · Segunda Edição Especial de Fim de Ano na Praia']),
        'dolar' => pfConta(5, ['isento' => 1500.0, 'spend' => 1500.0, 'escopo_isento' => true, 'dolar_frase' => 'Conta em dólar: gasto US$ 280,00 = R$ 1.500,00.']),
        'so-gasto' => pfConta(5, ['revenue' => 0, 'purchases' => 0, 'leads' => 0, 'addToCart' => 0, 'checkout' => 0, 'creatives' => [], 'daily' => []]),
        'sem-dados' => pfConta(0, $zero)];
    return $casos;
}

/** $evento: 0 = todas. $n transações, uma delas com $divisoes eventos na mesma fatura. */
function pfCobranca(int $n, int $evento = 0, array $extra = [], int $divisoes = 3, bool $imposto = true): array {
    $nomes = [1 => 'Festa Exemplo', 2 => 'Festival Exemplo de Verão com Nome Comprido', 3 => 'Baile Exemplo']; $contas = ['1001' => 'Conta Exemplo 01', '1002' => 'Conta Exemplo 02 - Nome Mais Comprido', '1003' => 'Conta Exemplo 03'];
    $tx = []; $te = []; $tm = []; $ev = []; $card = []; $tot = $fun = $ref = 0;
    for ($i = 0; $i < $n; $i++) {
        $st = $i % 13 === 7 ? 'FUNDED' : ($i % 17 === 11 ? 'REFUNDED' : ($i % 19 === 3 ? 'PENDING' : 'SETTLED'));
        $valor = round(480.37 + ($i * 211) % 2900, 2); $c = array_keys($contas)[$i % 3]; $forma = $i % 5 === 4 ? 'N/D' : 'Cartão Exemplo final 000' . ($i % 4);
        $tx[$i] = ['account_id' => $c, 'account_name' => $contas[$c], 'status' => $st, 'amount' => $valor, 'card_display' => $st === 'FUNDED' ? '' : $forma,
            'transaction_date' => date('Y-m-d H:i:s', strtotime("2026-12-20 10:00 -$i day")), 'transaction_id' => $i % 9 === 8 ? '' : '9000000000' . sprintf('%06d', $i) . '-1234567890'];
        if ($st === 'FUNDED') { $fun += $valor; continue; }
        if ($st === 'REFUNDED') { $ref += $valor; continue; }
        $tot += $valor; $k = temCartao($forma) ? $forma : 'Crédito da conta'; $card[$k] = ($card[$k] ?? 0) + $valor;
        $q = $i === 21 ? $divisoes : 1 + $i % 3;
        for ($e = 1; $e <= $q; $e++) {
            $m = round($valor * .8 / $q, 2); $imp = $imposto ? round($m * .1383, 2) : 0;
            $te[$i][$e] = ['name' => $nomes[$e] ?? "Evento Exemplo $e", 'value' => $m, 'imposto' => $imp, 'total' => $m + $imp];
            if ($evento && $e !== $evento) continue;
            $ev[$e] = ['name' => $te[$i][$e]['name'], 'midia' => ($ev[$e]['midia'] ?? 0) + $m, 'imposto' => ($ev[$e]['imposto'] ?? 0) + $imp, 'total' => ($ev[$e]['total'] ?? 0) + $m + $imp, 'linhas' => ($ev[$e]['linhas'] ?? 0) + 1];
        }
        if ($i % 4 === 1) $tm[$i]['others'] = ['[TRÁFEGO] Campanha sem evento' => round($valor * .1, 2), 'zerada' => 0];
    }
    if ($evento) { $tx = array_intersect_key($tx, array_filter($te, function ($e) use ($evento) { return isset($e[$evento]); })); $tot = array_sum(array_column($tx, 'amount')); $fun = $ref = 0; }
    arsort($card);
    // como transactions.php: índice seguido, e txEvents pelo mesmo índice
    $te2 = []; $tm2 = []; $j = 0; foreach (array_keys($tx) as $i) { if (isset($te[$i])) $te2[$j] = $te[$i]; if (isset($tm[$i])) $tm2[$j] = $tm[$i]; $j++; }
    return billingReportData($extra + ['periodo' => '01/11/2026 a 20/12/2026', 'evento' => $evento ? $nomes[$evento] : '', 'eventId' => $evento, 'filtros' => $evento ? [['Evento', $nomes[$evento]]] : [], 'transactions' => array_values($tx),
        'txEvents' => $te2, 'txMeta' => $tm2, 'evCobranca' => $ev, 'totalByCard' => $card, 'totalAmount' => $tot, 'totalFunded' => $fun, 'totalRefunded' => $ref, 'truncado' => false, 'obs' => '']);
}

function pfCobrancas(): array {
    return ['todas' => pfCobranca(60), 'de-um-evento' => pfCobranca(60, 1), 'evento-sem-imposto' => pfCobranca(12, 1, [], 3, false),
        'incompleto-com-observacoes' => pfCobranca(30, 0, ['truncado' => true, 'filtros' => [['Cartão', 'final 0001'], ['Conta', '1001'], ['Status', 'SETTLED'], ['Plataforma', 'meta'], ['Busca por valor', 'R$ 1.234,56']],
            'obs' => "Primeira observação fictícia, escrita por quem gerou o relatório, com texto que passa de uma linha para testar a quebra dentro do quadro.\n\nSegunda observação."]),
        'fatura-com-45-eventos' => pfCobranca(24, 0, [], 45), 'sem-cobrancas' => pfCobranca(0)];
}

class BancoFinanceiro extends BancoLink {
    /** $lancamentos: [tipo, categoria, descrição, valor, data]; $gasto em anúncios, na conta em real ou em dólar. */
    public function __construct(float $gasto, array $lancamentos, string $moeda = 'BRL') {
        parent::__construct(); $cat = [];
        foreach (['CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT, currency TEXT, sem_imposto_meta INT)', 'CREATE TABLE event_accounts (id INTEGER PRIMARY KEY, event_id INT, account_id TEXT)', 'CREATE TABLE events (id INT, account_id TEXT)',
            'CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT, campaign_name TEXT, objective TEXT, status TEXT)', 'CREATE TABLE campaign_snapshots (campaign_id TEXT, account_id TEXT, snapshot_date TEXT, spend REAL)',
            'CREATE TABLE event_financial_entries (id INTEGER PRIMARY KEY, event_id INT, category_id INT, type TEXT, description TEXT, amount REAL, entry_date TEXT)', 'CREATE TABLE financial_categories (id INT, name TEXT)',
            "INSERT INTO event_accounts VALUES (1,1,'a1')", "INSERT INTO events VALUES (1,'a1')", "INSERT INTO event_campaigns VALUES (1,'c1','Vendas','OUTCOME_SALES','ACTIVE')"] as $s) $this->execute($s);
        $this->execute("INSERT INTO ad_accounts VALUES ('a1','Conta Exemplo 01',?,0)", [$moeda]);
        if ($gasto > 0) $this->execute("INSERT INTO campaign_snapshots VALUES ('c1','a1','2026-12-01',?)", [$gasto]);
        foreach ($lancamentos as [$tipo, $c, $desc, $valor, $data]) {
            if (!isset($cat[$c])) { $cat[$c] = count($cat) + 1; $this->execute('INSERT INTO financial_categories VALUES (?,?)', [$cat[$c], $c]); }
            $this->execute('INSERT INTO event_financial_entries (event_id,category_id,type,description,amount,entry_date) VALUES (1,?,?,?,?,?)', [$cat[$c], $tipo, $desc, $valor, $data]);
        }
    }
}

function pfFinanceiros(): array {
    $ev = function ($nome) { return ['id' => 1, 'name' => $nome, 'account_id' => 'a1', 'date_event' => '2026-12-20']; };
    $custos = [['saida', 'Atrações', 'Cachê da atração principal', 8000, '2026-12-01'], ['saida', 'Estrutura', 'Palco, som e luz', 3500.5, '2026-12-02'], ['saida', 'Estrutura', 'Gerador', 900, '2026-12-03'], ['saida', 'Equipe', '', 1200, null]];
    $vendas = [['entrada', 'Bilheteria', 'Bilheteria · primeiro lote', 14000, '2026-12-05'], ['entrada', 'Bar', 'Venda do bar', 6250.75, '2026-12-20']];
    $muitas = [];
    for ($i = 1; $i <= 70; $i++) $muitas[] = [$i % 7 ? 'saida' : 'entrada', 'Categoria exemplo ' . ($i % 16 + 1), $i % 5 ? "Lançamento fictício $i" : "Lançamento fictício $i com uma descrição bem comprida, que ocupa mais de uma linha da tabela de propósito", 123.45 * $i, sprintf('2026-11-%02d', $i % 28 + 1)];
    return ['lucro' => eventFinancialData(new BancoFinanceiro(2500, array_merge($custos, $vendas)), $ev('Festa Exemplo')),
        'prejuizo' => eventFinancialData(new BancoFinanceiro(9800, array_merge($custos, $vendas)), $ev('Festa Exemplo')),
        'sem-entrada' => eventFinancialData(new BancoFinanceiro(4321.09, []), $ev('Festa Exemplo')),
        'muitos-lancamentos' => eventFinancialData(new BancoFinanceiro(4321.09, $muitas), $ev('🎉 Festival Internacional de Verão da Cidade Histórica com Nome Bem Comprido · Segunda Edição Especial de Fim de Ano')),
        'dolar' => eventFinancialData(new BancoFinanceiro(5000, $vendas, 'USD'), $ev('Festa Exemplo')),
        'sem-lancamentos' => eventFinancialData(new BancoFinanceiro(0, []), $ev('Festa Exemplo'))];
}
