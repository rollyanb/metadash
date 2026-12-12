<?php
// Coleta do relatório mensal: Meta simulada e SQLite em memória, dados fictícios. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/local_report_sync.php';

class Banco {
    public $pdo;
    function __construct($comTabelas = true) {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if (!$comTabelas) return;
        foreach (['CREATE TABLE local_ads (account_id, ad_id, name, piece_key, piece_approx, media, destination, conv_goal, thumb_url, created_date)',
                  'CREATE TABLE local_ad_daily (account_id, ad_id, snapshot_date, spend, impressions, conversations, first_replies, interactions, ig_follows, video_p25, video_p100, fx_ok DEFAULT 1)',
                  'CREATE TABLE local_month_reach (account_id, month, reach, synced_at)'] as $s) $this->pdo->exec($s);
    }
    function fetchAll($s, $p = []) { $q = $this->pdo->prepare($s); $q->execute($p); return $q->fetchAll(); }
    function execute($s, $p = []) { $this->pdo->prepare($s)->execute($p); }
}
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

$dia = ['ad_id'=>'1', 'date_start'=>'2026-11-03', 'spend'=>'10', 'impressions'=>'500',
    'actions'=>[['action_type'=>'onsite_conversion.messaging_conversation_started_7d','value'=>'4'], ['action_type'=>'onsite_conversion.messaging_first_reply','value'=>'3'],
                ['action_type'=>'post_reaction','value'=>'5'], ['action_type'=>'comment','value'=>'1'], ['action_type'=>'post','value'=>'2'], ['action_type'=>'onsite_conversion.post_save','value'=>'1'], ['action_type'=>'post_engagement','value'=>'99']],
    'video_p25_watched_actions'=>[['action_type'=>'video_view','value'=>'50']], 'video_p100_watched_actions'=>[['action_type'=>'video_view','value'=>'12']]];
$meta = function ($falha = '') use ($dia) {
    return function ($u) use ($dia, $falha) {
        $u = urldecode($u);
        if ($falha && strpos($u, $falha) !== false) return ['error' => ['message' => 'falha simulada']];
        if (strpos($u, 'ids=') !== false) return ['1' => ['name'=>'Peça A', 'created_time'=>'2026-11-02T10:00:00+0000', 'adset'=>['destination_type'=>'WHATSAPP'], 'creative'=>['source_instagram_media_id'=>'777', 'video_id'=>'9', 'thumbnail_url'=>'https://x/t.jpg']]];
        if (strpos($u, 'level=account') !== false) return ['data' => [['reach' => '18400']]];
        if (strpos($u, 'instagram_profile_follow_v2') !== false) return ['data' => [['ad_id'=>'1', 'date_start'=>'2026-11-03', 'instagram_profile_follow_v2'=>'7']]];
        return ['data' => [$dia]];
    };
};
$igual = function ($v) { return $v; };
$roda = function ($db, $get, $brl) { return lrSincronizarConta($db, $get, $brl, 'https://g', 'T', 'act_1', '2026-10-01', '2026-11-30', ['2026-11']); };

