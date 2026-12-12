<?php
// includes/local_periodo.php — o período escolhido nas telas de negócios locais e no PDF, e o anterior equivalente.

/** Meses para trás que a Meta ainda responde nos totais (alcance sem quebra incluído). Documentação, não testado. */
const LR_META_MESES = 37;

function lrData($s): ?string {
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return $s;
}
function lrDia(string $data, int $n): string { return date('Y-m-d', strtotime("$data " . ($n >= 0 ? "+$n" : $n) . ' days')); }
function lrBr(string $data): string { return date('d/m/Y', strtotime($data)); }

/**
 * $q: p = mes (m=AAAA-MM) | ano (a=AAAA) | datas (de, ate) | 1 | 7 | 30. Inválido = mês atual.
 * O fim nunca passa de ontem (dia fechado); período que ainda não acabou é "parcial". 'vazio' = nenhum dia fechado.
 */
function lrPeriodo(array $q, ?string $hoje = null): array {
    $hoje = $hoje ?: date('Y-m-d');
    $ontem = lrDia($hoje, -1);
    $p = (string)($q['p'] ?? 'mes');
    $r = null;
    if (in_array($p, ['1', '7', '30'], true)) {
        $n = (int)$p;
        $r = ['tipo' => $p, 'de' => lrDia($ontem, 1 - $n), 'fim' => $ontem, 'ant_de' => lrDia($ontem, 1 - 2 * $n), 'ant_ate' => lrDia($ontem, -$n),
              'rotulo' => $n === 1 ? 'Último dia' : "Últimos $n dias", 'query' => ['p' => $p]];
    } elseif ($p === 'ano' && preg_match('/^20\d{2}\z/', (string)($q['a'] ?? ''))) {
        $a = (int)$q['a'];
        $r = ['tipo' => 'ano', 'de' => "$a-01-01", 'fim' => "$a-12-31", 'ant_de' => ($a - 1) . '-01-01', 'ant_ate' => ($a - 1) . '-12-31',
              'rotulo' => "Ano de $a", 'query' => ['p' => 'ano', 'a' => (string)$a]];
        if ($r['fim'] >= $hoje && $ontem >= $r['de']) $r['ant_ate'] = date('Y-m-d', strtotime("$ontem -1 year"));
    } elseif ($p === 'datas' && lrData($q['de'] ?? null) && lrData($q['ate'] ?? null) && $q['de'] <= $q['ate']) {
        $de = $q['de']; $fim = $q['ate'];
        $n = (int)round((strtotime(max($de, min($fim, $ontem))) - strtotime($de)) / 86400) + 1;
        $r = ['tipo' => 'datas', 'de' => $de, 'fim' => $fim, 'ant_de' => lrDia($de, -$n), 'ant_ate' => lrDia($de, -1),
              'rotulo' => lrBr($de) . ' a ' . lrBr($fim), 'query' => ['p' => 'datas', 'de' => $de, 'ate' => $fim]];
    }
    if (!$r) {
        $m = preg_match('/^20\d{2}-(0[1-9]|1[0-2])\z/', (string)($q['m'] ?? '')) ? $q['m'] : substr($hoje, 0, 7);
        $de = "$m-01"; $fim = date('Y-m-t', strtotime($de));
        $antDe = date('Y-m-d', strtotime("$de -1 month")); $antFim = date('Y-m-t', strtotime($antDe));
        if ($fim >= $hoje && $ontem >= $de) $antFim = min($antFim, lrDia($antDe, (int)substr($ontem, 8, 2) - 1));
        $r = ['tipo' => 'mes', 'mes' => $m, 'de' => $de, 'fim' => $fim, 'ant_de' => $antDe, 'ant_ate' => $antFim,
              'rotulo' => substr($m, 5, 2) . '/' . substr($m, 0, 4), 'query' => ['p' => 'mes', 'm' => $m]];
    }
    $r['parcial'] = $r['fim'] >= $hoje;
    $r['ate'] = min($r['fim'], $ontem);
    $r['vazio'] = $r['ate'] < $r['de'];
    return $r;
}

/** Endereço da prévia do PDF para o mesmo período. */
function lrLinkPdf(int $cliente, array $per): string {
    $q = $per['tipo'] === 'mes' ? ['mes' => $per['mes']] : $per['query'];
    return 'relatorio_local.php?' . http_build_query(['id' => $cliente] + $q + ['previa' => 1]);
}

/** Seletor de período (GET). $ocultos: campos a manter, ex.: ['id' => 3]. */
function lrFormPeriodo(array $per, array $ocultos = []): string {
    $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES); };
    $q = $per['query'];
    $html = '<form method="GET" class="per-form" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">';
    foreach ($ocultos as $k => $v) $html .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
    $html .= '<select name="p" aria-label="Período" onchange="var f=this.form;f.querySelectorAll(\'[data-p]\').forEach(function(e){e.hidden=e.dataset.p!==f.p.value})">';
    foreach (['mes' => 'Mês', 'ano' => 'Ano inteiro', 'datas' => 'Datas personalizadas', '1' => 'Último dia', '7' => '7 dias', '30' => '30 dias'] as $k => $l)
        $html .= '<option value="' . $k . '"' . ((string)$k === $q['p'] ? ' selected' : '') . '>' . $l . '</option>';
    $html .= '</select>';
    $campo = function ($p, $tipo, $nome, $valor, $rotulo, $extra = '') use ($h, $q) {
        return '<input data-p="' . $p . '" type="' . $tipo . '" name="' . $nome . '" value="' . $h($valor) . '" aria-label="' . $rotulo . '"' . $extra . ($q['p'] === $p ? '' : ' hidden') . '>';
    };
    $html .= $campo('mes', 'month', 'm', $q['m'] ?? date('Y-m'), 'Mês')
           . $campo('ano', 'number', 'a', $q['a'] ?? date('Y'), 'Ano', ' min="2020" max="2099"')
           . $campo('datas', 'date', 'de', $per['de'], 'De') . $campo('datas', 'date', 'ate', $per['fim'], 'Até');
    return $html . '<button type="submit" class="btn btn-o btn-sm">Ver</button></form>';
}

/** Alcance do período só quando há consulta à Meta exatamente dele (não se soma por dia nem entre contas). */
function lrAlcanceConsultado($db, array $contas, array $per): ?int {
    if (count($contas) !== 1 || $per['tipo'] !== 'mes' || $per['vazio']) return null;
    try {
        if ($per['parcial']) $r = $db->fetchAll('SELECT reach FROM local_period_reach WHERE account_id=? AND month=? AND ate_dia=?',
                                                [$contas[0], $per['mes'], (int)substr($per['ate'], 8, 2)]);
        else $r = $db->fetchAll('SELECT reach FROM local_month_reach WHERE account_id=? AND month=? AND synced_at>?',
                                [$contas[0], $per['mes'], $per['fim'] . ' 23:59:59']);
    } catch (Throwable $e) { return null; }
    return $r && $r[0]['reach'] > 0 ? (int)$r[0]['reach'] : null;
}
