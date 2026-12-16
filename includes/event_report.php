<?php
// includes/event_report.php
// Dados dos relatórios de evento. Não faz controle de acesso: isso é do endpoint.

require_once __DIR__ . '/tax_helper.php';
require_once __DIR__ . '/tax_accounts.php';
require_once __DIR__ . '/report_theme.php';
require_once __DIR__ . '/funil.php';
require_once __DIR__ . '/event_diagnostico.php';

function rMoney($v) { $v = (float)$v; return ($v < 0 ? '- ' : '') . 'R$ ' . number_format(abs($v), 2, ',', '.'); }
function rInt($v)   { return number_format((float)$v, 0, ',', '.'); }
function rPct($v)   { return number_format((float)$v, 2, ',', '.') . '%'; }
function rX($v)     { return number_format((float)$v, 2, ',', '.') . 'x'; }
function rDate($d)  { return $d ? date('d/m/Y', strtotime($d)) : '—'; }

function rValidDate($s) {
    if (!is_string($s)) return null;
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : null;
}

function rSlug($s) {
    $s = strtr((string)$s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ü'=>'u','ç'=>'c',
                            'Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','É'=>'E','Ê'=>'E','Í'=>'I','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ú'=>'U','Ç'=>'C']);
    $s = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');
    return strtolower(substr($s ?: 'evento', 0, 60));
}

function rDerived(array $m) {
    $spend = (float)($m['spend'] ?? 0);   $rev = (float)($m['revenue'] ?? 0);
    $p = (int)($m['purchases'] ?? 0);     $l = (int)($m['leads'] ?? 0);
    $i = (int)($m['impressions'] ?? 0);   $c = (int)($m['clicks'] ?? 0);
    return [
        'spend' => $spend, 'revenue' => $rev, 'purchases' => $p, 'leads' => $l, 'impressions' => $i, 'clicks' => $c,
        'roas'   => $spend > 0 ? $rev / $spend : 0,
        'roi'    => $spend > 0 ? ($rev - $spend) / $spend * 100 : 0,
        'cpa'    => $p > 0 ? $spend / $p : 0,
        'cpl'    => $l > 0 ? $spend / $l : 0,
        'ticket' => $p > 0 ? $rev / $p : 0,
        'ctr'    => $i > 0 ? $c / $i * 100 : 0,
        'cpc'    => $c > 0 ? $spend / $c : 0,
        'cpm'    => $i > 0 ? $spend / $i * 1000 : 0,
    ];
}

