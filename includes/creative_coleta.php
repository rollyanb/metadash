<?php
// includes/creative_coleta.php — que período de anúncios pedir à Meta e como percorrê-lo. Comum à tarefa (cron/) e à tela (api/).
require_once __DIR__ . '/creative_rows.php';
require_once __DIR__ . '/sync_alvos.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/meta_api.php';

const CRIATIVOS_RELER_DIAS = 7;   // a Meta ainda acrescenta compras e ajusta o gasto nesses dias

function dataValida($d): bool { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d); }

/**
 * [primeiro dia, último dia] a pedir. Nunca parte do último dia gravado: uma rodada interrompida e o botão do evento também gravam
 * "hoje", e os dias anteriores ficariam de fora para sempre. Por isso volta sempre CRIATIVOS_RELER_DIAS.
 * Tarefa (conta inteira): a partir da última coleta que terminou. Botão do evento (uma campanha): a partir do último dia gravado dela ou do
 * primeiro dia que não bate com ela, o que vier antes; no caminho, pula os que já estão certos. Sem isso, desde o início da campanha.
 */
function periodoDosAnuncios($db, string $conta, int $evento = 0, string $campanha = ''): array {
    $hoje = date('Y-m-d');
    $antes = function (string $dia, int $n) { return date('Y-m-d', strtotime("$dia -$n days")); };
    if ($campanha !== '') {
        $e = $db->fetch('SELECT date_campaign_start, date_campaign_end FROM events WHERE id=?', [$evento]);
        $fim = dataValida($e['date_campaign_end'] ?? '') ? min($e['date_campaign_end'], $hoje) : $hoje;
        $inicio = dataValida($e['date_campaign_start'] ?? '') ? $e['date_campaign_start'] : $antes($fim, 32);
        $ultimo = $db->fetch('SELECT MAX(s.snapshot_date) AS dia FROM ad_creative_snapshots s JOIN ad_creatives a ON a.ad_id = s.ad_id AND a.account_id = s.account_id
                              WHERE a.account_id = ? AND a.campaign_id = ?', [$conta, $campanha])['dia'] ?? null;
        if (!$ultimo) return [$inicio, $fim];
        $errados = array_column(array_filter(diasDaCampanha($db, $conta, $campanha, $inicio, $fim), function ($d) { return $d['errado']; }), 'dia');
        return [max($inicio, min($errados[0] ?? $fim, $antes(min($ultimo, $fim), CRIATIVOS_RELER_DIAS))), $fim];
    }
    $ultima = $db->fetch('SELECT last_synced_at FROM creative_sync_accounts WHERE account_id = ?', [$conta])['last_synced_at'] ?? null;
    if ($ultima) return [$antes(min(substr($ultima, 0, 10), $hoje), CRIATIVOS_RELER_DIAS), $hoje];
    // nunca terminou uma coleta: recomeça do início mesmo com dias já gravados, porque a primeira pode ter caído no meio
    $corte = dataDeCorte($hoje);
    $inicio = $db->fetch('SELECT MIN(e.date_campaign_start) AS dia FROM events e LEFT JOIN event_accounts ea ON ea.event_id = e.id
                          WHERE ' . sqlEventoEmAndamento() . ' AND (ea.account_id = ? OR e.account_id = ?)', [$corte, $corte, $conta, $conta])['dia'] ?? null;
    return [dataValida($inicio) && $inicio <= $hoje ? $inicio : $antes($hoje, 32), $hoje];
}

// Quando um dia bate: os anúncios (n) somam o mesmo que a campanha (c), com 1% de folga no dinheiro. Vale também para o comando de recuperação.
const DIA_BATE = 'ABS(c.spend - n.gasto) <= 0.05 + c.spend * 0.01 AND ABS(c.revenue - n.receita) <= 0.05 + c.revenue * 0.01 AND c.purchases = n.compras AND c.leads = n.cadastros';

/**
 * Dias de uma campanha com número gravado, do mais antigo ao mais novo. errado: não bate com ela, porque uma parte falhou, a vez anterior parou
 * antes de chegar nele ou foi gravado por uma regra antiga; dia sem gasto, compra nem cadastro não conta, como no comando de recuperação.
 * certo: bate com ela, e todo anúncio foi lido depois que a Meta parou de mexer no dia. É "mais de" 7 dias, e não 7, porque o banco pode estar em UTC: à noite, a data dele já é a do dia seguinte.
 */
function diasDaCampanha($db, string $conta, string $campanha, string $de, string $ate): array {
    return $db->fetchAll('SELECT c.snapshot_date AS dia, (c.spend > 0 OR c.purchases > 0 OR c.leads > 0) AND (n.snapshot_date IS NULL OR NOT (' . DIA_BATE . ')) AS errado,
                                 ' . DIA_BATE . ' AND DATEDIFF(n.lido, c.snapshot_date) > ' . CRIATIVOS_RELER_DIAS . ' AS certo
                          FROM campaign_snapshots c
                          LEFT JOIN (SELECT s.snapshot_date, SUM(s.spend) AS gasto, SUM(s.revenue) AS receita, SUM(s.purchases) AS compras, SUM(s.leads) AS cadastros, MIN(s.synced_at) AS lido
                                     FROM ad_creative_snapshots s JOIN ad_creatives a ON a.ad_id = s.ad_id AND a.account_id = s.account_id
                                     WHERE a.account_id = ? AND a.campaign_id = ? GROUP BY s.snapshot_date) n ON n.snapshot_date = c.snapshot_date
                          WHERE c.campaign_id = ? AND c.snapshot_date >= ? AND c.snapshot_date <= ? ORDER BY c.snapshot_date',
                         [$conta, $campanha, $campanha, $de, $ate]);
}

// Do pedido mais completo ao mais simples; o seguinte só entra se a Meta recusar o anterior. Gasto, compras e valores estão em todos:
// sem eles a gravação zeraria o que já está certo.
const CRIATIVOS_CAMPOS = [
    'ad_id,ad_name,campaign_id,impressions,reach,clicks,ctr,spend,actions,action_values',
    'ad_id,ad_name,campaign_id,impressions,clicks,ctr,spend,actions,action_values',
    'ad_id,ad_name,campaign_id,impressions,clicks,spend,actions,action_values',
];
// A Meta deixa os apagados e arquivados fora da lista por anúncio, embora a campanha conte o gasto deles. São pedidos à parte, depois dos outros.
const CRIATIVOS_APAGADOS = [['field' => 'ad.effective_status', 'operator' => 'IN', 'value' => ['ARCHIVED', 'DELETED']]];

/** Limite de uso, acesso vencido ou sem permissão: qualquer outro pedido da conta teria a mesma resposta. */
function metaMandaParar(int $codigo): bool {
    return in_array($codigo, array_merge(array_diff(MetaAPI::RETRY_CODES, [1, 2]), [3, 10, 102, 190]), true) || ($codigo >= 200 && $codigo <= 299);
}

/**
 * Pede e grava uma página dos números por dia e por anúncio. Vai da janela mais nova para a mais antiga: se parar no meio, os dias recentes já
 * entraram. O que não veio não impede o resto: a resposta traz success falso, o motivo, o período que faltou (requested_since e _until) e, em
 * next_cursor, de onde seguir. Só não segue depois de três janelas seguidas em que o pedido dos anúncios falhou (o dos apagados não conta) ou quando
 * metaMandaParar (parar); nesses casos "parou" diz o que nem foi pedido. Quem chama só dá a conta como coletada se nada faltou.
 * A janela e a forma do pedido viajam no cursor: se mudassem entre uma página e outra, a Meta pularia linhas.
 * JANELA:primeiro dia do período|último dia da janela|forma|falhas seguidas|cursor da Meta, em que a forma é a posição em CRIATIVOS_CAMPOS,
 * com "x" na lista dos apagados.
 * $o: no (conta ou campanha consultada), conta, evento, campanha, dias (tamanho da janela), limite, espera (segundos), versao, token.
 */
function coletarDiasDosAnuncios($db, array $o, ?string $cursor = null): array {
    if ($cursor) {
        if (!preg_match('/^JANELA:(\d{4}-\d{2}-\d{2})\|(\d{4}-\d{2}-\d{2})\|([0-2])(x?)\|([0-2])\|(.*)$/s', $cursor, $m)) return ['success' => false, 'phase' => 'snapshots', 'message' => 'Cursor de período inválido. Inicie uma nova sincronização.'];
        list(, $ini, $fim, , , , $depois) = $m;
        $fim = min($fim, date('Y-m-d')); $forma = (int)$m[3]; $apagados = $m[4] === 'x'; $falhas = (int)$m[5];
    } else {
        list($ini, $fim) = periodoDosAnuncios($db, $o['conta'], (int)($o['evento'] ?? 0), (string)($o['campanha'] ?? ''));
        $forma = $falhas = 0; $apagados = false; $depois = '';
    }
    if ($ini > $fim) return ['success' => true, 'phase' => 'snapshots', 'saved' => 0, 'has_more' => false, 'next_cursor' => null, 'message' => 'Já atualizado'];
    $de = max($ini, date('Y-m-d', strtotime("{$fim} -" . ($o['dias'] - 1) . ' days')));

    // de onde seguir quando esta parte acaba, com ou sem falha: os apagados da mesma janela e, depois deles, a janela anterior
    $seguinte = function (int $forma) use ($db, $o, $ini, $de, $fim, $apagados) {
        if (!$apagados) return "{$fim}|{$forma}x";
        $antes = function (string $dia) { return date('Y-m-d', strtotime("{$dia} -1 day")); };
        $ate = $antes($de); $certos = [];
        if (!empty($o['campanha']) && $ate >= $ini) $certos = array_column(diasDaCampanha($db, $o['conta'], $o['campanha'], $ini, $ate), 'certo', 'dia');
        while (!empty($certos[$ate])) $ate = $antes($ate);   // botão do evento: os dias certos não precisam ser pedidos de novo
        return $ate >= $ini ? "{$ate}|{$forma}" : null;
    };
    $responde = function (?string $proximo, int $gravadas, string $faltou = '', bool $parar = false, string $pagina = '') use ($o, $ini, $de, $fim, $apagados, $falhas) {
        $r = ['success' => $faltou === '', 'phase' => 'snapshots', 'saved' => $gravadas, 'requested_since' => $de, 'requested_until' => $fim];
        $data = function ($d) { return date('d/m', strtotime($d)); };
        $seguidas = $apagados ? $falhas : ($faltou !== '' && !$gravadas ? $falhas + 1 : 0);
        if ($parar || $seguidas === 3) {
            if ($de > $ini) $r['parou'] = ($parar ? 'parou aqui' : 'três falhas seguidas') . ": nada antes de {$data($de)} foi pedido";
            $r['parar'] = $parar; $proximo = null;
        }
        return $r + ['has_more' => $proximo !== null, 'next_cursor' => $proximo === null ? null : "JANELA:{$ini}|{$proximo}|{$seguidas}|{$pagina}",
            'message' => $faltou === '' ? "{$gravadas} snapshots ({$data($de)} a {$data($fim)})" : ($apagados ? 'anúncios apagados: ' : '') . str_replace($o['token'], '***', $faltou)];
    };
    $pede = function (int $forma) use ($o, $de, $fim, $depois, $apagados) {
        $url = "https://graph.facebook.com/{$o['versao']}/{$o['no']}/insights?fields=" . CRIATIVOS_CAMPOS[$forma] . "&level=ad&time_increment=1&limit={$o['limite']}"
             . '&time_range=' . urlencode(json_encode(['since' => $de, 'until' => $fim]))
             . ($apagados ? '&filtering=' . urlencode(json_encode(CRIATIVOS_APAGADOS)) : '')
             . ($depois !== '' ? '&after=' . urlencode($depois) : '');
        $ch = curl_init();
        curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_TIMEOUT => $o['espera'],
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $o['token']]]);
        $bruto = curl_exec($ch);
        $r = $bruto !== false ? json_decode($bruto, true) : null;
        if (is_array($r) && (isset($r['data']) || isset($r['error']))) $volta = $r;
        else $volta = ['error' => ['code' => 0, 'message' => $bruto === false ? 'sem resposta da Meta: ' . curl_strerror(curl_errno($ch)) : 'resposta inválida da Meta']];
        curl_close($ch);
        return $volta;
    };

    for ($formaDaJanela = $forma;; $forma++) {
        $r = $pede($forma);
        // instabilidade ou limite de uso: mais uma tentativa igual
        if (isset($r['error']) && in_array((int)($r['error']['code'] ?? 0), array_merge([0], MetaAPI::RETRY_CODES), true)) { sleep(3); $r = $pede($forma); }
        if (!isset($r['error'])) break;
        $codigo = (int)($r['error']['code'] ?? 0);
        // recusado: tenta o mais simples, mas só no começo da janela, porque o cursor pertence ao pedido
        if ($codigo === 100 && $depois === '' && $forma < count(CRIATIVOS_CAMPOS) - 1) continue;
        $detalhe = $r['error']['error_user_msg'] ?? ($r['error']['error_subcode'] ?? '');
        return $responde($seguinte($formaDaJanela), 0, "Graph API erro {$codigo}: " . ($r['error']['message'] ?? 'desconhecido') . ($detalhe ? " [{$detalhe}]" : ''), metaMandaParar($codigo));
    }

    // Uma linha ruim não leva as outras. Sem o gasto, gravar poria zero por cima do valor certo.
    $gravadas = 0; $faltou = $cadastrados = [];
    foreach ($r['data'] as $l) {
        if (!isset($l['ad_id'], $l['spend'], $l['date_start'])) { $faltou['a Meta devolveu linha sem anúncio, gasto ou data'] = 1; continue; }
        try {
            if (!isset($cadastrados[$l['ad_id']])) cadastrarAnunciosQueFaltam($db, $o['conta'], [$l]);
            $cadastrados[$l['ad_id']] = 1;
            gravarDiaDoAnuncio($db, $o['conta'], $l);
            $gravadas++;
        } catch (Throwable $e) { $faltou['linha não gravada: ' . $e->getMessage()] = 1; }
    }
    $pagina = '';
    if (!empty($r['paging']['next'])) {
        $pagina = (string)($r['paging']['cursors']['after'] ?? '');
        if ($pagina === '') $faltou['a Meta anunciou outra página sem dizer qual'] = 1;
    }
    return $responde($pagina !== '' ? "{$fim}|{$forma}" . ($apagados ? 'x' : '') : $seguinte($forma), $gravadas, implode('; ', array_keys($faltou)), false, $pagina);
}

