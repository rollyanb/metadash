<?php
// includes/event_report_perf_pdf.php — PDF do relatório de performance do evento,
// no mesmo desenho do relatório dos negócios locais.
require_once __DIR__ . '/local_report_pdf.php';
require_once __DIR__ . '/event_diagnostico.php';

const EV_VERMELHO = '#B4442E', EV_VERMELHO_F = '#FBEDEA';

class EventPerfPdf extends LocalReportPdf
{
    // a seta "→" é removida pela limpeza de símbolos da base: vira "›"
    public function clean($s) { return parent::clean(str_replace('→', '›', (string)$s)); }

    function Footer() {
        $this->fit(13, 290, 130, $this->rodape !== '' ? $this->rodape : $this->meta['name'] . ' · ' . $this->meta['period'], '', 8, self::CINZA);
        $this->at(147, 290, 'Página ' . $this->PageNo() . ' de {nb}', '', 8, self::CINZA, 'R', 50);
    }

    public function poly(array $p, $cor) {
        $this->fill($cor); $k = $this->k; $h = $this->h; $s = '';
        foreach ($p as $i => $q) $s .= sprintf('%.2F %.2F %s ', $q[0] * $k, ($h - $q[1]) * $k, $i ? 'l' : 'm');
        $this->_out($s . 'h f');
    }

    /** Página nova com título. Devolve o y onde o conteúdo começa. */
    public function topo($titulo, $sub = '') {
        $this->AddPage(); $this->marca(13, 12, self::AZUL, '#FFFFFF', self::TINTA);
        $this->fit(97, 17, 100, $this->meta['name'] . ' · ' . $this->meta['period'], '', 9, self::CINZA, 'R');
        $this->rule(13, 23, 184, self::LINHA);
        $this->at(13, 37, $titulo, 'bold', 21, self::TINTA);
        if ($sub === '') return 45;
        return $this->para(13, 44, 184, $sub, 9.5, self::CINZA, 4.4) + 3;
    }

    /** Números em colunas com filete azul. $it = [valor, rótulo, apoio, cor?] */
    public function numeros($y, array $it, $cols) {
        $w = (184 - 4 * ($cols - 1)) / $cols;
        foreach ($it as $i => $c) {
            $x = 13 + ($i % $cols) * ($w + 4); $yy = $y + intdiv($i, $cols) * 24;
            $this->rule($x, $yy, $w, self::AZUL, .8);
            $this->fit($x, $yy + 9, $w, $c[0], 'bold', 17, $c[3] ?? self::TINTA);
            $this->fit($x, $yy + 14.5, $w, $c[1], 'bold', 9, self::TINTA);
            if (!empty($c[2])) $this->fit($x, $yy + 18.8, $w, $c[2], '', 8, self::CINZA);
        }
        return $y + ceil(count($it) / $cols) * 24;
    }

    /** Tabela: primeira coluna quebra em linhas; cabeçalho repete na página seguinte. */
    public function tabela($y, array $cols, array $rows, $titulo) {
        $head = function ($y) use ($cols) {
            $x = 13; foreach ($cols as $c) { $this->fit($x, $y, $c[1] - 1, $c[0], 'bold', 8, self::CINZA, $c[2]); $x += $c[1]; }
            $this->rule(13, $y + 2.5, 184, self::LINHA); return $y + 8;
        };
        $y = $head($y);
        foreach ($rows as $n => $r) {
            $f = !empty($r['total']) ? 'bold' : '';
            $nome = $this->lines($r['cells'][0], $cols[0][1] - 2, $f, 8.5);
            $extra = (count($nome) - 1) * 3.8 + (isset($r['sub']) ? 3.6 : 0);
            // o total nunca fica sozinho na página seguinte: a última linha vai junto
            $junto = ($n === count($rows) - 2 && !empty($rows[$n + 1]['total'])) ? 7.4 : 0;
            if ($y + $extra + $junto > 276) $y = $head($this->topo($titulo . ' (continuação)') + 3);
            $yy = $y; foreach ($nome as $l) { $this->at(13, $yy, $l, $f, 8.5, self::TINTA); $yy += 3.8; }
            if (isset($r['sub'])) $this->at(13, $yy - .2, $r['sub'], '', 7.2, self::CINZA);
            $x = 13 + $cols[0][1];
            for ($i = 1; $i < count($cols); $i++) { $this->fit($x, $y, $cols[$i][1] - 1, $r['cells'][$i], $f, 8.5, self::TINTA, $cols[$i][2]); $x += $cols[$i][1]; }
            $this->rule(13, $y + $extra + 2.8, 184, self::LINHA); $y += $extra + 7.4;
        }
        return $y;
    }

