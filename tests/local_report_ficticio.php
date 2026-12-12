<?php
// Banco SQLite com o negócio inventado da amostra (usado pelos testes).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
class BancoFicticio {
    public $pdo;
    function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }
    function fetchAll($s, $p = []) { $q = $this->pdo->prepare($s); $q->execute($p); return $q->fetchAll(); }
    function fetch($s, $p = []) { $r = $this->fetchAll($s, $p); return $r[0] ?? null; }
    function execute($s, $p = []) { $this->pdo->prepare($s)->execute($p); }
}
function lrBancoFicticio() {
    $db = new BancoFicticio;
    $db->execute('CREATE TABLE ad_accounts (account_id, account_name, sem_imposto_meta INT DEFAULT 0)');
    foreach (['CREATE TABLE local_ads (account_id, ad_id, name, piece_key, piece_approx, media, destination, conv_goal, thumb_url, created_date)',
              'CREATE TABLE local_ad_daily (account_id, ad_id, snapshot_date, spend, impressions, conversations, first_replies, interactions, ig_follows, video_p25, video_p100, fx_ok DEFAULT 1)',
              'CREATE TABLE local_month_reach (account_id, month, reach, synced_at)'] as $s) $db->execute($s);
    // [id, nome, mídia, destino, criado]
    foreach ([['1','Pão saindo do forno','video','whatsapp','2026-10-02'], ['2','Combo café da manhã','foto','whatsapp','2026-11-05'],
              ['3','Bolo do dia','video','whatsapp','2026-11-12'], ['4','Direct','foto','direct','2026-10-02'],
              ['5','Messenger','foto','messenger','2026-11-05'], ['6','Alcance','foto',null,'2026-10-02']] as $a)
        $db->execute('INSERT INTO local_ads VALUES (?,?,?,?,0,?,?,?,NULL,?)', ['act_1', $a[0], $a[1], 'p' . ([4=>1, 5=>2][$a[0]] ?? $a[0]), $a[2], $a[3], $a[3] ? 1 : 0, $a[4]]);
    $dia = function ($ad, $data, $gasto, $conv, $prim = 0, $inter = 0, $seg = 0, $p25 = 0, $p100 = 0) use ($db) {
        $db->execute('INSERT INTO local_ad_daily VALUES (?,?,?,?,1000,?,?,?,?,?,?,1)', ['act_1', $ad, $data, $gasto, $conv, $prim, $inter, $seg, $p25, $p100]);
    };
    $dia('1', '2026-10-10', 460.08, 71, 50, 720);
    $dia('1', '2026-11-03', 60, 11, 8, 100, 20, 100, 24); $dia('2', '2026-11-05', 40, 6);
    $dia('1', '2026-11-10', 80, 14, 10, 200, 40);         $dia('4', '2026-11-10', 10, 5);
    $dia('1', '2026-11-17', 40, 8, 20, 251, 48);          $dia('2', '2026-11-17', 90, 16);
    $dia('1', '2026-11-24', 5.16, 2, 23, 300, 50);        $dia('2', '2026-11-25', 15, 5);
    $dia('5', '2026-11-26', 15, 2);                       $dia('4', '2026-11-27', 4.84, 1);
    $dia('3', '2026-11-18', 0, 0);                        $dia('3', '2026-11-23', 120, 16);
    $dia('6', '2026-11-12', 120, 0);
    foreach ([['2026-10', 16100, '2026-11-02'], ['2026-11', 18400, '2026-12-02']] as $r)
        $db->execute('INSERT INTO local_month_reach VALUES (?,?,?,?)', ['act_1', $r[0], $r[1], $r[2] . ' 06:30:00']);
    return $db;
}
