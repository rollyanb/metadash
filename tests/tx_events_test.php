<?php
// Permissões do vínculo TikTok em lote. Banco simulado, dados fictícios. Só por linha de comando.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/tx_events.php';

class BancoFalso {
    public $tx = [1 => ['A', 'tiktok'], 2 => ['B', 'tiktok'], 3 => ['A', 'meta'], 4 => ['A', 'tiktok'], 5 => ['123', 'tiktok']];
    public $v  = [];   // transação => evento
    public function fetch($sql, $p) {
        if (strpos($sql, 'FROM transactions') !== false) {
            $t = $this->tx[$p[0]] ?? null;
            return $t && $t[1] === 'tiktok' ? ['account_id' => $t[0]] : false;
        }
        return isset($this->v[$p[0]]) ? ['event_id' => (string)$this->v[$p[0]]] : false;
    }
    public function execute($sql, $p) {
        if (strpos($sql, 'DELETE') === 0) unset($this->v[$p[0]]); else $this->v[$p[0]] = $p[1];
    }
}

$ok = 0; $falhou = 0;
function igual($nome, $esperado, $veio) {
    global $ok, $falhou;
    if ($esperado === $veio) { $ok++; return; }
    $falhou++; echo "FALHOU: $nome\n  esperado " . json_encode($esperado) . "\n  veio     " . json_encode($veio) . "\n";
}

// Caso que barrou a publicação: conta liberada, mas a cobrança está em evento que o usuário não acessa.
$db = new BancoFalso(); $db->v = [1 => 9];
igual('não desvincula de evento sem acesso', ['salvas' => 0, 'recusadas' => 1], txEventsSet($db, [1], 0, ['A'], 1, [7]));
igual('vínculo alheio intacto (desvincular)', [1 => 9], $db->v);
igual('não move de evento sem acesso', ['salvas' => 0, 'recusadas' => 1], txEventsSet($db, [1], 7, ['A'], 1, [7]));
igual('vínculo alheio intacto (mover)', [1 => 9], $db->v);

$db = new BancoFalso(); $db->v = [1 => 9];
igual('lote: só o item permitido', ['salvas' => 1, 'recusadas' => 1], txEventsSet($db, [1, 4], 7, ['A'], 1, [7]));
igual('lote: resultado', [1 => 9, 4 => 7], $db->v);

$db = new BancoFalso();
igual('destino sem acesso', ['salvas' => 0, 'recusadas' => 1], txEventsSet($db, [4], 8, ['A'], 1, [7]));
igual('conta alheia, Meta e inexistente', ['salvas' => 1, 'recusadas' => 3], txEventsSet($db, [2, 3, 99, 4, 4], 7, ['A'], 1, [7]));
igual('conta numérica em texto', ['salvas' => 1, 'recusadas' => 0], txEventsSet($db, [5], 7, [123], 1, [7]));
igual('sem contas liberadas', ['salvas' => 0, 'recusadas' => 1], txEventsSet($db, [4], 0, [], 1, [7]));
igual('desvincula o que acessa', ['salvas' => 1, 'recusadas' => 0], txEventsSet($db, [4], 0, ['A'], 1, [7]));

$db = new BancoFalso(); $db->v = [1 => 9, 2 => 9];
igual('admin move qualquer um', ['salvas' => 2, 'recusadas' => 0], txEventsSet($db, [1, 2], 8, null, 1, null));
igual('admin: resultado', [1 => 8, 2 => 8], $db->v);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