    /** Altura da caixa de uma perda, numa largura $w, e o texto já quebrado. */
    private function medir(array $p, $w, bool $parcial = false) {
        $titulo = $this->lines(evTitulo(['perdas' => [$p], 'parcial' => $parcial]), $w - 12, 'bold', 11);
        $h = 8 + count($titulo) * 5; $linhas = [];
        foreach ($p['blocos'] as $b) {
            $l = array_map(function ($t) use ($w) { return $this->lines($t, $w - 16, '', 8.8); }, $b[1]);
            $h += 5.6; foreach ($l as $x) $h += count($x) * 4.1 + .6;
            $linhas[] = [$b[0], $l];
        }
        return [$h, $linhas, $titulo];
    }

    public function caixaPerda($y, array $p, bool $parcial = false, $x = 17, $w = 176) {
        [$h, $linhas, $titulo] = $this->medir($p, $w, $parcial);
        $this->box($x, $y, $w, $h, 4, EV_VERMELHO_F);
        $this->rule($x, $y + 3, 1.2, EV_VERMELHO, $h - 6);
        $yy = $y + 7;
        foreach ($titulo as $t) { $this->at($x + 6, $yy, $t, 'bold', 11, EV_VERMELHO); $yy += 5; }
        $yy += .5;
        foreach ($linhas as $b) {
            $this->at($x + 6, $yy, $b[0], 'bold', 8.8, self::TINTA); $yy += 4.5;
            foreach ($b[1] as $l) { foreach ($l as $n => $t) { $this->at($x + ($n ? 9 : 6), $yy, ($n ? '' : '•  ') . $t, '', 8.8, self::TINTA); $yy += 4.1; } $yy += .6; }
            $yy += 1.1;
        }
        return $y + $h;
    }

