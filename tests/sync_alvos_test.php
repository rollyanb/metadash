<?php
// Quem entra no sync e timeout das conversões. SQLite em memória, Meta simulada. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$FILA = []; $PEDIDOS = [];
function metaGet($url) { global $FILA, $PEDIDOS; $PEDIDOS[] = $url; $f = $FILA; return is_callable($f) ? $f($url) : array_shift($FILA); }
require __DIR__ . '/../includes/sync_alvos.php';
require __DIR__ . '/../includes/conv_insights.php';

class Banco {
    public $pdo;
    function __construct() {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec("CREATE TABLE events (id INT, status TEXT, date_event TEXT, date_campaign_start TEXT, date_campaign_end TEXT, account_id TEXT);
          CREATE TABLE event_campaigns (event_id INT); CREATE TABLE event_accounts (event_id INT, account_id TEXT);
          CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT, status TEXT);
          INSERT INTO events VALUES
            (1,'active','2026-12-20','2026-12-01','2026-12-21',NULL),
            (2,'finished','2026-12-11','2026-12-01','2026-12-12',NULL),
            (3,'finished','2026-12-01','2026-11-01','2026-12-05','act_i'),
            (4,'finished','2026-11-01','2026-10-01','2026-11-02','act_velha'),
            (5,'finished','2026-12-10','2026-12-01',NULL,NULL),
            (6,'active','2026-12-30','2026-12-25',NULL,NULL),
            (7,'cancelled','2026-12-20','2026-12-01','2026-12-21','act_cancel'),
            (8,'active',NULL,'2026-10-01','2026-10-30',NULL);
          INSERT INTO event_campaigns VALUES (1),(2),(3),(4),(5),(6),(7),(8);
          INSERT INTO event_accounts VALUES (2,'act_z'), (4,'act_velha');
          INSERT INTO ad_accounts VALUES ('act_a','ativa','ACTIVE'), ('act_c','carencia','PAYMENT_REQUIRED'),
            ('act_z','do evento','INACTIVE'), ('act_i','principal do evento','INACTIVE'),
            ('act_velha','antiga','INACTIVE'), ('act_cancel','cancelado','INACTIVE');");
    }
    function fetch($sql, $p = []) { $s = $this->pdo->prepare($sql); $s->execute($p); return $s->fetch(); }
    function fetchAll($sql, $p = []) { $s = $this->pdo->prepare($sql); $s->execute($p); return $s->fetchAll(); }
}

$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
$db = new Banco;
$hoje = '2026-12-12';

$ev = array_column(eventosParaSincronizar($db, $hoje), null, 'id');
vale('evento encerrado há pouco segue sincronizando', isset($ev[2], $ev[3], $ev[5]));
vale('ativo segue', isset($ev[1]));
vale('encerrado há mais de 7 dias não entra', !isset($ev[4]) && !isset($ev[8]));
vale('ainda não começou e cancelado não entram', !isset($ev[6]) && !isset($ev[7]));
vale('7º dia entra, 8º não', in_array(2, array_column(eventosParaSincronizar($db, '2026-12-19'), 'id')) && !in_array(2, array_column(eventosParaSincronizar($db, '2026-12-20'), 'id')));
vale('encerrado é reconhecido', eventoJaTerminou($ev[3], $hoje) && eventoJaTerminou($ev[5], $hoje) && !eventoJaTerminou($ev[2], $hoje) && !eventoJaTerminou($ev[1], $hoje));

$c = array_column(contasParaConversoes($db, $hoje), 'account_id');
vale('carência e ativa entram', in_array('act_c', $c) && in_array('act_a', $c));
vale('conta de evento em andamento entra, e primeiro', array_slice($c, 0, 2) === ['act_i', 'act_z']);
vale('conta parada de evento antigo ou cancelado não entra', !in_array('act_velha', $c) && !in_array('act_cancel', $c));

$timeout = ['error' => ['message' => 'Falha de rede', '_transport' => true]];
$linha = ['data' => [['date_start' => '2026-12-01']]];
$url = function ($a, $b) { return "$a|$b"; };

$FILA = [$timeout, $linha];
$r = buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
vale('timeout é repetido', count($r) === 1 && $erro === null && !$fatiado);

$PEDIDOS = []; $FILA = [$timeout, $timeout, $linha, $linha];
$r = buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
vale('timeout duas vezes: fatia a janela', $fatiado && count($r) === 2 && $erro === null && $PEDIDOS[2] === '2026-12-01|2026-12-07');

$FILA = function () use ($timeout) { return $timeout; };
$r = buscarInsights($url, '2026-12-01', '2026-12-07', $erro, $fatiado);
vale('sempre falhando: registra o erro', $r === [] && $erro !== null);