vale('sem migração: detecta', !lrTabelasProntas(new Banco(false)) && lrTabelasProntas(new Banco));
$db = new Banco;
$roda($db, $meta(), $igual); $roda($db, $meta(), $igual);
$d = $db->fetchAll('SELECT * FROM local_ad_daily');
vale('rodar duas vezes não duplica', count($d) === 1 && count($db->fetchAll('SELECT * FROM local_ads')) === 1 && count($db->fetchAll('SELECT * FROM local_month_reach')) === 1);
vale('conversas, 1ª vez, interações, vídeo e seguidores', $d[0]['conversations'] == 4 && $d[0]['first_replies'] == 3 && $d[0]['interactions'] == 9 && $d[0]['video_p25'] == 50 && $d[0]['video_p100'] == 12 && $d[0]['ig_follows'] == 7);
$a = $db->fetchAll('SELECT * FROM local_ads')[0];
vale('peça pela publicação, vídeo e destino', $a['piece_key'] === 'ig:777' && $a['piece_approx'] == 0 && $a['media'] === 'video' && $a['destination'] === 'whatsapp');
vale('alcance do mês pela consulta do período', $db->fetchAll('SELECT reach FROM local_month_reach')[0]['reach'] == 18400);
$db2 = new Banco; $roda($db2, $meta('instagram_profile_follow_v2'), $igual);
vale('sem o campo de seguidores: grava o resto e deixa vazio', $db2->fetchAll('SELECT * FROM local_ad_daily')[0]['ig_follows'] === null);
$db3 = new Banco; $roda($db3, $meta(), function ($v) { return $v * 5; });
vale('gasto convertido para reais', $db3->fetchAll('SELECT spend FROM local_ad_daily')[0]['spend'] == 50);
$erros = [];
lrSincronizarConta($db, $meta('level=ad'), $igual, 'https://g', 'T', 'act_1', '2026-10-01', '2026-11-30', ['2026-11'], $erros);
vale('erro da Meta não apaga o que existe', count($erros) === 2 && count($db->fetchAll('SELECT * FROM local_ad_daily')) === 1);
$roda($db, function () { return ['data' => []]; }, $igual);
vale('resposta vazia não apaga', count($db->fetchAll('SELECT * FROM local_ad_daily')) === 1 && count($db->fetchAll('SELECT * FROM local_month_reach')) === 1);
vale('destinos', lrDestino('MESSAGING_INSTAGRAM_DIRECT_WHATSAPP') === 'varios' && lrDestino('MESSENGER') === 'messenger' && lrDestino('WEBSITE') === null);
vale('peça sem publicação é aproximada', lrPeca(['image_hash'=>'abc'], '1') === ['h:abc', 1]);
// Conta sem entrega no mês: registra a consulta, sem apagar alcance já gravado. Cotação real.
$dbz = new class extends Banco { function fetch($s, $p = []) { return $this->fetchAll($s, $p)[0] ?? null; } };
$nada = function ($u) { return ['data' => []]; };
lrSincronizarConta($dbz, $nada, function ($v) { return $v; }, 'https://g', 'T', 'act_9', '2026-10-01', '2026-11-30', ['2026-11']);
vale('mês sem entrega conta como consultado', $dbz->fetchAll("SELECT reach FROM local_month_reach")[0]['reach'] == 0);
$dbz->execute("UPDATE local_month_reach SET reach=500");
lrSincronizarConta($dbz, $nada, function ($v) { return $v; }, 'https://g', 'T', 'act_9', '2026-10-01', '2026-11-30', ['2026-11']);
vale('resposta vazia não apaga alcance', $dbz->fetchAll("SELECT reach FROM local_month_reach")[0]['reach'] == 500);
$dbz->execute('CREATE TABLE system_settings (`key` TEXT, `value` TEXT)'); $dbz->execute('CREATE TABLE fx_rates (currency TEXT, rate_date TEXT, rate REAL)');
$dbz->execute("INSERT INTO fx_rates VALUES ('USD','2026-11-03',5.1)");
vale('cotação real só a do dia', lrCotacaoReal($dbz, 'USD', '2026-11-03') && !lrCotacaoReal($dbz, 'USD', '2026-11-04'));
// Mês a mês, o mais recente primeiro; um mês ou um pedido com erro não perde os outros.
$pedidos = [];
$porMes = function ($u) use (&$pedidos, $dia) {
    $u = urldecode($u);
    if (strpos($u, 'ids=') !== false) return ['error' => ['message' => 'falha em https://g/?access_token=SEGREDO&x=1']];
    preg_match('/"since":"([\d-]+)","until":"([\d-]+)"/', $u, $m);
    if (strpos($u, 'level=account') !== false) return ['data' => [['reach' => '1']]];
    if (strpos($u, 'follow') !== false) return ['data' => []];
    $pedidos[] = $m[1] . ' ' . $m[2];
    if ($m[1] === '2026-11-01') return ['error' => ['message' => 'timeout']];
    return ['data' => [['date_start' => $m[1]] + $dia]];
};
$db4 = new Banco; $erros = [];
$n = lrSincronizarConta($db4, $porMes, $igual, 'https://g', 'SEGREDO', 'act_1', '2026-10-01', '2026-12-12', ['2026-11', '2026-12'], $erros);
vale('um pedido por mês, do mais recente', $pedidos === ['2026-12-01 2026-12-12', '2026-11-01 2026-11-30', '2026-10-01 2026-10-31']);
vale('mês com erro não perde os outros nem o alcance', $n === 2 && count($db4->fetchAll('SELECT * FROM local_ad_daily')) === 2 && count($db4->fetchAll('SELECT * FROM local_month_reach')) === 0);   // todos com alguma falha: nenhum vira "completo"
vale('falha nos dados do anúncio mantém os dias', count($erros) === 3);
vale('token nunca aparece nos erros', strpos(implode(' ', $erros), 'SEGREDO') === false);
$db5 = new Banco;
lrSincronizarConta($db5, $meta('"since":"2026-10-01"'), $igual, 'https://g', 'T', 'act_1', '2026-10-01', '2026-11-30', ['2026-10', '2026-11'], $erros);
vale('só o mês que falhou fica sem marca de completo', array_column($db5->fetchAll('SELECT month FROM local_month_reach'), 'month') === ['2026-11']);
$cron = file_get_contents(__DIR__ . '/../cron/sync_local_report.php');
vale('cron usa a chamada com token na URL', strpos($cron, "'lrMetaGet'") !== false && strpos($cron, 'metaGet($u') === false);
$r = lrMetaGet('http://127.0.0.1:1/?access_token=SEGREDO', 2);
vale('erro de rede sem URL nem token', isset($r['error']) && strpos($r['error']['message'], 'SEGREDO') === false);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
