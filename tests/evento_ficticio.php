<?php
// Casos inventados do relatório do evento, montados pela função real (eventReportData) num banco em memória.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/pdfs_ficticios.php';

class BancoEvento extends BancoLink {
    public function __construct() {
        parent::__construct();
        foreach (['CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT, currency TEXT, sem_imposto_meta INT)', 'CREATE TABLE event_accounts (id INTEGER PRIMARY KEY, event_id INT, account_id TEXT)', 'CREATE TABLE events (id INT, account_id TEXT)',
            'CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT, campaign_name TEXT, objective TEXT, status TEXT)', 'CREATE TABLE system_settings (`key` TEXT, `value` TEXT)', 'CREATE TABLE event_daily_sales (event_id INT, sale_date TEXT, total_sales INT)',
            'CREATE TABLE campaign_snapshots (campaign_id TEXT, account_id TEXT, snapshot_date TEXT, spend REAL, purchases INT, leads INT, revenue REAL, impressions INT, clicks INT, spend_original REAL, revenue_original REAL, currency TEXT, fx_rate REAL)',
            'CREATE TABLE campaign_conversion_snapshots (campaign_id TEXT, account_id TEXT, snapshot_date TEXT, spend REAL, purchases INT, leads INT, revenue REAL, views INT, add_to_cart INT, checkout INT, link_clicks INT, landing_views INT)',
            'CREATE TABLE conversion_snapshots (account_id TEXT, snapshot_date TEXT, link_clicks INT, landing_views INT)', 'CREATE TABLE fx_rates (rate_date TEXT, rate REAL, source TEXT)'] as $s) $this->execute($s);
    }
}
/** $camps: [id, nome, objetivo, situação, conta, gasto/dia, compras/dia, leads/dia, ticket]; $contas: [id => [nome, moeda]] */
function evCaso(array $camps, int $dias, array $o = []): array {
    $b = new BancoEvento; $contas = $o['contas'] ?? ['a1' => ['Conta Exemplo 01', 'BRL']];
    foreach ($contas as $id => [$n, $moeda]) { $b->execute('INSERT INTO ad_accounts VALUES (?,?,?,0)', [$id, $n, $moeda]); $b->execute('INSERT INTO event_accounts (event_id,account_id) VALUES (1,?)', [$id]); }
    if (!empty($o['cartao'])) $b->execute("INSERT INTO system_settings VALUES ('pct_dolar_evento_1',?)", [$o['cartao']]);
    foreach ($camps as [$id, $nome, $obj, $st, $conta, $g, $c, $l, $tk]) {
        $b->execute('INSERT INTO event_campaigns VALUES (1,?,?,?,?)', [$id, $nome, $obj, $st]); $usd = $contas[$conta][1] === 'USD';
        for ($i = 0; $i < $dias; $i++) {
            $dia = date('Y-m-d', strtotime("2026-11-01 +$i day")); $s = $g ? round($g * (.8 + ($i * 7 % 5) / 10), 2) : 0; $n = $c ? max(0, $c + $i % 5 - 2) : 0; $k = $l ? max(0, $l + $i % 7 - 3) : 0; $cl = (int)($s * .9);
            $b->execute('INSERT INTO campaign_snapshots VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [$id, $conta, $dia, $s, $n, $k, $n * $tk, (int)($s * 62), $cl, $usd ? round($s / 5.4, 2) : $s, $usd ? round($n * $tk / 5.4, 2) : $n * $tk, $usd ? 'USD' : 'BRL', $usd ? 5.4 : 1]);
            $b->execute('INSERT INTO campaign_conversion_snapshots VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [$id, $conta, $dia, $s, $n, $k, $n * $tk, (int)($cl * .6), $n * 5, $n * 2, (int)($cl * .8), (int)($cl * .55)]);
        }
    }
    return eventReportData($b, ['id' => 1, 'name' => $o['nome'] ?? 'Festa Exemplo', 'date_event' => '2026-12-20', 'date_campaign_start' => '2026-11-01', 'date_campaign_end' => date('Y-m-d', strtotime('2026-11-01 +' . max(0, $dias - 1) . ' day')),
        'created_at' => '2026-10-20 10:00:00', 'budget' => $o['verba'] ?? 0, 'account_id' => array_key_first($contas)], $o['tipo'] ?? 'parcial', '2026-11-01', date('Y-m-d', strtotime('2026-11-01 +' . max(0, $dias - 1) . ' day')));
}
function casosEvento(): array {
    $v = ['v1', '[VENDAS] Público aberto · primeiro lote', 'OUTCOME_SALES', 'ACTIVE', 'a1', 300, 5, 0, 97.5]; $v2 = ['v2', '🔥 [VENDAS] Remarketing · quem visitou a página nos últimos 30 dias · cidades da região', 'OUTCOME_SALES', 'PAUSED', 'a1', 90, 3, 0, 110];
    $c = ['c1', '[CADASTRO] Lista de espera', 'OUTCOME_LEADS', 'ACTIVE', 'a1', 60, 0, 12, 0]; $m = ['c2', '[CADASTRO] Vip com venda no formulário', 'OUTCOME_LEADS', 'ACTIVE', 'a1', 45, 2, 9, 80]; $a = ['a1', '[ALCANCE] Vídeo da atração', 'OUTCOME_AWARENESS', 'ACTIVE', 'a1', 40, 0, 0, 0];
    $us = ['u1', '[VENDAS] Conta em dólar · público aberto', 'OUTCOME_SALES', 'ACTIVE', 'a2', 250, 4, 0, 120]; $duas = ['a1' => ['Conta Exemplo 01', 'BRL'], 'a2' => ['Conta Exemplo 02 em dólar', 'USD']];
    $caro = ['v9', '[VENDAS] Campanha cara', 'OUTCOME_SALES', 'ACTIVE', 'a1', 420, 2, 0, 60]; $grande = ['v8', '[VENDAS] Festival inteiro_com_nome_sem_espaco_nenhum_para_quebrar_na_tabela_do_relatorio', 'OUTCOME_SALES', 'ACTIVE', 'a1', 13800, 220, 0, 132.4];
    return ['compras' => evCaso([$v, $v2, $a], 14, ['verba' => 8000]), 'cadastros' => evCaso([$c, $a], 10), 'compras-e-cadastros-45-dias' => evCaso([$v, $v2, $c, $m, $a], 45, ['verba' => 20000]),
        'prejuizo' => evCaso([$caro], 9, ['verba' => 4000]), 'dolar' => evCaso([$us], 8, ['contas' => ['a2' => $duas['a2']], 'verba' => 5000]), 'misto' => evCaso([$v, $us], 12, ['contas' => $duas]), 'misto-cartao' => evCaso([$v, $us, $c], 12, ['contas' => $duas, 'cartao' => 6.38, 'verba' => 9000]),
        'so-impressoes' => evCaso([$a], 3), 'sem-campanhas' => evCaso([], 5), 'final-grande' => evCaso([$grande, $v2, $c], 90, ['tipo' => 'final', 'verba' => 1500000, 'nome' => '🎉 Festival Internacional de Verão da Cidade Histórica com Nome Bem Comprido · Segunda Edição Especial de Fim de Ano na Praia'])];
}
