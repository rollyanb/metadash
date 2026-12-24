<?php
// includes/dinheiro.php — lê valor em dinheiro como a pessoa digita.

/**
 * "2.000,50", "2000,50", "2000.50" e "R$ 2.000" viram 2000.5, 2000.5, 2000.5 e 2000. null = não é um valor.
 * Com vírgula e ponto, o último separa os centavos. Só com ponto: grupos de três dígitos são milhar; senão, centavos.
 * Número (vindo de JSON) passa direto.
 */
function lerDinheiro($texto): ?float {
    if (is_int($texto) || is_float($texto)) return $texto >= 0 ? round((float)$texto, 2) : null;
    $t = preg_replace('/^R\$|[\s\x{A0}]/u', '', trim((string)$texto));
    if (!is_string($t) || !preg_match('/^\d[\d.,]*$/', $t)) return null;
    $virgula = strrpos($t, ','); $ponto = strrpos($t, '.');
    if ($virgula !== false && ($ponto === false || $virgula > $ponto)) $t = str_replace(',', '.', str_replace('.', '', $t));
    elseif ($virgula !== false) $t = str_replace(',', '', $t);
    elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $t)) $t = str_replace('.', '', $t);
    return is_numeric($t) ? round((float)$t, 2) : null;
}
