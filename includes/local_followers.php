<?php
// includes/local_followers.php — total real de seguidores (Instagram e página do Facebook). Nada é estimado:
// cada número é uma leitura com data, da Meta ou informada à mão, e o crescimento é a diferença entre leituras.

const LR_REDES = ['instagram' => 'Instagram', 'facebook' => 'Facebook'];

/** A migração 2026-12-12_seguidores.sql foi rodada? */
function lrTemSeguidores($db): bool {
    try { $db->fetchAll('SELECT 1 FROM local_followers LIMIT 1'); $db->fetchAll('SELECT 1 FROM local_client_social LIMIT 1'); return true; }
    catch (Throwable $e) { return false; }
}

function lrGravarSeguidores($db, int $cliente, string $canal, string $data, int $total, string $origem): void {
    $k = [$cliente, $canal, $data, $origem];
    $db->execute('DELETE FROM local_followers WHERE client_id=? AND canal=? AND data=? AND origem=?', $k);
    $db->execute('INSERT INTO local_followers (client_id,canal,data,origem,total) VALUES (?,?,?,?,?)', array_merge($k, [$total]));
}

/** Uma leitura do total pela página do cliente. Sem permissão ou sem campo, não grava nada. Devolve quantas redes gravou. */
function lrColetarSeguidores($db, callable $get, string $base, string $token, int $cliente, string $pagina, string $hoje): int {
    $r = $get($base . '/' . rawurlencode($pagina) . '?' . http_build_query(
        ['fields' => 'followers_count,instagram_business_account{followers_count}', 'access_token' => $token]));
    if (!is_array($r) || isset($r['error'])) throw new RuntimeException($r['error']['message'] ?? 'sem resposta da Meta');
    $n = 0;
    foreach (['facebook' => $r['followers_count'] ?? null, 'instagram' => $r['instagram_business_account']['followers_count'] ?? null] as $canal => $total) {
        if ($total === null) continue;
        lrGravarSeguidores($db, $cliente, $canal, $hoje, (int)$total, 'meta');
        $n++;
    }
    return $n;
}

/**
 * Por rede: total (última leitura até $ate), data, origem, e crescimento entre a primeira e a última leitura
 * da mesma origem dentro do período. Com uma leitura só, crescimento é null e 'desde' diz quando começou.
 */
function lrResumoSeguidores($db, int $cliente, string $de, string $ate): array {
    $out = [];
    foreach (LR_REDES as $canal => $nome) {
        // Leitura da Meta vale mais que a informada à mão no mesmo dia.
        $u = $db->fetchAll("SELECT data,total,origem FROM local_followers WHERE client_id=? AND canal=? AND data<=?
                            ORDER BY data DESC, origem DESC LIMIT 1", [$cliente, $canal, $ate]);
        if (!$u) continue;
        $u = $u[0];
        $serie = $db->fetchAll('SELECT data,total FROM local_followers WHERE client_id=? AND canal=? AND origem=? AND data<=? ORDER BY data',
                               [$cliente, $canal, $u['origem'], $ate]);
        $dentro = array_values(array_filter($serie, function ($l) use ($de) { return $l['data'] >= $de; }));
        $tem = count($dentro) > 1;
        $out[$canal] = ['nome' => $nome, 'total' => (int)$u['total'], 'data' => $u['data'], 'manual' => $u['origem'] === 'manual',
                        'cresceu' => $tem ? (int)$u['total'] - (int)$dentro[0]['total'] : null,
                        'desde' => $tem ? $dentro[0]['data'] : $serie[0]['data']];
    }
    return $out;
}
