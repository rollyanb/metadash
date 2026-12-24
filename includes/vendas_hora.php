<?php
// includes/vendas_hora.php — as horas do "Vendas do dia", no formato que a tela espera em $v['hora']. Quem guarda é includes/vendas_hora_coleta.php.

/**
 * $linhas: as do total do dia e do dia anterior, já com o acesso e os filtros de vddDados() aplicados. Só entra hora de campanha que está nelas e só até
 * a quantidade do total: assim quem vê o quê se decide num lugar só, e linhas + sem_hora dão sempre o total, no dia e em cada evento.
 */
function vendasPorHora($db, string $dia, string $hoje, array $linhas): array {
    $ontem = date('Y-m-d', strtotime("$dia -1 day"));
    $camp = []; $semHora = [$dia => 0, $ontem => 0]; $temOntem = false; $contas = [];
    foreach ($linhas as $l) {
        $k = "{$l['campaign_id']}|{$l['account_id']}|{$l['dia']}";
        // campanha em dois eventos conta uma vez; a linha dela traz os dois nomes
        if (!isset($camp[$k])) { $camp[$k] = ['resta' => (int)$l['vendas'], 'eventos' => [], 'cambio' => 1.0]; $semHora[$l['dia']] += (int)$l['vendas']; }
        $camp[$k]['eventos'][$l['evento_id']] = $l['evento'];
        $contas[$l['account_id']] = true;
        if ($l['dia'] === $ontem) $temOntem = true;
    }
    $v = ['coletado' => false, 'lido' => null, 'horas' => array_fill(0, 24, 0), 'melhor' => null, 'linhas' => [], 'sem_hora' => $semHora[$dia], 'ate' => null];
    if (!$contas) return $v;
    try {
        if (!$db->fetchAll("SHOW TABLES LIKE 'ad_hourly_reads'")) return $v;   // nasce na primeira coleta
        $onde = 'WHERE snapshot_date IN (?,?) AND account_id IN (' . implode(',', array_fill(0, count($contas), '?')) . ')';
        $args = array_merge([$dia, $ontem], array_map('strval', array_keys($contas)));
        $lido = [];
        foreach ($db->fetchAll("SELECT account_id, snapshot_date, read_at FROM ad_hourly_reads $onde", $args) as $r) if ($r['snapshot_date'] === $dia) $lido[$r['account_id']] = $r['read_at'];
        if (!$lido) return $v;
        foreach ($db->fetchAll("SELECT campaign_id, account_id, snapshot_date, fx_rate FROM campaign_conversion_snapshots $onde", $args) as $c) {
            $k = "{$c['campaign_id']}|{$c['account_id']}|{$c['snapshot_date']}";
            if (isset($camp[$k]) && (float)$c['fx_rate'] > 0) $camp[$k]['cambio'] = (float)$c['fx_rate'];
        }
        $vendas = $db->fetchAll("SELECT snapshot_date, sale_hour, account_id, campaign_id, campaign_name, ad_name, purchases, revenue_original FROM ad_hourly_sales $onde ORDER BY sale_hour, ad_id", $args);
    } catch (Throwable $e) {
        error_log('vendas por hora: ' . $e->getMessage());   // o total do dia continua na tela
        return $v;
    }

    $horas = [$dia => $v['horas'], $ontem => $v['horas']]; $valores = $v['horas'];
    foreach ($vendas as $h) {
        $k = "{$h['campaign_id']}|{$h['account_id']}|{$h['snapshot_date']}"; $n = (int)$h['purchases']; $hora = (int)$h['sale_hour'];
        // a hora é lida logo depois do total: a venda que entrou entre os dois espera o total da próxima rodada
        if (!isset($camp[$k]) || ($camp[$k]['resta'] -= $n) < 0) continue;
        $horas[$h['snapshot_date']][$hora] += $n; $semHora[$h['snapshot_date']] -= $n;
        if ($h['snapshot_date'] !== $dia) continue;
        $valor = $h['revenue_original'] === null ? null : round((float)$h['revenue_original'] * $camp[$k]['cambio'], 2);
        $valores[$hora] += (float)$valor;
        $v['linhas'][] = ['hora' => $hora, 'evento' => implode(' + ', $camp[$k]['eventos']), 'campanha' => $h['campaign_name'], 'anuncio' => $h['ad_name'], 'vendas' => $n, 'valor' => $valor,
            'nova' => $dia === $hoje && $hora >= (int)substr($lido[$h['account_id']], 11, 2)];
    }
    usort($v['linhas'], function ($a, $b) { return [$b['hora'], $b['valor'], $a['anuncio']] <=> [$a['hora'], $a['valor'], $b['anuncio']]; });
    foreach ($horas[$dia] as $hora => $n) if ($n && (!$v['melhor'] || [$n, $valores[$hora]] > [$v['melhor']['vendas'], $valores[$v['melhor']['hora']]])) $v['melhor'] = ['hora' => $hora, 'vendas' => $n];
    $v['coletado'] = true; $v['lido'] = min($lido); $v['horas'] = $horas[$dia]; $v['sem_hora'] = $semHora[$dia];
    // só horas completas nos dois dias. Com venda ainda sem hora de um dos lados, a comparação poderia dar o contrário do que houve
    $h = (int)substr($v['lido'], 11, 2);
    if ($dia === $hoje && $h > 0 && $temOntem && !$semHora[$dia] && !$semHora[$ontem])
        $v['ate'] = ['hora' => $h, 'hoje' => array_sum(array_slice($horas[$dia], 0, $h)), 'ontem' => array_sum(array_slice($horas[$ontem], 0, $h))];
    return $v;
}
