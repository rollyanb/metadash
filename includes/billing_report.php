<?php
// includes/billing_report.php — relatório de cobranças (PDF e tela), no mesmo
// modelo dos relatórios de evento. Os dados, filtros e permissões vêm prontos de
// transactions.php; aqui só se monta e se desenha.
require_once __DIR__ . '/event_report.php';
require_once __DIR__ . '/event_report_html.php';
require_once __DIR__ . '/cartao.php';

// Legenda própria: aqui nada é "resultado", então não há verde; vermelho é só o aviso de relatório incompleto.
const BILLING_COLOR_LEGEND = [
    ['accent', 'Azul',     'Valor a cobrar do cliente, que é a fatia do evento'],
    ['ink',    'Preto',    'Os outros valores, com sinal + nos créditos e - nos estornos'],
    ['alert',  'Vermelho', 'Aviso de relatório incompleto'],
];

/**
 * $x: periodo, evento, eventId, filtros, transactions, txEvents, txMeta,
 *     evCobranca, totalByCard, totalAmount, totalFunded, totalRefunded, truncado, obs
 */
function billingReportData(array $x) {
    $tx = $x['transactions']; $n = count($tx); $evento = $x['evento'];
    $accounts = [];
    foreach ($tx as $t) {
        $k = $t['account_id'];
        if (!isset($accounts[$k])) $accounts[$k] = ['nome' => $t['account_name'] ?? $k, 'id' => $k, 'n' => 0, 'valor' => 0];
        $accounts[$k]['n']++;
        if (!in_array(strtoupper($t['status']), ['FUNDED', 'REFUNDED'])) $accounts[$k]['valor'] += (float)$t['amount'];
    }
    uasort($accounts, function ($a, $b) { return $b['valor'] <=> $a['valor']; });
    $names = array_values(array_column($accounts, 'nome'));

    $sm = array_sum(array_column($x['evCobranca'], 'midia'));
    $si = array_sum(array_column($x['evCobranca'], 'imposto'));
    $st = array_sum(array_column($x['evCobranca'], 'total'));

    $total   = ['Total cobrado', rMoney($x['totalAmount']), 'Soma das cobranças do período', 'ink'];
    $count   = ['Cobranças', rInt($n), 'Linhas neste relatório', 'ink'];
    $funded  = ['Crédito adicionado', rMoney($x['totalFunded']), 'Depósitos na conta; fora do total', 'ink'];
    $refund  = ['Estornos', rMoney($x['totalRefunded']), 'Devolvido pela plataforma; fora do total', 'ink'];
    if ($evento !== '') {
        // com filtro de evento o documento é do cliente: o valor dele vem primeiro
        $temImp = $si > 0.005;
        $headline = [
            ['Valor a cobrar', rMoney($st), $temImp ? 'Mídia + impostos deste evento' : 'Mídia deste evento', 'accent'],
            ['Mídia do evento', rMoney($sm), 'Gasto das campanhas do evento', 'ink'],
            ['Impostos rateados', rMoney($si), 'Na proporção da mídia', 'ink'],
            ['Cobranças', rInt($n), 'Faturas que contêm o evento', 'ink'],
        ];
        if (!$temImp) array_splice($headline, 2, 1);
        $summary = 'Valor a cobrar referente a ' . $evento . ': ' . rMoney($st) . ($temImp ? ' (mídia ' . rMoney($sm) . ' + impostos ' . rMoney($si) . ')' : '')
                 . ', presente em ' . $n . ' cobrança(s). As faturas inteiras somam ' . rMoney($x['totalAmount'])
                 . ' e podem conter outros eventos e campanhas sem evento.';
    } else {
        $headline = [$total, $count, $funded, $refund];
        $summary = $n
            ? $n . ' cobrança(s) no recorte, com total cobrado de ' . rMoney($x['totalAmount']) . '. Créditos adicionados e estornos ficam fora desse total.'
            : 'Nenhuma cobrança no período com estes filtros.';
    }

    $glossario = [
        ['Cobrança', 'Dinheiro efetivamente cobrado no cartão ou debitado do saldo da conta. É o que soma no total cobrado.'],
        ['Crédito adicionado', 'Depósito que entrou na conta (PIX ou boleto). Não é gasto, por isso fica fora do total. Aparece com sinal +.'],
        ['Pago com crédito', 'Cobrança debitada do saldo da conta, sem cartão. Conta como gasto.'],
        ['Estorno', 'Valor devolvido pela plataforma. Fica fora do total e aparece com sinal -.'],
        ['Mídia', 'Gasto das campanhas dentro da fatura.'],
        ['Impostos', 'Tributo que vem no recibo da fatura, rateado entre os eventos na proporção da mídia de cada um. Recibo em dólar não traz esse imposto.'],
        ['A cobrar', 'Fatia da cobrança atribuída ao evento: mídia + parte dos impostos.'],
    ];
    if ($x['evCobranca'] && $si <= 0.005) {          // evento sem imposto nos recibos
        $glossario[6][1] = 'Fatia da cobrança atribuída ao evento: a mídia.';
        array_splice($glossario, 5, 1);
    }

    $m = ['accounts' => $names];
    $accTxt = !$names ? '—' : (count($names) <= 4 ? implode(' · ', $names) : count($names) . ' contas (lista dentro do relatório)');
    $filtTxt = implode(' · ', array_map(function ($f) { return $f[0] . ': ' . $f[1]; }, array_values(array_filter($x['filtros'], function ($f) { return $f[0] !== 'Evento'; }))));
    return $x + $m + [
        'typeLabel' => 'Relatório de cobranças',
        'name'      => $evento !== '' ? $evento : 'Todas as cobranças',
        'period'    => $x['periodo'],
        'generated' => date('d/m/Y H:i'),
        'eventDate' => '',
        'info'      => [['Período analisado', $x['periodo']], ['Filtros', $filtTxt ?: 'Nenhum além do período' . ($evento !== '' ? ' e do evento' : '')],
                        ['Contas de anúncio', $accTxt], ['Gerado em', date('d/m/Y H:i')]],
        'headline'  => $headline,
        'summary'   => $summary,
        'contas'    => $accounts,
        'sums'      => [$sm, $si, $st],
        'cards4'    => [$total, $count, $funded, $refund],
        'colorLegend' => array_slice(BILLING_COLOR_LEGEND, 0, $x['truncado'] ? 3 : 2),
        'glossary'  => $glossario,
    ];
}

