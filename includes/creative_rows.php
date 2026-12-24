<?php
// includes/creative_rows.php — leitura e gravação dos números de criativos, comum às duas coletas (cron/ e api/sync_creatives.php).
require_once __DIR__ . '/fx.php';
require_once __DIR__ . '/meta_leads.php';

/**
 * Condição para ler as peças (FROM ad_creative_assets p). Cada coleta grava uma linha nova com o total desde o início do anúncio, então
 * as linhas da mesma peça não se somam: vale só a que vai até o dia mais novo.
 */
const PECA_MAIS_RECENTE = 'NOT EXISTS (SELECT 1 FROM ad_creative_assets q WHERE q.ad_id = p.ad_id AND q.asset_id = p.asset_id
    AND (q.date_end > p.date_end OR (q.date_end = p.date_end AND q.date_start < p.date_start)))';

/**
 * Gasto e faturamento da Meta em BRL, pela mesma cotação ($data é o dia dela). O ROAS sai dos valores
 * originais: é o mesmo nas duas moedas.
 */
function criativoEmReal($db, $accountId, float $gasto, float $receita, $data): array {
    $moeda = FX::moedaDaConta($db, $accountId);
    $r = ['spend' => $gasto, 'revenue' => $receita, 'spend_original' => $gasto, 'currency' => $moeda,
          'roas' => $gasto > 0 ? round($receita / $gasto, 2) : 0];
    if ($moeda !== 'BRL') {
        list($r['spend'], $taxa) = FX::paraBRL($db, $gasto, $moeda, $data);
        $r['revenue'] = round($receita * $taxa, 2);
    }
    return $r;
}

/** Resultados de uma linha de Insights; o faturamento ('receita') ainda na moeda da conta. */
function resultadosDoAnuncio(array $linha): array {
    $r = ['engagement' => 0, 'video_views' => 0, 'purchases' => 0, 'checkout' => 0, 'receita' => 0.0, 'leads' => metaLeads($linha['actions'] ?? [])];
    foreach ($linha['actions'] ?? [] as $a) {
        $v = intval($a['value']); $t = $a['action_type'];
        if (in_array($t, ['post_engagement', 'page_engagement'])) $r['engagement'] = max($r['engagement'], $v);
        if ($t === 'video_view') $r['video_views'] = $v;
        if ($t === 'offsite_conversion.fb_pixel_purchase') $r['purchases'] += $v;
        if (in_array($t, ['initiate_checkout', 'omni_initiated_checkout'])) $r['checkout'] += $v;
    }
    foreach ($linha['action_values'] ?? [] as $a) {
        if ($a['action_type'] === 'offsite_conversion.fb_pixel_purchase') $r['receita'] += floatval($a['value']);
    }
    return $r;
}

/** Grava o dia de um anúncio (linha de Insights com time_increment=1). Alcance e CTR fora da resposta mantêm o que já estava gravado. */
function gravarDiaDoAnuncio($db, $accountId, array $linha): void {
    $m = resultadosDoAnuncio($linha);
    $v = criativoEmReal($db, $accountId, floatval($linha['spend'] ?? 0), $m['receita'], $linha['date_start'] ?? null);
    $alcance = isset($linha['reach']) ? 'VALUES(reach)' : 'reach';
    $ctr = isset($linha['ctr']) ? 'VALUES(ctr)' : 'ctr';
    $db->execute(
        "INSERT INTO ad_creative_snapshots
            (ad_id,account_id,snapshot_date,spend_original,currency,impressions,reach,clicks,ctr,spend,engagement,video_views,leads,purchases,revenue,roas,checkout,synced_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
         ON DUPLICATE KEY UPDATE
            impressions=VALUES(impressions),reach={$alcance},clicks=VALUES(clicks),
            ctr={$ctr},spend=VALUES(spend),spend_original=VALUES(spend_original),currency=VALUES(currency),engagement=VALUES(engagement),
            video_views=VALUES(video_views),leads=VALUES(leads),purchases=VALUES(purchases),
            revenue=VALUES(revenue),roas=VALUES(roas),checkout=VALUES(checkout),synced_at=NOW()",
        [$linha['ad_id'], $accountId, $linha['date_start'], $v['spend_original'], $v['currency'],
         intval($linha['impressions'] ?? 0), intval($linha['reach'] ?? 0), intval($linha['clicks'] ?? 0), floatval($linha['ctr'] ?? 0), $v['spend'],
         $m['engagement'], $m['video_views'], $m['leads'], $m['purchases'], $v['revenue'], $v['roas'], $m['checkout']]);
}

/**
 * Grava as peças (imagens ou vídeos) de um anúncio. A Meta devolve o total do período inteiro. Cada peça traz asset_id, asset_name,
 * thumbnail_url e 'linha' (a linha de Insights). Devolve quantas gravou.
 */
function gravarPecasDoAnuncio($db, $adId, $accountId, $tipo, array $pecas, $inicio, $fim): int {
    foreach ($pecas as $p) {
        $l = $p['linha'];
        $m = resultadosDoAnuncio($l);
        $v = criativoEmReal($db, $accountId, floatval($l['spend'] ?? 0), $m['receita'], $fim);
        $db->execute(
            "INSERT INTO ad_creative_assets
                (ad_id,account_id,asset_id,asset_type,asset_name,thumbnail_url,spend_original,currency,date_start,date_end,
                 impressions,reach,clicks,spend,leads,purchases,revenue,cpl,cpa,roas)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                impressions=VALUES(impressions),reach=VALUES(reach),clicks=VALUES(clicks),
                spend=VALUES(spend),spend_original=VALUES(spend_original),currency=VALUES(currency),leads=VALUES(leads),purchases=VALUES(purchases),
                revenue=VALUES(revenue),cpl=VALUES(cpl),cpa=VALUES(cpa),roas=VALUES(roas),
                thumbnail_url=VALUES(thumbnail_url),synced_at=NOW()",
            [$adId, $accountId, $p['asset_id'], $tipo, $p['asset_name'], $p['thumbnail_url'], $v['spend_original'], $v['currency'], $inicio, $fim,
             intval($l['impressions'] ?? 0), intval($l['reach'] ?? 0), intval($l['clicks'] ?? 0), $v['spend'], $m['leads'], $m['purchases'], $v['revenue'],
             $m['leads'] > 0 ? round($v['spend'] / $m['leads'], 2) : 0, $m['purchases'] > 0 ? round($v['spend'] / $m['purchases'], 2) : 0, $v['roas']]);
    }
    return count($pecas);
}
