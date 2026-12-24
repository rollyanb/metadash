<?php
// includes/vendas_do_dia.php — "Vendas do dia": total, número de vendas, ticket médio, por evento e comparação com ontem.
// Só usa o que o painel já guarda: campaign_conversion_snapshots (compras e faturamento por campanha e por dia, em reais,
// o mesmo valor que o resto do painel usa; imposto e câmbio não são recontados aqui).
// O que não é guardado (hora da venda, venda por venda, origem) aparece como "ainda não coletado", nunca como zero.

require_once __DIR__ . '/sync_alvos.php';

function vddH($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function vddMoney($v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function vddInt($v): string { return number_format((float)$v, 0, ',', '.'); }

/** Dia pedido no link: data válida e não futura; senão, hoje. */
function vddDia($pedido, string $hoje): string {
    if (is_string($pedido) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $pedido) && strtotime($pedido) !== false && $pedido <= $hoje) return $pedido;
    return $hoje;
}

function vddDiaSemana(string $dia, bool $curto = false): string {
    $l = $curto ? ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'] : ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
    return $l[(int)date('w', strtotime($dia))];
}

/**
 * $acesso: ['admin' => bool, 'uid' => int, 'contas' => null|array] (contas null = todas).
 * Devolve totais do dia e do dia anterior, por evento, e as opções dos filtros.
 */
function vddDados($db, string $dia, array $acesso, ?int $evento = null, ?string $conta = null): array {
    $ontem = date('Y-m-d', strtotime($dia . ' -1 day'));
    $conta = vddConta($conta);
    $onde = []; $args = [];
    if (empty($acesso['admin'])) { $onde[] = 'e.id IN (SELECT event_id FROM event_user_access WHERE user_id = ?)'; $args[] = (int)$acesso['uid']; }
    if ($acesso['contas'] !== null) {
        if (!$acesso['contas']) $onde[] = '1=0';
        else { $onde[] = 'ccs.account_id IN (' . implode(',', array_fill(0, count($acesso['contas']), '?')) . ')'; $args = array_merge($args, $acesso['contas']); }
    }
    $acessoSql = $onde ? ' AND ' . implode(' AND ', $onde) : '';
    // (evento, campanha) sem repetição: se a mesma ligação existir duas vezes, não conta em dobro
    $ligacao = '(SELECT DISTINCT event_id, campaign_id FROM event_campaigns)';
    $de = date('Y-m-d', strtotime($dia . ' -90 days'));

    // opções dos filtros não dependem do dia: trocar de dia não esvazia os selects
    $opEventos = []; $opContas = [];
    foreach ($db->fetchAll("SELECT DISTINCT e.id AS id, e.name AS nome FROM $ligacao ec JOIN events e ON e.id = ec.event_id
            JOIN campaign_conversion_snapshots ccs ON ccs.campaign_id = ec.campaign_id
            WHERE ccs.snapshot_date >= ?" . $acessoSql, array_merge([$de], $args)) as $o) $opEventos[$o['id']] = $o['nome'];
    foreach ($db->fetchAll("SELECT DISTINCT ccs.account_id AS id, a.account_name AS nome FROM $ligacao ec JOIN events e ON e.id = ec.event_id
            JOIN campaign_conversion_snapshots ccs ON ccs.campaign_id = ec.campaign_id LEFT JOIN ad_accounts a ON a.account_id = ccs.account_id
            WHERE ccs.snapshot_date >= ?" . $acessoSql, array_merge([$de], $args)) as $o) $opContas[$o['id']] = $o['nome'] ?: $o['id'];
    asort($opEventos); asort($opContas);

    $linhas = $db->fetchAll("SELECT ec.event_id AS evento_id, e.name AS evento, ccs.campaign_id, ccs.account_id, a.account_name AS conta, ccs.snapshot_date AS dia,
            ccs.purchases AS vendas, ccs.revenue AS valor, ccs.synced_at AS sincronizado
        FROM $ligacao ec
        JOIN events e ON e.id = ec.event_id
        JOIN campaign_conversion_snapshots ccs ON ccs.campaign_id = ec.campaign_id
        LEFT JOIN ad_accounts a ON a.account_id = ccs.account_id
        WHERE ccs.snapshot_date IN (?, ?)" . $acessoSql, array_merge([$dia, $ontem], $args));

    $nova = function () { return ['vendas' => 0, 'valor' => 0.0, 'coletado' => false]; };
    $tot = ['hoje' => $nova(), 'ontem' => $nova()]; $por = []; $atualizado = null; $visto = []; $contasDia = ['hoje' => [], 'ontem' => []];
    foreach ($linhas as $l) {
        if ($evento !== null && (int)$l['evento_id'] !== $evento) continue;
        if ($conta !== null && vddConta($l['account_id']) !== $conta) continue;
        $k = $l['dia'] === $dia ? 'hoje' : 'ontem';
        $contasDia[$k][$l['account_id']] = $l['conta'] ?: $l['account_id'];
        // o total geral conta cada campanha uma vez, mesmo ligada a mais de um evento; o detalhe por evento pode repetir
        $chave = $l['campaign_id'] . '|' . $l['account_id'] . '|' . $l['dia'];
        if (!isset($visto[$chave])) {
            $visto[$chave] = true;
            $tot[$k]['coletado'] = true; $tot[$k]['vendas'] += (int)$l['vendas']; $tot[$k]['valor'] += (float)$l['valor'];
            if ($k === 'hoje' && $l['sincronizado'] && ($atualizado === null || $l['sincronizado'] > $atualizado)) $atualizado = $l['sincronizado'];
        }
        if ($k === 'hoje') {
            $p = &$por[$l['evento_id']];
            if (!$p) $p = ['nome' => $l['evento'], 'vendas' => 0, 'valor' => 0.0];
            $p['vendas'] += (int)$l['vendas']; $p['valor'] += (float)$l['valor'];
            unset($p);
        }
    }
    uasort($por, function ($a, $b) { return [$b['valor'], $b['vendas']] <=> [$a['valor'], $a['vendas']]; });
    // coleta parcial: conta que tinha dado no dia anterior e ainda não tem neste dia, a não ser que a coleta mais recente a tenha lido
    // por inteiro (então não houve veiculação nem venda). Uma rodada passa de 10 minutos e vem a cada 30: uma hora cobre a mesma rodada.
    $faltando = $tot['hoje']['coletado'] ? array_diff_key($contasDia['ontem'], $contasDia['hoje']) : [];
    if ($faltando && $atualizado) $faltando = array_diff_key($faltando, array_flip(contasEmDia($db, array_map('strval', array_keys($faltando)), date('Y-m-d H:i:s', strtotime($atualizado) - 3600))));
    $faltando = array_values($faltando);
    return ['dia' => $dia, 'ontem' => $ontem, 'total' => $tot['hoje'], 'anterior' => $tot['ontem'], 'eventos' => array_values($por),
        'atualizado' => $atualizado, 'faltando' => $faltando, 'opcoes' => ['eventos' => $opEventos, 'contas' => $opContas], 'evento' => $evento, 'conta' => $conta];
}

/** Conta com ou sem o prefixo act_ vira a mesma coisa. */
function vddConta($c): ?string {
    $c = trim((string)$c);
    return $c === '' ? null : (strpos($c, 'act_') === 0 ? $c : 'act_' . $c);
}

/** Valor do dia para mostrar: dinheiro só quando há compra com valor registrado. */
function vddValorTexto(array $t): ?string {
    if (!$t['coletado']) return null;
    if ($t['vendas'] > 0 && $t['valor'] <= 0) return null;     // houve compra, mas o valor não veio: não dá para dizer R$ 0
    return vddMoney($t['valor']);
}

function vddLink(array $v, array $troca): string {
    $q = array_filter(array_merge(['d' => $v['dia'], 'e' => $v['evento'], 'c' => $v['conta']], $troca), function ($x) { return $x !== null && $x !== ''; });
    return '?' . http_build_query($q);
}

function renderVendasDoDia(array $v, string $hoje, string $voltar = 'index.php'): string {
    $t = $v['total']; $a = $v['anterior']; $dia = $v['dia'];
    $valor = vddValorTexto($t);
    $titulo = $dia === $hoje ? 'Vendas do dia · ' . vddDiaSemana($dia) . ', ' . date('d/m', strtotime($dia)) : 'Vendas de ' . vddDiaSemana($dia) . ', ' . date('d/m/Y', strtotime($dia));

    if (!$t['coletado']) { $grande = 'Ainda não coletado'; $sub = 'O painel ainda não recebeu as compras deste dia.'; }
    elseif ($valor === null) { $grande = vddInt($t['vendas']) . ($t['vendas'] == 1 ? ' venda' : ' vendas'); $sub = 'Valor ainda não coletado'; }
    else { $grande = $valor; $sub = vddInt($t['vendas']) . ($t['vendas'] == 1 ? ' venda' : ' vendas') . ($dia === $hoje ? ' hoje' : ''); }

    $cmp = ''; $quando = '';
    if (!$t['coletado']) $cmp = '';
    elseif (!$a['coletado']) $quando = 'Dia anterior ainda não coletado';
    else {
        $dif = $t['vendas'] - $a['vendas'];
        $ref = $dia === $hoje ? 'ontem inteiro' : 'o dia anterior';
        if ($dif > 0) $cmp = '<span class="cmp">▲ ' . vddInt($dif) . ' a mais que ' . $ref . '</span>';
        elseif ($dif < 0) $cmp = '<span class="cmp menos">▼ ' . vddInt(-$dif) . ' a menos que ' . $ref . '</span>';
        else $cmp = '<span class="cmp igual">= o mesmo número de ' . $ref . '</span>';
        $quando = ucfirst($ref === 'ontem inteiro' ? 'ontem' : 'dia anterior') . ' fechou com ' . vddInt($a['vendas']) . ($a['vendas'] == 1 ? ' venda' : ' vendas') . (vddValorTexto($a) ? ' · ' . vddValorTexto($a) : '');
    }
    $atual = $v['atualizado'] ? 'Atualizado às ' . date('H:i', strtotime($v['atualizado'])) : '';

    $ticket = ($t['vendas'] > 0 && $t['valor'] > 0) ? vddMoney($t['valor'] / $t['vendas']) : null;
    $aviso = !empty($v['faltando']) ? '<div class="falta" style="margin:14px 16px 0"><b>Coleta incompleta neste dia</b>Ainda sem dado de ' . vddH(implode(', ', $v['faltando'])) . '. O total pode estar menor que o real.</div>' : '';
    $kp = function ($rot, $val, $nota) {
        return '<div><span>' . vddH($rot) . '</span>' . ($val === null ? '<b class="sd">ainda não coletado</b>' : '<b>' . vddH($val) . '</b>') . '<small>' . vddH($nota) . '</small></div>';
    };

    // atalhos de dia: hoje, ontem e os dois anteriores; "outro dia" abre a data
    $atalhos = ''; $dias = [];
    for ($i = 0; $i < 4; $i++) $dias[] = date('Y-m-d', strtotime($hoje . " -$i day"));
    $rot = [$dias[0] => 'Hoje', $dias[1] => 'Ontem', $dias[2] => vddDiaSemana($dias[2], true) . ' ' . date('d/m', strtotime($dias[2])), $dias[3] => vddDiaSemana($dias[3], true) . ' ' . date('d/m', strtotime($dias[3]))];
    foreach ($dias as $d) $atalhos .= '<a href="' . vddH(vddLink($v, ['d' => $d === $hoje ? null : $d])) . '"' . ($d === $dia ? ' class="on" aria-current="page"' : '') . '>' . vddH($rot[$d]) . '</a>';
    $outro = !in_array($dia, $dias, true);
    $atalhos .= '<form method="get"><input type="date" name="d" max="' . vddH($hoje) . '" value="' . vddH($dia) . '" aria-label="Outro dia" onchange="this.form.submit()"' . ($outro ? ' class="on"' : '') . '>'
        . ($v['evento'] ? '<input type="hidden" name="e" value="' . (int)$v['evento'] . '">' : '') . ($v['conta'] ? '<input type="hidden" name="c" value="' . vddH($v['conta']) . '">' : '') . '<noscript><button>Ir</button></noscript></form>';

    $sel = function ($nome, $rotulo, $todos, array $ops, $atual) {
        $o = '<div><label for="f-' . $nome . '">' . $rotulo . '</label><select class="s" id="f-' . $nome . '" name="' . $nome . '" onchange="this.form.submit()"><option value="">' . $todos . '</option>';
        foreach ($ops as $id => $n) $o .= '<option value="' . vddH($id) . '"' . (vddConta($id) === vddConta($atual) && $nome === 'c' || (string)$id === (string)$atual ? ' selected' : '') . '>' . vddH($n) . '</option>';
        return $o . '</select></div>';
    };
    $filtros = '<form class="fil" method="get"><input type="hidden" name="d" value="' . vddH($dia) . '">'
        . $sel('e', 'Evento', 'Todos os eventos', $v['opcoes']['eventos'], $v['evento'])
        . $sel('c', 'Conta', 'Todas as contas', $v['opcoes']['contas'], $v['conta']) . '<noscript><button>Filtrar</button></noscript></form>';

    $eventos = '';
    if ($v['eventos']) {
        foreach ($v['eventos'] as $e) {
            $val = vddValorTexto(['coletado' => true] + $e);
            $eventos .= '<div class="gr"><span>' . vddH($e['nome']) . '<small>' . vddInt($e['vendas']) . ($e['vendas'] == 1 ? ' venda' : ' vendas') . '</small></span><b>' . ($val ?? 'valor ainda não coletado') . '</b></div>';
        }
        $eventos = '<div class="box">' . $eventos . '</div>';
    } else {
        $eventos = '<div class="falta"><b>Nenhuma compra neste dia</b>' . ($t['coletado'] ? 'O painel recebeu o dia e não veio compra para este filtro.' : 'O painel ainda não recebeu as compras deste dia.') . '</div>';
    }

    $css = file_get_contents(__DIR__ . '/vendas_do_dia.css');
    return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>Vendas do dia — MetaDash</title><link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet"><style>' . $css . '</style></head><body><div class="pg">'
        . '<header class="hero"><div class="marca"><b><i>M</i>MetaDash</b><span>' . vddH($atual) . '</span></div><h1>' . vddH($titulo) . '</h1>'
        . '<div><div class="num"' . ($t['coletado'] ? '' : ' style="font-size:30px"') . '>' . vddH($grande) . '</div><div class="sub">' . vddH($sub) . '</div></div>'
        . '<div class="dir">' . $cmp . ($quando ? '<div class="quando">' . vddH($quando) . '</div>' : '') . '<div class="quando"><a class="voltar" href="' . vddH($voltar) . '">← Voltar ao painel</a></div></div></header>'
        . '<nav class="dias" aria-label="Dia">' . $atalhos . '</nav>' . $filtros
        . $aviso . '<div class="kp">' . $kp('Total do dia', $valor, 'Soma das compras') . $kp('Vendas', $t['coletado'] ? vddInt($t['vendas']) : null, 'Compras do dia') . $kp('Ticket médio', $ticket, 'Total ÷ vendas')
        . $kp('Melhor hora', null, 'A hora da venda não é guardada') . '</div>'
        . '<section class="sec"><h2>Por evento</h2><p>Vendas do dia em cada evento.</p>' . $eventos . '</section>'
        . '<section class="sec"><h2>Ainda não coletado</h2><p>O painel guarda o total do dia por campanha. Isto ainda não vem da fonte.</p>'
        . '<div class="falta"><b>Vendas por hora</b>A hora de cada compra não é guardada.</div>'
        . '<div class="falta"><b>Venda por venda e origem</b>Cada compra, com o anúncio de onde veio, não é guardada.</div></section>'
        . '<div class="pe">Valores em reais, sem imposto, iguais aos do resto do painel (conta em dólar já convertida). Comparação com o dia anterior fechado: o painel não guarda a hora da venda.</div></div></body></html>';
}
