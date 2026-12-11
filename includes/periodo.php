<?php
// includes/periodo.php — período de comparação dos relatórios.

/** Período imediatamente anterior, com o mesmo número de dias (datas inclusivas). Devolve [início, fim]. */
function periodoAnterior($inicio, $fim) {
    $dias = max(1, (int)round((strtotime($fim) - strtotime($inicio)) / 86400) + 1);
    $fimAnt = date('Y-m-d', strtotime($inicio . ' -1 day'));
    return [date('Y-m-d', strtotime($fimAnt . ' -' . ($dias - 1) . ' days')), $fimAnt];
}
