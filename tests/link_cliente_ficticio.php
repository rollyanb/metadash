<?php
// Banco e dados inventados do link do cliente (teste e amostras).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
class BancoLink {
    private $p;
    public function __construct() { $this->p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
    public function execute($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); return $q; }
    public function fetch($s, $a = []) { return $this->execute($s, $a)->fetch() ?: null; }
    public function fetchAll($s, $a = []) { return $this->execute($s, $a)->fetchAll(); }
}

// [id, nome, objetivo, gasto/dia, leads/dia, compras/dia, cliques no link, páginas, carrinho, checkout, impressões]
function lcCampanhas($caso) {
    if ($caso === 'duas') return array_merge(lcCampanhas('vendas'), lcCampanhas('captacao'));
    return $caso === 'vendas'
        ? [['c1', 'Vendas · público aberto', 'OUTCOME_SALES', 300, 0, 5, 260, 180, 26, 11, 19000],
           ['c2', 'Alcance · cidade', 'OUTCOME_AWARENESS', 80, 0, 0, 40, 20, 0, 0, 24000]]
        : [['l1', 'Cadastro · lista de espera', 'OUTCOME_LEADS', 40, 9, 0, 60, 41, 0, 0, 0],
           ['e1', 'Engajamento · posts', 'OUTCOME_ENGAGEMENT', 15, 1, 0, 22, 8, 0, 0, 0],
           ['a1', 'Alcance · cidade', 'OUTCOME_AWARENESS', 6, 0, 0, 5, 2, 0, 0, 0]];
}

function lcBanco($caso) {
    $b = new BancoLink;
    foreach (['CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT, campaign_name TEXT, objective TEXT, status TEXT)',
        'CREATE TABLE campaign_conversion_snapshots (campaign_id TEXT, snapshot_date TEXT, spend REAL, purchases INT, leads INT, revenue REAL, views INT, add_to_cart INT, checkout INT, link_clicks INT, landing_views INT)',
        'CREATE TABLE conversion_snapshots (account_id TEXT, snapshot_date TEXT, link_clicks INT, landing_views INT)',
        'CREATE TABLE campaign_snapshots (campaign_id TEXT, snapshot_date TEXT, spend REAL, impressions INT, clicks INT)',
        'CREATE TABLE event_audience (event_id INT, tipo TEXT, valor TEXT, reach INT, purchases INT, leads INT)',
        'CREATE TABLE event_daily_sales (event_id INT, sale_date TEXT, total_sales INT)'] as $s) $b->execute($s);
    foreach (lcCampanhas($caso) as [$id, $nome, $obj, $g, $l, $c, $cl, $pg, $car, $ck, $imp]) {
        $b->execute("INSERT INTO event_campaigns VALUES (1,?,?,?,'ACTIVE')", [$id, $nome, $obj]);
        for ($i = 1; $i <= 10; $i++) {
            $dia = sprintf('2026-12-%02d', $i);
            $b->execute('INSERT INTO campaign_conversion_snapshots VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$id, $dia, $g, $c, $l, $c * 90, $pg, $car, $ck, $cl, $pg]);
            if ($imp) $b->execute('INSERT INTO campaign_snapshots VALUES (?,?,?,?,?)', [$id, $dia, $g, $imp, (int)($cl * 1.2)]);
        }
    }
    foreach ([['age', '18-24', 900, 12, 30], ['age', '25-34', 1500, 24, 52], ['age', '35-44', 700, 9, 18], ['gender', 'female', 2100, 30, 61], ['gender', 'male', 1100, 15, 39],
        ['platform', 'instagram · instagram_stories', 1800, 22, 44], ['platform', 'instagram · feed', 900, 11, 20], ['region', 'Bahia', 2800, 40, 90], ['region', 'Sergipe', 300, 5, 10],
        ['alcance', 'total', 38400, 0, 0]] as $r) $b->execute('INSERT INTO event_audience VALUES (1,?,?,?,?,?)', $r);
    return $b;
}

/** Como report.php: [dados do relatório, extras do evento]. */
function lcDados($caso) {
    $b = lcBanco($caso); $camps = lcCampanhas($caso); $ids = array_column($camps, 0);
    $ex = crEventoExtras($b, 1, $ids, '2026-12-01', '2026-12-10', true);
    $daily = $b->fetchAll("SELECT snapshot_date, SUM(spend) spend, SUM(purchases) purchases, SUM(leads) leads, SUM(revenue) revenue, SUM(add_to_cart) add_to_cart, SUM(checkout) checkout FROM campaign_conversion_snapshots GROUP BY snapshot_date ORDER BY snapshot_date");
    foreach ($daily as &$d) {
        $r = $b->fetch('SELECT SUM(impressions) i, SUM(clicks) c FROM campaign_snapshots WHERE snapshot_date=?', [$d['snapshot_date']]);
        $d['impressions'] = (int)($r['i'] ?? 0); $d['clicks'] = (int)($r['c'] ?? 0);
    }
    unset($d);
    $s = array_sum(array_column($daily, 'spend')); $rev = array_sum(array_column($daily, 'revenue'));
    $p = array_sum(array_column($daily, 'purchases')); $l = array_sum(array_column($daily, 'leads'));
    $imp = array_sum(array_column($daily, 'impressions')); $cli = array_sum(array_column($daily, 'clicks'));
    if ($ex['sem_entrega']) $imp = $cli = 0;
    $cr = [];
    foreach ($camps as $i => $c) $cr[] = ['ad_id' => "ad$i", 'ad_name' => 'Anúncio exemplo ' . ($i + 1), 'campaign_name' => $c[1], 'campaign_id' => $c[0], 'is_dynamic' => 0, 'image_url' => '', 'thumbnail_url' => '',
        'impressions' => $c[10] * 10, 'spend' => $c[3] * 10, 'purchases' => $c[5] * 10, 'leads' => $c[4] * 10, 'revenue' => $c[5] * 900, 'ctr' => $c[10] ? 1.4 : 0,
        'roas' => $c[5] ? round($c[5] * 90 / $c[3], 2) : 0, 'cpa' => $c[5] ? $c[3] / $c[5] : 0];
    return [clientReportData(['evento' => $ex, 'name' => 'Festa Exemplo', 'eventDate' => '2026-12-20', 'dateStart' => '2026-12-01', 'dateEnd' => '2026-12-10', 'all' => true,
        'syncedAt' => '2026-12-11 09:00:00', 'spend' => $s, 'revenue' => $rev, 'purchases' => $p, 'leads' => $l, 'views' => 0,
        'addToCart' => array_sum(array_column($daily, 'add_to_cart')), 'checkout' => array_sum(array_column($daily, 'checkout')),
        'impressions' => $imp, 'clicks' => $cli, 'reachCount' => 0, 'roas' => $s ? round($rev / $s, 2) : 0, 'roi' => $s ? ($rev - $s) / $s * 100 : 0,
        'cpa' => $p ? $s / $p : 0, 'cpl' => $l ? $s / $l : 0, 'ctr' => $imp ? $cli / $imp * 100 : 0, 'cpm' => $imp ? $s / $imp * 1000 : 0, 'freq' => 0,
        'show' => false, 'cmp' => ['revenue' => null, 'spend' => null, 'impressions' => null], 'daily' => $daily, 'tiktok' => 0, 'isento' => 0, 'escopo_isento' => false,
        'creatives' => $cr, 'assets' => [], 'dolar_frase' => '', 'pct_cartao' => 0]), $ex];
}
