<?php
// Público do evento: falha da Meta ou do banco mantém o perfil anterior. Dados fictícios.
require __DIR__ . '/../includes/publico_coleta.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }

class BancoPublico {
    private $p;
    public function __construct() {
        $this->p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->p->exec('CREATE TABLE event_audience (event_id INT, tipo TEXT, valor TEXT CHECK (valor <> \'quebra\'), impressions INT, reach INT, clicks INT, spend REAL, purchases INT, leads INT)');
        $this->p->exec("INSERT INTO event_audience (event_id, tipo, valor) VALUES (1,'v:age','anterior'), (2,'age','outro evento')");
        $this->p->exec("CREATE TRIGGER desfaz BEFORE INSERT ON event_audience WHEN NEW.valor = 'queda' BEGIN SELECT RAISE(ROLLBACK, 'motivo de verdade'); END");   // o próprio banco encerra a transação
    }
    public function getConnection() { return $this->p; }
    public function fetch($s, $a = []) { return $this->execute($s, $a)->fetch() ?: null; }
    public function execute($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); return $q; }
    public function valores() { return array_column($this->execute('SELECT valor FROM event_audience ORDER BY event_id, valor')->fetchAll(), 'valor'); }
}

$linhas = [['campaign_id' => '1', 'objective' => 'OUTCOME_SALES'], ['campaign_id' => '2', 'objective' => 'OUTCOME_LEADS']];
$pedidos = 0;
// responde como a Meta; $quebra escolhe qual pedido falha
$meta = function (int $quebra = 0) use (&$pedidos) {
    $pedidos = 0;
    return function (string $caminho) use (&$pedidos, $quebra) {
        if (++$pedidos === $quebra) throw new RuntimeException('limite de chamadas');
        return ['data' => [['age' => '18-24', 'gender' => 'female', 'region' => 'Bahia', 'publisher_platform' => 'instagram', 'platform_position' => 'feed',
            'impressions' => '100', 'reach' => '80', 'clicks' => '5', 'spend' => '10', 'actions' => [['action_type' => 'lead', 'value' => '3']]]]];
    };
};
$coleta = function ($pede) use ($linhas) { return publicoColetar($pede, ['act_1'], $linhas, ['1', '2'], '2026-12-01', '2026-12-10'); };

$a = $coleta($meta()); $total = $pedidos;
vale('coleta completa traz fases e alcance', isset($a['age'], $a['v:age'], $a['c:gender']) && array_keys($a['alcance']) === ['total', 'v', 'c'] && $a['age']['18-24']['leads'] === 3);

// cada um dos pedidos, se falhar, interrompe (inclusive alcance, atribuição e funil)
$passou = 0;
for ($i = 1; $i <= $total; $i++) {
    try { $coleta($meta($i)); } catch (RuntimeException $e) { $passou++; }
}
vale('qualquer pedido com falha interrompe', $total > 10 && $passou === $total);

$b = new BancoPublico;
try { publicoGravar($b, 1, $coleta($meta(3))); } catch (RuntimeException $e) {}
vale('falha da Meta mantém o perfil anterior', $b->valores() === ['anterior', 'outro evento']);

$ruim = $a; $ruim['region']['quebra'] = $a['age']['18-24'];
$erro = false;
try { publicoGravar($b, 1, $ruim); } catch (RuntimeException $e) { $erro = true; }
vale('falha ao gravar mantém o anterior', $erro && $b->valores() === ['anterior', 'outro evento']);
$outro = new BancoPublico; $ruim = $a; $ruim['region']['queda'] = $a['age']['18-24']; $erro = '';
try { publicoGravar($outro, 1, $ruim); } catch (Throwable $e) { $erro = $e->getMessage(); }
vale("quando o próprio banco desfaz a gravação, o motivo que aparece é o dele ($erro)", strpos($erro, 'motivo de verdade') !== false && $outro->valores() === ['anterior', 'outro evento']);

$n = publicoGravar($b, 1, $a);
vale('com tudo certo, substitui só o evento', $n > 0 && !in_array('anterior', $b->valores(), true) && in_array('outro evento', $b->valores(), true));

// a Meta conta a mesma compra com dois nomes, em todo recorte e na origem da compra
$dobrada = $coleta(function () {
    $compra = ['value' => '7', '1d_click' => '5', '7d_click' => '6', '1d_view' => '1'];
    return ['data' => [['age' => '18-24', 'gender' => 'female', 'region' => 'Bahia', 'publisher_platform' => 'instagram', 'platform_position' => 'feed', 'impressions' => '100',
        'actions' => [['action_type' => 'purchase'] + $compra, ['action_type' => 'offsite_conversion.fb_pixel_purchase'] + $compra, ['action_type' => 'omni_purchase'] + $compra]]]];
});
$soma = []; foreach ($dobrada as $tipo => $valores) $soma[$tipo] = array_sum(array_column($valores, 'purchases'));
vale('a mesma compra conta uma vez em cada recorte', [$soma['age'], $soma['gender'], $soma['region'], $soma['platform'], $soma['hour'], $soma['funil']] === [7, 7, 7, 7, 7, 7]);
vale('e na origem da compra', array_map(function ($m) { return $m['purchases']; }, $dobrada['atribuicao']) == ['Clique (1 dia)' => 5, 'Clique (7 dias)' => 6, 'Visualização (1 dia)' => 1]);

$cron = file_get_contents(__DIR__ . '/../cron/sync_audience.php');
vale('o cron só grava pela função com transação', strpos($cron, 'publicoGravar(') !== false && strpos($cron, 'DELETE FROM event_audience') === false);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
