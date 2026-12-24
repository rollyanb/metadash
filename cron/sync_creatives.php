<?php
// api/sync_creatives.php — sync paginado, nunca dá timeout
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);
set_time_limit(60); // cada fase tem no máximo 60s

// Quando uma fase roda dentro do mesmo processo (sem shell_exec), j() devolve
// o resultado por exceção em vez de encerrar o script inteiro.
// Guardas obrigatórias: o arquivo é reincluído a cada fase e redeclarar
// classe ou função é erro fatal.
if (!class_exists('FaseConcluida')) {
    class FaseConcluida extends Exception {
        public $dados;
        public function __construct($dados) { $this->dados = $dados; parent::__construct('fase concluida'); }
    }
}
if (!function_exists('j')) {
    function j($d){
        if (!empty($GLOBALS['SYNC_EM_PROCESSO'])) throw new FaseConcluida($d);
        echo json_encode($d, JSON_UNESCAPED_UNICODE); exit;
    }
}

if (!function_exists('registrarColeta')) {
    /** A rodada aparece no registro de Configurações, com o motivo de cada falha. */
    function registrarColeta($db, $status, $mensagem, $contas) {
        try { $db->execute("INSERT INTO sync_log (sync_type, status, message, accounts_synced) VALUES ('creatives', ?, ?, ?)", [$status, mb_substr($mensagem, 0, 1000), $contas]); }
        catch (Exception $e) { app_log('error', 'Coleta de anúncios sem registro: ' . $e->getMessage()); }
    }
}

// Só registra o handler uma vez: o arquivo é reincluído a cada fase.
if (empty($GLOBALS['SYNC_SHUTDOWN_OK'])) {
$GLOBALS['SYNC_SHUTDOWN_OK'] = true;
register_shutdown_function(function(){
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success'=>false,'error'=>'Fatal: '.$e['message'].' em '.$e['file'].':'.$e['line']], JSON_UNESCAPED_UNICODE);
    }
});
}

require_once __DIR__ . '/../includes/auth.php';
if (PHP_SAPI !== 'cli' && (!Auth::isLoggedIn() || Auth::getRole() !== 'admin')) j(['error'=>'Acesso negado']);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/meta_api.php';
require_once __DIR__ . '/../includes/fx.php';
require_once __DIR__ . '/../includes/meta_leads.php';
require_once __DIR__ . '/../includes/sync_alvos.php';
require_once __DIR__ . '/../includes/creative_coleta.php';

$db  = Database::getInstance();
$api = new MetaAPI();
if (!$api->hasToken()) j(['success'=>false,'message'=>'Token não configurado']);

$cliPayload = null;
if (PHP_SAPI === 'cli') {
    foreach (($argv ?? []) as $arg) {
        if (strpos($arg, '--payload=') === 0) {
            $decoded = base64_decode(substr($arg, 10), true);
            $cliPayload = $decoded !== false ? json_decode($decoded, true) : null;
            break;
        }
    }
}
if (isset($GLOBALS['SYNC_PAYLOAD_FASE'])) {
    $input = $GLOBALS['SYNC_PAYLOAD_FASE'];
    $cliRunner = false;
} else {
    $input     = is_array($cliPayload) ? $cliPayload : (json_decode(file_get_contents('php://input'), true) ?: []);
    $cliRunner = PHP_SAPI === 'cli' && !is_array($cliPayload);
}
$input['action'] = $input['action'] ?? ($cliRunner ? 'cli_runner' : 'sync_one');
$action    = $input['action']     ?? 'sync_one';
$token     = $api->getTokenValue();
$ver       = metaApiVersion();

