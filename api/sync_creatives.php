<?php
// api/sync_creatives.php — sync paginado, nunca dá timeout
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);
set_time_limit(45); // mantém a chamada abaixo do timeout do proxy da hospedagem

function j($d){ echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

register_shutdown_function(function(){
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success'=>false,'error'=>'Fatal: '.$e['message'].' em '.$e['file'].':'.$e['line']], JSON_UNESCAPED_UNICODE);
    }
});

require_once __DIR__ . '/../includes/auth.php';
if (!Auth::isLoggedIn() || Auth::getRole() !== 'admin') j(['error'=>'Acesso negado']);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/meta_api.php';
require_once __DIR__ . '/../includes/fx.php';
require_once __DIR__ . '/../includes/meta_leads.php';
require_once __DIR__ . '/../includes/sync_alvos.php';
require_once __DIR__ . '/../includes/creative_coleta.php';

$db  = Database::getInstance();
$api = new MetaAPI();
if (!$api->hasToken()) j(['success'=>false,'message'=>'Token não configurado']);

$input     = json_decode(file_get_contents('php://input'), true) ?: [];
$action    = $input['action']     ?? 'sync_one';
$token     = $api->getTokenValue();
$ver       = metaApiVersion();

function eventCampaignAccountIds($db, $eventId) {
    $accounts = array_column($db->fetchAll('SELECT account_id FROM event_accounts WHERE event_id=?', [$eventId]), 'account_id');
    if (!$accounts) {
        $event = $db->fetch('SELECT account_id FROM events WHERE id=?', [$eventId]);
        if (!empty($event['account_id'])) $accounts[] = $event['account_id'];
    }
    return array_values(array_unique(array_map(function($id) {
        return 'act_' . preg_replace('/^act_/', '', (string)$id);
    }, $accounts)));
}

function assertEventCampaign($db, $eventId, $campaignId, $accountId) {
    if (!$eventId || !$campaignId || !$accountId) j(['success'=>false,'message'=>'Escopo do evento incompleto.']);
    $linked = $db->fetch('SELECT 1 FROM event_campaigns WHERE event_id=? AND campaign_id=?', [$eventId, $campaignId]);
    $accountId = 'act_' . preg_replace('/^act_/', '', (string)$accountId);
    if (!$linked || !in_array($accountId, eventCampaignAccountIds($db, $eventId), true)) {
        j(['success'=>false,'message'=>'A campanha ou a conta não está vinculada a este evento.']);
    }
}

// O botão dentro do evento trabalha só com as campanhas associadas a ele.
if ($action === 'get_event_scope') {
    $eventId = (int)($input['event_id'] ?? 0);
    $event = $eventId ? $db->fetch('SELECT date_campaign_start,date_campaign_end FROM events WHERE id=?', [$eventId]) : null;
    if (!$event) j(['success'=>false,'message'=>'Evento não encontrado.']);
    $campaigns = $db->fetchAll('SELECT campaign_id,campaign_name FROM event_campaigns WHERE event_id=? ORDER BY campaign_name', [$eventId]);
    if (!$campaigns) j(['success'=>false,'message'=>'Vincule campanhas ao evento antes de sincronizar os criativos.']);
    $ids = array_values(array_unique(array_column($campaigns, 'campaign_id')));
    $accounts = eventCampaignAccountIds($db, $eventId);
    $metaById = [];
    foreach (array_chunk($ids, 50) as $chunk) {
        $encoded = implode(',', array_map('rawurlencode', $chunk));
        $batch = metaGet("https://graph.facebook.com/{$ver}/?ids={$encoded}&fields=id,account_id&access_token=" . rawurlencode($token));
        if (!isset($batch['error'])) {
            foreach ($batch as $campaignId => $meta) {
                if (is_array($meta) && !isset($meta['error']) && !empty($meta['account_id'])) {
                    $metaById[(string)$campaignId] = 'act_' . preg_replace('/^act_/', '', (string)$meta['account_id']);
                }
            }
        }
    }
    $result = [];
    foreach ($campaigns as $campaign) {
        $campaignId = (string)$campaign['campaign_id'];
        $accountId = $metaById[$campaignId] ?? '';
        if (!$accountId || !in_array($accountId, $accounts, true)) {
            j(['success'=>false,'message'=>'Não foi possível confirmar a conta da campanha ' . ($campaign['campaign_name'] ?: $campaignId) . '. Confira as contas vinculadas ao evento.']);
        }
        $result[] = ['campaign_id'=>$campaignId,'campaign_name'=>$campaign['campaign_name'],'account_id'=>$accountId];
    }
    $start = $event['date_campaign_start'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$start)) $start = date('Y-m-d', strtotime('-32 days'));
    $today = date('Y-m-d');
    $end = $event['date_campaign_end'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$end) || $end > $today) $end = $today;
    j(['success'=>true,'campaigns'=>$result,'date_start'=>$start,'date_end'=>$end]);
}

