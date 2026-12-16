<?php
// api/sync_conversions.php — sync de conversões via AJAX, paginado por contas
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);
set_time_limit(55); // abaixo do timeout do proxy (60s)

function j($d){ echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

require_once __DIR__ . '/../includes/auth.php';
if (!Auth::isLoggedIn() || Auth::getRole() !== 'admin') j(['error'=>'Acesso negado']);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/meta_api.php';
require_once __DIR__ . '/../includes/fx.php';

$db  = Database::getInstance();
$api = new MetaAPI();
if (!$api->hasToken()) j(['success'=>false,'message'=>'Token não configurado']);

$input     = json_decode(file_get_contents('php://input'), true) ?: [];
$offset    = max(0, (int)($input['offset'] ?? 0));
$batchSize = 5; // contas por request — mantém bem abaixo do timeout de 60s

$token     = $api->getTokenValue();
$ver       = metaApiVersion();
$dateStart = date('Y-m-d', strtotime('-32 days'));
$dateEnd   = date('Y-m-d');

require_once __DIR__ . '/../includes/sync_alvos.php';
require_once __DIR__ . '/../includes/funil.php';
require_once __DIR__ . '/../includes/meta_leads.php';
$temFunil = funilTemColunas($db);
$allAccounts = contasParaConversoes($db);
// os lotes são pedidos um a um: a ordem precisa ser a mesma em todos
usort($allAccounts, function ($a, $b) { return strcmp($a['account_id'], $b['account_id']); });
$total   = count($allAccounts);
$slice   = array_slice($allAccounts, $offset, $batchSize);

if (empty($slice)) {
    j(['success'=>true,'message'=>'Nenhuma conta para processar','synced'=>0,'has_more'=>false,'next_offset'=>$offset,'total'=>$total]);
}

$synced = 0; $errors = 0;

foreach ($slice as $account) {
    $accountId = $account['account_id'];
    try {
        $url = "https://graph.facebook.com/{$ver}/{$accountId}/insights"
             . "?fields=spend,actions,action_values"
             . "&time_range=" . urlencode('{"since":"'.$dateStart.'","until":"'.$dateEnd.'"}')
             . "&time_increment=1&level=account&limit=50"
             . "&access_token={$token}";

        $r = metaGet($url, 20); // timeout 20s
        if (!$r || isset($r['error'])) { $errors++; continue; }

        foreach ($r['data'] ?? [] as $day) {
            $date  = $day['date_start'];
            $spend = floatval($day['spend'] ?? 0);
            $views = $cart = $checkout = $purchases = $leads = 0;
            $revenue = 0.0;

            foreach ($day['actions'] ?? [] as $a) {
                $v = intval($a['value']); $t = $a['action_type'];
                if ($t === 'offsite_conversion.fb_pixel_view_content')      $views += $v;
                if ($t === 'offsite_conversion.fb_pixel_add_to_cart')       $cart  += $v;
                if ($t === 'offsite_conversion.fb_pixel_initiate_checkout')  $checkout += $v;
                if ($t === 'offsite_conversion.fb_pixel_purchase')          $purchases += $v;
            }
            $leads = metaLeads($day['actions'] ?? []);
            foreach ($day['action_values'] ?? [] as $a) {
                if ($a['action_type'] === 'offsite_conversion.fb_pixel_purchase') $revenue += floatval($a['value']);
            }

            $moedaV = FX::moedaDaConta($db, $accountId);
            $spendOrigV = $spend; $revOrigV = $revenue; $taxaV = 1.0;
            if ($moedaV !== 'BRL') {
                list($spend, $taxaV) = FX::paraBRL($db, $spendOrigV, $moedaV, $date);
                list($revenue, $zz)  = FX::paraBRL($db, $revOrigV, $moedaV, $date);
            }
            $cpv=$views>0?round($spend/$views,4):0; $cpaCart=$cart>0?round($spend/$cart,2):0;
            $cpaCheck=$checkout>0?round($spend/$checkout,2):0; $cpa=$purchases>0?round($spend/$purchases,2):0;
            $cpl=$leads>0?round($spend/$leads,2):0; $roas=$spend>0?round($revenue/$spend,2):0;

            $db->execute("INSERT INTO conversion_snapshots
                (account_id,snapshot_date,views,add_to_cart,checkout,purchases,leads,revenue,spend,cpv,cpa_cart,cpa_checkout,cpa,cpl,roas,spend_original,revenue_original,currency,fx_rate)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE views=VALUES(views),add_to_cart=VALUES(add_to_cart),checkout=VALUES(checkout),
                purchases=VALUES(purchases),leads=VALUES(leads),revenue=VALUES(revenue),spend=VALUES(spend),
                cpv=VALUES(cpv),cpa_cart=VALUES(cpa_cart),cpa_checkout=VALUES(cpa_checkout),
                cpa=VALUES(cpa),cpl=VALUES(cpl),roas=VALUES(roas),
                spend_original=VALUES(spend_original),revenue_original=VALUES(revenue_original),
                currency=VALUES(currency),fx_rate=VALUES(fx_rate),synced_at=NOW()",
            [$accountId,$date,$views,$cart,$checkout,$purchases,$leads,$revenue,$spend,$cpv,$cpaCart,$cpaCheck,$cpa,$cpl,$roas,$spendOrigV,$revOrigV,$moedaV,$taxaV]);
            if ($temFunil) funilGravar($db, false, $accountId, $day);
            $synced++;
        }
        usleep(150000); // 150ms entre contas
    } catch (Exception $e) { $errors++; }
}

$nextOffset = $offset + $batchSize;
$hasMore    = $nextOffset < $total;
$processed  = $offset + count($slice);

j([
    'success'     => true,
    'message'     => "{$processed}/{$total} contas | {$synced} registros | {$errors} erros",
    'synced'      => $synced,
    'errors'      => $errors,
    'has_more'    => $hasMore,
    'next_offset' => $nextOffset,
    'total'       => $total,
]);
