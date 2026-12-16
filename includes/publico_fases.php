<?php
// includes/publico_fases.php — público do evento separado por fase (vendas e captação).
// event_audience.tipo tem 20 caracteres: os códigos são 'age' (evento todo), 'v:age' e 'c:age'.

const PUBLICO_VENDAS   = ['OUTCOME_SALES', 'CONVERSIONS', 'PRODUCT_CATALOG_SALES'];
const PUBLICO_CAPTACAO = ['OUTCOME_LEADS', 'LEAD_GENERATION'];

/** Fase da campanha pelo objetivo: 'v', 'c' ou '' (alcance, engajamento etc.). */
function faseDoObjetivo(?string $objetivo): string {
    if (in_array($objetivo, PUBLICO_VENDAS, true)) return 'v';
    return in_array($objetivo, PUBLICO_CAPTACAO, true) ? 'c' : '';
}

/** prefixo => campanhas. As fases só entram quando o evento tem as duas. */
function publicoGrupos(array $campanhas): array {
    $grupos = ['' => array_column($campanhas, 'campaign_id')];
    $fases = [];
    foreach ($campanhas as $c) if ($f = faseDoObjetivo($c['objective'] ?? '')) $fases[$f][] = $c['campaign_id'];
    if (count($fases) === 2) foreach ($fases as $f => $ids) $grupos["$f:"] = $ids;
    return $grupos;
}

function publicoFiltro(array $ids): string {
    return json_encode([['field' => 'campaign.id', 'operator' => 'IN', 'value' => array_values($ids)]]);
}
