<?php
// includes/event_diagnostico.php — onde o evento mais perde gente no funil.
// A regra e os textos são do Tráfego (regras-diagnostico.md) e ainda não foram entregues:
// até lá a função não aponta nada. Não escolher por "menor porcentagem": as quedas não são comparáveis.

/** Nomes das cinco etapas desenhadas, na ordem. */
const EV_ETAPAS = [
    ['Clique no link', 'tocaram no anúncio'],
    ['Abriu a página', 'a página carregou'],
    ['Carrinho', 'escolheram o ingresso'],
    ['Início do checkout', 'começaram a pagar'],
    ['Compra', 'pagamento feito'],
];

/** Seis totais de funilTotais() → cinco etapas desenhadas ("viu o conteúdo" não entra). */
function evFunilCinco(array $totais): array {
    $out = [];
    foreach (['cliques', 'pagina', 'carrinho', 'checkout', 'compras'] as $k) $out[] = $totais[$k] ?? null;
    return $out;
}

/**
 * $v: as cinco etapas (int ou null). Devolve null (não aponta perda) ou
 * ['etapa' => 1..4 (etapa onde a perda chega), 'blocos' => [[título, [frases]], ...]].
 */
function eventDiagnostico(array $v): ?array {
    return null;
}

/** Frase para quando o relatório não aponta perda. */
function evSemDiagnostico(array $v): string {
    return in_array(null, $v, true)
        ? 'Há etapas sem coleta neste período: o relatório não aponta onde está a maior perda.'
        : 'O relatório não aponta uma maior perda neste período.';
}
