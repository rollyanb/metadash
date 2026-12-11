<?php
// includes/conv_insights.php — leitura de insights usada pelo cron/sync_conversions.php.
// Precisa de metaGet() (includes/meta_api.php).

const MAX_PAGES  = 100;    // teto de paginação por janela
const CHUNK_DIAS = 7;      // tamanho da janela quando precisa fatiar

$GLOBALS['CONV_PRAZO']  = 0;          // timestamp limite da execução (0 = sem limite)
$GLOBALS['CONV_ESPERA'] = [20, 40];   // segundos de recuo quando a Meta limita as chamadas

/** metaGet devolve ['error'=>['_transport'=>true]] em timeout ou resposta inválida. */
function falhaDeRede($r) {
    return !$r || !empty($r['error']['_transport']);
}

/** Erros 1 e 2 (temporário/consulta pesada) e falha de rede: vale pedir uma janela menor. */
function valeFatiar($r) {
    return falhaDeRede($r) || in_array((int)($r['error']['code'] ?? 0), [1, 2], true);
}

function limiteDeChamadas($r) {
    return in_array((int)($r['error']['code'] ?? 0), [4, 17, 613], true);
}

function prazoEsgotado($folga = 0) {
    return $GLOBALS['CONV_PRAZO'] && time() + $folga >= $GLOBALS['CONV_PRAZO'];
}

/** Uma chamada, nunca depois do prazo da execução. */
function chamar($url) {
    if (prazoEsgotado()) return ['error' => ['message' => 'tempo da execução esgotado', '_prazo' => true]];
    return metaGet($url, 25);
}

/**
 * Uma requisição: repete uma vez em falha de rede; em limite de chamadas, espera e tenta de novo.
 */
function pedir($url) {
    $r = chamar($url);
    if (falhaDeRede($r)) { usleep(800000); $r = chamar($url); }
    foreach ($GLOBALS['CONV_ESPERA'] as $segundos) {
        if (!limiteDeChamadas($r) || prazoEsgotado($segundos)) break;
        sleep($segundos);
        $r = chamar($url);
    }
    return $r;
}

/**
 * Busca insights de uma janela inteira, garantindo que nenhum dia fique de fora.
 *
 * A Graph API devolve insights em ordem cronológica CRESCENTE, então uma
 * resposta truncada perde justamente os dias mais recentes. Pior: com este
 * token a URL de paginação volta "(#200) Provide valid app ID" a partir da
 * segunda página, o que deixava contas grandes congeladas no passado.
 * Por isso, quando a janela inteira não cabe numa página, ela é refeita em
 * fatias de CHUNK_DIAS dias — cada fatia cabe numa resposta só.
 *
 * $montarUrl recebe (since, until) e devolve a URL pronta.
 */
function buscarInsights(callable $montarUrl, $ini, $fim, &$erro = null, &$fatiado = false) {
    $erro = null;
    $r = pedir($montarUrl($ini, $fim));

    if ($r && !isset($r['error']) && empty($r['paging']['next'])) {
        return $r['data'] ?? [];   // coube numa página: está completo
    }
    if ($r && isset($r['error']) && !valeFatiar($r)) {
        // Permissão, credencial, limite de chamadas ou fim do prazo não melhoram fatiando.
        $erro = $r['error']['message'] ?? 'erro desconhecido';
        return [];
    }

    // Ou truncou (e a paginação não é confiável), ou a janela inteira é pesada
    // demais e estourou o tempo. Fatiar resolve os dois casos.
    $fatiado = true;
    $linhas  = [];
    $cursor  = strtotime($ini);
    $limite  = strtotime($fim);
    $voltas  = 0;

    while ($cursor <= $limite && $voltas < MAX_PAGES) {
        if (prazoEsgotado()) { $erro = 'tempo da execução esgotado'; break; }
        $a = date('Y-m-d', $cursor);
        $b = date('Y-m-d', min($limite, strtotime('+' . (CHUNK_DIAS - 1) . ' days', $cursor)));

        $rr = pedir($montarUrl($a, $b));
        if (!$rr || isset($rr['error'])) {
            $erro = ($rr['error']['message'] ?? 'sem resposta') . " (janela {$a}..{$b})";
            if ($rr && limiteDeChamadas($rr)) break;   // insistir nas outras fatias só piora
        } else {
            foreach ($rr['data'] ?? [] as $row) $linhas[] = $row;
            if (!empty($rr['paging']['next'])) {
                $erro = "janela {$a}..{$b} ainda truncada — reduzir CHUNK_DIAS";
            }
        }

        $cursor = strtotime('+' . CHUNK_DIAS . ' days', $cursor);
        $voltas++;
        usleep(120000);
    }
    return $linhas;
}
