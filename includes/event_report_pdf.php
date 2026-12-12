<?php
// includes/event_report_pdf.php — desenha os relatórios em PDF (vetorial, A4).
require_once __DIR__ . '/report_theme.php';
require_once __DIR__ . '/../lib/pdf/tfpdf.php';
require_once __DIR__ . '/../lib/pdf/font/unifont/ttfonts.php';

class ReportPdf extends tFPDF
{
    const L = 14;      // margem lateral
    const W = 182;     // largura útil
    const BOTTOM = 279;

    public $meta = [];
    private $section = 0;

    public function __construct(array $meta) {
        parent::__construct('P', 'mm', 'A4');
        $this->meta = $meta;
        $this->AddFont('Lato', '',  'Lato-Regular.ttf', true);
        $this->AddFont('Lato', 'B', 'Lato-Bold.ttf', true);
        $this->AddFont('LatoBlack', '', 'Lato-Black.ttf', true);
        $this->AddFont('Serif', '', 'DMSerifDisplay-Regular.ttf', true);
        $this->SetMargins(self::L, 14, self::L);
        $this->SetAutoPageBreak(false);
        $this->AliasNbPages();
        $this->SetTitle($meta['typeLabel'] . ' - ' . $this->clean($meta['name']), true);
        $this->SetCreator('MetaDash', true);
    }

