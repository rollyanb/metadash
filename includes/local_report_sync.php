<?php
// includes/local_report_sync.php — coleta do relatório mensal: por anúncio e por dia, e o alcance do mês.
// A chamada à Meta entra por parâmetro ($get) e a conversão de moeda também ($paraBRL), para testar sem rede.

/** As tabelas da migração existem? */
function lrTabelasProntas($db): bool {
    try {
        foreach (['local_ads', 'local_ad_daily', 'local_month_reach'] as $t) $db->fetchAll("SELECT 1 FROM $t LIMIT 1");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function lrAcao($lista, array $tipos): int {
    $n = 0;
    foreach ((array)$lista as $a) if (in_array($a['action_type'] ?? '', $tipos, true)) $n += (int)($a['value'] ?? 0);
    return $n;
}

/** Destino do conjunto => canal do relatório. null = o anúncio não é de conversa. */
function lrDestino($tipo): ?string {
    $t = strtoupper((string)$tipo);
    if ($t === 'WHATSAPP') return 'whatsapp';
    if ($t === 'INSTAGRAM_DIRECT') return 'direct';
    if ($t === 'MESSENGER') return 'messenger';
    return strpos($t, 'MESSAGING_') === 0 ? 'varios' : null;
}

/** Peça = publicação de origem; sem ela, imagem ou vídeo (e aí pode contar a mais). Devolve [chave, aproximada]. */
function lrPeca(array $creative, string $adId): array {
    if (!empty($creative['source_instagram_media_id'])) return ['ig:' . $creative['source_instagram_media_id'], 0];
    if (!empty($creative['video_id']))   return ['v:' . $creative['video_id'], 1];
    if (!empty($creative['image_hash'])) return ['h:' . $creative['image_hash'], 1];
    return ['ad:' . $adId, 1];
}

function lrLinhaDia(array $r): array {
    $a = $r['actions'] ?? [];
    return [
        'spend'         => (float)($r['spend'] ?? 0),
        'impressions'   => (int)($r['impressions'] ?? 0),
        'conversations' => lrAcao($a, ['onsite_conversion.messaging_conversation_started_7d']),
        'first_replies' => lrAcao($a, ['onsite_conversion.messaging_first_reply']),
        // curtidas, comentários, envios (compartilhamentos) e salvos
        'interactions'  => lrAcao($a, ['post_reaction', 'comment', 'post', 'onsite_conversion.post_save']),
        'video_p25'     => lrAcao($r['video_p25_watched_actions'] ?? [], ['video_view']),
        'video_p100'    => lrAcao($r['video_p100_watched_actions'] ?? [], ['video_view']),
    ];
}

/** Há cotação de verdade para o dia (ou cotação fixa escolhida em Configurações)? */
function lrCotacaoReal($db, string $moeda, string $data): bool {
    $modo = $db->fetch("SELECT `value` AS v FROM system_settings WHERE `key`='fx_mode'");
    if ($modo && $modo['v'] === 'manual') {
        $f = $db->fetch("SELECT `value` AS v FROM system_settings WHERE `key`=?", ['fx_fixed_' . strtolower($moeda)]);
        if ($f && (float)str_replace(',', '.', $f['v']) > 0) return true;
    }
    return (bool)$db->fetch("SELECT rate FROM fx_rates WHERE currency=? AND rate_date=? AND rate>0", [$moeda, $data]);
}

/** Tira o token de qualquer texto que vá para log ou tela. */
function lrSemToken(string $t): string { return preg_replace('/access_token=[^&\s"\']*/', 'access_token=***', $t); }

/**
 * Chamada à Meta do mesmo jeito do cron/sync_local.php (access_token na URL), que funciona com estas contas.
 * O metaGet manda o token no cabeçalho e corta em 20 s: não serve aqui. A URL nunca é registrada.
 */
function lrMetaGet(string $url, int $timeout = 60): array {
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true]);
    $raw = curl_exec($ch);
    $erro = curl_errno($ch) ? 'cURL ' . curl_errno($ch) . ': ' . curl_error($ch) : '';
    curl_close($ch);
    $r = $raw !== false ? json_decode($raw, true) : null;
    return is_array($r) ? $r : ['error' => ['message' => lrSemToken($erro ?: 'resposta inválida da Meta')]];
}

