<?php
require_once __DIR__ . '/config/database.php';

$token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
if (!$token) showError('Link inválido', 'Este link não contém um token de acesso.');

$db = Database::getInstance();

function showError($title, $msg) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>' . htmlspecialchars($title) . ' — MetaDash</title>
    <style>*{box-sizing:border-box;margin:0;padding:0}body{font-family:Lato,system-ui,sans-serif;background:#FAF6EF;color:#172033;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px}.box{text-align:center;max-width:400px;background:#fff;border:1px solid #E9E2D5;border-top:4px solid #16285C;border-radius:18px;padding:34px 28px}.ttl{font-size:21px;font-weight:700;margin-bottom:10px}.msg{color:#667085;font-size:14px;line-height:1.7}</style>
    </head><body><div class="box"><div class="ttl">' . htmlspecialchars($title) . '</div><div class="msg">' . htmlspecialchars($msg) . '</div></div></body></html>';
    exit;
}

$tokenRow = $db->fetch("SELECT t.*, a.account_name, e.name AS event_name, e.account_id AS event_account,
                               e.date_campaign_start, e.date_event
                        FROM report_tokens t
                        LEFT JOIN ad_accounts a ON a.account_id = t.account_id
                        LEFT JOIN events e ON e.id = t.event_id
                        WHERE t.token=? AND t.active=1", [$token]);
if (!$tokenRow) showError('Link inválido ou expirado', 'Este link não existe ou foi desativado. Solicite um novo link ao administrador.');

// Token de EVENTO: soma só as campanhas vinculadas. Token de CONTA: comportamento antigo.
$isEventReport = !empty($tokenRow['event_id']);
$eventCampaignIds = [];
if ($isEventReport) {
    $accountId   = $tokenRow['event_account'];
    $accountName = $tokenRow['event_name'] ?: 'Evento';
    // evento pode rodar em mais de uma conta — o escopo real vem das campanhas
    try {
        $evAccs = array_column($db->fetchAll("SELECT account_id FROM event_accounts WHERE event_id=?",
            [$tokenRow['event_id']]), 'account_id');
        if ($evAccs) $accountId = $evAccs[0];
    } catch (Exception $e) {}
    $eventCampaignIds = array_column(
        $db->fetchAll("SELECT campaign_id FROM event_campaigns WHERE event_id=?", [$tokenRow['event_id']]), 'campaign_id');
    if (empty($eventCampaignIds)) {
        showError('Relatório sem campanhas', 'Este evento ainda não tem campanhas vinculadas. Fale com o responsável.');
    }
} else {
    $accountId   = $tokenRow['account_id'];
    $accountName = $tokenRow['account_name'] ?? $accountId;
}

// Período
// Relatório de evento: períodos relativos ao evento, com "todo o período" (a campanha inteira).
// Relatório de conta: mantém os períodos antigos em dias.
$eventStart = $isEventReport && !empty($tokenRow['date_campaign_start'])
    ? $tokenRow['date_campaign_start'] : null;

if ($isEventReport) {
    $periodOptions = [
        'hoje'  => 'Hoje', 'ontem' => 'Ontem', '3' => 'Últimos 3d',
        '7'     => 'Últimos 7d', '15' => 'Últimos 15d', 'tudo' => 'Todo o período',
    ];
    $periodKey = (string)($_GET['period'] ?? 'tudo');
    if (!isset($periodOptions[$periodKey])) $periodKey = 'tudo';

    switch ($periodKey) {
        case 'hoje':
            $dateStart = $dateEnd = date('Y-m-d');
            break;
        case 'ontem':
            $dateStart = $dateEnd = date('Y-m-d', strtotime('-1 day'));
            break;
        case 'tudo':
            $dateEnd   = date('Y-m-d');
            $dateStart = $eventStart ?: date('Y-m-d', strtotime('-90 days'));
            break;
        default: // 3, 7, 15
            $dias      = (int)$periodKey;
            $dateEnd   = date('Y-m-d');
            $dateStart = date('Y-m-d', strtotime('-' . ($dias - 1) . ' days'));
            // nunca antes do início da campanha
            if ($eventStart && $dateStart < $eventStart) $dateStart = $eventStart;
    }
    $period = max(1, (int)ceil((strtotime($dateEnd) - strtotime($dateStart)) / 86400) + 1);
} else {
    $period    = intval($_GET['period'] ?? 30);
    if (!in_array($period, [3,7,14,30,60,90])) $period = 30;
    $periodKey = (string)$period;
    $dateEnd   = date('Y-m-d');
    $dateStart = date('Y-m-d', strtotime('-' . ($period - 1) . ' days'));   // conta hoje: "7 dias" são 7
}
// Período anterior para comparativo
require_once __DIR__ . '/includes/periodo.php';
list($prevStart, $prevEnd) = periodoAnterior($dateStart, $dateEnd);
// "Todo o período" não tem período anterior para comparar
$showCompare = !($isEventReport && $periodKey === 'tudo');
if ($isEventReport && $eventStart && $prevStart < $eventStart) $showCompare = $showCompare && $prevEnd >= $eventStart;

// Fonte dos números: por evento usa campaign_conversion_snapshots (só as campanhas
// vinculadas); por conta mantém conversion_snapshots.
$convTable = $isEventReport ? 'campaign_conversion_snapshots' : 'conversion_snapshots';
$campPh    = $isEventReport ? implode(',', array_fill(0, count($eventCampaignIds), '?')) : '';
$scopeSql  = $isEventReport ? "campaign_id IN ($campPh)" : "account_id=?";
$scopeArgs = $isEventReport ? $eventCampaignIds : [$accountId];

// ── DADOS ATUAIS ─────────────────────────────────────────────
$totals = $db->fetch("
    SELECT SUM(views) AS views, SUM(add_to_cart) AS add_to_cart,
           SUM(checkout) AS checkout, SUM(purchases) AS purchases,
           SUM(leads) AS leads, SUM(revenue) AS revenue, SUM(spend) AS spend
    FROM {$convTable} WHERE {$scopeSql} AND snapshot_date BETWEEN ? AND ?
", array_merge($scopeArgs, [$dateStart, $dateEnd]));

$reach = $db->fetch("
    SELECT SUM(impressions) AS impressions, SUM(clicks) AS clicks, "
    . ($isEventReport ? "0" : "SUM(reach)") . " AS reach
    FROM " . ($isEventReport ? 'campaign_snapshots' : 'spend_snapshots') . "
    WHERE {$scopeSql} AND snapshot_date BETWEEN ? AND ?
", array_merge($scopeArgs, [$dateStart, $dateEnd]));

// Se conversion_snapshots vazio, usa ad_creative_snapshots como fallback para KPIs
$hasTotals = ($totals['spend'] ?? 0) > 0 || ($totals['leads'] ?? 0) > 0 || ($totals['purchases'] ?? 0) > 0;
// Só no relatório de CONTA: no de evento isso somaria anúncios de fora do evento.
if (!$hasTotals && !$isEventReport) {
    $totals = $db->fetch("
        SELECT SUM(spend) AS spend, SUM(revenue) AS revenue,
               SUM(purchases) AS purchases, SUM(leads) AS leads,
               0 AS views, 0 AS add_to_cart, 0 AS checkout
        FROM ad_creative_snapshots
        WHERE account_id=? AND snapshot_date BETWEEN ? AND ?
    ", [$accountId, $dateStart, $dateEnd]);
    $usingCreativeAsSource = true;
} else {
    $usingCreativeAsSource = false;
}

// effectiveDateStart = mesmo dateStart (sem ajuste extra agora que a fonte é unificada)
$effectiveDateStart = $dateStart;

// ── DADOS PERÍODO ANTERIOR ────────────────────────────────────
$prevTotals = $db->fetch("
    SELECT SUM(purchases) AS purchases, SUM(revenue) AS revenue,
           SUM(spend) AS spend, SUM(leads) AS leads
    FROM {$convTable} WHERE {$scopeSql} AND snapshot_date BETWEEN ? AND ?
", array_merge($scopeArgs, [$prevStart, $prevEnd]));

$prevReach = $db->fetch("
    SELECT SUM(impressions) AS impressions, SUM(clicks) AS clicks
    FROM " . ($isEventReport ? 'campaign_snapshots' : 'spend_snapshots') . "
    WHERE {$scopeSql} AND snapshot_date BETWEEN ? AND ?
", array_merge($scopeArgs, [$prevStart, $prevEnd]));

// ── DADOS DIÁRIOS ─────────────────────────────────────────────
if ($isEventReport) {
    $daily = $db->fetchAll("
        SELECT c.snapshot_date,
               SUM(c.purchases) purchases, SUM(c.revenue) revenue, SUM(c.spend) spend,
               SUM(c.leads) leads, SUM(c.views) views, SUM(c.add_to_cart) add_to_cart,
               SUM(c.checkout) checkout,
               COALESCE(SUM(k.impressions),0) AS impressions,
               COALESCE(SUM(k.clicks),0)      AS clicks,
               0 AS reach
        FROM campaign_conversion_snapshots c
        LEFT JOIN campaign_snapshots k ON k.campaign_id=c.campaign_id AND k.snapshot_date=c.snapshot_date
        WHERE c.campaign_id IN ($campPh) AND c.snapshot_date BETWEEN ? AND ?
        GROUP BY c.snapshot_date ORDER BY c.snapshot_date ASC
    ", array_merge($eventCampaignIds, [$dateStart, $dateEnd]));
} else {
$daily = $db->fetchAll("
    SELECT c.snapshot_date, c.purchases, c.revenue, c.spend, c.leads,
           c.views, c.add_to_cart, c.checkout,
           COALESCE(s.impressions,0) AS impressions,
           COALESCE(s.clicks,0)      AS clicks,
           COALESCE(s.reach,0)       AS reach
    FROM conversion_snapshots c
    LEFT JOIN spend_snapshots s ON s.account_id=c.account_id AND s.snapshot_date=c.snapshot_date
    WHERE c.account_id=? AND c.snapshot_date BETWEEN ? AND ?
    ORDER BY c.snapshot_date ASC
", [$accountId, $dateStart, $dateEnd]);
}

// ── CRIATIVOS ─────────────────────────────────────────────────
$creatives = $db->fetchAll("
    SELECT ac.ad_id, ac.ad_name, ac.is_dynamic, ac.campaign_id,
           ac.image_url, ac.thumbnail_url,
           COALESCE(SUM(s.impressions), 0) AS impressions,
           COALESCE(SUM(s.clicks),      0) AS clicks,
           COALESCE(SUM(s.spend),       0) AS spend,
           COALESCE(SUM(s.purchases),   0) AS purchases,
           COALESCE(SUM(s.leads),       0) AS leads,
           COALESCE(SUM(s.revenue),     0) AS revenue,
           CASE WHEN COALESCE(SUM(s.impressions),0)>0
                THEN ROUND(COALESCE(SUM(s.clicks),0)/COALESCE(SUM(s.impressions),0)*100,2)
                ELSE 0 END AS ctr,
           CASE WHEN COALESCE(SUM(s.spend),0)>0
                THEN ROUND(COALESCE(SUM(s.revenue),0)/COALESCE(SUM(s.spend),0),2)
                ELSE 0 END AS roas,
           CASE WHEN COALESCE(SUM(s.purchases),0)>0
                THEN ROUND(COALESCE(SUM(s.spend),0)/COALESCE(SUM(s.purchases),0),2)
                ELSE 0 END AS cpa
    FROM ad_creatives ac
    INNER JOIN ad_creative_snapshots s ON s.ad_id=ac.ad_id
                                       AND s.account_id=ac.account_id
                                       AND s.snapshot_date BETWEEN ? AND ?
    WHERE " . ($isEventReport ? "ac.campaign_id IN ($campPh)" : "ac.account_id=?") . "
    GROUP BY ac.ad_id
    HAVING (SUM(s.purchases)>0 OR SUM(s.leads)>0 OR SUM(s.spend)>0)
    ORDER BY SUM(s.purchases) DESC, SUM(s.leads) DESC, roas DESC, SUM(s.spend) DESC
    LIMIT " . ($isEventReport ? 60 : 10) . "
", array_merge([$dateStart, $dateEnd], $isEventReport ? $eventCampaignIds : [$accountId]));

// ── ASSETS dos criativos dinâmicos (para o modal do relatório) ──
$assetsByAd = [];
$dynAdIds = [];
foreach ($creatives as $cr) { if (!empty($cr['is_dynamic'])) $dynAdIds[] = $cr['ad_id']; }
if ($dynAdIds) {
    require_once __DIR__ . '/includes/creative_rows.php';
    $aph = implode(',', array_fill(0, count($dynAdIds), '?'));
    $rowsA = $db->fetchAll("
        SELECT ad_id, asset_type, asset_name, MAX(thumbnail_url) thumbnail_url,
               SUM(impressions) impressions, SUM(clicks) clicks, SUM(spend) spend,
               SUM(purchases) purchases, SUM(leads) leads, SUM(revenue) revenue
        FROM ad_creative_assets p
        WHERE ad_id IN ($aph) AND date_start <= ? AND date_end >= ? AND " . PECA_MAIS_RECENTE . "
        GROUP BY ad_id, asset_type, asset_name
        ORDER BY SUM(purchases) DESC, SUM(leads) DESC, SUM(impressions) DESC",
        array_merge($dynAdIds, [$dateEnd, $dateStart]));
    foreach ($rowsA as $ra) {
        if (count($assetsByAd[$ra['ad_id']] ?? []) >= 8) continue;
        $sp = (float)$ra['spend'];
        $assetsByAd[$ra['ad_id']][] = [
            'name'  => $ra['asset_name'] ?: ($ra['asset_type'] === 'video' ? 'Vídeo' : 'Imagem'),
            'type'  => $ra['asset_type'],
            'thumb' => $ra['thumbnail_url'],
            'impr'  => (int)$ra['impressions'],
            'spend' => $sp,
            'purch' => (int)$ra['purchases'],
            'leads' => (int)$ra['leads'],
            'roas'  => $sp > 0 ? round($ra['revenue'] / $sp, 2) : 0,
            'cpa'   => $ra['purchases'] > 0 ? round($sp / $ra['purchases'], 2) : 0,
        ];
    }
}

// ── MÉTRICAS DERIVADAS ────────────────────────────────────────
$spend       = floatval($totals['spend']       ?? 0);
$revenue     = floatval($totals['revenue']     ?? 0);
$purchases   = intval($totals['purchases']     ?? 0);
$leads       = intval($totals['leads']         ?? 0);
$views       = intval($totals['views']         ?? 0);
$addToCart   = intval($totals['add_to_cart']   ?? 0);
$checkout    = intval($totals['checkout']      ?? 0);
$impressions = intval($reach['impressions']    ?? 0);
$clicks      = intval($reach['clicks']         ?? 0);
$reachCount  = intval($reach['reach']          ?? 0);

$roas  = $spend > 0 ? round($revenue / $spend, 2) : 0;
$roi   = $spend > 0 ? round(($revenue - $spend) / $spend * 100, 1) : 0;
$cpa   = $purchases > 0 ? round($spend / $purchases, 2) : 0;
$cpl   = $leads > 0 ? round($spend / $leads, 2) : 0;
$ctr   = $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0;
$cpm   = $impressions > 0 ? round($spend / $impressions * 1000, 2) : 0;
$freq  = $reachCount > 0 ? round($impressions / $reachCount, 1) : 0;

// TikTok vinculado ao evento (sem imposto, só BRL). CTR e CPM acima continuam só da Meta.
$tiktok = 0.0;
if ($isEventReport) {
    require_once __DIR__ . '/includes/tx_events.php';
    $eventId = (int)$tokenRow['event_id'];
    $todo    = $periodKey === 'tudo';
    $ttDias  = tiktokEventDaily($db, $eventId, $todo ? null : $dateStart, $todo ? null : $dateEnd);
    $tiktok  = round(array_sum($ttDias), 2);
    if ($tiktok > 0) {
        $spend += $tiktok;
        $roas = round($revenue / $spend, 2);
        $roi  = round(($revenue - $spend) / $spend * 100, 1);
        $cpa  = $purchases > 0 ? round($spend / $purchases, 2) : 0;
        $cpl  = $leads > 0 ? round($spend / $leads, 2) : 0;
        $daily = tiktokMergeDaily($daily, $ttDias);
    }
    if ($showCompare) {
        $prevTt = array_sum(tiktokEventDaily($db, $eventId, $prevStart, $prevEnd));
        if ($prevTt > 0) $prevTotals['spend'] = floatval($prevTotals['spend'] ?? 0) + $prevTt;
    }
}

// Taxas de funil
$rateViewsToCart     = $views > 0 && $addToCart > 0 ? round($addToCart / $views * 100, 1) : 0;
$rateViewsToCheckout = $views > 0 && $checkout > 0  ? round($checkout  / $views * 100, 1) : 0;
$rateViewsToPurchase = $views > 0 && $purchases > 0 ? round($purchases / $views * 100, 1) : 0;
$rateCartToCheckout  = $addToCart > 0 && $checkout > 0  ? round($checkout  / $addToCart * 100, 1) : 0;
$rateCheckoutToPurch = $checkout > 0 && $purchases > 0  ? round($purchases / $checkout * 100, 1) : 0;

// Melhor dia
$bestDay = null;
foreach ($daily as $d) {
    if (!$bestDay || floatval($d['revenue']) > floatval($bestDay['revenue'])) $bestDay = $d;
}

// Comparativo vs período anterior
function pctChange($curr, $prev) {
    if (!$prev || $prev == 0) return null;
    return round(($curr - $prev) / $prev * 100, 1);
}
$cmpRevenue  = pctChange($revenue,    floatval($prevTotals['revenue']  ?? 0));
$cmpSpend    = pctChange($spend,      floatval($prevTotals['spend']    ?? 0));
$cmpPurch    = pctChange($purchases,  intval($prevTotals['purchases']  ?? 0));
$cmpLeads    = pctChange($leads,      intval($prevTotals['leads']      ?? 0));
$cmpImpr     = pctChange($impressions,intval($prevReach['impressions'] ?? 0));
$cmpClicks   = pctChange($clicks,     intval($prevReach['clicks']      ?? 0));
$prevRoas    = floatval($prevTotals['spend'] ?? 0) > 0
    ? round(floatval($prevTotals['revenue'] ?? 0) / floatval($prevTotals['spend']), 2) : 0;
$cmpRoas     = pctChange($roas, $prevRoas);

// Nome da campanha de cada criativo (nomes de anúncio se repetem entre campanhas)
$campNames = [];
$ids = array_values(array_unique(array_filter(array_column($creatives, 'ad_id'))));
if ($ids) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    foreach ($db->fetchAll("SELECT ac.ad_id, MAX(c.campaign_name) AS nome FROM ad_creatives ac
        JOIN campaign_conversion_snapshots c ON c.campaign_id = ac.campaign_id
        WHERE ac.ad_id IN ($ph) GROUP BY ac.ad_id", $ids) as $r) $campNames[$r['ad_id']] = $r['nome'];
}
foreach ($creatives as &$cr) $cr['campaign_name'] = $campNames[$cr['ad_id']] ?? '';
unset($cr);

// Horário da última sincronização dos dados deste relatório (não o horário da visita)
$syncedAt = $db->fetch("SELECT MAX(synced_at) AS t FROM {$convTable} WHERE {$scopeSql}", $scopeArgs)['t'] ?? null;

require_once __DIR__ . '/includes/client_report.php';
// Contas pagas em dólar: a parte delas não leva o imposto da Meta.
require_once __DIR__ . '/includes/tax_accounts.php';
try {
    $dolarFrase = frasesDolar($usingCreativeAsSource
        ? dolarValores($db, 'ad_creative_snapshots', 'account_id=? AND snapshot_date BETWEEN ? AND ?', [$accountId, $dateStart, $dateEnd])
        : dolarValores($db, $convTable, "{$scopeSql} AND snapshot_date BETWEEN ? AND ?", array_merge($scopeArgs, [$dateStart, $dateEnd])));
    $escopoIsento = escopoTodoSemImposto($db, $isEventReport ? contasDoEvento($db, (int)$tokenRow['event_id'], $eventCampaignIds) : [$accountId]);
} catch (PDOException $e) {
    showError('Relatório indisponível', 'Não foi possível calcular os valores agora. Tente novamente em alguns minutos.');
}
$isentoDias = [];
if ($isEventReport) {
    $isentoDias = gastoSemImpostoPorDia($db, $eventCampaignIds, $dateStart, $dateEnd, $convTable);
} elseif (in_array($accountId, contasSemImposto($db), true)) {
    foreach ($daily as $d) $isentoDias[$d['snapshot_date']] = (float)$d['spend'];
}
$isento = $isEventReport ? array_sum($isentoDias) : (in_array($accountId, contasSemImposto($db), true) ? $spend : 0);
foreach ($daily as &$d) $d['isento'] = $isentoDias[$d['snapshot_date']] ?? 0;
unset($d);
$extras = null;
if ($isEventReport) {
    $extras = crEventoExtras($db, (int)$tokenRow['event_id'], $eventCampaignIds, $dateStart, $dateEnd, $periodKey === 'tudo');
    if ($extras['sem_entrega']) $impressions = $clicks = $ctr = $cpm = 0;
    elseif ($impressions > 0) $cpm = round($extras['gasto_entrega'] / $impressions * 1000, 2);
}
$data = clientReportData([
    'evento' => $extras,
    'dolar_frase' => $dolarFrase,
    'pct_cartao' => $isEventReport ? pctSalvo($db, 'pct_dolar_evento_' . (int)$tokenRow['event_id']) : 0,
    'name' => $accountName, 'eventDate' => $isEventReport ? ($tokenRow['date_event'] ?? null) : null,
    'dateStart' => $dateStart, 'dateEnd' => $dateEnd, 'all' => $isEventReport && $periodKey === 'tudo', 'syncedAt' => $syncedAt,
    'spend' => $spend, 'revenue' => $revenue, 'purchases' => $purchases, 'leads' => $leads, 'views' => $views,
    'addToCart' => $addToCart, 'checkout' => $checkout, 'impressions' => $impressions, 'clicks' => $clicks, 'reachCount' => $reachCount,
    'roas' => $roas, 'roi' => $roi, 'cpa' => $cpa, 'cpl' => $cpl, 'ctr' => $ctr, 'cpm' => $cpm, 'freq' => $freq,
    'show' => $showCompare, 'cmp' => ['revenue' => $cmpRevenue, 'spend' => $cmpSpend, 'impressions' => $cmpImpr],
    'daily' => $daily, 'tiktok' => $tiktok, 'isento' => $isento, 'escopo_isento' => $escopoIsento, 'creatives' => $creatives, 'assets' => $assetsByAd,
]);

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

if (($_GET['format'] ?? '') === 'pdf') {
    $pdf = renderClientReportPdf($data);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="relatorio-' . rSlug($accountName) . '-' . date('Y-m-d') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$link = function ($p, $extra = []) use ($token) { return '?' . http_build_query(['token' => $token, 'period' => $p] + $extra); };
$opts = $isEventReport ? $periodOptions : [3 => '3 dias', 7 => '7 dias', 14 => '14 dias', 30 => '30 dias', 60 => '60 dias', 90 => '90 dias'];
$periods = [];
foreach ($opts as $k => $label) $periods[] = [$label, $link($k), (string)$k === (string)$periodKey];
header('Content-Type: text/html; charset=utf-8');
echo renderClientReportHtml($data, $periods, $periodKey, $link($periodKey, ['format' => 'pdf']));
