<?php
// includes/local_report_data.php — números do relatório mensal de um negócio local.
// Nada é estimado: sem dado, o campo fica null e a seção some do PDF.

date_default_timezone_set('America/Sao_Paulo');   // telas e tarefas do relatório no mesmo fuso

require_once __DIR__ . '/tax_accounts.php';

const LR_MESES = [1=>'janeiro','fevereiro','março','abril','maio','junho','julho','agosto','setembro','outubro','novembro','dezembro'];
const LR_CANAIS = ['whatsapp'=>'WhatsApp', 'direct'=>'Direct do Instagram', 'messenger'=>'Messenger', 'varios'=>'Vários canais'];

function lrMesValido($m): bool { return is_string($m) && (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])\z/', $m); }
function lrNomeMes(string $mes): string { return LR_MESES[(int)substr($mes, 5, 2)]; }
function lrMesAnterior(string $mes): string { return date('Y-m', strtotime($mes . '-01 -1 month')); }
function lrMesSeguinte(string $mes): string { return date('Y-m', strtotime($mes . '-01 +1 month')); }

/**
 * Último dia fechado do mês em andamento que foi coletado: ontem, limitado ao dia anterior à última coleta.
 * 0 = nenhum (dia 1, ou alguma conta ainda sem coleta no mês).
 */
function lrUltimoDiaFechado($db, array $contas, string $mes, string $hoje): int {
    $n = (int)substr($hoje, 8, 2) - 1;
    foreach ($contas as $c) {
        $r = $db->fetchAll('SELECT synced_at FROM local_month_reach WHERE account_id=? AND month=?', [$c, $mes]);
        $n = min($n, $r ? (int)substr($r[0]['synced_at'], 8, 2) - 1 : 0);
    }
    return max(0, $n);
}