    /**
     * Funil em pé, inteiro e contínuo à esquerda; cada caixa de perda fica só na coluna da direita, na altura
     * da sua passagem. $soltas devolve true quando o texto completo precisa ir para a página seguinte.
     * $v: cinco valores (int|null). A faixa nunca alarga (menor valor acumulado); o número escrito é o real.
     */
    public function funil($y, array $v, array $diag, &$soltas = null) {
        $teto = null; $base = null; $larg = [];
        foreach ($v as $x) {
            if ($x === null) { $larg[] = null; continue; }
            if ($base === null) $base = max(1, $x);
            $teto = min($teto === null ? 58 : $teto, $x > 0 ? min(58, max(1.5, 58 * $x / $base)) : 0);
            $larg[] = $teto;
        }
        $cx = 47;
        $perdas = $diag['perdas'] ?? []; $gs = array_column($perdas, 'etapa'); $parcial = !empty($diag['parcial']);
        $alt = count($perdas) > 1 ? 14.5 : 17;   // duas caixas: etapas um pouco mais juntas, para caber na página
        // Caixas completas na coluna da direita; se não couberem na página, ali fica só o "Fato" de cada uma
        // e o texto inteiro vai para a página seguinte ($soltas).
        foreach ([false, true] as $soltas) {
            $caixas = [];   // etapa => [perda, altura]
            foreach ($perdas as $p) {
                if ($soltas) $p['blocos'] = array_slice($p['blocos'], 0, 1);
                $caixas[$p['etapa']] = [$p, $this->medir($p, 112, $parcial)[0]];
            }
            $extra = array_sum(array_map(function ($c) { return $c[1] + 4; }, $caixas));
            if ($y + count($v) * $alt + 8 + $extra <= 276) break;
        }
        $this->box(13, $y, 184, count($v) * $alt + $extra + 8, 5, self::FUNDO);
        $y += 4;
        foreach ($v as $i => $x) {
            if (isset($caixas[$i])) {
                [$p, $h] = $caixas[$i]; $gap = $h + 4;
                $de = $larg[$i - 1] ?? null; $ate = $larg[$i] ?? null;
                if ($de !== null && $ate !== null)   // a passagem com a perda, sem interromper o desenho
                    $this->poly([[$cx - $de / 2, $y - .4], [$cx + $de / 2, $y - .4], [$cx + max(.8, $ate) / 2, $y + $gap + .4], [$cx - max(.8, $ate) / 2, $y + $gap + .4]], EV_VERMELHO);
                $this->caixaPerda($y + 2, $p, $parcial, 81, 112);
                $y += $gap;
            }
            $cor = in_array($i, $gs, true) ? EV_VERMELHO : self::AZUL;
            if ($larg[$i] === null) {
                for ($d = 2; $d < $alt - 2; $d += 3.2) $this->rule($cx, $y + $d, .4, '#CDD3DC', 1.8);
            } else {
                $a = $larg[$i]; $b = isset($caixas[$i + 1]) ? $a : ($larg[$i + 1] ?? $a);
                $this->poly([[$cx - $a / 2, $y + .4], [$cx + $a / 2, $y + .4], [$cx + max(.8, $b) / 2, $y + $alt - .4], [$cx - max(.8, $b) / 2, $y + $alt - .4]], $cor);
            }
            $this->at(83, $y + 7, EV_ETAPAS[$i][0], 'bold', 11, self::TINTA);
            $this->at(83, $y + 12.5, $x === null ? 'ainda não coletado' : EV_ETAPAS[$i][1], '', 8.5, self::CINZA);
            $this->fit(127, $y + 10.5, 33, $x === null ? 'sem dado' : lrInt($x), 'bold', $x === null ? 11 : 17, $x === null ? self::CINZA : self::TINTA, 'R');
            $ant = $i ? $v[$i - 1] : null;
            if ($ant > 0 && $x !== null) {
                $this->box(164, $y + 5, 29, 7.4, 3.7, in_array($i, $gs, true) ? EV_VERMELHO : '#FFFFFF');
                $this->fit(165, $y + 9.9, 27, number_format($x / $ant * 100, $x / $ant < .1 ? 1 : 0, ',', '.') . '% da anterior', 'bold', 8.5, in_array($i, $gs, true) ? '#FFFFFF' : self::TINTA, 'C');
            }
            if ($i < count($v) - 1) $this->rule(83, $y + $alt, 110, self::LINHA);
            $y += $alt;
        }
        return $y + 4;
    }

    /** Barras por dia, em faixas de até 14 dias na mesma escala. */
    public function graficos($y, array $daily, $chave, $titulo, $cor, $dinheiro) {
        $max = max(array_map(function ($r) use ($chave) { return $r['m'][$chave]; }, $daily)) ?: 1;
        foreach (array_chunk($daily, 14) as $faixa) {
            if ($y + 56 > 280) $y = $this->topo('Dia a dia (continuação)');
            $this->box(13, $y, 184, 56, 5, self::FUNDO);
            $rotulo = $titulo . (count($daily) > 14 ? ' · ' . date('d/m', strtotime($faixa[0]['date'])) . ' a ' . date('d/m', strtotime(end($faixa)['date'])) : '');
            $this->at(19, $y + 9, $rotulo, 'bold', 11, self::TINTA);
            $passo = 172 / max(10, count($faixa));
            foreach ($faixa as $i => $r) {
                $v = $r['m'][$chave]; $x = 19 + $i * $passo; $h = 30 * $v / $max;
                if ($v > 0) $this->box($x + $passo * .15, $y + 48 - max(.8, $h), $passo * .7, max(.8, $h), 1.2, $cor);
                $this->fit($x + .3, $y + 46.5 - max(0, $h), $passo - .6, $dinheiro ? number_format($v, 0, ',', '.') : lrInt($v), 'bold', 8, self::TINTA, 'C');
                $this->at($x, $y + 53, date('d/m', strtotime($r['date'])), '', 7.5, self::CINZA, 'C', $passo);
            }
            $y += 61;
        }
        return $y;
    }
}