/** Linhas do detalhamento, comuns ao PDF e à tela. */
function billingRows(array $d) {
    $rows = []; $soma = 0;
    foreach ($d['transactions'] as $idx => $t) {
        $up = strtoupper($t['status']);
        if (temCartao($t['card_display'])) $pg = $t['card_display'];
        elseif ($up === 'FUNDED')          $pg = 'Depósito de crédito';
        elseif ($up === 'REFUNDED')        $pg = 'Estorno';
        else                               $pg = 'Crédito da conta';
        $sig = $up === 'FUNDED' ? '+ ' : ($up === 'REFUNDED' ? '- ' : '');
        $sub = [($t['transaction_date'] ? date('d/m/Y H:i', strtotime($t['transaction_date'])) : 'sem data') . ' · ' . $pg];
        if (!empty($t['transaction_id'])) $sub[] = 'ID ' . $t['transaction_id'];
        $cobrar = 0;
        foreach ($d['txEvents'][$idx] ?? [] as $eid => $ev) {
            if ($d['eventId'] && $eid !== $d['eventId']) continue;
            $imp = $ev['imposto'] ?? 0; $tot = $ev['total'] ?? $ev['value'];
            $cobrar += $tot;
            $sub[] = ($d['eventId'] ? '' : $ev['name'] . ': ' . rMoney($tot) . ' ')
                   . ($imp > 0.005 ? '(mídia ' . rMoney($ev['value']) . ' + imp. ' . rMoney($imp) . ')' : ($d['eventId'] ? 'sem imposto rateado' : ''));
        }
        if (!$d['eventId'] && isset($d['txMeta'][$idx])) {
            foreach ($d['txMeta'][$idx]['others'] as $label => $v) if ($v >= 0.011) $sub[] = 'Sem evento ' . $label . ': mídia ' . rMoney($v);
        }
        $soma += $cobrar;
        $cells = [$t['account_name'] ?? $t['account_id'], statusLabel($t['status']), $sig . rMoney(abs($t['amount']))];
        $colors = [];
        if ($d['eventId']) { $cells[] = rMoney($cobrar); $colors[3] = 'accent'; }
        $rows[] = ['cells' => $cells, 'subs' => array_values(array_filter($sub)), 'colors' => $colors];
    }
    if ($rows) {
        $total = ['Total cobrado', '', rMoney($d['totalAmount'])];
        if ($d['eventId']) $total[] = rMoney($soma);
        $rows[] = ['total' => true, 'cells' => $total, 'colors' => $d['eventId'] ? [3 => 'accent'] : []];
    }
    return $rows;
}