/** Junta a falta da resposta $r às anteriores (motivo => períodos). Janelas vizinhas, da mais nova para a mais antiga, viram um período só. */
function anotarFalta(array &$faltou, array $r): void {
    $motivo = $r['message'] ?? 'erro'; $faltou += [$motivo => []];
    if (isset($r['requested_since'])) {
        $n = count($faltou[$motivo]) - 1;
        if ($n >= 0 && $faltou[$motivo][$n][0] <= date('Y-m-d', strtotime("{$r['requested_until']} +1 day"))) $faltou[$motivo][$n][0] = $r['requested_since'];
        else $faltou[$motivo][] = [$r['requested_since'], $r['requested_until']];
    }
    if (isset($r['parou'])) $faltou += [$r['parou'] => []];
}

function faltaPorExtenso(array $faltou): string {
    $data = function ($d) { return date('d/m', strtotime($d)); }; $itens = [];
    foreach ($faltou as $motivo => $periodos) $itens[] = $motivo . ($periodos ? ' (' . implode(', ', array_map(function ($p) use ($data) { return $data($p[0]) . ' a ' . $data($p[1]); }, $periodos)) . ')' : '');
    return implode('; ', $itens);
}

/** Anúncio apagado antes de a lista de anúncios passar por ele não teria nome nem campanha, e o gasto ficaria fora do evento. */
function cadastrarAnunciosQueFaltam($db, string $conta, array $linhas): void {
    $novos = [];
    foreach ($linhas as $l) if (!empty($l['ad_id']) && !empty($l['campaign_id'])) $novos[$l['ad_id']] = $l;
    if (!$novos) return;
    $ja = $db->fetchAll('SELECT ad_id FROM ad_creatives WHERE account_id=? AND ad_id IN (' . implode(',', array_fill(0, count($novos), '?')) . ')', array_merge([$conta], array_map('strval', array_keys($novos))));
    foreach (array_diff_key($novos, array_flip(array_column($ja, 'ad_id'))) as $id => $l) {
        $db->execute("INSERT INTO ad_creatives (account_id,ad_id,campaign_id,ad_name,creative_id,title,body,image_url,thumbnail_url,is_dynamic) VALUES (?,?,?,?,'','','','','',0)
                      ON DUPLICATE KEY UPDATE campaign_id=VALUES(campaign_id)", [$conta, (string)$id, $l['campaign_id'], $l['ad_name'] ?? '']);
    }
}

/**
 * Anúncios que valem a busca de peças: os dinâmicos e, depois, os de maior gasto desde $desde. A marca de dinâmico falha em alguns
 * formatos, e a Meta responde vazio quando o anúncio não é dinâmico. $onde filtra ad_creatives (alias a).
 */
function anunciosComPecas($db, string $desde, string $onde, array $args): array {
    return $db->fetchAll("SELECT a.ad_id, a.account_id, a.campaign_id FROM ad_creatives a
        JOIN (SELECT ad_id, account_id, SUM(spend) AS gasto FROM ad_creative_snapshots WHERE snapshot_date >= ? GROUP BY ad_id, account_id) s
          ON s.ad_id = a.ad_id AND s.account_id = a.account_id
        WHERE s.gasto > 0 AND {$onde} ORDER BY a.is_dynamic DESC, s.gasto DESC LIMIT 25",
        array_merge([$desde], $args));
}
