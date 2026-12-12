<?php
// Conta com moeda USD na Meta não paga imposto, sem marcação manual. Rodar: php tests/dolar_auto_test.php
require __DIR__ . '/../includes/tax_accounts.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = new class($pdo) {
    function __construct(public $p) {}
    function fetchAll($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); return $q->fetchAll(PDO::FETCH_ASSOC); }
};
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
function ids($db) { $i = contasSemImposto($db); sort($i); return implode(',', $i); }

$pdo->exec('CREATE TABLE ad_accounts (account_id TEXT, currency TEXT)');
$pdo->exec("INSERT INTO ad_accounts VALUES ('usd','USD'),('brl','BRL'),('marcada','BRL'),('nula',NULL)");
vale('sem a coluna da marcação, USD já entra', ids($db) === 'usd');
$pdo->exec('ALTER TABLE ad_accounts ADD COLUMN sem_imposto_meta INT DEFAULT 0');
$pdo->exec("UPDATE ad_accounts SET sem_imposto_meta=1 WHERE account_id='marcada'");
vale('USD sem marcar e marcada à mão', ids($db) === 'marcada,usd');
vale('evento só em dólar não tem imposto', escopoTodoSemImposto($db, ['usd']));
vale('evento misto não é todo isento', !escopoTodoSemImposto($db, ['usd', 'brl']));
$t = calcMetaTaxParcial(3922.54, 3922.54, true);
vale('evento Dimmish: total igual ao gasto', abs($t['total_geral'] - 3922.54) < 0.005 && $t['sem_imposto']);
vale('texto do dólar aparece', textoContaDolar($t) === TEXTO_CONTA_DOLAR);
// Salvar não apaga a marcação manual de conta USD (caixa desabilitada não é enviada)
$h = marcacaoPreservada($pdo->query("SELECT 'usd' account_id, 'USD' currency, 1 sem_imposto_meta UNION SELECT 'usd2','USD',0 UNION SELECT 'marcada','BRL',1")->fetchAll(PDO::FETCH_ASSOC));
vale('só a USD já marcada vai oculta', substr_count($h, '<input') === 1 && strpos($h, 'value="usd"') !== false);
vale('settings usa o campo oculto', strpos(file_get_contents(__DIR__ . '/../settings.php'), 'marcacaoPreservada($contasImposto)') !== false);
// quadro ROAS e ROI
$real = quadroRetorno(6000, 5000, calcMetaTaxParcial(5000, 0));
vale('real: sem e com imposto', array_column($real['cartoes'], 1) === ['1,20x', '1,05x', '20,0%', '5,4%'] && strpos($real['nota'], 'atribuído pela Meta') !== false && strpos($real['nota'], 'não outros custos') !== false);
$dol = quadroRetorno(6000, 3000, calcMetaTaxParcial(3000, 3000, true));
vale('dólar: um valor só, sem imposto', array_column($dol['cartoes'], 0) === ['ROAS', 'ROI'] && !preg_match('/imposto/', $dol['nota']));
$mis = quadroRetorno(6000, 5000, calcMetaTaxParcial(5000, 1000));
vale('misto: diz que o imposto é só do real', count($mis['cartoes']) === 4 && strpos($mis['nota'], 'só sobre a parte em real') !== false);
$sf = quadroRetorno(0, 5000, calcMetaTaxParcial(5000, 0));
vale('sem faturamento, nunca 0x', !$sf['cartoes'] && $sf['nota'] === 'ROAS e ROI: sem faturamento informado.');
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