/** $notas: fizemos, proximo, precisamos (texto, um item por linha) e vendas (número ou null). */
function lrDadosDoMes($db, array $contas, string $nome, string $mes, array $notas = [], ?string $hoje = null): array {
    $ant = lrMesAnterior($mes);
    $hoje = $hoje ?: date('Y-m-d');
    $parcial = $mes === substr($hoje, 0, 7);          // mês em andamento: compara dia 1 ao N nos dois meses
    $d = ['nome' => $nome, 'mes' => $mes, 'mes_nome' => lrNomeMes($mes), 'ano' => substr($mes, 0, 4),
          'mes_anterior' => lrNomeMes($ant), 'mes_seguinte' => lrNomeMes(lrMesSeguinte($mes)),
          'parcial' => $parcial, 'ate' => 0, 'ate_ant' => 0, 'sem_dado' => [], 'tem_dados' => false, 'completo' => false, 'cambio_ok' => true, 'conversas' => 0, 'conversas_ant' => null,
          'investido' => null, 'texto_dolar' => '', 'custo' => null, 'custo_ant' => null, 'gasto_conversa' => null, 'conversas_custo' => 0,
          'primeiras' => null, 'semanas' => [], 'canais' => [], 'canal_unico' => null, 'anuncios' => [], 'novas' => null,
          'alcance' => null, 'alcance_ant' => null, 'interacoes' => null, 'interacoes_ant' => null, 'seguidores' => null, 'video' => null,
          'vendas' => isset($notas['vendas']) && $notas['vendas'] !== '' ? (int)$notas['vendas'] : null];
    foreach (['fizemos', 'proximo', 'precisamos'] as $k)
        $d[$k] = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($notas[$k] ?? ''))), 'strlen'));
    if (!$contas) return $d;
    $ph = implode(',', array_fill(0, count($contas), '?'));

    $n = $parcial ? lrUltimoDiaFechado($db, $contas, $mes, $hoje) : 31;
    $fim = function ($m) use ($n) { return sprintf('%s-%02d', $m, min($n, (int)date('t', strtotime($m . '-01')))); };
    if ($parcial) {
        $d['ate'] = $n; $d['ate_ant'] = min($n, (int)date('t', strtotime($ant . '-01')));
        if ($n < 1) return $d;
    }

    $linhas = function ($m, $ate) use ($db, $contas, $ph) {
        return $db->fetchAll("SELECT d.*, a.name, a.piece_key, a.media, a.destination, a.conv_goal, a.thumb_url
            FROM local_ad_daily d LEFT JOIN local_ads a ON a.account_id=d.account_id AND a.ad_id=d.ad_id
            WHERE d.account_id IN ($ph) AND d.snapshot_date BETWEEN ? AND ?",
            array_merge($contas, [$m . '-01', $ate]));
    };
    $resumo = function (array $ls) {
        $r = ['spend'=>0.0, 'conv'=>0, 'primeiras'=>0, 'inter'=>0, 'gasto_conv'=>0.0, 'conv_custo'=>0, 'p25'=>0, 'p100'=>0, 'seg'=>0, 'seg_ok'=>true];
        foreach ($ls as $l) {
            $r['spend'] += $l['spend']; $r['conv'] += $l['conversations']; $r['primeiras'] += $l['first_replies'];
            $r['inter'] += $l['interactions']; $r['p25'] += $l['video_p25']; $r['p100'] += $l['video_p100'];
            if ($l['ig_follows'] === null) $r['seg_ok'] = false; else $r['seg'] += $l['ig_follows'];
            // custo por conversa: só o gasto e as conversas dos anúncios que chamam para conversar
            if (!empty($l['conv_goal'])) { $r['gasto_conv'] += $l['spend']; $r['conv_custo'] += $l['conversations']; }
        }
        return $r;
    };
    $atual = $linhas($mes, $fim($mes));
    if (!$atual) return $d;
    $antes = $linhas($ant, $fim($ant));
    // No parcial, "nada nos mesmos dias" é zero de verdade se o mês anterior tem histórico.
    $temAnt = $antes || ($parcial && $linhas($ant, date('Y-m-t', strtotime($ant . '-01'))));
    $a = $resumo($atual); $b = $temAnt ? $resumo($antes) : null;

    $d['tem_dados'] = true;
    $semCambio = function (array $ls) { foreach ($ls as $l) if (isset($l['fx_ok']) && !$l['fx_ok']) return true; return false; };
    $d['investido'] = round($a['spend'], 2);
    $d['conversas'] = $a['conv'];
    $d['conversas_ant'] = $b ? $b['conv'] : null;
    if ($a['conv_custo'] > 0) {
        $d['custo'] = round($a['gasto_conv'] / $a['conv_custo'], 2);
        $d['gasto_conversa'] = round($a['gasto_conv'], 2);
        $d['conversas_custo'] = $a['conv_custo'];
        if ($b && $b['conv_custo'] > 0) $d['custo_ant'] = round($b['gasto_conv'] / $b['conv_custo'], 2);
    }
    // Sem cotação real, nenhum valor em reais aparece como se fosse exato.
    if ($semCambio($antes)) $d['custo_ant'] = null;
    if ($semCambio($atual)) { $d['cambio_ok'] = false; $d['investido'] = $d['custo'] = $d['custo_ant'] = $d['gasto_conversa'] = null; }
    if ($d['investido'] > 0) {
        $isentas = contasSemImposto($db); $isento = 0;
        foreach ($atual as $l) if (in_array($l['account_id'], $isentas, true)) $isento += $l['spend'];
        if ($isento > 0) $d['texto_dolar'] = $isento >= $a['spend'] - 0.005 ? TEXTO_CONTA_DOLAR : TEXTO_CONTA_DOLAR_MISTO;
    }
    if ($a['primeiras'] > 0) $d['primeiras'] = $a['primeiras'];
    if ($a['inter'] > 0) { $d['interacoes'] = $a['inter']; $d['interacoes_ant'] = $b ? $b['inter'] : null; }
    if ($a['seg_ok'] && $a['seg'] > 0) $d['seguidores'] = $a['seg'];
    if ($a['p25'] > 0) $d['video'] = (int)min(100, round($a['p100'] / $a['p25'] * 100));

    if ($a['conv'] > 0) {
        $ultimo = (int)date('t', strtotime($mes . '-01'));
        $abrev = mb_substr($d['mes_nome'], 0, 3);
        foreach ([[1,7], [8,14], [15,21], [22,$ultimo]] as $f) {
            if ($f[0] > $n) break;
            $f[1] = min($f[1], $n);
            $soma = 0;
            foreach ($atual as $l) { $dia = (int)substr($l['snapshot_date'], 8, 2); if ($dia >= $f[0] && $dia <= $f[1]) $soma += $l['conversations']; }
            $d['semanas'][] = ["{$f[0]} a {$f[1]} $abrev", $soma];
        }
    }
    $canais = []; $pecas = [];
    foreach ($atual as $l) {
        if (!empty($l['destination']) && $l['conversations'] > 0) $canais[$l['destination']] = ($canais[$l['destination']] ?? 0) + $l['conversations'];
        $k = $l['piece_key'] ?: 'ad:' . $l['ad_id'];
        if (!isset($pecas[$k])) $pecas[$k] = ['conversas'=>0, 'gasto'=>0.0, 'cc'=>0, 'ads'=>[]];
        $pecas[$k]['conversas'] += $l['conversations'];
        if (!empty($l['conv_goal'])) { $pecas[$k]['gasto'] += $l['spend']; $pecas[$k]['cc'] += $l['conversations']; }
        $pecas[$k]['ads'][$l['ad_id']] = ['conv' => ($pecas[$k]['ads'][$l['ad_id']]['conv'] ?? 0) + $l['conversations'], 'l' => $l];
    }
    foreach (LR_CANAIS as $k => $rotulo) if (!empty($canais[$k])) $d['canais'][] = [$rotulo, $canais[$k]];
    if ($d['canais']) {
        $sobra = $a['conv'] - array_sum($canais);
        if ($sobra > 0) $d['canais'][] = ['Outros anúncios', $sobra];
        if (count($d['canais']) === 1) { $d['canal_unico'] = $d['canais'][0][0]; $d['canais'] = []; }
    }
    uasort($pecas, function ($x, $y) { return [$y['conversas'], $x['gasto']] <=> [$x['conversas'], $y['gasto']]; });
    foreach (array_slice($pecas, 0, 3) as $p) {
        if ($p['conversas'] < 1) break;
        $top = null; foreach ($p['ads'] as $ad) if (!$top || $ad['conv'] > $top['conv']) $top = $ad;
        $d['anuncios'][] = ['nome' => $top['l']['name'] ?: 'Anúncio', 'video' => $top['l']['media'] ? $top['l']['media'] === 'video' : null,
            'conversas' => $p['conversas'], 'custo' => $d['cambio_ok'] && $p['cc'] > 0 ? round($p['gasto'] / $p['cc'], 2) : null, 'thumb_url' => $top['l']['thumb_url'] ?: null];
    }

    // Peças novas: primeira entrega no mês e nenhum anúncio dela criado antes. Só com histórico anterior ao mês.
    if ($antes) {
        $primeiro = []; $aproximado = false;
        $inicio = $db->fetchAll("SELECT MIN(snapshot_date) m FROM local_ad_daily WHERE account_id IN ($ph)", $contas)[0]['m'];
        foreach ($db->fetchAll("SELECT a.piece_key k, MIN(d.snapshot_date) ini, MIN(a.created_date) criado, MAX(a.piece_approx) aprox FROM local_ad_daily d
            JOIN local_ads a ON a.account_id=d.account_id AND a.ad_id=d.ad_id
            WHERE d.account_id IN ($ph) AND d.impressions > 0 GROUP BY a.piece_key", $contas) as $r) {
            if (substr($r['ini'], 0, 7) === $mes && $r['ini'] <= $fim($mes) && (!$r['criado'] || $r['criado'] >= $inicio)) $primeiro[$r['k']] = $r['ini'];
            if (isset($primeiro[$r['k']]) && $r['aprox']) $aproximado = true;
        }
        if ($primeiro && !$aproximado) $d['novas'] = [count($primeiro), count(array_unique($primeiro))];
    }

    // Alcance: a consulta do período. Com mais de uma conta não se soma (a mesma pessoa contaria duas vezes).
    if ($parcial) {
        if (count($contas) === 1) {
            foreach (['alcance' => [$mes, $d['ate']], 'alcance_ant' => [$ant, $d['ate_ant']]] as $campo => $p) {
                try { $r = $db->fetchAll('SELECT reach FROM local_period_reach WHERE account_id=? AND month=? AND ate_dia=?', [$contas[0], $p[0], $p[1]]); }
                catch (Throwable $e) { $r = []; }
                if ($r && $r[0]['reach'] > 0) $d[$campo] = (int)$r[0]['reach'];
            }
        }
    } else {
        $fimMes = date('Y-m-t', strtotime($mes . '-01')) . ' 23:59:59';
        $feitas = 0;
        foreach ($contas as $c) {
            $r = $db->fetchAll('SELECT reach, synced_at FROM local_month_reach WHERE account_id=? AND month=?', [$c, $mes]);
            if ($r && $r[0]['synced_at'] > $fimMes) $feitas++;
        }
        $d['completo'] = $feitas === count($contas);
        if (count($contas) === 1) {
            foreach (['alcance' => $mes, 'alcance_ant' => $ant] as $campo => $m) {
                $r = $db->fetchAll('SELECT reach FROM local_month_reach WHERE account_id=? AND month=?', [$contas[0], $m]);
                if ($r && $r[0]['reach'] > 0) $d[$campo] = (int)$r[0]['reach'];
            }
        }
    }

    // O que não dá para mostrar, dito pelo nome.
    $mesmos = $parcial ? ' nos mesmos dias' : '';
    if ($d['conversas_ant'] === null) $d['sem_dado'][] = 'comparação com ' . $d['mes_anterior'];
    if (!$d['cambio_ok']) $d['sem_dado'][] = 'valores em reais';
    if ($d['alcance'] === null) $d['sem_dado'][] = count($contas) > 1 ? 'alcance (mais de uma conta)' : 'alcance';
    elseif ($d['alcance_ant'] === null) $d['sem_dado'][] = 'alcance de ' . $d['mes_anterior'] . $mesmos;
    if (!$a['seg_ok']) $d['sem_dado'][] = 'seguidores vindos dos anúncios';
    return $d;
}