    /* ── base ── */
    // Remove emojis e símbolos que as fontes não têm (nomes vindos da Meta costumam ter)
    public function clean($s) {
        $s = preg_replace('/[\x{2190}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200B}-\x{200F}\x{20E3}\x{E000}-\x{F8FF}\x{10000}-\x{10FFFF}]/u', '', (string)$s);
        return trim(preg_replace('/\s+/u', ' ', (string)$s));
    }
    private function rgb($k) { return sscanf(REPORT_COLORS[$k] ?? $k, '#%02x%02x%02x'); }
    public function fill($k) { list($r,$g,$b) = $this->rgb($k); $this->SetFillColor($r,$g,$b); }
    public function draw($k) { list($r,$g,$b) = $this->rgb($k); $this->SetDrawColor($r,$g,$b); }
    public function ink($k)  { list($r,$g,$b) = $this->rgb($k); $this->SetTextColor($r,$g,$b); }
    public function font($f, $size) {
        if ($f === 'serif') $this->SetFont('Serif', '', $size);
        elseif ($f === 'black') $this->SetFont('LatoBlack', '', $size);
        else $this->SetFont('Lato', $f === 'bold' ? 'B' : '', $size);
    }
    public function at($x, $y, $text, $font = '', $size = 9, $color = 'ink', $align = 'L', $w = 0, $track = 0) {
        $text = $this->clean($text);
        $this->font($font, $size); $this->ink($color);
        $width = $this->GetStringWidth($text) + $track * max(0, mb_strlen($text) - 1);
        if ($align === 'R') $x = $x + $w - $width; elseif ($align === 'C') $x = $x + ($w - $width) / 2;
        if ($track) $this->_out(sprintf('%.3F Tc', $track * $this->k));
        $this->Text($x, $y, $text);
        if ($track) $this->_out('0 Tc');
    }
    // texto que encolhe até caber
    public function fit($x, $y, $w, $text, $font, $size, $color = 'ink', $align = 'L') {
        $this->font($font, $size);
        while ($size > 6 && $this->GetStringWidth($this->clean($text)) > $w) { $size -= .5; $this->font($font, $size); }
        $this->at($x, $y, $text, $font, $size, $color, $align, $w);
    }
    public function lines($text, $w, $font = '', $size = 9) {
        $this->font($font, $size);
        $out = []; $line = '';
        foreach (explode(' ', $this->clean($text)) as $word) {
            $try = $line === '' ? $word : "$line $word";
            if ($this->GetStringWidth($try) <= $w) { $line = $try; continue; }
            if ($line !== '') $out[] = $line;
            while ($this->GetStringWidth($word) > $w && mb_strlen($word) > 1) { // palavra longa (nomes_com_sublinhado)
                $n = mb_strlen($word) - 1;
                while ($n > 1 && $this->GetStringWidth(mb_substr($word, 0, $n)) > $w) $n--;
                $out[] = mb_substr($word, 0, $n); $word = mb_substr($word, $n);
            }
            $line = $word;
        }
        if ($line !== '') $out[] = $line;
        return $out ?: [''];
    }
    public function para($x, $y, $w, $text, $size = 9, $color = 'muted', $lh = 4.4, $font = '') {
        foreach ($this->lines($text, $w, $font, $size) as $l) { $this->at($x, $y, $l, $font, $size, $color); $y += $lh; }
        return $y;
    }
    public function box($x, $y, $w, $h, $r, $fill, $border = null) {
        $this->fill($fill); if ($border) { $this->draw($border); $this->SetLineWidth(.25); }
        $r = max(0, min($r, $w / 2, $h / 2));
        $k = $this->k; $hp = $this->h; $a = 4/3 * (sqrt(2) - 1);
        $curve = function ($x1,$y1,$x2,$y2,$x3,$y3) use ($k,$hp) {
            $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x1*$k, ($hp-$y1)*$k, $x2*$k, ($hp-$y2)*$k, $x3*$k, ($hp-$y3)*$k));
        };
        $line = function ($px,$py) use ($k,$hp) { $this->_out(sprintf('%.2F %.2F l', $px*$k, ($hp-$py)*$k)); };
        $this->_out(sprintf('%.2F %.2F m', ($x+$r)*$k, ($hp-$y)*$k));
        $line($x+$w-$r, $y); $curve($x+$w-$r+$r*$a,$y, $x+$w,$y+$r-$r*$a, $x+$w,$y+$r);
        $line($x+$w, $y+$h-$r); $curve($x+$w,$y+$h-$r+$r*$a, $x+$w-$r+$r*$a,$y+$h, $x+$w-$r,$y+$h);
        $line($x+$r, $y+$h); $curve($x+$r-$r*$a,$y+$h, $x,$y+$h-$r+$r*$a, $x,$y+$h-$r);
        $line($x, $y+$r); $curve($x,$y+$r-$r*$a, $x+$r-$r*$a,$y, $x+$r,$y);
        $this->_out($border ? 'b' : 'f');
    }
    public function rule($x, $y, $w, $color = 'line', $thick = .25) { $this->fill($color); $this->Rect($x, $y, $w, $thick, 'F'); }

    /* ── cabeçalho e rodapé ── */
    function Header() {
        if ($this->page == 1) return;
        $this->fill('paper'); $this->Rect(0, 0, 210, 297, 'F');
        $this->fill('brand'); $this->Rect(0, 0, 210, 17, 'F');
        $this->fill('gold');  $this->Rect(0, 17, 210, .6, 'F');
        $this->at(self::L, 10.8, 'METADASH', 'black', 8, '#FFFFFF', 'L', 0, .6);
        $this->fit(48, 8.2, 96, $this->meta['name'], 'bold', 8.5, '#FFFFFF');
        $this->at(48, 12.8, $this->meta['typeLabel'], '', 7, '#BFCBF0');
        $this->at(146, 8.2, 'Período', '', 7, '#BFCBF0', 'R', 50);
        $this->at(146, 12.8, $this->meta['period'], 'bold', 8, '#FFFFFF', 'R', 50);
        $this->SetY(26);
    }
    function Footer() {
        if ($this->page == 1) return;
        $this->rule(self::L, 284, self::W);
        $this->at(self::L, 289.5, 'Gerado em ' . $this->meta['generated'] . ' pelo MetaDash · Next Management', '', 7, 'muted');
        $this->font('bold', 7.5); $this->ink('accent');
        $this->SetXY(166, 286.3); $this->Cell(30, 4.5, 'Página ' . $this->PageNo() . ' de {nb}', 0, 0, 'R');
    }
    public function newPage() { $this->AddPage(); $this->y = 26; }
    public function ensure($h) { if ($this->y + $h > self::BOTTOM) { $this->newPage(); return true; } return false; }

    /* ── blocos ── */
    public function cover() {
        $m = $this->meta;
        $this->AddPage();
        $this->fill('brand'); $this->Rect(0, 0, 210, 297, 'F');
        $this->draw('gold'); $this->SetLineWidth(.35); $this->Rect(8, 8, 194, 281, 'D');
        $this->at(20, 28, 'METADASH', 'black', 12, '#FFFFFF', 'L', 0, 1.4);
        $this->at(20, 34, 'Next Management', '', 8.5, '#BFCBF0');
        $this->at(110, 28, mb_strtoupper($m['typeLabel']), 'bold', 8.5, 'gold', 'R', 80, .5);

        $size = 34; $lines = $this->lines($m['name'], 168, 'serif', $size);
        while (count($lines) > 3 && $size > 20) { $size -= 3; $lines = $this->lines($m['name'], 168, 'serif', $size); }
        $y = 78; $this->fill('gold'); $this->Rect(20, $y - 20, 18, .9, 'F');
        foreach ($lines as $l) { $this->at(20, $y, $l, 'serif', $size, '#FFFFFF'); $y += $size * .43; }

        $y += 6;
        $info = $m['info'] ?? [['Período analisado', $m['period']], ['Data do evento', $m['eventDate']],
                 ['Contas de anúncio', $m['accounts'] ? implode(' · ', $m['accounts']) : 'Meta Ads'], ['Gerado em', $m['generated']]];
        foreach ($info as $i) {
            $this->at(20, $y, mb_strtoupper($i[0]), 'bold', 7, 'gold', 'L', 0, .35);
            $y = $this->para(70, $y, 118, $i[1], 9.5, '#FFFFFF', 4.8) + 3.2;
        }

        $top = 190;
        $this->box(20, $top, 170, 78, 4, 'paper');
        $this->at(28, $top + 10, 'NÚMEROS PRINCIPAIS', 'bold', 7.5, 'accent', 'L', 0, .5);
        foreach ($m['headline'] as $i => $h) {
            $x = 28 + ($i % 2) * 80; $yy = $top + 22 + intdiv($i, 2) * 27;
            $this->at($x, $yy, $h[0], 'bold', 8, 'muted');
            $this->fit($x, $yy + 9, 72, $h[1], 'black', 19, $h[3]);
            $this->fit($x, $yy + 14.5, 74, $h[2], '', 7.2, 'muted');
        }
    }

    public function section($title, $explain, $minBody = 30) {
        $lines = $this->lines($explain, self::W - 14, '', 8.6);
        $h = 12 + count($lines) * 4.2 + 3;
        $this->ensure($h + $minBody);
        if ($this->y > 27) $this->y += 4;
        $this->section++;
        $y = $this->y;
        $this->box(self::L, $y, 10, 10, 2.4, 'brand');
        $this->at(self::L, $y + 6.4, sprintf('%02d', $this->section), 'bold', 8.5, 'gold', 'C', 10);
        $this->at(self::L + 14, $y + 7.2, $title, 'serif', 16, 'accent');
        $yy = $y + 15;
        foreach ($lines as $l) { $this->at(self::L + 14, $yy, $l, '', 8.6, 'muted'); $yy += 4.2; }
        $this->rule(self::L, $yy - 2.2, self::W, 'line', .2);
        $this->y = $yy + 1;
    }

    // cartões [rótulo, valor, explicação, cor]
    public function cards(array $items, $cols = 4, $h = 27) {
        $gap = 3.5;
        foreach (array_chunk($items, $cols) as $row) {
            $this->ensure($h + $gap);
            $n = count($row); $w = (self::W - $gap * ($n - 1)) / $n;
            foreach ($row as $i => $c) {
                $x = self::L + $i * ($w + $gap); $y = $this->y;
                $this->box($x, $y, $w, $h, 3, 'card', 'line');
                $this->fit($x + 4, $y + 6.5, $w - 8, $c[0], 'bold', 7.8, 'muted');
                $this->fit($x + 4, $y + 15, $w - 8, $c[1], 'black', 15, $c[3] ?? 'ink');
                $yy = $y + 20;
                foreach (array_slice($this->lines($c[2], $w - 8, '', 6.6), 0, 2) as $l) { $this->at($x + 4, $yy, $l, '', 6.6, 'muted'); $yy += 3.1; }
            }
            $this->y += $h + $gap;
        }
    }

    public function note($text, $color = 'accent') {
        $lines = $this->lines($text, self::W - 14, '', 9.2);
        $h = count($lines) * 4.8 + 6;
        $this->ensure($h + 3);
        $this->box(self::L, $this->y, self::W, $h, 2.5, 'soft');
        $this->fill($color); $this->Rect(self::L + 3, $this->y + 3, 1, $h - 6, 'F');
        $y = $this->y + 6.8;
        foreach ($lines as $l) { $this->at(self::L + 8, $y, $l, '', 9.2, 'ink'); $y += 4.8; }
        $this->y += $h + 4;
    }

    /**
     * Tabela com quebra de página e cabeçalho repetido.
     * $cols: [[título, largura, alinhamento]]. Linha: ['cells'=>[...], 'sub'=>?, 'colors'=>[i=>cor], 'total'=>bool]
     * A primeira coluna quebra em várias linhas.
     * 'subs' => [linhas]: detalhes abaixo da primeira célula, na largura toda da tabela.
     */
    public function table(array $cols, array $rows, callable $onBreak = null) {
        $head = function () use ($cols) {
            $this->box(self::L, $this->y, self::W, 8, 1.8, 'soft');
            $this->rule(self::L, $this->y + 7.8, self::W, 'gold', .3);
            $x = self::L;
            foreach ($cols as $c) { $this->at($x + 2.5, $this->y + 5.2, $c[0], 'bold', 7, 'muted', $c[2], $c[1] - 5); $x += $c[1]; }
            $this->y += 8.6;
        };
        $this->ensure(10 + min(count($rows), 8) * 7.8); $head(); // não começa tabela com poucas linhas no pé
        foreach ($rows as $n => $r) {
            $bold = !empty($r['total']);
            $first = $this->lines($r['cells'][0], $cols[0][1] - 5, $bold ? 'bold' : '', 7.8);
            $subs = [];
            foreach ($r['subs'] ?? [] as $s) foreach ($this->lines($s, self::W - 6, '', 6.5) as $l) $subs[] = $l;
            // detalhes começam abaixo do nome, para não passar por cima das outras colunas
            $h = max(7.4, count($first) * 3.7 + 3.6 + (isset($r['sub']) ? 3.4 : 0) + count($subs) * 3.3);
            // a linha de total nunca fica sozinha na página seguinte
            $need = $h + (!empty($rows[$n + 1]['total']) && $n + 2 === count($rows) ? 11 : 0);
            if ($this->y + $need > self::BOTTOM) { $this->newPage(); if ($onBreak) $onBreak(); $head(); }
            $this->fill($bold ? 'soft' : 'card'); $this->Rect(self::L, $this->y, self::W, $h, 'F');
            $this->rule(self::L, $this->y + $h - .2, self::W, 'line', .2);
            $ty = $this->y + 4.8;
            foreach ($first as $l) { $this->at(self::L + 2.5, $ty, $l, $bold ? 'bold' : '', 7.8, 'ink'); $ty += 3.7; }
            if (isset($r['sub'])) $this->at(self::L + 2.5, $ty - .1, $r['sub'], '', 6.5, 'muted');
            foreach ($subs as $l) { $this->at(self::L + 2.5, $ty - .2, $l, '', 6.5, 'muted'); $ty += 3.3; }
            $x = self::L + $cols[0][1];
            for ($i = 1; $i < count($cols); $i++) {
                $this->fit($x + 1.5, $this->y + 4.8, $cols[$i][1] - 3, $r['cells'][$i], $bold ? 'bold' : '', 7.8, $r['colors'][$i] ?? 'ink', $cols[$i][2]);
                $x += $cols[$i][1];
            }
            $this->y += $h;
        }
        $this->y += 5;
    }

    // texto na vertical, lendo de baixo para cima, começando em ($x, $y)
    public function vertical($x, $y, $text, $font = '', $size = 6, $color = 'ink') {
        $this->font($font, $size);
        $px = $x * $this->k; $py = ($this->h - $y) * $this->k;
        $this->_out(sprintf('q 0 1 -1 0 %.2F %.2F cm', $px + $py, $py - $px));
        $this->at($x, $y, $text, $font, $size, $color);
        $this->_out('Q');
    }

    // Gráfico de barras com o valor de CADA dia sobre a coluna. Períodos longos são
    // divididos em faixas de até 31 dias, todas na mesma escala.
    public function bars(array $points, $title, $color, $money = true) {
        $vals = array_column($points, 1); $max = max($vals) ?: 1;
        $best = array_search(max($vals), $vals);
        $n = count($points);
        $wide = $n <= 12;                       // poucos dias: valor deitado
        $per = (int)ceil($n / max(1, ceil($n / 31)));
        $fmt = function ($v) use ($money) { return $money ? 'R$ ' . number_format($v, 2, ',', '.') : rInt($v); };
        foreach (array_chunk($points, max(1, $per)) as $part => $chunk) {
            $H = $wide ? 54 : 68;
            $this->ensure($H + 4);
            $y = $this->y;
            $this->box(self::L, $y, self::W, $H, 3, 'card', 'line');
            $this->fill($color); $this->Rect(self::L + 5, $y + 4.6, 3, 3, 'F');
            $range = $n > $per ? ' · ' . $chunk[0][0] . ' a ' . $chunk[count($chunk) - 1][0] : '';
            $this->at(self::L + 10.5, $y + 7.3, $title . $range, 'bold', 8.5, 'ink');
            if (!$part) $this->at(self::L + 90, $y + 7.3, 'Maior dia: ' . ($money ? rMoney($vals[$best]) : rInt($vals[$best])) . ' em ' . $points[$best][0], '', 7.2, 'muted', 'R', 87);
            $x0 = self::L + 4; $w = self::W - 8;
            $base = $y + $H - ($wide ? 8 : 11);
            $area = $wide ? $H - 24 : $H - 11 - 11 - 17;   // sobra no topo para o valor
            $slot = $w / max($per, 1); $bw = min($wide ? 12 : 4.4, $slot * .72);
            for ($g = 1; $g <= 3; $g++) $this->rule($x0, $base - $area * $g / 3, $w, 'soft', .25); // grade leve, antes das barras
            $this->rule($x0, $base, $w, 'line');
            foreach ($chunk as $i => $p) {
                $bh = $p[1] > 0 ? max(.8, $p[1] / $max * $area) : 0;
                $cx = $x0 + $i * $slot + $slot / 2; $x = $cx - $bw / 2;
                if ($bh) $this->box($x, $base - $bh, $bw, $bh, min(1.1, $bh / 2), $color);
                $label = $fmt($p[1]); $tone = $p[1] > 0 ? 'ink' : 'muted';
                if ($wide) {
                    $this->fit($cx - $slot / 2 + .3, $base - $bh - 1.6, $slot - .6, $label, 'bold', 7, $tone, 'C');
                    $this->at($cx - $slot / 2, $base + 4.5, $p[0], '', 6.4, 'muted', 'C', $slot);
                } else {
                    $this->vertical($cx + .75, $base - $bh - 1.2, $label, 'bold', 5.9, $tone);
                    $this->font('', 5.6);
                    $this->vertical($cx + .7, $base + 1.2 + $this->GetStringWidth($p[0]), $p[0], '', 5.6, 'muted');
                }
            }
            $this->y = $y + $H + 4;
        }
    }

    public function legend(array $glossary) {
        $colors = $this->meta['colorLegend'] ?? REPORT_COLOR_LEGEND;
        $need = count($colors) * 7 + 16; // glossário e cores ficam juntos
        foreach ($glossary as $g) $need += count($this->lines($g[1], 128, '', 8.4)) * 4.2 + 4.4;
        $this->section('Como ler este relatório', 'Significado de cada número e de cada cor usada nas páginas anteriores.', $need);
        foreach ($glossary as $g) {
            $lines = $this->lines($g[1], 128, '', 8.4);
            $h = count($lines) * 4.2 + 4.4;
            $this->ensure($h);
            $this->fit(self::L + 2, $this->y + 5, 46, $g[0], 'bold', 8.4, 'ink');
            $yy = $this->y + 5; foreach ($lines as $l) { $this->at(self::L + 52, $yy, $l, '', 8.4, 'muted'); $yy += 4.2; }
            $this->y += $h; $this->rule(self::L, $this->y, self::W, 'line', .2);
        }
        $this->y += 5; $this->ensure(count($colors) * 7 + 12);
        $h = count($colors) * 7 + 11;
        $this->box(self::L, $this->y, self::W, $h, 3, 'card', 'line');
        $this->at(self::L + 5, $this->y + 7, 'CORES', 'bold', 7.5, 'accent', 'L', 0, .5);
        $yy = $this->y + 14;
        foreach ($colors as $c) {
            $this->box(self::L + 5, $yy - 3.2, 4, 4, 1, $c[0]);
            $this->at(self::L + 12, $yy, $c[1], 'bold', 8.2, 'ink');
            $this->at(self::L + 36, $yy, $c[2], '', 8.2, 'muted');
            $yy += 7;
        }
        $this->y += $h + 4;
    }
}