/** Tabelas dos blocos: [título, explicação, colunas[título, largura mm, alinhamento], linhas] */
function billingTables(array $d) {
    $b = [];
    if ($d['evCobranca']) {
        $rows = [];
        foreach ($d['evCobranca'] as $e) $rows[] = ['cells' => [$e['name'], rInt($e['linhas']), rMoney($e['midia']), $e['imposto'] > 0.005 ? rMoney($e['imposto']) : '—', rMoney($e['total'])], 'colors' => [4 => 'accent']];
        list($sm, $si, $st) = $d['sums'];
        if (count($rows) > 1) $rows[] = ['total' => true, 'cells' => ['Total', '', rMoney($sm), rMoney($si), rMoney($st)], 'colors' => [4 => 'accent']];
        $cols = [['Evento', 62, 'L'], ['Cobranças', 22, 'R'], ['Mídia', 33, 'R'], ['Impostos', 30, 'R'], ['A cobrar', 35, 'R']];
        $nota = 'Mídia é o gasto das campanhas do evento. O imposto da fatura é rateado na proporção dessa mídia. A cobrar = mídia + imposto.';
        if ($si <= 0.005) {          // recibos sem imposto (conta em dólar): a coluna sai
            array_splice($cols, 3, 1); $cols[0][1] = 92;
            foreach ($rows as &$row) { array_splice($row['cells'], 3, 1); $row['colors'] = [3 => 'accent']; }
            unset($row);
            $nota = 'Mídia é o gasto das campanhas do evento. A cobrar = mídia.';
        }
        $b[] = ['Atribuído ao evento', $nota, $cols, $rows];
    }
    if ($d['totalByCard']) {
        $rows = [];
        foreach ($d['totalByCard'] as $n => $v) $rows[] = ['cells' => [$n, rMoney($v), $d['totalAmount'] > 0 ? rPct($v / $d['totalAmount'] * 100) : '—']];
        $rows[] = ['total' => true, 'cells' => ['Total', rMoney($d['totalAmount']), $d['totalAmount'] > 0 ? '100,00%' : '—']];
        $b[] = ['Formas de pagamento', 'Como cada cobrança foi paga. "Crédito da conta" é débito do saldo, não cartão.' . ($d['eventId'] ? ' Valores das faturas inteiras.' : ''),
                [['Forma de pagamento', 112, 'L'], ['Valor', 42, 'R'], ['Participação', 28, 'R']], $rows];
    }
    if ($d['contas']) {
        $rows = [];
        foreach ($d['contas'] as $c) $rows[] = ['cells' => [$c['nome'], rInt($c['n']), rMoney($c['valor'])], 'subs' => [(string)$c['id']]];
        $b[] = ['Contas de anúncio', 'Contas que originaram as cobranças deste recorte.' . ($d['eventId'] ? ' Valores das faturas inteiras.' : ''),
                [['Conta', 112, 'L'], ['Cobranças', 28, 'R'], ['Valor', 42, 'R']], $rows];
    }
    $cols = $d['eventId']
        ? [['Conta / data / pagamento', 92, 'L'], ['Situação', 24, 'R'], ['Fatura', 33, 'R'], ['A cobrar', 33, 'R']]
        : [['Conta / data / pagamento', 122, 'L'], ['Situação', 25, 'R'], ['Valor', 35, 'R']];
    $b[] = ['Detalhamento das cobranças', 'Uma linha por cobrança, da mais recente para a mais antiga.' . ($d['eventId'] ? ' "A cobrar" é a fatia do evento.' : ' Abaixo de cada uma, a divisão por evento, quando há recibo importado.'),
            $cols, billingRows($d)];
    return $b;
}

