<?php
// includes/spark.php — sparkline SVG (só apresentação). Dia sem registro não vira zero:
// a linha é interrompida e o ponto isolado aparece como um ponto.
if (!function_exists('mdSpark')) {
    /** $points: ['Y-m-d' => valor]. $de/$ate: intervalo do eixo horizontal. Menos de 2 pontos: nada. */
    function mdSpark(array $points, $color, $label, $de, $ate) {
        if (count($points) < 2) return '';
        ksort($points);
        $ini = new DateTime($de);
        $total = max(1, $ini->diff(new DateTime($ate))->days);
        $min = min(0, min($points));
        $amp = (max($points) - $min) ?: 1;
        $segs = []; $seg = []; $prev = null;
        foreach ($points as $data => $v) {
            $d = $ini->diff(new DateTime($data))->days;
            if ($prev !== null && $d - $prev > 1) { $segs[] = $seg; $seg = []; }
            $seg[] = [round(2 + $d / $total * 116, 1), round(26 - ($v - $min) / $amp * 24, 1)];
            $prev = $d;
        }
        $segs[] = $seg;
        $svg = '';
        foreach ($segs as $s) {
            if (count($s) === 1) { $svg .= '<circle cx="' . $s[0][0] . '" cy="' . $s[0][1] . '" r="1.8" fill="' . $color . '"/>'; continue; }
            $pts = implode(' ', array_map(function ($p) { return $p[0] . ',' . $p[1]; }, $s));
            $svg .= '<polyline points="' . $pts . '" fill="none" stroke="' . $color . '" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>';
        }
        return '<svg class="md-spark sensivel" viewBox="0 0 120 28" role="img" aria-label="' . htmlspecialchars($label) . '">' . $svg . '</svg>';
    }
}