function renderEventReportPdf(array $d) {
    $pdf = new ReportPdf($d);
    $m = $d['m'];
    $pdf->cover();
    $pdf->newPage();

    $pdf->section('Resumo executivo', 'Os quatro números que respondem quanto foi investido e o que voltou no período.', 45);
    $pdf->note($d['summary']);
    $pdf->cards($d['headline'], 4, 28);

    $pdf->section('Investimento e orçamento', $d['tax']['sem_imposto'] ? 'Quanto saiu em anúncios e quanto do orçamento do evento já foi usado.' : 'Quanto saiu em anúncios, quanto a Meta acrescenta de impostos e quanto do orçamento do evento já foi usado.', 34);
    $cartoes = [
        ['Gasto em tráfego', rMoney($m['spend']), 'Valor aplicado nos anúncios', 'ink'],
        ['Investimento total', rMoney($d['tax']['total_geral']), $d['tax']['sem_imposto'] ? 'Gasto em tráfego' : 'Tráfego + impostos', 'ink'],
    ];
    if (!$d['tax']['sem_imposto']) array_splice($cartoes, 1, 0, [['Impostos da Meta', rMoney($d['tax']['total']), 'ISS ' . rMoney($d['tax']['iss']) . ' · PIS e COFINS ' . rMoney($d['tax']['pis_cofins']), 'ink']]);
    $pdf->cards($cartoes, count($cartoes), 27);
    if (!empty($d['textoDolar'])) $pdf->note($d['textoDolar']);
    if ($d['budget'] > 0) {
        $pdf->ensure(28); $y = $pdf->GetY(); $pct = $d['budgetPct']; $col = $pct >= 90 ? 'alert' : 'accent';
        $pdf->box(14, $y, 182, 25, 3, 'card', 'line');
        $pdf->at(19, $y + 7.5, 'Orçamento do evento (todo o período, tráfego sem imposto)', 'bold', 8.4, 'ink');
        $pdf->at(110, $y + 7.5, number_format($pct, 1, ',', '.') . '% utilizado', 'black', 11, $col, 'R', 81);
        $pdf->box(19, $y + 11, 172, 3.4, 1.7, 'soft');
        if ($pct > 0) $pdf->box(19, $y + 11, max(3.4, 172 * min(100, $pct) / 100), 3.4, 1.7, $col);
        $pdf->at(19, $y + 20.5, 'Usado ' . rMoney($d['spendAll']) . ' de ' . rMoney($d['budget']), '', 8, 'muted');
        $left = $d['budget'] - $d['spendAll'];
        $pdf->at(110, $y + 20.5, ($left >= 0 ? 'Restam ' : 'Excedido em ') . rMoney(abs($left)), 'bold', 8, $left >= 0 ? 'ink' : 'alert', 'R', 81);
        $pdf->SetY($y + 29);
    }

    $pdf->section('Alcance e entrega', 'Como os anúncios foram vistos: volume de exibições, interesse gerado e o custo dessa entrega.', 30);
    $pdf->cards([
        ['Impressões', rInt($m['impressions']), 'Exibições dos anúncios', 'ink'],
        ['Cliques', rInt($m['clicks']), 'Cliques nos anúncios', 'ink'],
        ['CTR', rPct($m['ctr']), 'Cliques a cada 100 exibições', 'ink'],
        ['CPC médio', rMoney($m['cpc']), 'Custo por clique', 'ink'],
        ['CPM médio', rMoney($m['cpm']), 'Custo por mil exibições', 'ink'],
    ], 5, 27);

    if ($m['purchases'] > 0 || $m['leads'] > 0) {
        $pdf->section('Conversões', 'O que o público fez depois do anúncio: compras e cadastros atribuídos pela Meta.', 30);
        if ($m['purchases'] > 0) $pdf->cards([
            ['Compras', rInt($m['purchases']), 'Compras atribuídas', 'ink'],
            ['Faturamento', rMoney($m['revenue']), 'Valor das compras', $m['revenue'] > 0 ? 'revenue' : 'ink'],
            ['Custo por compra', rMoney($m['cpa']), 'Tráfego ÷ compras', 'ink'],
            ['Ticket médio', rMoney($m['ticket']), 'Faturamento ÷ compras', 'ink'],
            ['ROI', number_format($m['roi'], 1, ',', '.') . '%', 'Sobre o tráfego, sem imposto', $m['roi'] >= 0 ? 'revenue' : 'alert'],
        ], 5, 27);
        if ($m['leads'] > 0) $pdf->cards([
            ['Leads', rInt($m['leads']), 'Cadastros captados', 'ink'],
            ['Custo por lead', rMoney($m['cpl']), 'Tráfego ÷ leads', 'ink'],
        ], 2, 27);
    }

    if ($d['daily']) {
        $pdf->section('Evolução dia a dia', 'Ritmo de investimento e retorno em cada data do período. O gráfico mostra a tendência e a tabela, o valor exato.', 58);
        $pts = function ($k) use ($d) { return array_map(function ($r) use ($k) { return [date('d/m', strtotime($r['date'])), $r['m'][$k]]; }, $d['daily']); };
        $pdf->bars($pts('spend'), 'Gasto em tráfego por dia', 'spend');
        if ($d['hasRevenue']) $pdf->bars($pts('revenue'), 'Faturamento por dia', 'revenue');
        elseif ($m['leads'] > 0) $pdf->bars($pts('leads'), 'Leads por dia', 'accent', false);
        $rows = [];
        foreach ($d['daily'] as $r) { $x = $r['m'];
            $rows[] = ['cells'=>[rDate($r['date']), rMoney($x['spend']), rInt($x['clicks']), rInt($x['purchases']), rMoney($x['revenue']), rInt($x['leads']), $x['spend'] > 0 && $x['revenue'] > 0 ? rX($x['roas']) : '—'],
                       'colors'=>[4 => $x['revenue'] > 0 ? 'revenue' : 'muted']];
        }
        $rows[] = ['total'=>true, 'cells'=>['Total', rMoney($m['spend']), rInt($m['clicks']), rInt($m['purchases']), rMoney($m['revenue']), rInt($m['leads']), $d['hasRevenue'] ? rX($m['roas']) : '—'], 'colors'=>[4 => $d['hasRevenue'] ? 'revenue' : 'muted']];
        $pdf->table([['Data',30,'L'],['Gasto',32,'R'],['Cliques',22,'R'],['Compras',22,'R'],['Faturamento',36,'R'],['Leads',20,'R'],['ROAS',20,'R']], $rows);
    }

    if ($d['phases']) {
        $pdf->section('Fases e campanhas', 'Campanhas agrupadas pelo objetivo configurado na Meta, da maior para a menor em investimento.', 45);
        foreach ($d['phases'] as $p) {
            $s = $p['m']; $hasP = $s['purchases'] > 0; $hasL = $s['leads'] > 0;
            $title = function ($cont = false) use ($pdf, $p, $s) {
                $y = $pdf->GetY();
                $pdf->at(14, $y + 5, $p['label'] . ($cont ? ' (continuação)' : ''), 'serif', 12.5, 'ink');
                $pdf->at(100, $y + 4.8, count($p['campaigns']) . ' campanha(s) · gasto ' . rMoney($s['spend']) . ' · ' . rInt($s['impressions']) . ' impressões', '', 7.4, 'muted', 'R', 96);
                $pdf->SetY($y + 8);
            };
            // com compras entra o Faturamento: as outras colunas encolhem para o nome não sumir
            $cols = [['Gasto',$hasP?21:23,'R'],['Cliques',$hasP?13:15,'R'],['CTR',$hasP?12:14,'R']];
            if (!($hasP && $hasL)) $cols[] = ['CPC',$hasP?15:17,'R'];
            if ($hasP) array_push($cols, ['Compras',14,'R'], ['Faturamento',23,'R'], ['Custo/compra',20,'R'], ['ROAS',13,'R']);
            if ($hasL) array_push($cols, ['Leads',$hasP?11:13,'R'], ['Custo/lead',$hasP?17:18,'R']);
            array_unshift($cols, ['Campanha', 182 - array_sum(array_column($cols, 1)), 'L']);
            $rows = [];
            $line = function ($name, $x) use ($hasP, $hasL) {
                $c = [$name, rMoney($x['spend']), rInt($x['clicks']), rPct($x['ctr'])];
                if (!($hasP && $hasL)) $c[] = $x['clicks'] ? rMoney($x['cpc']) : '—';
                if ($hasP) array_push($c, rInt($x['purchases']), rMoney($x['revenue']), $x['purchases'] ? rMoney($x['cpa']) : '—', $x['revenue'] > 0 ? rX($x['roas']) : '—');
                if ($hasL) array_push($c, rInt($x['leads']), $x['leads'] ? rMoney($x['cpl']) : '—');
                return $c;
            };
            foreach ($p['campaigns'] as $c) $rows[] = ['cells'=>$line($c['name'], $c['m']), 'sub'=>$c['active'] ? 'Ativa' : 'Pausada'];
            if (count($rows) > 1) $rows[] = ['total'=>true, 'cells'=>$line('Total da fase', $s)];
            // título e começo da tabela sempre na mesma página (mesma conta usada em table())
            $pdf->ensure(8 + 10 + min(count($rows), 8) * 7.8);
            $title();
            $pdf->table($cols, $rows, function () use ($title) { $title(true); });
        }
    } else {
        $pdf->note('Este evento não tem campanhas vinculadas, por isso não há números de anúncios no período.', 'gold');
    }

    $pdf->legend($d['glossary']);
    return $pdf->Output('S');
}

