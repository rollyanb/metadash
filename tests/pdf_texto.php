<?php
// Leitura dos PDFs nos testes: textos, posições e cores.
/** Conteúdo das páginas, na ordem. O "\r" antes de endstream faz parte dos dados: tirar dali perde a página. */
function pdfFluxos(string $pdf): array {
    preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $m); $r = [];
    foreach ($m[1] as $s) { $t = @gzuncompress($s); if ($t !== false && strpos($t, ' Tj ET') !== false) $r[] = $t; }
    return $r;
}
// Onde cada texto do PDF foi escrito: [[y em mm, ...] por página]. Serve para achar texto em cima do rodapé.
function pdfAlturas(string $pdf): array {
    $pag = [];
    foreach (pdfFluxos($pdf) as $t) {
        if (preg_match_all('/BT [\d.]+ ([\d.]+) Td/', $t, $y)) $pag[] = array_map(function ($v) { return 297 - $v * 25.4 / 72; }, $y[1]);
    }
    return $pag;
}
/** Páginas com texto entre o fim do conteúdo (284 mm) e a linha do rodapé (290 mm), ou abaixo dela. */
function pdfSobreRodape(string $pdf): array {
    $r = [];
    foreach (pdfAlturas($pdf) as $i => $ys) foreach ($ys as $y) if ($y > 284.5 && abs($y - 290) > .1) { $r[] = $i + 1; break; }
    return $r;
}
/**
 * Textos de cada página: [texto, cor '#RRGGBB', x0, y0, x1, y1], em mm, do alto das maiúsculas à perna das letras.
 * $mede: um ReportPdf com página aberta, que conhece a largura das letras. Texto em pé (dias do gráfico) vem sem posição.
 */
function pdfTextos(string $pdf, ReportPdf $mede): array {
    $pag = []; $mm = 25.4 / 72;
    foreach (pdfFluxos($pdf) as $t) {
        preg_match_all('#q 0 1 -1 0 [\d. -]+cm|\nQ\n|BT /F(\d+) ([\d.]+) Tf ET|(?:q ([\d.]+) (?:([\d.]+) ([\d.]+) rg|g) )?BT ([\d.-]+) ([\d.-]+) Td \(((?:[^\\\\()]|\\\\.)*)\) Tj ET#s', $t, $x, PREG_SET_ORDER);
        $l = []; $f = ''; $tam = 9; $pe = false;
        foreach ($x as $k) {
            if (isset($k[8])) {
                $txt = mb_convert_encoding(strtr($k[8], ['\\\\' => '\\', '\\(' => '(', '\\)' => ')', '\\r' => "\r"]), 'UTF-8', 'UTF-16BE');
                $cor = $k[3] === '' ? '' : vsprintf('#%02X%02X%02X', array_map(function ($v) use ($k) { return (int)round(255 * ($v === '' ? $k[3] : $v)); }, [$k[3], $k[4], $k[5]]));
                if ($pe) { $l[] = [$txt, $cor]; continue; }
                $mede->font($f, $tam); $x0 = $k[6] * $mm; $y = 297 - $k[7] * $mm;
                $l[] = [$txt, $cor, $x0, $y - .72 * $tam * $mm, $x0 + $mede->GetStringWidth($txt), $y + .2 * $tam * $mm];
            } elseif (isset($k[2])) { $f = $k[1] === '2' ? 'bold' : ''; $tam = (float)$k[2]; }
            else $pe = $k[0][0] === 'q';
        }
        $pag[] = $l;
    }
    return $pag;
}
/** Textos fora das margens ou em cima de outro: [página, texto, outro]. */
function pdfColisoes(string $pdf, ReportPdf $mede): array {
    $r = [];
    foreach (pdfTextos($pdf, $mede) as $n => $l) {
        $l = array_values(array_filter($l, function ($a) { return isset($a[2]) && trim($a[0]) !== ''; }));
        foreach ($l as $i => $a) {
            // "Página 10 de 12" passa um algarismo da margem: a largura é medida antes de saber o total
            if ($a[2] < 12.9 || $a[4] > (strpos($a[0], 'Página ') === 0 ? 201 : 197.6)) $r[] = [$n + 1, $a[0], 'margem'];
            for ($j = $i + 1; $j < count($l); $j++) { $b = $l[$j];
                if (min($a[4], $b[4]) - max($a[2], $b[2]) > .3 && min($a[5], $b[5]) - max($a[3], $b[3]) > .3) $r[] = [$n + 1, $a[0], $b[0]];
            }
        }
    }
    return $r;
}
