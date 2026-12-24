<?php
// includes/vendas_do_dia.php — "Vendas do dia": total, número de vendas, ticket médio, por evento e comparação com ontem.
// Só usa o que o painel já guarda: campaign_conversion_snapshots (compras e faturamento por campanha e por dia, em reais,
// o mesmo valor que o resto do painel usa; imposto e câmbio não são recontados aqui).
// O que falta aparece como "ainda não coletado", nunca como zero.
// As horas chegam prontas em $v['hora'] (includes/vendas_hora.php): coletado, lido, horas (24 números), melhor, linhas, sem_hora e ate. Sem
// essa chave, a tela fica sem gráfico por hora e sem lista. A Meta informa a hora, não o minuto, e junta as vendas do mesmo anúncio na mesma hora.

require_once __DIR__ . '/sync_alvos.php';
require_once __DIR__ . '/vendas_hora.php';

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
 * Devolve totais do dia e do dia anterior, por evento, as horas das vendas e as opções dos filtros.
 */
function vddDados($db, string $dia, array $acesso, ?int $evento = null, ?string $conta = null, ?string $hoje = null): array {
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
    $tot = ['hoje' => $nova(), 'ontem' => $nova()]; $por = []; $atualizado = null; $visto = []; $usadas = []; $contasDia = ['hoje' => [], 'ontem' => []];
    foreach ($linhas as $l) {
        if ($evento !== null && (int)$l['evento_id'] !== $evento) continue;
        if ($conta !== null && vddConta($l['account_id']) !== $conta) continue;
        $usadas[] = $l;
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
        'hora' => vendasPorHora($db, $dia, $hoje ?? date('Y-m-d'), $usadas), 'atualizado' => $atualizado, 'faltando' => $faltando, 'opcoes' => ['eventos' => $opEventos, 'contas' => $opContas], 'evento' => $evento, 'conta' => $conta];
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

function vddVendas($n): string { return vddInt($n) . ((int)$n === 1 ? ' venda' : ' vendas'); }

/** Comparação dos dois dias até a mesma hora: [selo do topo, frase de baixo]. */
function vddCompararAteHora(array $ate, int $total, bool $ehHoje): array {
    $agora = (int)$ate['hoje']; $antes = (int)$ate['ontem']; $h = (int)$ate['hora']; $dif = $agora - $antes;
    $hora = 'até ' . ($h < 2 ? 'a ' : 'as ') . $h . 'h';
    if ($dif > 0) $selo = '<span class="cmp">▲ ' . vddInt($dif) . ' a mais que ' . ($ehHoje ? 'ontem ' : 'o dia anterior ') . $hora . '</span>';
    elseif ($dif < 0) $selo = '<span class="cmp menos">▼ ' . vddInt(-$dif) . ' a menos que ' . ($ehHoje ? 'ontem ' : 'o dia anterior ') . $hora . '</span>';
    else $selo = '<span class="cmp igual">= o mesmo número ' . ($ehHoje ? 'de ontem ' : 'do dia anterior ') . $hora . '</span>';
    $frase = ($ehHoje ? 'Ontem ' : 'Dia anterior ') . $hora . ': ' . vddVendas($antes);
    // o número grande pode ter venda fora desta conta (de uma hora mais nova ou sem hora): aí a frase traz também o lado deste dia
    if ($agora !== $total) $frase .= ($ehHoje ? ' · Hoje ' : ' · Neste dia ') . $hora . ': ' . vddInt($agora);
    return [$selo, $frase];
}

/** Última hora que a Meta já informou neste dia. Depois dela, coluna sem venda quer dizer "ainda não chegou", não zero. */
function vddHoraLida(?string $lido, string $dia): int {
    if ($lido && substr($lido, 0, 10) > $dia) return 23;
    return $lido && substr($lido, 0, 10) === $dia ? (int)substr($lido, 11, 2) : -1;
}

/** Gráfico de 0h a 23h. Hora lida sem venda fica só com a base clara; hora que ainda não chegou fica vazia. */
function vddGraficoHoras(array $hora, string $dia, bool $ehHoje): string {
    $horas = array_slice(array_pad(array_map('intval', array_values($hora['horas'] ?? [])), 24, 0), 0, 24);
    $maior = max($horas); $lida = vddHoraLida($hora['lido'] ?? null, $dia);
    $cols = ''; $fala = []; $rotulo = -99;
    foreach ($horas as $h => $n) {
        if ($n <= 0) { $cols .= $h > $lida ? '<i class="f"></i>' : '<i></i>'; continue; }
        $fala[] = $h . 'h: ' . vddVendas($n);
        // o número vai só em cima das maiores; com dois dígitos, colunas vizinhas não têm largura para os dois
        $topo = $n === $maior && $h - $rotulo >= strlen((string)$maior);
        if ($topo) $rotulo = $h;
        $cols .= '<i class="m' . ($topo ? ' p' : '') . '" style="height:' . number_format(max(5, $n / $maior * 100), 1, '.', '') . '%"' . ($topo ? ' data-v="' . $n . '"' : '') . ' title="' . $h . 'h: ' . vddVendas($n) . '"></i>';
    }
    $eixo = '';
    foreach ([0, 6, 12, 18, 23] as $h) $eixo .= '<span style="grid-column:' . ($h + 1) . '">' . sprintf('%02dh', $h) . '</span>';
    // a coluna mais alta parece a melhor hora: o que ficou fora do gráfico é dito junto dele, e não só na lista
    $sem = (int)($hora['sem_hora'] ?? 0); $ainda = $ehHoje ? 'ainda ' : '';
    $leg = !$fala ? 'Nenhuma venda com hora ' . ($ehHoje ? 'até agora.' : 'neste dia.')
        : implode(' ', array_filter([$sem > 0 ? vddVendas($sem) . ' ' . $ainda . 'sem hora não ' . ($sem === 1 ? 'aparece' : 'aparecem') . ' aqui.' : '', $lida < 23 ? 'Horas que ' . $ainda . 'não chegaram ficam vazias.' : '']));
    return '<div class="box graf"><h3>Compras por hora</h3><div class="cols" role="img" aria-label="Compras por hora. ' . vddH($fala ? implode(', ', $fala) : 'Nenhuma venda com hora') . '">' . $cols . '</div>'
        . '<div class="eixo" aria-hidden="true">' . $eixo . '</div>' . ($leg !== '' ? '<div class="leg">' . $leg . '</div>' : '') . '</div>';
}

/** Uma linha da lista. Vendas do mesmo anúncio na mesma hora chegam juntas: a linha diz quantas são e soma o valor. */
function vddLinhaVenda(array $l, string $quando): string {
    $n = (int)$l['vendas']; $nova = !empty($l['nova']);
    $evento = trim((string)($l['evento'] ?? '')); $campanha = trim((string)($l['campanha'] ?? '')); $anuncio = trim((string)($l['anuncio'] ?? ''));
    $origem = $campanha === '' && $anuncio === '' ? 'Sem origem informada' : ($campanha === '' ? '' : $campanha . ' · ') . ($anuncio === '' ? 'Anúncio não informado' : 'Anúncio: ' . $anuncio);
    $valor = vddValorTexto(['coletado' => true, 'vendas' => $n, 'valor' => $l['valor'] ?? null]);
    return '<li class="v' . ($nova ? ' novo' : '') . '"><div class="h">' . (int)$l['hora'] . 'h<small>' . vddH($quando) . '</small></div>'
        . '<div class="ev">' . vddH($evento === '' ? 'Evento não informado' : $evento) . ($nova ? '<span class="tag">Nova</span>' : '') . '</div><div class="or">' . vddH($origem) . '</div>'
        . '<div class="vl' . ($valor === null ? ' sv' : '') . '">' . ($valor ?? 'valor ainda não coletado') . ($n > 1 ? '<small>' . vddVendas($n) . '</small>' : '') . '</div></li>';
}

/** Lista venda por venda: 7 linhas à vista e as outras num toque. O botão conta vendas, não linhas. */
function vddListaVendas(array $linhas, int $semHora, string $quando, bool $ehHoje): string {
    $ainda = $ehHoje ? 'ainda ' : '';
    $nota = $semHora < 1 ? '' : '<div class="semh">' . ($semHora === 1 ? '1 venda deste dia ' . $ainda . 'está sem hora. Já conta no total, mas não aparece no gráfico nem na lista.'
        : vddInt($semHora) . ' vendas deste dia ' . $ainda . 'estão sem hora. Já contam no total, mas não aparecem no gráfico nem na lista.') . '</div>';
    if (!$linhas) return $nota !== '' ? $nota : '<div class="falta"><b>' . ($ehHoje ? 'Nenhuma venda hoje até agora' : 'Nenhuma venda neste dia') . '</b>' . ($ehHoje ? 'A primeira aparece aqui assim que a Meta informar.' : 'A Meta não informou compra neste dia para este filtro.') . '</div>';
    $html = array_map(function ($l) use ($quando) { return vddLinhaVenda($l, $quando); }, $linhas);
    $o = $nota . '<ul class="lista">' . implode('', array_slice($html, 0, 7)) . '</ul>';
    $fora = (int)array_sum(array_column(array_slice($linhas, 7), 'vendas'));
    if ($fora > 0) $o .= '<details class="resto"><summary class="mais">' . ($fora === 1 ? 'Ver a outra venda' : 'Ver as outras ' . vddVendas($fora)) . '</summary><ul class="lista">' . implode('', array_slice($html, 7)) . '</ul></details>';
    return $o;
}

/** Eventos sem venda ficam atrás de um botão: abertos, empurram a lista de vendas para longe, ainda mais no celular. */
function vddEventosSemVenda(array $sem, bool $haComVenda, bool $ehHoje): string {
    $n = count($sem);
    if ($n < 1) return '';
    if ($haComVenda) $rot = $n === 1 ? 'Ver o outro evento, sem venda' : 'Ver os outros ' . $n . ' eventos, sem venda';
    else $rot = $n === 1 ? 'Ver o evento sem venda' : 'Ver os ' . $n . ' eventos sem venda';
    return ($haComVenda ? '' : '<div class="nada">Nenhum evento com venda ' . ($ehHoje ? 'até agora.' : 'neste dia.') . '</div>')
        . '<details class="resto"><summary class="mais">' . $rot . '</summary>' . implode('', $sem) . '</details>';
}

function renderVendasDoDia(array $v, string $hoje, string $voltar = 'index.php'): string {
    $t = $v['total']; $a = $v['anterior']; $dia = $v['dia'];
    // sem o total do dia, as horas também esperam: gráfico vazio embaixo de "Ainda não coletado" pareceria dia sem venda
    $hora = $v['hora'] ?? null; $comHora = $t['coletado'] && !empty($hora['coletado']); $ehHoje = $dia === $hoje;
    // a coleta das horas só relê os últimos dias: em dia passado, "ainda" prometeria uma hora que pode não vir. Sem o total nem as horas, vale o do alto
    $ainda = $hora !== null && !$ehHoje && ($t['coletado'] || !empty($hora['coletado'])) ? '' : 'ainda ';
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
        else $cmp = '<span class="cmp igual">= o mesmo número ' . ($dia === $hoje ? 'de ontem inteiro' : 'do dia anterior') . '</span>';
        $quando = ucfirst($ref === 'ontem inteiro' ? 'ontem' : 'dia anterior') . ' fechou com ' . vddInt($a['vendas']) . ($a['vendas'] == 1 ? ' venda' : ' vendas') . (vddValorTexto($a) ? ' · ' . vddValorTexto($a) : '');
    }
    if ($comHora && !empty($hora['ate'])) [$cmp, $quando] = vddCompararAteHora($hora['ate'], (int)$t['vendas'], $ehHoje);
    $atual = $v['atualizado'] ? 'Atualizado às ' . date('H:i', strtotime($v['atualizado'])) : '';

    $ticket = ($t['vendas'] > 0 && $t['valor'] > 0) ? vddMoney($t['valor'] / $t['vendas']) : null;
    if ($hora !== null && $t['coletado'] && (int)$t['vendas'] === 0) $ticket = '—';     // dia lido e sem venda: não há ticket para coletar
    $aviso = !empty($v['faltando']) ? '<div class="falta" style="margin:14px 16px 0"><b>Coleta incompleta neste dia</b>Ainda sem dado de ' . vddH(implode(', ', $v['faltando'])) . '. O total pode estar menor que o real.</div>' : '';
    $kp = function ($rot, $val, $nota, $falta = 'ainda não coletado') {
        return '<div><span>' . vddH($rot) . '</span>' . ($val === null ? '<b class="sd">' . $falta . '</b>' : '<b>' . vddH($val) . '</b>') . '<small>' . vddH($nota) . '</small></div>';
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
        $semVenda = [];
        foreach ($v['eventos'] as $e) {
            $val = vddValorTexto(['coletado' => true] + $e);
            $linhaEvento = '<div class="gr"><span>' . vddH($e['nome']) . '<small>' . vddInt($e['vendas']) . ($e['vendas'] == 1 ? ' venda' : ' vendas') . '</small></span><b' . ($comHora && $val === null ? ' class="sv"' : '') . '>' . ($val ?? 'valor ainda não coletado') . '</b></div>';
            // quem filtrou um evento quer ver esse evento, mesmo sem venda
            if ($hora !== null && !$v['evento'] && (int)$e['vendas'] < 1) $semVenda[] = $linhaEvento; else $eventos .= $linhaEvento;
        }
        $eventos = '<div class="box">' . ($comHora ? '<h3>Por evento</h3>' : '') . $eventos . vddEventosSemVenda($semVenda, $eventos !== '', $ehHoje) . '</div>';
    } else {
        $eventos = '<div class="falta"><b>Nenhuma compra neste dia</b>' . ($t['coletado'] ? 'O painel recebeu o dia e não veio compra para este filtro.' : 'O painel ainda não recebeu as compras deste dia.') . '</div>';
    }

    $melhorHora = [null, $hora === null ? 'A hora da venda não é guardada' : 'Falta a hora das vendas'];
    $pe = 'Comparação com o dia anterior fechado' . ($hora === null ? ': o painel não guarda a hora da venda.' : '.');
    if ($hora !== null) $pe = ($comHora && !empty($hora['ate']) ? '' : $pe . ' ') . 'A Meta informa a hora da venda, não o minuto, e só entram vendas que ela ligou a um anúncio.';
    if ($comHora) {
        $linhas = array_values(array_filter($hora['linhas'] ?? [], function ($l) { return (int)($l['vendas'] ?? 0) > 0; }));
        // sem nenhuma linha, tudo o que está no total ainda está sem hora: nunca dizer "nenhuma venda" embaixo de um total
        $semHora = $linhas ? (int)($hora['sem_hora'] ?? 0) : max((int)($hora['sem_hora'] ?? 0), (int)$t['vendas']);
        if (!empty($hora['melhor'])) $melhorHora = [(int)$hora['melhor']['hora'] . 'h', vddVendas($hora['melhor']['vendas'])];
        else $melhorHora = ['—', $semHora > 0 ? vddVendas($semHora) . ' ' . $ainda . 'sem hora' : ($ehHoje ? 'Nenhuma venda até agora' : 'Nenhuma venda neste dia')];
        $quandoDia = $ehHoje ? 'hoje' : ($dia === $dias[1] ? 'ontem' : date('d/m', strtotime($dia)));
        $detalhe = '<section class="sec"><h2>Vendas por hora</h2><p>Quando as compras aconteceram ' . ($ehHoje ? 'hoje' : 'neste dia') . '.</p><div class="duo">' . vddGraficoHoras($hora, $dia, $ehHoje) . $eventos . '</div></section>'
            . '<section class="sec"><h2>Venda por venda</h2><p>Da mais recente para a mais antiga. Sem nome do comprador.</p>' . vddListaVendas($linhas, $semHora, $quandoDia, $ehHoje) . '</section>';
    } else {
        $detalhe = '<section class="sec"><h2>Por evento</h2><p>Vendas do dia em cada evento.</p>' . $eventos . '</section>'
            . '<section class="sec"><h2>' . ucfirst($ainda . 'não coletado') . '</h2><p>' . ($hora === null ? 'O painel guarda o total do dia por campanha. Isto ainda não vem da fonte.' : 'O painel ' . $ainda . 'não tem a hora das vendas deste dia.') . '</p>'
            . '<div class="falta"><b>Vendas por hora</b>' . ($hora === null ? 'A hora de cada compra não é guardada.' : 'A hora de cada compra deste dia ' . $ainda . 'não foi coletada.') . '</div>'
            . '<div class="falta"><b>Venda por venda e origem</b>Cada compra, com o anúncio de onde veio, ' . ($hora === null ? 'não é guardada.' : $ainda . 'não foi coletada.') . '</div></section>';
    }

    $css = file_get_contents(__DIR__ . '/vendas_do_dia.css');
    return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>Vendas do dia — MetaDash</title><link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet"><style>' . $css . '</style></head><body><div class="pg">'
        . '<header class="hero"><div class="marca"><a class="voltar" href="' . vddH($voltar) . '" aria-label="Voltar ao painel">‹ Voltar</a><b><i>M</i>MetaDash</b><span>' . vddH($atual) . '</span></div><h1>' . vddH($titulo) . '</h1>'
        . '<div><div class="num"' . ($t['coletado'] ? '' : ' style="font-size:30px"') . '>' . vddH($grande) . '</div><div class="sub">' . vddH($sub) . '</div></div>'
        . '<div class="dir">' . $cmp . ($quando ? '<div class="quando">' . vddH($quando) . '</div>' : '') . '</div></header>'
        . '<nav class="dias" aria-label="Dia">' . $atalhos . '</nav>' . $filtros
        . $aviso . '<div class="kp">' . $kp('Total do dia', $valor, 'Soma das compras') . $kp('Vendas', $t['coletado'] ? vddInt($t['vendas']) : null, 'Compras do dia') . $kp('Ticket médio', $ticket, 'Total ÷ vendas')
        . $kp('Melhor hora', $melhorHora[0], $melhorHora[1], $ainda . 'não coletado') . '</div>' . $detalhe
        . '<div class="pe">Valores em reais, sem imposto, iguais aos do resto do painel (conta em dólar já convertida). ' . $pe . '</div></div></body></html>';
}