function rAccountNames($db, array $event) {
    try {
        $n = array_column($db->fetchAll(
            "SELECT COALESCE(a.account_name, ea.account_id) AS nome
             FROM event_accounts ea LEFT JOIN ad_accounts a ON a.account_id = ea.account_id
             WHERE ea.event_id = ? ORDER BY ea.id ASC", [$event['id']]), 'nome');
        if ($n) return $n;
    } catch (Exception $e) {}
    $a = $db->fetch("SELECT account_name FROM ad_accounts WHERE account_id = ?", [$event['account_id'] ?? '']);
    return $a ? [$a['account_name']] : [];
}

/** Relatório de performance. $type: 'parcial' | 'final' */
/** Campanhas agrupadas pelo objetivo, da maior para a menor em investimento. $byCamp: somas por campaign_id. */
function rFases(array $campaigns, array $byCamp): array {
    $labels = ['OUTCOME_SALES'=>'Vendas','OUTCOME_LEADS'=>'Captação de leads','OUTCOME_TRAFFIC'=>'Tráfego',
               'OUTCOME_ENGAGEMENT'=>'Engajamento','OUTCOME_AWARENESS'=>'Alcance','OUTCOME_APP_PROMOTION'=>'Aplicativo','OUTROS'=>'Outros'];
    // campanhas antigas ainda vêm com os nomes anteriores de objetivo
    $antigos = ['CONVERSIONS'=>'OUTCOME_SALES', 'PRODUCT_CATALOG_SALES'=>'OUTCOME_SALES', 'LEAD_GENERATION'=>'OUTCOME_LEADS',
                'LINK_CLICKS'=>'OUTCOME_TRAFFIC', 'POST_ENGAGEMENT'=>'OUTCOME_ENGAGEMENT', 'REACH'=>'OUTCOME_AWARENESS', 'BRAND_AWARENESS'=>'OUTCOME_AWARENESS'];
    $phases = [];
    foreach ($campaigns as $c) {
        $obj = $antigos[$c['objective'] ?? ''] ?? ($c['objective'] ?? '');
        $key = isset($labels[$obj]) ? $obj : 'OUTROS';
        if (!isset($phases[$key])) $phases[$key] = ['label'=>$labels[$key], 'campaigns'=>[], 'sum'=>[]];
        $m = $byCamp[$c['campaign_id']] ?? [];
        foreach (['spend','purchases','leads','revenue','impressions','clicks'] as $k)
            $phases[$key]['sum'][$k] = ($phases[$key]['sum'][$k] ?? 0) + (float)($m[$k] ?? 0);
        $phases[$key]['campaigns'][] = ['name'=>$c['campaign_name'], 'active'=>($c['status'] === 'ACTIVE'), 'm'=>rDerived($m)];
    }
    foreach ($phases as &$p) {
        $p['m'] = rDerived($p['sum']);
        usort($p['campaigns'], function ($a, $b) { return $b['m']['spend'] <=> $a['m']['spend']; });
    }
    unset($p);
    uasort($phases, function ($a, $b) { return $b['m']['spend'] <=> $a['m']['spend']; });
    return $phases;
}

function eventReportData($db, array $event, $type, $start = null, $end = null) {
    $type  = $type === 'final' ? 'final' : 'parcial';
    $start = rValidDate($start); $end = rValidDate($end);
    if (!($type === 'parcial' && $start && $end)) {
        $start = substr($event['date_campaign_start'] ?: $event['created_at'], 0, 10);
        $end   = ($type === 'final' && $event['date_campaign_end']) ? substr($event['date_campaign_end'], 0, 10) : date('Y-m-d');
    }

    $campaigns = $db->fetchAll(
        "SELECT campaign_id, campaign_name, objective, status FROM event_campaigns WHERE event_id=? ORDER BY objective, campaign_name",
        [$event['id']]);
    $ids = array_column($campaigns, 'campaign_id');

    $total = []; $daily = []; $byCamp = []; $spendAll = 0;
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $cols = "SUM(spend) spend, SUM(purchases) purchases, SUM(leads) leads, SUM(revenue) revenue, SUM(impressions) impressions, SUM(clicks) clicks";
        $range = array_merge($ids, [$start, $end]);
        $total = $db->fetch("SELECT $cols FROM campaign_snapshots WHERE campaign_id IN ($ph) AND snapshot_date BETWEEN ? AND ?", $range) ?: [];
        $daily = $db->fetchAll("SELECT snapshot_date, $cols FROM campaign_snapshots WHERE campaign_id IN ($ph) AND snapshot_date BETWEEN ? AND ? GROUP BY snapshot_date ORDER BY snapshot_date", $range);
        foreach ($db->fetchAll("SELECT campaign_id, $cols FROM campaign_snapshots WHERE campaign_id IN ($ph) AND snapshot_date BETWEEN ? AND ? GROUP BY campaign_id", $range) as $r) $byCamp[$r['campaign_id']] = $r;
        $t = $db->fetch("SELECT SUM(spend) spend FROM campaign_snapshots WHERE campaign_id IN ($ph)", $ids);
        $spendAll = (float)($t['spend'] ?? 0);
    }

    $phases = rFases($campaigns, $byCamp);

    $m   = rDerived($total);
    $tax = calcMetaTaxParcial($m['spend'], array_sum(gastoSemImpostoPorDia($db, $ids, $start, $end)),
        escopoTodoSemImposto($db, contasDoEvento($db, (int)$event['id'], $ids)));
    $tax = aplicarImpostoCartao($tax, pctSalvo($db, 'pct_dolar_evento_' . (int)$event['id']));
    $sem = semQuadroImposto($tax);
    $cartao = (float)($tax['cartao'] ?? 0);
    $budget = (float)($event['budget'] ?? 0);
    $hasRevenue = $m['revenue'] > 0;
    $balance = $m['revenue'] - $tax['total_geral'];
    $partes = partesContaMista($tax, $m['spend']);   // contas em dólar e em real no mesmo evento

    $d = [
        'type' => $type, 'typeLabel' => $type === 'final' ? 'Relatório final' : 'Resultado parcial',
        'name' => $event['name'], 'accounts' => rAccountNames($db, $event),
        'eventDate' => rDate($event['date_event']), 'start' => $start, 'end' => $end,
        'period' => rDate($start) . ' a ' . rDate($end),
        'days' => count($daily), 'generated' => date('d/m/Y \à\s H:i'),
        'm' => $m, 'tax' => $tax, 'textoDolar' => textoContaDolar($tax), 'dolarFrase' => $ids ? frasesDolar(dolarValores($db, 'campaign_snapshots', "campaign_id IN ($ph) AND snapshot_date BETWEEN ? AND ?", $range)) : '', 'hasRevenue' => $hasRevenue, 'balance' => $balance,
        'budget' => $budget, 'spendAll' => $spendAll,
        'budgetPct' => $budget > 0 ? $spendAll / $budget * 100 : 0,
        'daily' => array_map(function ($r) { return ['date'=>$r['snapshot_date'], 'm'=>rDerived($r)]; }, $daily),
        'phases' => array_values($phases), 'campaignCount' => count($campaigns),
        'retorno' => quadroRetorno((float)$m['revenue'], (float)$m['spend'], $tax),
    ];

    // Funil e diagnóstico no mesmo período, só campanhas de vendas
    [$d['funil'], $d['diagnostico']] = evFunilEvento($db, (int)$event['id'], $start, $end);

    // Números principais: cada um é [rótulo, valor, explicação, cor]
    // quadro de investimento: em dólar só o gasto em anúncios; em real, anúncios e imposto separados
    $h = [$sem ? ['Valor gasto em anúncios', rMoney($tax['total_geral']), 'Tráfego pago', 'ink']
               : ['Investimento total', rMoney($tax['total_geral']), $partes ? 'Imposto ' . rMoney($tax['total']) . ' (só sobre o real)'
                   : 'Anúncios ' . rMoney($m['spend']) . ' + imposto ' . rMoney($tax['total']), 'ink']];
    if ($hasRevenue) {
        $h[] = ['Faturamento', rMoney($m['revenue']), 'Vendas atribuídas pela Meta às campanhas', 'revenue'];  // só entra com faturamento > 0
        $h[] = ['ROAS', rX($m['roas']), $sem ? 'Faturamento ÷ gasto em anúncios' : 'Faturamento ÷ gasto em anúncios, sem imposto', 'ink'];
        $h[] = [$balance >= 0 ? 'Saldo positivo' : 'Saldo negativo', rMoney($balance), 'Faturamento menos o investimento total', $balance >= 0 ? 'revenue' : 'alert'];
    } elseif ($m['leads'] > 0) {
        $h[] = ['Leads', rInt($m['leads']), 'Cadastros captados no período', 'ink'];
        $h[] = ['Custo por lead', rMoney($m['cpl']), 'Gasto em tráfego ÷ leads', 'ink'];
        $h[] = ['Cliques', rInt($m['clicks']), 'CTR de ' . rPct($m['ctr']), 'ink'];
    } else {
        $h[] = ['Impressões', rInt($m['impressions']), 'Vezes em que os anúncios apareceram', 'ink'];
        $h[] = ['Cliques', rInt($m['clicks']), 'CTR de ' . rPct($m['ctr']), 'ink'];
        $h[] = ['Custo por clique', rMoney($m['cpc']), 'Gasto em tráfego ÷ cliques', 'ink'];
    }
    if ($cartao > 0) {          // ROAS e saldo com e sem o imposto do cartão
        $h[0] = ['Valor gasto em anúncios + imposto', rMoney($tax['total_geral']),
            'Anúncios ' . rMoney($m['spend']) . ' + imposto ' . rMoney($tax['total'] + $cartao), 'ink'];
        if ($hasRevenue && $m['spend'] > 0) {
            $h[2][2] = 'Sem imposto. Com imposto: ' . rX($m['revenue'] / $tax['total_geral']);
            $h[3][2] = 'Com imposto. Sem imposto: ' . rMoney($m['revenue'] - $m['spend']);
        }
    }
    $d['headline'] = $h;

    $s = 'Entre ' . rDate($start) . ' e ' . rDate($end) . ', o evento investiu ' . rMoney($tax['total_geral']) . ($sem ? ' em tráfego' : ($partes
        ? ' (' . rMoney($partes['dolar']) . ' em dólar, sem imposto da Meta; ' . rMoney($partes['real']) . ' em real; e ' . rMoney($partes['imposto']) . ' de imposto da Meta sobre a parte em real)'
        : ' (' . rMoney($m['spend']) . ' em tráfego e ' . rMoney($tax['total']) . ' em impostos)'));
    if ($cartao > 0) $s = 'Entre ' . rDate($start) . ' e ' . rDate($end) . ', o evento gastou ' . rMoney($m['spend']) . ' em anúncios; com imposto, '
        . rMoney($tax['total_geral']) . ' (cartão ' . fmtPct($tax['pct']) . ': ' . rMoney($cartao) . ($tax['total'] > 0 ? '; Meta sobre a parte em real: ' . rMoney($tax['total']) : '') . ')';
    $got = [];
    if ($m['purchases'] > 0) $got[] = rInt($m['purchases']) . ($m['purchases'] == 1 ? ' compra' : ' compras') . ($hasRevenue ? ', somando ' . rMoney($m['revenue']) . ' em faturamento' : '');
    if ($m['leads'] > 0)     $got[] = rInt($m['leads']) . ($m['leads'] == 1 ? ' lead' : ' leads');
    $d['summary'] = $s . ($got ? ' e registrou ' . implode(' e ', $got) . '.' : ' e ainda não registrou compras nem leads.');

    $d['glossary'] = [
        [$sem ? 'Valor gasto em anúncios' : 'Investimento total', $sem ? 'Gasto em tráfego.' : ($partes ? 'Gasto em tráfego em dólar e em real, somado ao imposto da Meta (ISS, PIS e COFINS), que incide só sobre a parte em real.' : 'Gasto em tráfego somado aos impostos cobrados pela Meta (ISS, PIS e COFINS).')],
        ['Faturamento', 'Valor das compras que a Meta atribuiu às campanhas vinculadas. Pode diferir da bilheteria.'],
        ['ROAS', 'Quantos reais de faturamento voltaram para cada real gasto.' . ($sem ? '' : ' Aparece sem imposto e com imposto.')],
        ['ROI', 'Quanto sobrou sobre o gasto: (faturamento - gasto) ÷ gasto. Desconta só mídia' . ($sem ? '' : ' e imposto') . ', não outros custos do evento.'],
        ['Saldo', 'Faturamento menos o investimento total. Não inclui outras despesas do evento.'],
        ['Custo por compra / lead', 'Gasto em tráfego dividido pela quantidade de compras ou leads.'],
        ['Impressões e cliques', 'Quantas vezes os anúncios apareceram e quantas vezes foram clicados.'],
        ['CTR, CPC e CPM', 'Percentual de cliques, custo de cada clique e custo a cada mil impressões.'],
        ['Funil', 'Conta eventos, não pessoas. A faixa nunca alarga; o número escrito é o real. "Sem dado" é o que ainda não foi coletado.'],
    ];
    if ($cartao > 0) $d['glossary'][0] = ['Valor gasto em anúncios + imposto', 'Gasto em tráfego somado ao imposto do cartão (' . fmtPct($tax['pct'])
        . ' sobre a parte em dólar, informado pela agência; não é cobrança da Meta)' . ($tax['total'] > 0 ? ' e ao imposto da Meta sobre a parte em real' : '') . '.'];
    return $d;
}

/** Relatório financeiro (entradas e despesas do evento, todo o período). */
function eventFinancialData($db, array $event) {
    $ids = array_column($db->fetchAll("SELECT campaign_id FROM event_campaigns WHERE event_id=?", [$event['id']]), 'campaign_id');
    $spend = 0;
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $r = $db->fetch("SELECT SUM(spend) total FROM campaign_snapshots WHERE campaign_id IN ($ph)", $ids);
        $spend = (float)($r['total'] ?? 0);
    }
    $tax = calcMetaTaxParcial($spend, array_sum(gastoSemImpostoPorDia($db, $ids)),
        escopoTodoSemImposto($db, contasDoEvento($db, (int)$event['id'], $ids)));
    $semImp = semQuadroImposto($tax);
    $misto = !$semImp && $tax['isento'] > 0;
    $rows = $db->fetchAll(
        "SELECT efe.*, fc.name category_name FROM event_financial_entries efe
         LEFT JOIN financial_categories fc ON fc.id = efe.category_id
         WHERE efe.event_id=? ORDER BY efe.type, efe.entry_date DESC", [$event['id']]);
    $in = []; $out = [];
    if ($spend > 0) {
        $out[] = ['desc'=>'Meta Ads (tráfego)', 'cat'=>'Tráfego · automático', 'date'=>'Todo o período', 'amount'=>$spend];
        if (!$semImp) $out[] = ['desc'=>'Impostos Meta (ISS, PIS e COFINS)' . ($misto ? ' · só sobre as contas em real' : ''), 'cat'=>'Fiscal · automático', 'date'=>'Todo o período', 'amount'=>$tax['total']];
    }
    require_once __DIR__ . '/tx_events.php';
    $tiktok = tiktokEventSpend($db, (int)$event['id']);
    if ($tiktok > 0) $out[] = ['desc'=>'TikTok Ads', 'cat'=>'Tráfego · automático', 'date'=>'Todo o período', 'amount'=>$tiktok];
    foreach ($rows as $e) {
        $item = ['desc'=>$e['description'] ?: ($e['category_name'] ?: ($e['type'] === 'entrada' ? 'Entrada' : 'Despesa')),
                 'cat'=>$e['category_name'] ?: '—', 'date'=>$e['entry_date'] ? rDate($e['entry_date']) : '—', 'amount'=>(float)$e['amount']];
        if ($e['type'] === 'entrada') $in[] = $item; else $out[] = $item;
    }
    $ti = array_sum(array_column($in, 'amount')); $to = array_sum(array_column($out, 'amount'));
    $res = $ti - $to;

    $cats = [];
    foreach ($out as $o) { $k = $o['cat']; $cats[$k] = ($cats[$k] ?? 0) + $o['amount']; }
    arsort($cats);

    return [
        'name'=>$event['name'], 'accounts'=>rAccountNames($db, $event), 'eventDate'=>rDate($event['date_event']),
        'period'=>'Todo o período', 'generated'=>date('d/m/Y \à\s H:i'), 'typeLabel'=>'Relatório financeiro',
        'sem_imposto'=>$semImp, 'in'=>$in, 'out'=>$out, 'totalIn'=>$ti, 'totalOut'=>$to, 'result'=>$res, 'cats'=>$cats,
        'headline'=>[
            ['Entradas', rMoney($ti), count($in) . ' lançamento(s) de receita', $ti > 0 ? 'revenue' : 'ink'],
            ['Despesas', rMoney($to), count($out) . ' lançamento(s), incluindo Meta Ads', 'ink'],
            $in ? [$res >= 0 ? 'Lucro' : 'Prejuízo', rMoney($res), 'Entradas menos despesas', $res >= 0 ? 'revenue' : 'alert']
                : ['Resultado parcial', rMoney($res), 'Nenhuma entrada lançada ainda', 'ink'],
            ['Margem', $ti > 0 ? rPct($res / $ti * 100) : '—', 'Resultado ÷ entradas', 'ink'],
        ],
        'summary'=>$in ? 'O evento registra ' . rMoney($ti) . ' em entradas e ' . rMoney($to) . ' em despesas, com ' . ($res >= 0 ? 'lucro de ' : 'prejuízo de ') . rMoney(abs($res)) . '.'
                       : 'O evento registra ' . rMoney($to) . ' em despesas e nenhuma entrada lançada. O resultado abaixo ainda considera apenas os custos.',
        'glossary'=>[
            ['Entradas', 'Receitas lançadas manualmente na aba Financeiro do evento.'],
            ['Despesas', $semImp ? 'Lançamentos manuais somados ao gasto de Meta Ads, calculado automaticamente.' : 'Lançamentos manuais somados ao gasto de Meta Ads e aos impostos, calculados automaticamente.' . ($misto ? ' O imposto incide só sobre as contas pagas em real.' : '')],
            ['Resultado', 'Entradas menos despesas, considerando todo o período do evento.'],
            ['Margem', 'Parte das entradas que sobra como resultado.'],
        ],
    ];
}