function renderFinancialReportPdf(array $d) {
    $pdf = new ReportPdf($d);
    $pdf->cover();
    $pdf->newPage();
    $pdf->section('Resumo financeiro', 'Tudo o que entrou, tudo o que saiu e o que sobrou no evento.', 45);
    $pdf->note($d['summary'], !$d['in'] ? 'gold' : ($d['result'] >= 0 ? 'revenue' : 'alert'));
    $pdf->cards($d['headline'], 4, 28);

    if ($d['cats']) {
        $pdf->section('Para onde foi o dinheiro', 'Despesas somadas por categoria, com a participação de cada uma no total.', 30);
        $rows = [];
        foreach ($d['cats'] as $k => $v) $rows[] = ['cells'=>[$k, rMoney($v), $d['totalOut'] > 0 ? rPct($v / $d['totalOut'] * 100) : '—']];
        $pdf->table([['Categoria',112,'L'],['Valor',42,'R'],['Participação',28,'R']], $rows);
    }
    foreach ([['Entradas','Receitas lançadas no evento.','in','totalIn','revenue'], ['Despesas','Custos lançados, incluindo anúncios e impostos calculados automaticamente.','out','totalOut','ink']] as $b) {
        $pdf->section($b[0], $b[1], 30);
        if (!$d[$b[2]]) { $pdf->note('Nenhum lançamento registrado.', 'gold'); continue; }
        $rows = [];
        foreach ($d[$b[2]] as $e) $rows[] = ['cells'=>[$e['desc'], $e['cat'], $e['date'], rMoney($e['amount'])], 'colors'=>[3=>$b[4]]];
        $rows[] = ['total'=>true, 'cells'=>['Total de ' . mb_strtolower($b[0]), '', '', rMoney($d[$b[3]])], 'colors'=>[3=>$b[4]]];
        $pdf->table([['Descrição',74,'L'],['Categoria',46,'L'],['Data',28,'L'],['Valor',34,'R']], $rows);
    }
    $pdf->legend($d['glossary']);
    return $pdf->Output('S');
}