/** Todas as páginas, ou exceção: resultado pela metade não é gravado. */
function lrPaginas(callable $get, string $url): array {
    $out = [];
    for ($i = 0; $url && $i < 100; $i++) {
        $r = $get($url);
        if (!is_array($r) || isset($r['error'])) throw new RuntimeException($r['error']['message'] ?? 'sem resposta da Meta');
        $out = array_merge($out, $r['data'] ?? []);
        $url = $r['paging']['next'] ?? null;
    }
    if ($url) throw new RuntimeException('limite de páginas atingido');
    return $out;
}

/** Alcance do dia 1 até ontem no mês corrente, e nos mesmos dias do mês anterior (não se soma por dia). */
function lrAlcanceParcial($db, callable $get, callable $url, string $conta, string $ate): void {
    $n = (int)substr($ate, 8, 2) - 1;
    if ($n < 1) return;
    try { $db->fetchAll('SELECT 1 FROM local_period_reach LIMIT 1'); } catch (Throwable $e) { return; }   // sem a migração
    $mes = substr($ate, 0, 7);
    foreach ([$mes, date('Y-m', strtotime($mes . '-01 -1 month'))] as $m) {
        $dia = min($n, (int)date('t', strtotime($m . '-01')));
        $r = lrPaginas($get, $url("$conta/insights", ['level' => 'account', 'fields' => 'reach',
            'time_range' => json_encode(['since' => "$m-01", 'until' => sprintf('%s-%02d', $m, $dia)])]));
        $db->execute('DELETE FROM local_period_reach WHERE account_id=? AND month=? AND ate_dia=?', [$conta, $m, $dia]);
        $db->execute('INSERT INTO local_period_reach (account_id,month,ate_dia,reach) VALUES (?,?,?,?)', [$conta, $m, $dia, (int)($r[0]['reach'] ?? 0)]);
    }
}

/**
 * Coleta uma conta, mês a mês do mais recente para o mais antigo: dias de $desde até $ate e o alcance de cada mês
 * de $meses ('AAAA-MM'). Um mês ou pedido com erro não impede os outros; as falhas saem em $erros.
 * $paraBRL(valor, data) converte o gasto e devolve o valor, ou [valor, cotaçãoReal]. Devolve o número de linhas diárias gravadas.
 */
