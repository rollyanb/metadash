<?php
// Vínculo evento x contas, com SQLite em memória e dados fictícios. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/event_accounts.php';

class Banco {
    public $pdo; public $falharEm = null;
    function __construct() {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec("CREATE TABLE events (id INTEGER PRIMARY KEY, account_id TEXT, budget REAL);
            CREATE TABLE event_accounts (id INTEGER PRIMARY KEY, event_id INT, account_id TEXT, UNIQUE(event_id, account_id));
            CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT, status TEXT);
            INSERT INTO ad_accounts VALUES ('act_1','A ativa','ACTIVE'), ('act_2','B carencia','PAYMENT_REQUIRED'),
              ('act_3','C inativa','INACTIVE'), ('act_4','D outro','OUTRO');");
    }
    function getConnection() { return $this->pdo; }
    function execute($sql, $p = []) {
        if ($this->falharEm && strpos($sql, $this->falharEm) !== false) throw new Exception('falha simulada');
        $s = $this->pdo->prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql)); $s->execute($p); return $s;
    }
    function fetch($sql, $p = []) { return $this->execute($sql, $p)->fetch(); }
    function fetchAll($sql, $p = []) { return $this->execute($sql, $p)->fetchAll(); }
}

$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
function banco($vinculos, $principal) {
    $db = new Banco; $db->execute("INSERT INTO events VALUES (1,?,100), (2,'act_3',50)", [$principal]);
    foreach ($vinculos as $v) $db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,?)", [$v]);
    $db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (2,'act_3')");
    return $db;
}
$contas = function ($db, $ev = 1) { return array_column($db->fetchAll("SELECT account_id FROM event_accounts WHERE event_id=? ORDER BY id", [$ev]), 'account_id'); };
$principal = function ($db) { return $db->fetch("SELECT account_id FROM events WHERE id=1")['account_id']; };
$lista = function ($db) { return array_column(contasParaConfiguracao($db, 1), 'account_id'); };

// o caso que falhou: conta em carência
$db = banco(['act_2'], 'act_2');
vale('conta em carência aparece na lista', in_array('act_2', $lista($db), true));
foreach (['lista vazia' => [], 'sem o campo' => null, 'só vazios' => ['', ' ']] as $nome => $entrada) {
    vale("$nome: não troca", salvarContasDoEvento($db, 1, $entrada) === false);
    vale("$nome: vínculo e principal mantidos", $contas($db) === ['act_2'] && $principal($db) === 'act_2');
}

// admin desvincula de propósito escolhendo outra
vale('escolher outra conta troca', salvarContasDoEvento($db, 1, ['act_1']) === true);
vale('antiga saiu e principal mudou', $contas($db) === ['act_1'] && $principal($db) === 'act_1');
vale('outro evento intacto', $contas($db, 2) === ['act_3']);
salvarContasDoEvento($db, 1, ['act_3', 'act_1', 'act_3']);
vale('várias: primeira é a principal, sem repetir', $contas($db) === ['act_3', 'act_1'] && $principal($db) === 'act_3');

// lista da tela
$db = banco(['act_4', 'act_9'], 'act_4');
vale('vinculada em outro status e fora do cadastro aparecem', !array_diff(['act_4', 'act_9'], $lista($db)));
$db = banco([], 'act_4');
vale('só a conta principal (evento antigo) aparece', in_array('act_4', $lista($db), true));
$db = banco([], null);
vale('não vinculada em outro status não aparece', $lista($db) === ['act_1', 'act_2', 'act_3']);

// falha no meio não deixa o evento sem conta
$db = banco(['act_2'], 'act_2'); $db->falharEm = 'INSERT';
try { salvarContasDoEvento($db, 1, ['act_1']); $erro = false; } catch (Exception $e) { $erro = true; }
vale('falha ao gravar desfaz tudo', $erro && $contas($db) === ['act_2'] && $principal($db) === 'act_2');
// com a conexão caída, desfazer também falha: o erro que sai é o primeiro
$db = new class extends Banco { function getConnection() { return new class { function beginTransaction() {} function inTransaction() { return true; } function commit() {} function rollBack() { throw new Exception('conexão caída'); } }; } };
$db->falharEm = 'DELETE'; $erro = '';
try { salvarContasDoEvento($db, 1, ['act_1']); } catch (Exception $e) { $erro = $e->getMessage(); }
vale("conexão caída: o erro que sai é o primeiro (saiu \"$erro\")", $erro === 'falha simulada');

// budget
$db = banco(['act_2'], 'act_2');
foreach ([null, '', '  '] as $c) salvarBudgetDoEvento($db, 1, 900, $c);
vale('editar budget não apaga a conta', $principal($db) === 'act_2' && $db->fetch("SELECT budget FROM events WHERE id=1")['budget'] == 900);
salvarBudgetDoEvento($db, 1, 900, 'act_1');
vale('conta enviada de propósito é gravada', $principal($db) === 'act_1');

// os pontos de entrada usam as funções acima
$r = __DIR__ . '/..';
$api = file_get_contents("$r/api/events.php"); $perf = file_get_contents("$r/api/event_performance.php");
vale('update_event não apaga nem zera por conta própria', strpos($api, 'DELETE FROM event_accounts') === false && strpos($api, "\$body['account_id']??null") === false && strpos($api, 'salvarContasDoEvento') !== false);
vale('update_budget usa a função', strpos($perf, 'account_id=? WHERE id=?",') === false && strpos($perf, 'salvarBudgetDoEvento') !== false);
vale('Configurações usa a lista nova', strpos(file_get_contents("$r/event.php"), 'contasParaConfiguracao($db, $eventId)') !== false);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
