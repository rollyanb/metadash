<?php
// includes/meta_leads.php — uma regra só para contar lead em todas as coletas.

/**
 * 'lead' é o total da Meta (pixel e formulário juntos). Sem ele, vale o maior dos
 * detalhados: somar os três contaria o mesmo cadastro mais de uma vez.
 */
function metaLeads(array $acoes): int {
    $v = [];
    foreach ($acoes as $a) $v[$a['action_type'] ?? ''] = (int)($a['value'] ?? 0);
    if (isset($v['lead'])) return $v['lead'];
    return max($v['onsite_web_lead'] ?? 0, $v['offsite_conversion.fb_pixel_lead'] ?? 0);
}