// A tarefa cron chama este arquivo sem sessão web. Orquestra as mesmas fases
// em processos curtos para respeitar o limite de execução de cada requisição.
if ($action === 'cli_runner') {
    // A hospedagem compartilhada da Hostinger desativa shell_exec/proc_open, então
    // cada fase roda neste mesmo processo: o arquivo é reincluído com o payload
    // em uma global e j() devolve o resultado por exceção em vez de encerrar.
    // O limite de tempo é renovado a cada fase, que era o motivo original de
    // abrir um processo por fase.
    $runPhase = function (array $payload) {
        $GLOBALS['SYNC_PAYLOAD_FASE'] = $payload;
        $GLOBALS['SYNC_EM_PROCESSO']  = true;
        $resultado = ['success'=>false,'message'=>'A fase terminou sem devolver resultado'];
        ob_start();
        try {
            @set_time_limit(120);
            include __FILE__;
        } catch (FaseConcluida $fim) {
            $resultado = is_array($fim->dados) ? $fim->dados : ['success'=>false,'message'=>'Resultado inesperado da fase'];
        } catch (Throwable $e) {
            $resultado = ['success'=>false,'message'=>get_class($e) . ': ' . $e->getMessage()];
        }
        $lixo = trim((string)ob_get_clean());
        unset($GLOBALS['SYNC_PAYLOAD_FASE'], $GLOBALS['SYNC_EM_PROCESSO']);
        // Se a fase imprimiu algo fora do j(), é aviso do PHP: não contamina o retorno.
        if ($lixo !== '' && empty($resultado['success']) && empty($resultado['message'])) {
            $resultado['message'] = substr($lixo, 0, 180);
        }
        return $resultado;
    };
    $list = $runPhase(['action'=>'get_accounts']);
    if (!isset($list['accounts']) || !is_array($list['accounts'])) {
        $msg = 'Falha ao listar contas: ' . ($list['message'] ?? $list['error'] ?? 'resposta inválida');
        registrarColeta($db, 'error', $msg, 0); fwrite(STDERR, $msg . PHP_EOL); exit(1);
    }
    // 1º os números de todas as contas; as peças são complemento e não podem gastar o limite da Meta antes deles
    $erros = []; $feitas = []; $linhas = 0;
    foreach ($list['accounts'] as $account) {
        if (empty($account['needs_sync'])) continue;
        $accountId = (string)$account['account_id']; $nome = $account['account_name'] ?: $accountId;
        $falhas = [];
        foreach (['ads','snapshots'] as $phaseName) {   // os números não dependem da lista de anúncios: uma falha nela não os impede
            $cursor = null; $faltou = [];
            do {
                $result = $runPhase(['action'=>'sync_one','phase'=>$phaseName,'account_id'=>$accountId] + ($cursor ? ['cursor'=>$cursor] : []));
                if ($phaseName === 'snapshots') $linhas += (int)($result['saved'] ?? 0);
                $cursor = $result['next_cursor'] ?? null;   // nos números vem também na falha: o que não veio não impede o resto
                if (empty($result['success'])) anotarFalta($faltou, $result);
                elseif (!empty($result['has_more']) && !$cursor) $faltou['a Meta anunciou outra página sem dizer qual'] = [];
            } while ($cursor);
            if ($faltou) $falhas[] = "{$phaseName}: " . faltaPorExtenso($faltou);
        }
        if (!$falhas) {
            $done = $runPhase(['action'=>'sync_one','phase'=>'done','account_id'=>$accountId]);   // só depois de tudo dar certo
            if (empty($done['success'])) $falhas[] = 'data da coleta não gravada: ' . ($done['message'] ?? 'erro');
        }
        if ($falhas) { $erros[] = "{$nome} (" . implode('; ', $falhas) . ')'; fwrite(STDERR, end($erros) . PHP_EOL); }
        else { $feitas[$accountId] = $nome; fwrite(STDOUT, "{$nome}: sincronizada" . PHP_EOL); }
    }
    $resumo = count($feitas) . ' conta(s) sincronizada(s), ' . count($erros) . " com erro; {$linhas} linha(s) de anúncio por dia";
    if ($feitas || $erros) registrarColeta($db, $erros ? ($feitas ? 'partial' : 'error') : 'success', $resumo . ($erros ? ' · ' . implode(' | ', array_slice($erros, 0, 5)) : ''), count($feitas));

    // 2º as peças (imagens e vídeos) dos anúncios
    $comPecas = 0; $recusas = [];
    foreach ($feitas as $accountId => $nome) {
        $lista = $runPhase(['action'=>'list_dynamic','account_id'=>$accountId]);
        if (empty($lista['success'])) $recusas[] = "{$nome}: " . ($lista['message'] ?? 'erro');
        foreach (($lista['ads'] ?? []) as $adId) {
            $gravadas = 0;
            foreach (['image_asset','video_asset'] as $breakdown) {
                $pecas = $runPhase(['action'=>'sync_one','phase'=>'assets','account_id'=>$accountId,'ad_id'=>$adId,'breakdown'=>$breakdown]);
                if (empty($pecas['success'])) $recusas[] = "anúncio {$adId}: " . ($pecas['message'] ?? 'erro');
                $gravadas += (int)($pecas['saved'] ?? 0);
            }
            if ($gravadas) $comPecas++;
        }
    }
    if ($recusas) registrarColeta($db, 'partial', "Peças: {$comPecas} anúncio(s) com peças, " . count($recusas) . ' pedido(s) sem resposta. Primeiro motivo: ' . $recusas[0], count($feitas));
    fwrite(STDOUT, "Concluído: {$resumo}; {$comPecas} anúncio(s) com peças, " . count($recusas) . ' pedido(s) de peças sem resposta.' . PHP_EOL);
    exit($erros ? 1 : 0);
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
        SELECT c.account_id, a.account_name, c.last_synced_at, c.last_sync_status,
               TIMESTAMPDIFF(MINUTE, c.last_synced_at, NOW()) AS minutos_sync
        FROM creative_sync_accounts c
        JOIN ad_accounts a ON a.account_id = c.account_id
        WHERE a.status IN ('ACTIVE','PAYMENT_REQUIRED')
        ORDER BY a.account_name
    ");
    $accounts = array_values(array_filter($accounts, function ($c) use ($deEventos) { return in_array($c['account_id'], $deEventos, true); }));

    foreach ($accounts as &$acc) list($acc['needs_sync'], $acc['skip_reason']) = precisaColetarCriativos($acc['minutos_sync'], $force);
    unset($acc);

    $toSync = 0;
    foreach ($accounts as $a) { if ($a['needs_sync']) $toSync++; }
    j(['accounts'=>$accounts,'total'=>count($accounts),'to_sync'=>$toSync,'to_skip'=>count($accounts)-$toSync]);
}