$PEDIDOS = []; $FILA = [['error' => ['message' => 'sem permissão', 'code' => 200]]];
$fatiado = false; // quem chama zera antes, como o cron
buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
vale('erro de permissão não repete nem fatia', count($PEDIDOS) === 1 && !$fatiado && $erro === 'sem permissão');

// códigos da Meta
$GLOBALS['CONV_ESPERA'] = [0, 0];
$erroMeta = function ($c) { return ['error' => ['message' => "erro $c", 'code' => $c]]; };
foreach ([1, 2] as $c) {
    $PEDIDOS = []; $FILA = [$erroMeta($c), $linha, $linha]; $fatiado = false;
    $r = buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
    vale("erro $c fatia", $fatiado && count($r) === 2 && $erro === null);
}
foreach ([4, 17, 613] as $c) {
    $PEDIDOS = []; $FILA = [$erroMeta($c), $linha]; $fatiado = false;
    $r = buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
    vale("erro $c espera e tenta de novo", count($r) === 1 && !$fatiado && count($PEDIDOS) === 2);
    $PEDIDOS = []; $FILA = function () use ($erroMeta, $c) { return $erroMeta($c); }; $fatiado = false;
    buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
    vale("erro $c persistente: desiste sem fatiar", count($PEDIDOS) === 3 && !$fatiado && $erro === "erro $c");
}
$GLOBALS['CONV_PRAZO'] = time() - 1; $PEDIDOS = []; $fatiado = false;
buscarInsights($url, '2026-12-01', '2026-12-14', $erro, $fatiado);
vale('prazo esgotado: nenhuma chamada', $PEDIDOS === [] && $erro !== null);
$GLOBALS['CONV_PRAZO'] = 0;

// throttle de evento encerrado
$db->pdo->sqliteCreateFunction('NOW', function () { return '2026-12-12 12:00:00'; });
$db->pdo->exec("CREATE TABLE event_sync_runs (id INTEGER PRIMARY KEY, event_id INT, status TEXT, created_at TEXT)");
$db->pdo->exec("INSERT INTO event_sync_runs (event_id,status,created_at) VALUES (1,'succeeded','2026-12-12 10:00:00'),
    (2,'partial','2026-12-12 10:00:00'), (3,'failed','2026-12-12 10:00:00'), (4,'failed','2026-12-12 05:00:00')");
vale('sucesso, parcial e falha recentes seguram', sincronizadoHaPouco($db, 1) && sincronizadoHaPouco($db, 2) && sincronizadoHaPouco($db, 3));
vale('rodada antiga ou nenhuma não segura', !sincronizadoHaPouco($db, 4) && !sincronizadoHaPouco($db, 99));

// resposta vazia não apaga o que já existe
function publicar($linhas) {
    $db = new class { public $sql = []; private $c; function getConnection() { return $this->c = $this->c ?:  new class { function beginTransaction() { $this->abriu = true; } function commit() { if (empty($this->abriu)) throw new Exception('commit sem begin'); } public $abriu; }; } function fetch($s) { return ['viva' => 1]; } function execute($s) { $this->sql[] = $s; } };
    return [publicarSnapshotsDaCampanha($db, 1, '10', '2026-12-01', '2026-12-10', $linhas), $db->sql];
}
// carrega só a função de publicação (o arquivo inteiro puxa a API da Meta de verdade)
require __DIR__ . '/../includes/conexao.php';
preg_match('/^function publicarSnapshotsDaCampanha\(.*?^}/ms', file_get_contents(__DIR__ . '/../includes/event_campaign_sync.php'), $f);
eval($f[0]);
list($fez, $sql) = publicar(0);
vale('200 sem linhas: nenhum DELETE', $fez === false && $sql === []);
list($fez, $sql) = publicar(3);
vale('com linhas: substitui o período', $fez === true && strpos($sql[0], 'DELETE FROM campaign_snapshots') === 0 && count($sql) === 2);

// período anterior com o mesmo número de dias
require __DIR__ . '/../includes/periodo.php';
vale('7 dias contra 7 dias', periodoAnterior('2026-12-05', '2026-12-11') === ['2026-11-28', '2026-12-04']);
vale('1 dia contra 1 dia', periodoAnterior('2026-12-10', '2026-12-10') === ['2026-12-09', '2026-12-09']);

// link de evento nunca cai no total da conta
vale('fallback por criativos só no relatório de conta', strpos(file_get_contents(__DIR__ . '/../report.php'), 'if (!$hasTotals && !$isEventReport)') !== false);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
