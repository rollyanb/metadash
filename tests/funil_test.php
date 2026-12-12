<?php
// Funil de conversão. Banco SQLite em memória, dados fictícios. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/funil.php';

class Banco {
    public $pdo;
    function __construct(bool $migrado = true) {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $novas = $migrado ? ', link_clicks INT, landing_views INT' : '';
        foreach (['conversion_snapshots' => 'account_id TEXT', 'campaign_conversion_snapshots' => 'campaign_id TEXT, account_id TEXT'] as $t => $chave)
            $this->pdo->exec("CREATE TABLE $t ($chave, snapshot_date TEXT, views INT DEFAULT 0, add_to_cart INT DEFAULT 0, checkout INT DEFAULT 0, purchases INT DEFAULT 0$novas)");
        $this->pdo->exec('CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT, objective TEXT)');
    }
    function fetchAll($s, $p = []) { $q = $this->pdo->prepare($s); $q->execute($p); return $q->fetchAll(); }
    function fetch($s, $p = []) { $r = $this->fetchAll($s, $p); return $r[0] ?? false; }
    function execute($s, $p = []) { $this->pdo->prepare($s)->execute($p); }
}
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
$dia = function ($data, $cliques, $pag) {
    return ['date_start' => $data, 'actions' => [['action_type' => 'link_click', 'value' => (string)$cliques],
        ['action_type' => 'landing_page_view', 'value' => (string)$pag], ['action_type' => 'comment', 'value' => '9']]];
};

$db = new Banco();
$db->execute("INSERT INTO conversion_snapshots (account_id,snapshot_date,views,add_to_cart,checkout,purchases) VALUES ('a','2026-12-01',50,10,5,2),('a','2026-12-02',30,0,0,0),('b','2026-12-01',7,1,1,1)");
vale('antes da coleta: etapas novas sem dado', funilTotais($db, '2026-12-01', '2026-12-02', ['contas' => ['a']]) === ['cliques' => null, 'pagina' => null, 'conteudo' => 80, 'carrinho' => 10, 'checkout' => 5, 'compras' => 2]);
funilGravar($db, false, 'a', $dia('2026-12-01', 100, 70));
vale('um dia sem coleta: total null', funilTotais($db, '2026-12-01', '2026-12-02', ['contas' => ['a']])['cliques'] === null);
funilGravar($db, false, 'a', ['date_start' => '2026-12-02']);
$t = funilTotais($db, '2026-12-01', '2026-12-02', ['contas' => ['a']]);
vale('coletado sem ação vale zero', $t['cliques'] === 100 && $t['pagina'] === 70);
vale('várias contas somam', funilTotais($db, '2026-12-01', '2026-12-02', ['contas' => ['a', 'b']])['compras'] === 3);
vale('conta não permitida fica fora', funilTotais($db, '2026-12-01', '2026-12-01', ['contas' => ['b']])['conteudo'] === 7);
$nada = array_fill_keys(array_keys(FUNIL_ETAPAS), null);
vale('sem conta permitida: nada', funilTotais($db, '2026-12-01', '2026-12-02', ['contas' => []]) === $nada);
vale('período sem linha: nada', funilTotais($db, '2026-11-01', '2026-11-30', ['contas' => ['a']]) === $nada);

$db->execute("INSERT INTO campaign_conversion_snapshots (campaign_id,account_id,snapshot_date,views,add_to_cart,checkout,purchases) VALUES ('c1','a','2026-12-01',20,4,3,1),('c2','a','2026-12-01',99,9,9,9)");
$db->execute("INSERT INTO event_campaigns VALUES (1,'c1','OUTCOME_SALES'),(1,'c1','OUTCOME_SALES'),(2,'c2','OUTCOME_SALES'),(1,'c2','OUTCOME_AWARENESS')");
funilGravar($db, true, 'c1', $dia('2026-12-01', 40, 25));
vale('evento: só as campanhas dele, sem duplicar', funilTotais($db, '2026-12-01', '2026-12-01', ['evento' => 1]) === ['cliques' => 40, 'pagina' => 25, 'conteudo' => 20, 'carrinho' => 4, 'checkout' => 3, 'compras' => 1]);

$db->execute('CREATE TABLE ad_accounts (account_id TEXT, status TEXT)');
$db->execute("INSERT INTO ad_accounts VALUES ('a','ACTIVE'),('b','ACTIVE'),('x','inactive')");
vale('admin: todas menos as inativas', funilContas($db, null) === ['a', 'b']);
vale('usuário: só as permitidas', funilContas($db, ['b', 'x', 'z']) === ['b'] && funilContas($db, []) === []);

$velho = new Banco(false);
$velho->execute("INSERT INTO conversion_snapshots (account_id,snapshot_date,views) VALUES ('a','2026-12-01',5)");
$v = funilTotais($velho, '2026-12-01', '2026-12-01', ['contas' => ['a']]);
vale('sem migração: não quebra', !funilTemColunas($velho) && $v['cliques'] === null && $v['conteudo'] === 5);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
