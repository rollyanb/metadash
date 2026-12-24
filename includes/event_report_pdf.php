<?php
// includes/event_report_pdf.php — base dos PDFs (vetorial, A4) e o relatório financeiro.
// Desenho: página branca, marca e contexto no alto, números com filete azul e quadros cinza-claros.
require_once __DIR__ . '/../lib/pdf/tfpdf.php';
require_once __DIR__ . '/../lib/pdf/font/unifont/ttfonts.php';

class ReportPdf extends tFPDF
{
    const AZUL = '#2F5BEA', TINTA = '#0F172A', CINZA = '#5B6677', FUNDO = '#F7F8FA', LINHA = '#E4E7EC', VERDE = '#17754F';
    const VERMELHO = '#B4442E', VERMELHO_F = '#FBEDEA';
    // nomes de cor que vêm prontos nos dados (a tela usa os mesmos nomes, com a paleta de report_theme.php)
    const CORES = ['ink' => self::TINTA, 'muted' => self::CINZA, 'accent' => self::AZUL, 'spend' => self::AZUL, 'revenue' => self::VERDE,
                   'alert' => self::VERMELHO, 'line' => self::LINHA];
    const L = 13;      // margem lateral
    const W = 184;     // largura útil
    const TOPO = 31;   // começo do conteúdo nas páginas de dentro
    const FIM = 281;   // fim do conteúdo; o rodapé fica em 290

    public $meta = [];
    private $pendente = null;   // seção aberta, com o título ainda por escrever
    private $titulo = '';       // seção atual, repetida quando a tabela continua na página seguinte

