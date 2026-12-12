<?php
// Funil de conversão: coleta das duas primeiras etapas e totais das seis.

/** Etapa => coluna nas tabelas de conversão, na ordem do funil. */
const FUNIL_ETAPAS = [
    'cliques'  => 'link_clicks',
    'pagina'   => 'landing_views',
    'conteudo' => 'views',
    'carrinho' => 'add_to_cart',
    'checkout' => 'checkout',
    'compras'  => 'purchases',
];

/** Objetivos da Meta que contam como campanha de vendas (os antigos inclusive). */
const FUNIL_VENDAS = "'OUTCOME_SALES','CONVERSIONS','PRODUCT_CATALOG_SALES'";

/** A migração já rodou nas duas tabelas? */
function funilTemColunas($db): bool {
    try {
        foreach (['conversion_snapshots', 'campaign_conversion_snapshots'] as $t)
            $db->fetchAll("SELECT link_clicks, landing_views FROM $t LIMIT 1");
        return true;
    } catch (Throwable $e) { return false; }
}

/**
 * Grava clique no link e visualização da página de um dia já salvo.
 * $dia é a linha da Graph API; $chave é account_id (conta) ou campaign_id (campanha).
 */
function funilGravar($db, bool $porCampanha, string $chave, array $dia): void {
    $t = ['link_click' => 0, 'landing_page_view' => 0];
    foreach ($dia['actions'] ?? [] as $a) {
        $tipo = $a['action_type'] ?? '';
        if (isset($t[$tipo])) $t[$tipo] += (int)($a['value'] ?? 0);
    }
    $tabela = $porCampanha ? 'campaign_conversion_snapshots' : 'conversion_snapshots';
    $coluna = $porCampanha ? 'campaign_id' : 'account_id';
    $db->execute("UPDATE $tabela SET link_clicks=?, landing_views=? WHERE $coluna=? AND snapshot_date=?",
        [$t['link_click'], $t['landing_page_view'], $chave, $dia['date_start']]);
}

/** Contas que entram no funil do total: as permitidas ($permitidas null = admin, todas), sem as inativas. */
function funilContas($db, ?array $permitidas): array {
    $ids = array_column($db->fetchAll("SELECT account_id FROM ad_accounts WHERE status != 'inactive'"), 'account_id');
    return $permitidas === null ? $ids : array_values(array_intersect($ids, $permitidas));
}

/**
 * Totais do funil no intervalo (datas AAAA-MM-DD, inclusive).
 * $filtro: ['contas' => [ids permitidos ou um só]] ou ['evento' => id] (campanhas de vendas ligadas ao evento).
 * Devolve etapa => int, ou null quando não há dado. Nas etapas novas, um único dia
 * não coletado no intervalo deixa o total null: soma pela metade seria número errado.
 */
function funilTotais($db, string $de, string $ate, array $filtro): array {
    $vazio = array_fill_keys(array_keys(FUNIL_ETAPAS), null);
    $params = [$de, $ate];
    if (isset($filtro['evento'])) {
        $tabela = 'campaign_conversion_snapshots';
        // só campanhas de vendas: alcance e engajamento trazem cliques que não viram carrinho
        $onde = "campaign_id IN (SELECT campaign_id FROM event_campaigns WHERE event_id = ? AND objective IN (" . FUNIL_VENDAS . "))";
        $params[] = (int)$filtro['evento'];
    } else {
        $contas = array_values($filtro['contas'] ?? []);
        if (!$contas) return $vazio;                     // sem conta permitida não vira "todas"
        $tabela = 'conversion_snapshots';
        $onde = 'account_id IN (' . implode(',', array_fill(0, count($contas), '?')) . ')';
        $params = array_merge($params, $contas);
    }
    $novas = funilTemColunas($db);
    $campos = ['COUNT(*) AS linhas'];
    foreach (FUNIL_ETAPAS as $etapa => $col) {
        if (!$novas && ($etapa === 'cliques' || $etapa === 'pagina')) continue;
        $campos[] = "SUM($col) AS $etapa";
        $campos[] = "COUNT($col) AS n_$etapa";
    }
    $r = $db->fetch('SELECT ' . implode(', ', $campos) . " FROM $tabela WHERE snapshot_date BETWEEN ? AND ? AND $onde", $params);
    $out = $vazio;
    if (!$r || !(int)$r['linhas']) return $out;
    foreach (array_keys(FUNIL_ETAPAS) as $etapa)
        if (isset($r["n_$etapa"]) && (int)$r["n_$etapa"] === (int)$r['linhas']) $out[$etapa] = (int)$r[$etapa];
    return $out;
}