// ── GET ACCOUNTS ─────────────────────────────────────────────────────────────
if ($action === 'get_accounts') {
    $force    = !empty($input['force']);

    // Garante que toda conta usada por evento ativo esteja na lista de sync.
    // Sem isso, a 2ª conta de um evento multi-contas nunca teria criativos.
    $deEventos = contasDeEventosEmAndamento($db);
    try { registrarContasDeCriativos($db, $deEventos); }          // falha numa conta nova não para o sync das outras
    catch (Exception $e) { error_log('creative_sync_accounts: ' . $e->getMessage()); }

    $accounts = $db->fetchAll("
        SELECT c.account_id, a.account_name, c.last_synced_at, c.last_sync_status
        FROM creative_sync_accounts c
        JOIN ad_accounts a ON a.account_id = c.account_id
        WHERE a.status IN ('ACTIVE','PAYMENT_REQUIRED')
        ORDER BY a.account_name
    ");

    $threeDaysAgo = strtotime('-3 days');
    foreach ($accounts as &$acc) {
        if ($force || empty($acc['last_synced_at'])) {
            $acc['needs_sync']  = true;
            $acc['skip_reason'] = '';
        } else {
            $lastSync = strtotime($acc['last_synced_at']);
            if ($lastSync < $threeDaysAgo) {
                $acc['needs_sync']  = true;
                $acc['skip_reason'] = '';
            } else {
                $acc['needs_sync']  = false;
                $hrs = round((time() - $lastSync) / 3600, 1);
                $acc['skip_reason'] = "sync há {$hrs}h";
            }
        }
    }
    unset($acc);

    $toSync = 0;
    foreach ($accounts as $a) { if ($a['needs_sync']) $toSync++; }
    j(['accounts'=>$accounts,'total'=>count($accounts),'to_sync'=>$toSync,'to_skip'=>count($accounts)-$toSync]);
}

// Lista os anúncios dinâmicos da conta, para buscar os assets de cada um
if (($input['action'] ?? '') === 'list_dynamic') {
    $eventId = (int)($input['event_id'] ?? 0);
    if ($eventId) {
        try {
            $rows = $db->fetchAll("SELECT ac.ad_id,ac.account_id,ac.campaign_id FROM ad_creatives ac
                                   JOIN event_campaigns ec ON ec.campaign_id=ac.campaign_id AND ec.event_id=?
                                   ORDER BY ac.is_dynamic DESC,ac.spend DESC LIMIT 25", [$eventId]);
            j(['success'=>true,'ads'=>$rows]);
        } catch (Exception $e) { j(['success'=>false,'message'=>$e->getMessage()]); }
    }
    $accId = $input['account_id'] ?? '';
    if (!$accId) j(['success'=>false,'message'=>'account_id não informado']);
    try {
        // Inclui os marcados como dinâmicos E os de maior gasto: a detecção por
        // asset_feed_spec falha em alguns formatos (Advantage+ sem feed explícito),
        // e a própria Meta responde vazio quando o anúncio não é dinâmico.
        $rows = $db->fetchAll("SELECT ad_id FROM ad_creatives
                               WHERE account_id = ?
                               ORDER BY is_dynamic DESC, spend DESC
                               LIMIT 25", [$accId]);
        j(['success'=>true, 'ads'=>array_column($rows, 'ad_id')]);
    } catch (Exception $e) {
        j(['success'=>false, 'message'=>$e->getMessage()]);
    }
}

// ── FASES DE SYNC ─────────────────────────────────────────────────────────────
$accountId = $input['account_id'] ?? '';
$eventId = (int)($input['event_id'] ?? 0);
$campaignId = (string)($input['campaign_id'] ?? '');
$phase     = $input['phase']      ?? 'ads'; // ads | snapshots | assets | done
if (!$accountId) j(['success'=>false,'message'=>'account_id não informado']);

if ($campaignId) assertEventCampaign($db, $eventId, $campaignId, $accountId);

// ── FASE 1: ADS ───────────────────────────────────────────────────────────────
if ($phase === 'ads') {
    $cursor = $input['cursor'] ?? null;
    $saved  = 0;
    $dynamic = 0;

    $adsNode = $campaignId ?: $accountId;
    $url = "https://graph.facebook.com/{$ver}/{$adsNode}/ads"
         . "?fields=id,name,campaign_id,creative{id,name,title,body,image_url,thumbnail_url,object_story_spec,asset_feed_spec}"
         // Respostas menores evitam 504 ao expandir o objeto creative em contas grandes.
         . ($campaignId ? "&limit=10" : "&effective_status=[\"ACTIVE\",\"PAUSED\",\"CAMPAIGN_PAUSED\",\"ADSET_PAUSED\",\"ARCHIVED\"]&limit=10")
         . "&access_token={$token}";
    if ($cursor) $url .= "&after={$cursor}";

    $r = metaGet($url);
    if (!$r || isset($r['error'])) {
        $msg = $r['error']['message'] ?? 'Erro ao buscar anúncios';
        j(['success'=>false,'message'=>$msg]);
    }

    foreach ($r['data'] ?? [] as $ad) {
        $cre = $ad['creative'] ?? [];
        $img = $cre['image_url'] ?? '';
        if (!$img) {
            $spec = $cre['object_story_spec'] ?? [];
            $img  = $spec['link_data']['picture'] ?? $spec['video_data']['image_url'] ?? '';
        }
        if (!$img) $img = $cre['thumbnail_url'] ?? '';

        $afs       = $cre['asset_feed_spec'] ?? [];
        $isDynamic = 0;
        if (!empty($afs)) {
            $ic = count($afs['images']??[]);
            $vc = count($afs['videos']??[]);
            $bc = count($afs['bodies']??[]);
            $tc = count($afs['titles']??[]);
            if ($ic > 1 || $vc > 1 || ($ic + $vc > 1) || $bc > 1 || $tc > 1) $isDynamic = 1;
        }
        if ($isDynamic) $dynamic++;

        $db->execute(
            "INSERT INTO ad_creatives (account_id,ad_id,campaign_id,ad_name,creative_id,title,body,image_url,thumbnail_url,is_dynamic)
             VALUES (?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                campaign_id=VALUES(campaign_id),
                ad_name=VALUES(ad_name),title=VALUES(title),body=VALUES(body),
                image_url=VALUES(image_url),thumbnail_url=VALUES(thumbnail_url),is_dynamic=VALUES(is_dynamic)",
            [$accountId,$ad['id'],$ad['campaign_id']??'',$ad['name']??'',$cre['id']??'',$cre['title']??'',$cre['body']??'',$img,$cre['thumbnail_url']??'',$isDynamic]
        );
        $saved++;
    }

    $nextCursor = $r['paging']['cursors']['after'] ?? null;
    $hasNext    = !empty($r['paging']['next']);

    j(['success'=>true,'phase'=>'ads','saved'=>$saved,'dynamic'=>$dynamic,
       'next_cursor'=>$hasNext ? $nextCursor : null,
       'has_more'=>$hasNext,'message'=>"{$saved} anúncios ({$dynamic} dinâmicos)"]);
}

// ── FASE 2: SNAPSHOTS DIÁRIOS ─────────────────────────────────────────────────
if ($phase === 'snapshots') {
    j(coletarDiasDosAnuncios($db, ['no'=>$campaignId ?: $accountId, 'conta'=>$accountId, 'evento'=>$eventId, 'campanha'=>$campaignId,
        'dias'=>3, 'limite'=>100, 'espera'=>20, 'versao'=>$ver, 'token'=>$token], $input['cursor'] ?? null));   // 3 dias por pedido: períodos longos por anúncio estouram o limite da Meta
}

// ── FASE 3: ASSETS DE UM ANÚNCIO DINÂMICO ────────────────────────────────────
if ($phase === 'assets') {
    $adId     = $input['ad_id'] ?? '';
    $breakdown = $input['breakdown'] ?? 'image_asset'; // image_asset | video_asset
    if (!$adId) j(['success'=>false,'message'=>'ad_id não informado']);
    if ($campaignId) {
        $adLinked = $db->fetch('SELECT 1 FROM ad_creatives WHERE ad_id=? AND account_id=? AND campaign_id=? LIMIT 1', [$adId,$accountId,$campaignId]);
        if (!$adLinked) j(['success'=>false,'message'=>'O anúncio não pertence à campanha vinculada ao evento.']);
    }

    // Janela própria: o $dateStart do sync incremental vira "hoje" depois que os
    // snapshots rodam, e a busca de assets voltava vazia. Aqui usamos o período
    // de vida do anúncio (ou os últimos 90 dias).
    // datas reais de veiculação vêm dos snapshots diários; ad_creatives pode estar vazio
    $aDates = $db->fetch("SELECT MIN(snapshot_date) ini, MAX(snapshot_date) fim
                          FROM ad_creative_snapshots WHERE ad_id=?", [$adId]);
    if (empty($aDates['ini'])) {
        $aDates = $db->fetch("SELECT MIN(date_start) ini, MAX(date_end) fim FROM ad_creatives WHERE ad_id=?", [$adId]);
    }
    $aIni = !empty($aDates['ini']) ? $aDates['ini'] : date('Y-m-d', strtotime('-90 days'));
    $aFim = !empty($aDates['fim']) ? min($aDates['fim'], date('Y-m-d')) : date('Y-m-d');
    if ($aIni > $aFim) { $aIni = date('Y-m-d', strtotime('-90 days')); $aFim = date('Y-m-d'); }
    // a Meta limita breakdown de asset a 90 dias
    if (strtotime($aFim) - strtotime($aIni) > 90 * 86400) {
        $aIni = date('Y-m-d', strtotime($aFim . ' -90 days'));
    }

    $url = "https://graph.facebook.com/{$ver}/{$adId}/insights"
         . "?fields=impressions,reach,clicks,spend,actions,action_values"
         . "&breakdowns={$breakdown}"
         . "&time_range=" . urlencode('{"since":"'.$aIni.'","until":"'.$aFim.'"}')
         . "&limit=100&access_token={$token}";

    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL=>$url, CURLOPT_RETURNTRANSFER=>true,
                            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_TIMEOUT=>45]);
    $rawA = curl_exec($ch);
    $errA = curl_error($ch);
    curl_close($ch);
    $r = $rawA !== false ? json_decode($rawA, true) : null;

    if (!$r || isset($r['error'])) {
        // reporta o motivo em vez de esconder como "sem dados"
        $m = $r['error']['message'] ?? ($errA ?: 'resposta inválida');
        j(['success'=>true,'phase'=>'assets','saved'=>0,
           'message'=>'sem assets (' . mb_substr($m, 0, 90) . ')',
           'periodo'=>$aIni . ' a ' . $aFim]);
    }
    if (empty($r['data'])) {
        j(['success'=>true,'phase'=>'assets','saved'=>0,
           'message'=>'sem assets no período', 'periodo'=>$aIni . ' a ' . $aFim]);
    }

    $pecas = [];
    $assetType = ($breakdown === 'video_asset') ? 'video' : 'image';

    foreach ($r['data'] ?? [] as $row) {
        $asset     = $row[$breakdown] ?? [];
        $assetId   = $asset['id'] ?? ($asset['hash'] ?? '');
        if (!$assetId) continue;
        $assetName = $asset['name'] ?? $asset['url'] ?? $assetId;
        $thumbUrl  = $asset['url']  ?? '';

        // Thumbnail de vídeo
        if ($assetType === 'video' && !empty($asset['id'])) {
            $vt = metaGet("https://graph.facebook.com/{$ver}/{$asset['id']}/thumbnails?access_token={$token}");
            if (!empty($vt['data'][0]['uri'])) $thumbUrl = $vt['data'][0]['uri'];
        }

        $pecas[] = ['asset_id'=>$assetId, 'asset_name'=>$assetName, 'thumbnail_url'=>$thumbUrl, 'linha'=>$row];
    }
    $saved = gravarPecasDoAnuncio($db, $adId, $accountId, $assetType, $pecas, $aIni, $aFim);

    j(['success'=>true,'phase'=>'assets','saved'=>$saved,'breakdown'=>$breakdown,'message'=>"{$saved} assets ({$assetType})"]);
}

// ── FASE FINAL: MARK DONE ─────────────────────────────────────────────────────
if ($phase === 'done') {
    $db->execute("UPDATE creative_sync_accounts SET last_synced_at=NOW(), last_sync_status='ok' WHERE account_id=?", [$accountId]);
    j(['success'=>true,'phase'=>'done','message'=>'Conta marcada como sincronizada']);
}

j(['success'=>false,'message'=>'Fase desconhecida: '.$phase]);