// Lista os anúncios da conta em que vale buscar as peças
if ($action === 'list_dynamic') {
    $accId = (string)($input['account_id'] ?? '');
    if ($accId === '') j(['success'=>false,'message'=>'account_id não informado']);
    try { $ads = array_column(anunciosComPecas($db, date('Y-m-d', strtotime('-10 days')), 'a.account_id = ?', [$accId]), 'ad_id'); }
    catch (Exception $e) { j(['success'=>false,'message'=>$e->getMessage()]); }
    j(['success'=>true,'ads'=>$ads]);   // fora do try: na tarefa, j() devolve o resultado por exceção
}

// ── FASES DE SYNC ─────────────────────────────────────────────────────────────
$accountId = $input['account_id'] ?? '';
$phase     = $input['phase']      ?? 'ads'; // ads | snapshots | assets | done
if (!$accountId) j(['success'=>false,'message'=>'account_id não informado']);

// ── FASE 1: ADS ───────────────────────────────────────────────────────────────
if ($phase === 'ads') {
    $cursor = $input['cursor'] ?? null;
    $saved  = 0;
    $dynamic = 0;

    $url = "https://graph.facebook.com/{$ver}/{$accountId}/ads"
         . "?fields=id,name,campaign_id,creative{id,name,title,body,image_url,thumbnail_url,object_story_spec,asset_feed_spec}"
         . "&effective_status=[\"ACTIVE\",\"PAUSED\",\"CAMPAIGN_PAUSED\",\"ADSET_PAUSED\",\"ARCHIVED\"]&limit=50&access_token={$token}";
    if ($cursor) $url .= "&after={$cursor}";

    $r = metaGet($url);
    if (!$r || isset($r['error'])) {
        $msg = str_replace($token, '***', $r['error']['message'] ?? 'Erro ao buscar anúncios');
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
    j(coletarDiasDosAnuncios($db, ['no'=>$accountId, 'conta'=>$accountId,
        'dias'=>7, 'limite'=>200, 'espera'=>55, 'versao'=>$ver, 'token'=>$token], $input['cursor'] ?? null));   // 7 dias por pedido: períodos longos por anúncio estouram o limite da Meta
}

// ── FASE 3: ASSETS DE UM ANÚNCIO DINÂMICO ────────────────────────────────────
if ($phase === 'assets') {
    $adId     = $input['ad_id'] ?? '';
    $breakdown = $input['breakdown'] ?? 'image_asset'; // image_asset | video_asset
    if (!$adId) j(['success'=>false,'message'=>'ad_id não informado']);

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
        j(['success'=>false,'phase'=>'assets','saved'=>0,
           'message'=>'sem assets (' . mb_substr(str_replace($token, '***', $m), 0, 90) . ')',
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