function lrSincronizarConta($db, callable $get, callable $paraBRL, string $base, string $token,
                            string $conta, string $desde, string $ate, array $meses, ?array &$erros = null): int {
    $erros = [];
    $url = function ($caminho, array $q) use ($base, $token) {
        return $base . '/' . $caminho . '?' . http_build_query($q + ['access_token' => $token]);
    };
    $falha = function (string $onde, Throwable $e) use (&$erros) { $erros[] = $onde . ': ' . lrSemToken($e->getMessage()); };

    $n = 0; $ruins = [];
    for ($mes = substr($ate, 0, 7); $mes >= substr($desde, 0, 7); $mes = date('Y-m', strtotime($mes . '-01 -1 month'))) {
        $antes = count($erros);
        try {
            $n += lrSincronizarPeriodo($db, $get, $paraBRL, $url, $conta, max($mes . '-01', $desde),
                                       min(date('Y-m-t', strtotime($mes . '-01')), $ate), $falha);
        } catch (Throwable $e) { $falha($mes, $e); }
        if (count($erros) > $antes) $ruins[$mes] = true;
    }

    rsort($meses);
    foreach ($meses as $mes) {
        $ini = $mes . '-01';
        // O registro do alcance é o que marca o mês como completo: mês com falha fica sem ele.
        if ($ini > $ate || isset($ruins[$mes])) continue;
        try {
            $fim = min(date('Y-m-t', strtotime($ini)), $ate);
            $r = lrPaginas($get, $url("$conta/insights", ['level' => 'account', 'fields' => 'reach',
                'time_range' => json_encode(['since' => $ini, 'until' => $fim])]));
            if (!$r) {
                // Sem entrega: registra a consulta com zero (senão o mês nunca fica completo); não apaga número já gravado.
                if ($db->fetchAll('SELECT 1 FROM local_month_reach WHERE account_id=? AND month=? AND reach>0', [$conta, $mes])) continue;
            }
            $db->execute('DELETE FROM local_month_reach WHERE account_id=? AND month=?', [$conta, $mes]);
            $db->execute('INSERT INTO local_month_reach (account_id,month,reach,synced_at) VALUES (?,?,?,?)',
                [$conta, $mes, (int)($r[0]['reach'] ?? 0), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { $falha("alcance $mes", $e); }
    }
    try { lrAlcanceParcial($db, $get, $url, $conta, $ate); } catch (Throwable $e) { $falha('alcance parcial', $e); }
    return $n;
}

/** Dias e anúncios de um intervalo (dentro de um mês). Resposta vazia não apaga o que já estava gravado. */
function lrSincronizarPeriodo($db, callable $get, callable $paraBRL, callable $url,
                              string $conta, string $desde, string $ate, callable $falha): int {
    $periodo = json_encode(['since' => $desde, 'until' => $ate]);
    $comum = ['level' => 'ad', 'time_increment' => 1, 'time_range' => $periodo, 'limit' => 300,
              'use_unified_attribution_setting' => 'true'];

    $dias = lrPaginas($get, $url("$conta/insights", $comum + ['fields' =>
        'ad_id,ad_name,spend,impressions,actions,video_p25_watched_actions,video_p100_watched_actions']));

    // Seguidores vindos dos anúncios: pedido à parte, para a falta do campo não derrubar o resto.
    $seg = null;
    try {
        $seg = [];
        foreach (lrPaginas($get, $url("$conta/insights", $comum + ['fields' => 'ad_id,instagram_profile_follow_v2'])) as $r) {
            if (!isset($r['instagram_profile_follow_v2'])) continue;
            $v = $r['instagram_profile_follow_v2'];
            $seg[$r['ad_id'] . '|' . $r['date_start']] = is_array($v) ? (int)array_sum(array_column($v, 'value')) : (int)$v;
        }
        if (!$seg) $seg = null;                       // campo ignorado em tudo: "sem dado", nunca zero
    } catch (RuntimeException $e) { $seg = null; }

    $n = 0;
    foreach ($dias as $r) {
        $m = lrLinhaDia($r); $k = [$conta, $r['ad_id'], $r['date_start']];
        $brl = $paraBRL($m['spend'], $r['date_start']);
        list($gasto, $fxOk) = is_array($brl) ? $brl : [$brl, true];
        $db->execute('DELETE FROM local_ad_daily WHERE account_id=? AND ad_id=? AND snapshot_date=?', $k);
        $db->execute('INSERT INTO local_ad_daily (account_id,ad_id,snapshot_date,spend,fx_ok,impressions,conversations,first_replies,interactions,ig_follows,video_p25,video_p100) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            array_merge($k, [$gasto, $fxOk || !$m['spend'] ? 1 : 0, $m['impressions'], $m['conversations'], $m['first_replies'], $m['interactions'],
                $seg === null ? null : ($seg[$r['ad_id'] . '|' . $r['date_start']] ?? 0), $m['video_p25'], $m['video_p100']]));
        $n++;
    }

    // Dados dos anúncios depois dos dias: se falhar, o gasto e as conversas já estão gravados.
    try {
        $ids = array_values(array_unique(array_column($dias, 'ad_id')));
        $anuncios = [];
        foreach (array_chunk($ids, 50) as $lote) {
            $r = $get($url('', ['ids' => implode(',', $lote), 'fields' =>
                'name,created_time,adset{destination_type,optimization_goal},creative{source_instagram_media_id,video_id,image_hash,thumbnail_url,image_url}']));
            if (!is_array($r) || isset($r['error'])) throw new RuntimeException($r['error']['message'] ?? 'sem resposta da Meta');
            $anuncios += $r;
        }
        foreach ($anuncios as $adId => $a) {
            $c = $a['creative'] ?? [];
            list($peca, $aprox) = lrPeca($c, (string)$adId);
            $db->execute('DELETE FROM local_ads WHERE account_id=? AND ad_id=?', [$conta, $adId]);
            $db->execute('INSERT INTO local_ads (account_id,ad_id,name,piece_key,piece_approx,media,destination,conv_goal,thumb_url,created_date) VALUES (?,?,?,?,?,?,?,?,?,?)', [
                $conta, $adId, mb_substr((string)($a['name'] ?? ''), 0, 255), $peca, $aprox, !empty($c['video_id']) ? 'video' : 'foto',
                lrDestino($a['adset']['destination_type'] ?? ''), ($a['adset']['optimization_goal'] ?? '') === 'CONVERSATIONS' ? 1 : 0, $c['image_url'] ?? ($c['thumbnail_url'] ?? null),
                !empty($a['created_time']) ? substr($a['created_time'], 0, 10) : null]);
        }
    } catch (Throwable $e) { $falha('anúncios ' . substr($desde, 0, 7), $e); }
    return $n;
}