    public function __construct(array $meta) {
        parent::__construct('P', 'mm', 'A4');
        $this->meta = $meta;
        $this->AddFont('Lato', '',  'Lato-Regular.ttf', true);
        $this->AddFont('Lato', 'B', 'Lato-Bold.ttf', true);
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
    private function rgb($k) { return sscanf(self::CORES[$k] ?? $k, '#%02x%02x%02x'); }
    public function fill($k) { list($r,$g,$b) = $this->rgb($k); $this->SetFillColor($r,$g,$b); }
    public function draw($k) { list($r,$g,$b) = $this->rgb($k); $this->SetDrawColor($r,$g,$b); }
    public function ink($k)  { list($r,$g,$b) = $this->rgb($k); $this->SetTextColor($r,$g,$b); }
    public function font($f, $size) { $this->SetFont('Lato', $f === 'bold' ? 'B' : '', $size); }
    public function at($x, $y, $text, $font = '', $size = 9, $color = 'ink', $align = 'L', $w = 0) {
        $text = $this->clean($text);
        $this->font($font, $size); $this->ink($color);
        $width = $this->GetStringWidth($text);
        if ($align === 'R') $x = $x + $w - $width; elseif ($align === 'C') $x = $x + ($w - $width) / 2;
        $this->Text($x, $y, $text);
    }
    /** Tamanho em que o texto cabe na largura (nunca menor que 6). */
    public function cabe($w, $text, $font, $size) {
        $this->font($font, $size);
        while ($size > 6 && $this->GetStringWidth($this->clean($text)) > $w) { $size -= .5; $this->font($font, $size); }
        return $size;
    }
    // texto que encolhe até caber
    public function fit($x, $y, $w, $text, $font, $size, $color = 'ink', $align = 'L') {
        $this->at($x, $y, $text, $font, $this->cabe($w, $text, $font, $size), $color, $align, $w);
    }
    public function lines($text, $w, $font = '', $size = 9, $junto = false) {
        $this->font($font, $size);
        $text = $this->clean($text); $out = []; $line = '';
        if ($junto) $text = preg_replace('/(?<=R\$|÷| \p{L}|^\p{L}) | (?=[%÷])/u', "\u{A0}", $text);   // sinal fica com o número; letra sozinha, com a palavra seguinte
        foreach (explode(' ', $text) as $word) {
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
    /** Linhas que não terminam em "R$", "÷" ou letra sozinha; a última ocupa ao menos a parte $min da largura (sem palavra perdida). */
    private function quebra($text, $w, $font, $size, $min = 0) {
        $r = $this->lines($text, $w, $font, $size, true); $n = count($r); $v = $w;
        while ($n > 1 && $this->GetStringWidth(end($r)) < $w * $min) {
            $l = $this->lines($text, --$v, $font, $size, true);
            if (count($l) !== $n || implode(' ', $l) !== implode(' ', $r)) break;      // abriria outra linha, ou partiria uma palavra
            $r = $l;
        }
        return $r;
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
    // texto na vertical, lendo de baixo para cima, começando em ($x, $y)
    public function vertical($x, $y, $text, $font = '', $size = 6, $color = 'ink') {
        $this->font($font, $size);
        $px = $x * $this->k; $py = ($this->h - $y) * $this->k;
        $this->_out(sprintf('q 0 1 -1 0 %.2F %.2F cm', $px + $py, $py - $px));
        $this->at($x, $y, $text, $font, $size, $color);
        $this->_out('Q');
    }
    public function marca($x, $y, $fundo, $letra, $nome) {
        $this->box($x, $y, 7, 7, 2, $fundo);
        $this->at($x, $y + 5, 'M', 'bold', 11, $letra, 'C', 7);
        $this->at($x + 9.5, $y + 5, 'Meta', 'bold', 11.5, $nome);
        $this->at($x + 9.5 + $this->GetStringWidth('Meta'), $y + 5, 'Dash', 'bold', 11.5, $nome === '#FFFFFF' ? $nome : self::AZUL);
    }

    /* ── página ── */
    private function contexto() { return $this->meta['name'] . ' · ' . preg_replace('/^Campanha completa: /', '', $this->meta['period']); }
    function Header() {
        if ($this->page == 1) return;          // a primeira abre com a faixa azul
        $this->marca(self::L, 12, self::AZUL, '#FFFFFF', self::TINTA);
        $this->fit(97, 17, 100, $this->contexto(), '', 9, self::CINZA, 'R');
        $this->rule(self::L, 23, self::W, self::LINHA);
    }
    function Footer() {
        $this->fit(self::L, 290, 130, $this->contexto(), '', 8, self::CINZA);
        $t = 'Página ' . $this->PageNo() . ' de ';     // {nb} só vira número no fim: a largura é a de um algarismo
        $this->font('', 8);
        $this->at(self::L + self::W - $this->GetStringWidth($t . '0'), 290, $t . '{nb}', '', 8, self::CINZA);
    }
    public function newPage() { $this->AddPage(); $this->y = self::TOPO; }

    /** Abre a seção. O título só é escrito junto do primeiro bloco, para nunca ficar sozinho no pé da página. */
    public function section($titulo, $explica) { $this->pendente = [$titulo, $explica]; }

    /** Garante $h mm nesta página, ou passa para a próxima, e escreve o título da seção que estiver aberta. */
    private function abre($h) {
        list($titulo, $explica) = $this->pendente ?: [null, '']; $this->pendente = null;
        if ($titulo === null) { if ($this->y + $h > self::FIM) $this->continua(); return; }
        $linhas = $this->quebra($explica, self::W, '', 9.5, .15);
        if ($this->y > self::TOPO) $this->y += 7;
        if ($this->y + 13 + count($linhas) * 4.4 + $h > self::FIM) $this->newPage();
        $this->titulo = $titulo;
        $this->at(self::L, $this->y + 6, $titulo, 'bold', 17, self::TINTA);
        $yy = $this->y + 12.5;
        foreach ($linhas as $l) { $this->at(self::L, $yy, $l, '', 9.5, self::CINZA); $yy += 4.4; }
        $this->y = $yy + .5;
    }

    /** Página nova no meio de uma seção: repete o nome dela. */
    private function continua() {
        $this->newPage();
        $this->at(self::L, $this->y + 5, $this->titulo, 'bold', 13, self::TINTA);
        $this->at(self::L + 2 + $this->GetStringWidth($this->titulo), $this->y + 5, '(continuação)', '', 9.5, self::CINZA);
        $this->y += 11;
    }

    /* ── blocos ── */
    /**
     * Página 1: faixa azul com a resposta do relatório e, embaixo, os números principais.
     * $grande: o número; $frases: até duas linhas; $nums: [rótulo, valor, apoio, cor].
     */
    public function cover($grande, array $frases, array $nums) {
        $m = $this->meta; $branco = '#FFFFFF';
        $info = $m['info'] ?? [['Contas de anúncio', $m['accounts'] ? implode(' · ', $m['accounts']) : 'Meta Ads']];
        $apoio = [];           // o período e a data do evento já ficam no alto
        foreach ($info as $i) if (strpos($i[0], 'Período') !== 0 && !in_array($i[0], ['Data do evento', 'Gerado em'], true)) $apoio[] = $i[0] . ': ' . $i[1];
        $apoio[] = 'Gerado em ' . $m['generated'] . ' pelo MetaDash · Next Management';
        $linhas = $this->quebra(implode(' · ', $apoio), self::W, '', 8.5);      // não coube numa linha: um item por linha
        if (count($linhas) > 1) $linhas = array_merge(...array_map(function ($a) { return $this->quebra($a, self::W, '', 8.5); }, $apoio));
        $fim = 81 + 9 * count($frases) + 4.2 * count($linhas);
        $size = 15; while (count($nome = $this->quebra($m['name'], self::W, '', $size)) > 2 && $size > 8) $size -= .5;

        $this->AddPage();
        $this->fill(self::AZUL); $this->Rect(0, 0, 210, $fim + 13, 'F');
        $this->marca(self::L, 12, $branco, self::AZUL, $branco);
        $this->fit(77, 15.5, 120, $m['typeLabel'] . ' · ' . $m['period'], '', 9, $branco, 'R');
        if (!in_array($m['eventDate'], ['', '—'], true)) $this->at(97, 20.5, 'Evento em ' . $m['eventDate'], 'bold', 9, $branco, 'R', 100);
        foreach ($nome as $i => $l) $this->at(self::L, 32 + $i * 6.5, $l, '', $size, $branco);
        $this->fit(self::L, 74, self::W, $grande, 'bold', 112, $branco);
        foreach ($frases as $i => $f) $this->fit(self::L, 87 + $i * 9, self::W, $f, 'bold', 19, $branco);
        foreach ($linhas as $i => $l) $this->at(self::L, 90 + 9 * count($frases) + $i * 4.2, $l, '', 8.5, $branco);

        $this->y = $fim + 21;
        $col = (self::W + 8.5) / count($nums); $w = $col - 8.5;
        $size = min(array_map(function ($c) use ($w) { return $this->cabe($w, $c[1], 'bold', 23); }, $nums));   // todos no mesmo tamanho
        $sub = array_map(function ($c) use ($w) { return $this->quebra($c[2], $w, '', 8.5, .5); }, $nums);
        $h = 17 + 3.8 * max(array_map('count', $sub));
        foreach ($nums as $i => $c) {
            $x = self::L + $i * $col;
            if ($i) $this->rule($x - 5, $this->y, .25, self::LINHA, $h);
            $this->fit($x, $this->y + 4, $w, $c[0], 'bold', 9.5, self::CINZA);
            $this->at($x, $this->y + 14.5, $c[1], 'bold', $size, $c[3] ?? 'ink');
            foreach ($sub[$i] as $k => $l) $this->at($x, $this->y + 20.5 + $k * 3.8, $l, '', 8.5, self::CINZA);
        }
        $this->y += $h + 7;
    }

    /** Números em colunas com filete azul: [rótulo, valor, apoio, cor]. */
    public function cards(array $items) {
        $cols = count($items) > 4 ? 3 : max(3, count($items)); $w = (self::W - 4 * ($cols - 1)) / $cols;
        foreach (array_chunk($items, $cols) as $linha) {
            $sub = array_map(function ($c) use ($w) { return $this->quebra($c[2], $w, '', 8, .5); }, $linha);
            $h = 16 + 3.6 * max(array_map('count', $sub));
            $this->abre($h);
            foreach ($linha as $i => $c) {
                $x = self::L + $i * ($w + 4); $y = $this->y;
                $this->rule($x, $y, $w, self::AZUL, .8);
                $this->fit($x, $y + 9, $w, $c[1], 'bold', 17, $c[3] ?? 'ink');
                $this->fit($x, $y + 14.5, $w, $c[0], 'bold', 9, self::TINTA);
                foreach ($sub[$i] as $k => $l) $this->at($x, $y + 18.8 + $k * 3.6, $l, '', 8, self::CINZA);
            }
            $this->y += $h + 5;
        }
    }

    /** Texto num quadro. $color 'alert': aviso que não pode passar batido. */
    public function note($text, $color = '') {
        $alerta = $color === 'alert';
        $lines = $this->quebra($text, self::W - 12, $alerta ? 'bold' : '', 9.5, .15);
        $h = count($lines) * 4.6 + 6.4;
        $this->abre($h);
        $this->box(self::L, $this->y, self::W, $h, 4, $alerta ? self::VERMELHO_F : self::FUNDO);
        $y = $this->y + 6.8;
        foreach ($lines as $l) { $this->at(self::L + 6, $y, $l, $alerta ? 'bold' : '', 9.5, $alerta ? self::VERMELHO : self::TINTA); $y += 4.6; }
        $this->y += $h + 4;
    }

    /**
     * Tabela com quebra de página e cabeçalho repetido.
     * $cols: [[título, largura, alinhamento]]; a primeira coluna quebra em linhas e fica com a sobra da largura.
     * Linha: ['cells'=>[...], 'subs'=>[detalhes abaixo do nome, na largura toda], 'colors'=>[i=>cor], 'barra'=>0 a 1, 'total'=>bool]
     */
    public function table(array $cols, array $rows) {
        $cols[0][1] += self::W - array_sum(array_column($cols, 1));
        $head = function () use ($cols) {
            $x = self::L;
            foreach ($cols as $i => $c) { $f = $i ? 2.5 : 0; $this->fit($x + $f, $this->y + 3.2, $c[1] - $f, $c[0], 'bold', 8, self::CINZA, $c[2]); $x += $c[1]; }
            $this->rule(self::L, $this->y + 5.6, self::W, self::LINHA);
            $this->y += 6.4;
        };
        // Mede antes. Linha com muitos detalhes vira partes de 20, para poder continuar na página seguinte.
        $partes = [];
        foreach ($rows as $r) {
            $nome = $this->quebra($r['cells'][0], $cols[0][1] - 2, empty($r['total']) ? '' : 'bold', 8.5); $subs = [];
            foreach ($r['subs'] ?? [] as $s) $subs = array_merge($subs, $this->quebra($s, self::W - 2, '', 7.2));
            $blocos = array_chunk($subs, 20) ?: [[]];
            foreach ($blocos as $i => $b) $partes[] = ['r' => $i ? [] : $r, 'nome' => $i ? [] : $nome, 'subs' => $b, 'fim' => $i === count($blocos) - 1,
                'h' => ($i ? 0 : 1.8 + count($nome) * 3.8 + (isset($r['barra']) ? 3.8 : 0)) + count($b) * 3.5 + ($i === count($blocos) - 1 ? 1.8 : 0)];
        }
        $h = array_column($partes, 'h'); $curta = count($rows) <= 8;   // a curta não se divide; a longa começa com até quatro linhas
        $this->abre(6.4 + min($curta ? 150 : 60, array_sum(array_slice($h, 0, $curta ? 8 : 4))));
        $head();
        foreach ($partes as $n => $p) {
            $r = $p['r']; $f = !empty($r['total']) ? 'bold' : '';
            // o total nunca fica sozinho na página seguinte
            $junto = $n + 2 === count($partes) && !empty($partes[$n + 1]['r']['total']) ? $h[$n + 1] : 0;
            if ($this->y + $p['h'] + $junto > self::FIM) {
                $this->continua(); $head();
            }
            $ty = $this->y + ($r ? 4.6 : 2.8);
            foreach ($p['nome'] as $l) { $this->at(self::L, $ty, $l, $f, 8.5); $ty += 3.8; }
            foreach ($p['subs'] as $l) { $this->at(self::L, $ty - .1, $l, '', 7.2, self::CINZA); $ty += 3.5; }
            if (isset($r['barra'])) {
                $this->box(self::L, $ty - 2.2, $cols[0][1] - 6, 2.2, 1.1, self::LINHA);
                if ($r['barra'] > 0) $this->box(self::L, $ty - 2.2, max(2.2, ($cols[0][1] - 6) * min(1, $r['barra'])), 2.2, 1.1, self::AZUL);
            }
            $x = self::L + $cols[0][1];
            for ($i = 1; $r && $i < count($cols); $i++) {
                $this->fit($x + 2.5, $this->y + 4.6, $cols[$i][1] - 2.5, $r['cells'][$i], $f, 8.5, $r['colors'][$i] ?? 'ink', $cols[$i][2]);
                $x += $cols[$i][1];
            }
            $this->y += $p['h'];
            if ($p['fim']) $this->rule(self::L, $this->y - .25, self::W, self::LINHA);
        }
        $this->y += 5;
    }

    // Barras com o valor de CADA dia sobre a coluna. Períodos longos são divididos em
    // faixas de até 31 dias, todas na mesma escala.
    public function bars(array $points, $title, $color, $money = true) {
        $vals = array_column($points, 1); $max = max($vals) ?: 1;
        $best = array_search(max($vals), $vals);
        $n = count($points);
        $wide = $n <= 12;                       // poucos dias: valor deitado
        $per = (int)ceil($n / max(1, ceil($n / 31)));
        $fmt = function ($v) use ($money) { return $money ? 'R$ ' . number_format($v, 2, ',', '.') : rInt($v); };
        $this->font('bold', 6.8);               // valor em pé: a folga acima da coluna é a do maior texto
        $folga = $wide ? 18 : 16 + max(array_map(function ($v) use ($fmt) { return $this->GetStringWidth($fmt($v)); }, $vals));
        foreach (array_chunk($points, max(1, $per)) as $part => $chunk) {
            $H = $wide ? 56 : 70;
            $this->abre($H);
            $y = $this->y; $x0 = self::L + 6; $w = self::W - 12;
            $this->box(self::L, $y, self::W, $H, 5, self::FUNDO);
            $range = $n > $per ? ' · ' . $chunk[0][0] . ' a ' . $chunk[count($chunk) - 1][0] : '';
            $this->at($x0, $y + 9, $title . $range, 'bold', 11, self::TINTA);
            if (!$part) $this->at($x0, $y + 9, 'Maior dia: ' . ($money ? rMoney($vals[$best]) : rInt($vals[$best])) . ' em ' . $points[$best][0], '', 8.5, self::CINZA, 'R', $w);
            $base = $y + $H - ($wide ? 8 : 12);
            $area = $base - $y - $folga;
            $slot = $w / ($wide ? max(10, $n) : $per); $bw = $slot * ($wide ? .7 : .62);
            $tam = $wide ? min(array_map(function ($v) use ($fmt, $slot) { return $this->cabe($slot - .6, $fmt($v), 'bold', 8); }, $vals)) : 6.8;
            foreach ($chunk as $i => $p) {
                $bh = $p[1] > 0 ? max(.8, $p[1] / $max * $area) : 0;
                $cx = $x0 + $i * $slot + $slot / 2;
                if ($bh) $this->box($cx - $bw / 2, $base - $bh, $bw, $bh, min(1.2, $bh / 2), $color);
                $label = $fmt($p[1]); $tone = $p[1] > 0 ? 'ink' : 'muted';
                if ($wide) {
                    $this->at($cx - $slot / 2, $base - $bh - 1.6, $label, 'bold', $tam, $tone, 'C', $slot);
                    $this->at($cx - $slot / 2, $base + 5, $p[0], '', 7.5, self::CINZA, 'C', $slot);
                } else {
                    $this->vertical($cx + .85, $base - $bh - 1.2, $label, 'bold', $tam, $tone);
                    $this->font('', 6.5);
                    $this->vertical($cx + .8, $base + 1.6 + $this->GetStringWidth($p[0]), $p[0], '', 6.5, self::CINZA);
                }
            }
            $this->y = $y + $H + 5;
        }
    }

    /** Glossário no fim do documento. $cores: o que cada cor quer dizer neste PDF. */
    public function legend(array $glossary, $cores) {
        $glossary[] = ['Cores', $cores]; $need = 0; $med = [];
        foreach ($glossary as $g) { $med[] = $this->quebra($g[1], 135, '', 9.5, .15); $need += count(end($med)) * 4.6 + 4.6; }
        $this->section('Como ler este relatório', 'Significado de cada número e de cada cor usada nas páginas anteriores.');
        $this->abre(min(200, $need));
        foreach ($glossary as $i => $g) {
            $h = count($med[$i]) * 4.6 + 4.6;
            $this->abre($h);
            $this->fit(self::L, $this->y + 5.6, 46, $g[0], 'bold', 9.5, self::TINTA);
            foreach ($med[$i] as $k => $l) $this->at(62, $this->y + 5.6 + $k * 4.6, $l, '', 9.5, self::CINZA);
            $this->y += $h; $this->rule(self::L, $this->y - .25, self::W, self::LINHA);
        }
    }
}

function renderFinancialReportPdf(array $d) {
    $pdf = new ReportPdf($d);
    [$entradas, $despesas, $resultado, $margem] = $d['headline'];
    $pdf->cover($resultado[1], [$resultado[0], $resultado[2]], [$entradas, $despesas, $margem]);
    $pdf->section('Resumo financeiro', 'Tudo o que entrou, tudo o que saiu e o que sobrou no evento.');
    $pdf->note($d['summary'], $d['in'] && $d['result'] < 0 ? 'alert' : '');

    if ($d['cats']) {
        $pdf->section('Para onde foi o dinheiro', 'Despesas somadas por categoria, com a participação de cada uma no total.');
        $rows = [];
        foreach ($d['cats'] as $k => $v) $rows[] = ['cells'=>[$k, rMoney($v), $d['totalOut'] > 0 ? rPct($v / $d['totalOut'] * 100) : '—'], 'barra'=>$d['totalOut'] > 0 ? $v / $d['totalOut'] : 0];
        $pdf->table([['Categoria',114,'L'],['Valor',42,'R'],['Participação',28,'R']], $rows);
    }
    foreach ([['Entradas','Receitas lançadas no evento.','in','totalIn','revenue'], ['Despesas',!empty($d['sem_imposto']) ? 'Custos lançados, incluindo anúncios, somados automaticamente.' : 'Custos lançados, incluindo anúncios e impostos calculados automaticamente.','out','totalOut','ink']] as $b) {
        $pdf->section($b[0], $b[1]);
        if (!$d[$b[2]]) { $pdf->note('Nenhum lançamento registrado.'); continue; }
        $rows = [];
        foreach ($d[$b[2]] as $e) $rows[] = ['cells'=>[$e['desc'], $e['cat'], $e['date'], rMoney($e['amount'])], 'colors'=>[3=>$b[4]]];
        $rows[] = ['total'=>true, 'cells'=>['Total de ' . mb_strtolower($b[0]), '', '', rMoney($d[$b[3]])], 'colors'=>[3=>$b[4]]];
        $pdf->table([['Descrição',76,'L'],['Categoria',46,'L'],['Data',28,'L'],['Valor',34,'R']], $rows);
    }
    $pdf->legend($d['glossary'], 'Verde: entradas. Vermelho: prejuízo. Azul: a parte de cada categoria nas despesas.');
    return $pdf->Output('S');
}