const BILLING_TRUNCADO = 'Relatório possivelmente incompleto: o período atingiu o teto de 500 cobranças carregadas. Reduza o intervalo de datas e gere de novo.';

function renderBillingReportPdf(array $d) {
    require_once __DIR__ . '/event_report_pdf.php';
    $pdf = new ReportPdf($d);
    $h = $d['headline'];
    $pdf->cover($h[0][1], [$h[0][0], $h[0][2]], array_slice($h, 1));
    $pdf->section('Resumo', 'Total cobrado é a soma das cobranças. Créditos e estornos ficam fora dele.');
    if ($d['truncado']) $pdf->note(BILLING_TRUNCADO, 'alert');
    $pdf->note($d['summary']);
    if ($d['cards4'] !== $h) $pdf->cards($d['cards4']);       // sem filtro de evento são os mesmos números da faixa azul
    foreach (billingTables($d) as $b) {
        $pdf->section($b[0], $b[1]);
        if (!$b[3]) { $pdf->note('Nenhuma cobrança no período com estes filtros.'); continue; }
        $pdf->table($b[2], $b[3]);
    }
    if ($d['obs'] !== '') {
        $pdf->section('Observações gerais', 'Anotações incluídas por quem gerou o relatório.');
        foreach (preg_split('/\R+/u', $d['obs']) as $p) if (trim($p) !== '') $pdf->note($p);
    }
    $pdf->legend($d['glossary'], 'Azul: valor a cobrar do cliente, que é a fatia do evento. Preto: os outros valores, com sinal + nos créditos e - nos estornos.' . ($d['truncado'] ? ' Vermelho: aviso de relatório incompleto.' : ''));
    return $pdf->Output('S');
}

function renderBillingReportHtml(array $d, $pdfUrl = null, $htmlUrl = null) {
    $h = $d['headline'];
    $b = rhSection('Resumo', 'Total cobrado é a soma das cobranças. Créditos e estornos ficam fora dele.',
        ($d['truncado'] ? rhNota(BILLING_TRUNCADO, true) : '') . rhNota($d['summary']) . ($d['cards4'] !== $h ? rhCards($d['cards4']) : ''));   // sem filtro de evento são os mesmos números da faixa
    foreach (billingTables($d) as $t) $b .= rhSection($t[0], $t[1], $t[3] ? rhTable(array_column($t[2], 0), $t[3]) : rhNota('Nenhuma cobrança no período com estes filtros.'));
    if ($d['obs'] !== '') $b .= rhSection('Observações gerais', 'Anotações incluídas por quem gerou o relatório.', '<div class="note">' . nl2br(h($d['obs'])) . '</div>');
    return rhPage($d, [$h[0][1], [$h[0][0], $h[0][2]], array_slice($h, 1)], $b, $pdfUrl, $htmlUrl);
}

/** ?formato=pdf abre o PDF; formato=html baixa o .html; sem formato mostra na tela. */
function sendBillingReport(array $d, array $query) {
    $formato = $query['formato'] ?? '';
    $file = 'cobrancas-' . ($d['evento'] !== '' ? rSlug($d['evento']) . '-' : '') . date('Y-m-d');
    header('Cache-Control: private, no-store');
    if ($formato === 'pdf') {
        $pdf = renderBillingReportPdf($d);
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (!empty($query['download']) ? 'attachment' : 'inline') . '; filename="' . $file . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    if ($formato === 'html') {
        header('Content-Disposition: attachment; filename="' . $file . '.html"');
        echo renderBillingReportHtml($d);
        return;
    }
    // os botões levam TODOS os filtros e as observações, só trocando o formato
    unset($query['formato'], $query['download']);
    echo renderBillingReportHtml($d, '?' . http_build_query($query + ['formato' => 'pdf']), '?' . http_build_query($query + ['formato' => 'html']));
}
