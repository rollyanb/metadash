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
 * Tarefa (conta inteira): a partir da última coleta que terminou. Botão do evento (uma campanha): a partir do último dia gravado dela.
 * Sem isso, desde o início da campanha.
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
        return [$ultimo ? max($inicio, $antes(min($ultimo, $fim), CRIATIVOS_RELER_DIAS)) : $inicio, $fim];
    }
    $ultima = $db->fetch('SELECT last_synced_at FROM creative_sync_accounts WHERE account_id = ?', [$conta])['last_synced_at'] ?? null;
    if ($ultima) return [$antes(min(substr($ultima, 0, 10), $hoje), CRIATIVOS_RELER_DIAS), $hoje];
    // nunca terminou uma coleta: recomeça do início mesmo com dias já gravados, porque a primeira pode ter caído no meio
    $corte = dataDeCorte($hoje);
    $inicio = $db->fetch('SELECT MIN(e.date_campaign_start) AS dia FROM events e LEFT JOIN event_accounts ea ON ea.event_id = e.id
                          WHERE ' . sqlEventoEmAndamento() . ' AND (ea.account_id = ? OR e.account_id = ?)', [$corte, $corte, $conta, $conta])['dia'] ?? null;
    return [dataValida($inicio) && $inicio <= $hoje ? $inicio : $antes($hoje, 32), $hoje];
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

/**
 * Pede e grava uma página dos números por dia e por anúncio. A janela, o último dia e a forma do pedido viajam no cursor: se mudassem
 * entre uma página e outra, a Meta pularia linhas. JANELA:primeiro dia|último dia|forma|cursor da Meta, em que a forma é a posição em
 * CRIATIVOS_CAMPOS seguida de "x" (página dos apagados) ou "-" (a Meta recusou o pedido dos apagados: não insistir).
 * Vai do dia mais antigo para o mais novo. Se falhar no meio, a conta não é marcada como coletada, e a próxima vez relê desde a última que terminou.
 * $o: no (conta ou campanha consultada), conta, evento, campanha, dias (tamanho da janela), limite, espera (segundos), versao, token.
 */
function coletarDiasDosAnuncios($db, array $o, ?string $cursor = null): array {
    $falha = function ($msg, array $mais = []) { return ['success' => false, 'phase' => 'snapshots', 'message' => $msg] + $mais; };
    if ($cursor) {
        if (!preg_match('/^JANELA:(\d{4}-\d{2}-\d{2})\|(\d{4}-\d{2}-\d{2})\|([0-2])([x-]?)\|(.*)$/s', $cursor, $m)) return $falha('Cursor de período inválido. Inicie uma nova sincronização.');
        list(, $ini, $fim, , $marca, $depois) = $m;
        $forma = (int)$m[3]; $fim = min($fim, date('Y-m-d'));
    } else {
        list($ini, $fim) = periodoDosAnuncios($db, $o['conta'], (int)($o['evento'] ?? 0), (string)($o['campanha'] ?? ''));
        $forma = 0; $marca = $depois = '';
    }
    if ($ini > $fim) return ['success' => true, 'phase' => 'snapshots', 'saved' => 0, 'has_more' => false, 'next_cursor' => null, 'message' => 'Já atualizado'];
    $ate = min($fim, date('Y-m-d', strtotime($ini . ' +' . ($o['dias'] - 1) . ' days')));
    $apagados = $marca === 'x';

    $pede = function (int $forma) use ($o, $ini, $ate, $depois, $apagados) {
        $url = "https://graph.facebook.com/{$o['versao']}/{$o['no']}/insights?fields=" . CRIATIVOS_CAMPOS[$forma] . "&level=ad&time_increment=1&limit={$o['limite']}"
             . '&time_range=' . urlencode(json_encode(['since' => $ini, 'until' => $ate]))
             . ($apagados ? '&filtering=' . urlencode(json_encode(CRIATIVOS_APAGADOS)) : '')
             . ($depois !== '' ? '&after=' . urlencode($depois) : '');
        $ch = curl_init();
        curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_TIMEOUT => $o['espera'],
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $o['token']]]);
        $bruto = curl_exec($ch);
        $r = $bruto !== false ? json_decode($bruto, true) : null;
        if (is_array($r) && (isset($r['data']) || isset($r['error']))) $volta = $r;
        else $volta = ['error' => ['code' => 0, 'message' => $bruto === false ? 'sem resposta da Meta: ' . curl_error($ch) : 'resposta inválida da Meta']];
        curl_close($ch);
        return $volta;
    };
    for (;; $forma++) {
        $r = $pede($forma);
        // instabilidade ou limite de uso: mais uma tentativa igual
        if (isset($r['error']) && in_array((int)($r['error']['code'] ?? 0), array_merge([0], MetaAPI::RETRY_CODES), true)) { sleep(3); $r = $pede($forma); }
        if (!isset($r['error'])) break;
        $codigo = (int)($r['error']['code'] ?? 0);
        $detalhe = $r['error']['error_user_msg'] ?? ($r['error']['error_subcode'] ?? '');
        $motivo = "Graph API erro {$codigo}: " . ($r['error']['message'] ?? 'desconhecido') . ($detalhe ? " [{$detalhe}]" : '');
        if ($apagados && $codigo === 100 && $depois === '') {   // a Meta não aceita o filtro: os outros anúncios já estão gravados
            app_log('warning', 'Anúncios apagados ou arquivados fora da coleta: ' . $motivo, ['conta' => $o['conta'], 'de' => $ini, 'ate' => $ate]);
            $r = ['data' => []]; $marca = '-';
            break;
        }
        // recusado: tenta o mais simples, mas só no começo da janela, porque o cursor pertence ao pedido
        if ($codigo !== 100 || $depois !== '' || $forma >= count(CRIATIVOS_CAMPOS) - 1) return $falha($motivo, ['requested_since' => $ini, 'requested_until' => $ate]);
    }

    // gravar uma linha sem o gasto poria zero por cima do valor certo
    foreach ($r['data'] as $l) if (!isset($l['spend'], $l['date_start'])) return $falha('A Meta devolveu uma linha sem gasto ou sem data.', ['requested_since' => $ini, 'requested_until' => $ate]);

    cadastrarAnunciosQueFaltam($db, $o['conta'], $r['data']);
    foreach ($r['data'] as $linha) gravarDiaDoAnuncio($db, $o['conta'], $linha);

    $proximo = null;
    if (!empty($r['paging']['next'])) {
        $depois = (string)($r['paging']['cursors']['after'] ?? '');
        if ($depois === '') return $falha('A Meta anunciou outra página sem dizer qual.', ['requested_since' => $ini, 'requested_until' => $ate]);
        $proximo = "JANELA:{$ini}|{$fim}|{$forma}{$marca}|{$depois}";
    } elseif ($marca === '') {
        $proximo = "JANELA:{$ini}|{$fim}|{$forma}x|";
    } elseif ($ate < $fim) {
        $proximo = 'JANELA:' . date('Y-m-d', strtotime($ate . ' +1 day')) . "|{$fim}|{$forma}" . ($marca === '-' ? '-' : '') . '|';
    }
    return ['success' => true, 'phase' => 'snapshots', 'saved' => count($r['data']), 'has_more' => $proximo !== null, 'next_cursor' => $proximo,
        'message' => count($r['data']) . ' snapshots (' . date('d/m', strtotime($ini)) . ' a ' . date('d/m', strtotime($ate)) . ')'];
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