/** $opc: rodape (texto) e soFunil (capa e funil apenas), usados nas amostras. */
function renderEventPerfPdf(array $d, array $opc = []): string {
    $pdf = new EventPerfPdf($d);
    $pdf->rodape = $opc['rodape'] ?? '';
    $m = $d['m']; $T = EventPerfPdf::TINTA; $C = EventPerfPdf::CINZA; $F = EventPerfPdf::FUNDO; $A = EventPerfPdf::AZUL;
    $L = EventPerfPdf::LINHA; $V = EventPerfPdf::VERDE;
    $v = evFunilCinco($d['funil'] ?? []);
    $diag = $d['diagnostico'] ?? ['perdas' => [], 'frases' => []];
    $cor = function ($k) use ($T, $V) { return $k === 'revenue' ? $V : ($k === 'alert' ? EV_VERMELHO : $T); };

    // ── 1: a resposta ── (a amostra só do funil não tem capa)
    if (empty($opc['soFunil'])) {
    $pdf->AddPage();
    $pdf->fill($A); $pdf->Rect(0, 0, 210, 116, 'F');
    $pdf->marca(13, 12, '#FFFFFF', $A, '#FFFFFF');
    $pdf->at(97, 15.5, $d['typeLabel'] . ' · ' . $d['period'], '', 9, '#FFFFFF', 'R', 100);
    if ($d['eventDate'] !== '—') $pdf->at(97, 20.5, 'Evento em ' . $d['eventDate'], 'bold', 9, '#FFFFFF', 'R', 100);
    $yn = 32;
    foreach (array_slice($pdf->lines($d['name'], 184, '', 15), 0, 2) as $l) { $pdf->at(13, $yn, $l, '', 15, '#FFFFFF'); $yn += 6.5; }

    if ($d['hasRevenue']) {
        $grande = $m['purchases']; $usado = 'Faturamento';
        $f1 = $m['purchases'] == 1 ? 'compra veio dos seus anúncios' : 'compras vieram dos seus anúncios';
        $f2 = 'somando ' . rMoney($m['revenue']) . ' em faturamento';
    } elseif ($m['leads'] > 0) {
        $grande = $m['leads']; $usado = 'Leads';
        $f1 = $m['leads'] == 1 ? 'cadastro veio dos seus anúncios' : 'cadastros vieram dos seus anúncios'; $f2 = '';
    } else {
        $grande = $m['impressions']; $usado = 'Impressões';
        $f1 = $grande == 1 ? 'vez seus anúncios apareceram' : 'vezes seus anúncios apareceram'; $f2 = '';
    }
    $pdf->fit(13, 74, 184, lrInt($grande), 'bold', 112, '#FFFFFF');
    $pdf->fit(13, 87, 184, $f1, 'bold', 19, '#FFFFFF');
    if ($f2 !== '') $pdf->fit(13, 96, 184, $f2, 'bold', 19, '#FFFFFF');
    $pdf->fit(13, 108, 184, 'Contas de anúncio: ' . ($d['accounts'] ? implode(' · ', $d['accounts']) : 'Meta Ads') . ' · Gerado em ' . $d['generated'], '', 8.5, '#FFFFFF');

    $trio = array_slice(array_values(array_filter($d['headline'], function ($h) use ($usado) { return $h[0] !== $usado; })), 0, 3);
    foreach ($trio as $i => $t) {
        $x = 13 + $i * 62.5; if ($i) $pdf->rule($x - 5, 124, .25, $L, 24);
        $pdf->at($x, 128, $t[0], 'bold', 9.5, $C);
        $pdf->fit($x, 139, 54, $t[1], 'bold', 23, $cor($t[3]));
        $pdf->fit($x, 145, 56, $t[2], '', 8.5, $C);
    }
    $resumo = $pdf->lines($d['summary'], 172, '', 10);
    $h = count($resumo) * 5 + 8;
    $pdf->box(13, 155, 184, $h, 4, $F);
    $y = 163; foreach ($resumo as $l) { $pdf->at(19, $y, $l, '', 10, $T); $y += 5; }
    $y = 155 + $h + 5;
    if ($d['budget'] > 0) {
        $pct = $d['budgetPct']; $c = $pct >= 90 ? EV_VERMELHO : $A; $left = $d['budget'] - $d['spendAll'];
        $pdf->box(13, $y, 184, 27, 4, $F);
        $pdf->at(19, $y + 9, 'Orçamento do evento (todo o período' . (semQuadroImposto($d['tax']) ? '' : ', tráfego sem imposto') . ')', 'bold', 9.5, $T);
        $pdf->at(100, $y + 9, number_format($pct, 1, ',', '.') . '% utilizado', 'bold', 11, $c, 'R', 91);
        $pdf->box(19, $y + 13, 172, 3.4, 1.7, $L);
        if ($pct > 0) $pdf->box(19, $y + 13, max(3.4, 172 * min(100, $pct) / 100), 3.4, 1.7, $c);
        $pdf->at(19, $y + 22.5, 'Usado ' . rMoney($d['spendAll']) . ' de ' . rMoney($d['budget']), '', 8.5, $C);
        $pdf->at(100, $y + 22.5, ($left >= 0 ? 'Restam ' : 'Excedido em ') . rMoney(abs($left)), 'bold', 8.5, $left >= 0 ? $T : EV_VERMELHO, 'R', 91);
        $y += 32;
    }
    if ($diag['perdas']) {
        $pdf->box(13, $y, 184, 20, 4, EV_VERMELHO_F);
        $pdf->fit(19, $y + 8.5, 172, evTitulo($diag), 'bold', 12, EV_VERMELHO);
        $pdf->at(19, $y + 15, 'A explicação está junto do funil, nas próximas páginas.', '', 9, $C);
    }

    }

    // ── 2: funil ──
    $y = $pdf->topo('Do anúncio até a compra', 'Só campanhas de vendas. São contagens de eventos, não de pessoas.');
    $y = $pdf->funil($y, $v, $diag, $soltas);
    if ($v[0] > 0 && $v[4] !== null) { $pdf->at(13, $y + 6, 'Do clique à compra: ' . number_format($v[4] / $v[0] * 100, 1, ',', '.') . '%.', 'bold', 10, $T); $y += 8; }
    foreach ($diag['frases'] as $f) {
        if ($y > 270) $y = $pdf->topo('Do anúncio até a compra (continuação)');
        $y = $pdf->para(13, $y + 5, 184, $f, 9.5, $C) - 4;
    }
    if ($soltas && $diag['perdas']) {
        $y = $pdf->topo(count($diag['perdas']) > 1 ? 'Quedas parecidas' : 'Onde a contagem cai');
        foreach ($diag['perdas'] as $p) $y = $pdf->caixaPerda($y, $p, !empty($diag['parcial'])) + 6;
    }

    if (!empty($opc['soFunil'])) return $pdf->Output('S');

    // ── 3: dinheiro e alcance ──
    $tax = $d['tax'];
    $y = $pdf->topo('Dinheiro e alcance', 'Quanto saiu em anúncios, o que voltou e como os anúncios foram vistos.');
    $secao = function ($titulo, array $it, $cols) use ($pdf, &$y, $T) {
        $pdf->at(13, $y + 3, $titulo, 'bold', 13, $T);
        $y = $pdf->numeros($y + 8, $it, $cols) + 3;
    };
    $semImp = semQuadroImposto($tax);
    $inv = [[rMoney($m['spend']), 'valor gasto em anúncios', 'tráfego pago']];
    if (!$semImp) $inv[] = [rMoney($tax['total']), 'valor gasto em imposto', 'ISS ' . rMoney($tax['iss']) . ' · PIS e COFINS ' . rMoney($tax['pis_cofins'])];
    if (!$semImp) $inv[] = [rMoney($tax['total_geral']), 'investimento total', 'anúncios + imposto'];
    if ($partes = partesContaMista($tax, $m['spend'])) $inv = [
        [rMoney($partes['dolar']), 'anúncios em dólar', 'sem imposto da Meta'],
        [rMoney($partes['real']), 'anúncios em real', 'parte com imposto'],
        [rMoney($partes['imposto']), 'valor gasto em imposto', 'só sobre a parte em real'],
        [rMoney($tax['total_geral']), 'investimento total', 'dólar + real + imposto'],
    ];
    $secao('Investimento', $inv, max(3, count($inv)));
    foreach (array_filter([$d['textoDolar'] ?? '', $d['dolarFrase'] ?? '']) as $texto) {
        $lin = $pdf->lines($texto, 172, '', 9);
        $pdf->box(13, $y, 184, count($lin) * 4.4 + 6, 4, $F);
        $yy = $y + 6.5; foreach ($lin as $l) { $pdf->at(19, $yy, $l, '', 9, $T); $yy += 4.4; }
        $y += count($lin) * 4.4 + 10;
    }
    if (!empty($d['retorno'])) {
        $r = $d['retorno'];
        if ($r['cartoes']) $secao('ROAS e ROI', array_map(function ($c) { return [$c[1], $c[0], $c[2]]; }, $r['cartoes']), 4);
        $y = $pdf->para(13, $y + 3, 184, $r['nota'], 9, $C) + 2;
    }
    $volta = [];
    if ($m['purchases'] > 0) $volta = [
        [lrInt($m['purchases']), 'compras', 'atribuídas pela Meta'],
        [rMoney($m['revenue']), 'faturamento', 'valor das compras', $m['revenue'] > 0 ? $V : $T],
        [rMoney($m['cpa']), 'custo por compra', 'tráfego ÷ compras'],
        [rMoney($m['ticket']), 'ticket médio', 'faturamento ÷ compras'],
    ];
    if ($m['leads'] > 0) array_push($volta, [lrInt($m['leads']), 'leads', 'cadastros captados'], [rMoney($m['cpl']), 'custo por lead', 'tráfego ÷ leads']);
    if ($volta) $secao('O que voltou', $volta, 3);
    $secao('Alcance e entrega', [
        [lrInt($m['impressions']), 'impressões', 'vezes na tela'], [lrInt($m['clicks']), 'cliques', 'cliques nos anúncios'],
        [rPct($m['ctr']), 'CTR', 'cliques a cada 100 exibições'], [rMoney($m['cpc']), 'CPC médio', 'custo por clique'],
        [rMoney($m['cpm']), 'CPM médio', 'custo por mil exibições'],
    ], 3);
    if (!$d['phases']) $pdf->para(13, $y + 4, 184, 'Este evento não tem campanhas vinculadas, por isso não há números de anúncios no período.', 10, $C);

    // ── 4: dia a dia ──
    if ($d['daily']) {
        $y = $pdf->topo('Dia a dia', 'Ritmo do gasto e do retorno. A tabela tem o valor exato.');
        $y = $pdf->graficos($y, $d['daily'], 'spend', 'Gasto em tráfego por dia (R$)', $A, true);
        if ($d['hasRevenue']) $y = $pdf->graficos($y, $d['daily'], 'revenue', 'Faturamento por dia (R$)', $V, true);
        elseif ($m['leads'] > 0) $y = $pdf->graficos($y, $d['daily'], 'leads', 'Leads por dia', $A, false);
        $rows = [];
        foreach ($d['daily'] as $r) { $x = $r['m'];
            $rows[] = ['cells' => [rDate($r['date']), rMoney($x['spend']), lrInt($x['clicks']), lrInt($x['purchases']), rMoney($x['revenue']), lrInt($x['leads']), $x['spend'] > 0 && $x['revenue'] > 0 ? rX($x['roas']) : '—']];
        }
        $rows[] = ['total' => true, 'cells' => ['Total', rMoney($m['spend']), lrInt($m['clicks']), lrInt($m['purchases']), rMoney($m['revenue']), lrInt($m['leads']), $d['hasRevenue'] ? rX($m['roas']) : '—']];
        if ($y > 250) $y = $pdf->topo('Dia a dia (continuação)');
        $pdf->tabela($y + 4, [['Data', 32, 'L'], ['Gasto', 32, 'R'], ['Cliques', 22, 'R'], ['Compras', 22, 'R'], ['Faturamento', 36, 'R'], ['Leads', 18, 'R'], ['ROAS', 22, 'R']], $rows, 'Dia a dia');
    }

    // ── 5: campanhas ──
    if ($d['phases']) {
        $y = $pdf->topo('Fases e campanhas', 'Agrupadas pelo objetivo na Meta, da maior para a menor em investimento.');
        foreach ($d['phases'] as $p) {
            $s = $p['m']; $hasP = $s['purchases'] > 0; $hasL = $s['leads'] > 0;
            $cols = [['Gasto', 20, 'R'], ['Cliques', 13, 'R'], ['CTR', 13, 'R']];
            if (!($hasP && $hasL)) $cols[] = ['CPC', 15, 'R'];
            if ($hasP) array_push($cols, ['Compras', 14, 'R'], ['Faturamento', 22, 'R'], ['Custo/compra', 19, 'R'], ['ROAS', 12, 'R']);
            if ($hasL) array_push($cols, ['Leads', 12, 'R'], ['Custo/lead', 17, 'R']);
            array_unshift($cols, ['Campanha', 184 - array_sum(array_column($cols, 1)), 'L']);
            $line = function ($nome, $x) use ($hasP, $hasL) {
                $c = [$nome, rMoney($x['spend']), lrInt($x['clicks']), rPct($x['ctr'])];
                if (!($hasP && $hasL)) $c[] = $x['clicks'] ? rMoney($x['cpc']) : '—';
                if ($hasP) array_push($c, lrInt($x['purchases']), rMoney($x['revenue']), $x['purchases'] ? rMoney($x['cpa']) : '—', $x['revenue'] > 0 ? rX($x['roas']) : '—');
                if ($hasL) array_push($c, lrInt($x['leads']), $x['leads'] ? rMoney($x['cpl']) : '—');
                return $c;
            };
            $rows = [];
            foreach ($p['campaigns'] as $c) $rows[] = ['cells' => $line($c['name'], $c['m']), 'sub' => $c['active'] ? 'Ativa' : 'Pausada'];
            if (count($rows) > 1) $rows[] = ['total' => true, 'cells' => $line('Total da fase', $s)];
            if ($y > 245) $y = $pdf->topo('Fases e campanhas (continuação)');
            $pdf->at(13, $y + 4, $p['label'], 'bold', 13, $T);
            $pdf->at(80, $y + 4, count($p['campaigns']) . ' campanha(s) · gasto ' . rMoney($s['spend']) . ' · ' . lrInt($s['impressions']) . ' impressões', '', 8.5, $C, 'R', 117);
            $y = $pdf->tabela($y + 12, $cols, $rows, 'Fases e campanhas') + 6;
        }
    }

    // ── 6: glossário ──
    $y = $pdf->topo('Como ler este relatório');
    $itens = array_merge($d['glossary'], [['Cores', 'Azul: etapa normal. Vermelho: onde a contagem mais cai, saldo negativo ou orçamento no limite. Verde: faturamento e resultado positivo.']]);
    foreach ($itens as $g) {
        if (count($pdf->lines($g[1], 135, '', 9.5)) * 4.6 + $y > 275) $y = $pdf->topo('Como ler este relatório (continuação)');
        $pdf->fit(13, $y + 5, 47, $g[0], 'bold', 9.5, $T);
        $fim = $pdf->para(62, $y + 5, 135, $g[1], 9.5, $C, 4.6);
        $pdf->rule(13, $fim - 1, 184, $L); $y = $fim + 3;
    }
    return $pdf->Output('S');
}
