<?php
// Regra de acesso por evento em auth.php e ações de escrita da API do evento. Banco SQLite em memória.
// O caminho real (login, tela e API) está em acesso_telas_test.php.
ob_start();
session_save_path(sys_get_temp_dir());
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; fwrite(STDOUT, "FALHOU: $n\n"); } }
require __DIR__ . '/../includes/auth.php';

class BancoAcesso {
    public $p;
    public function __construct() {
        $this->p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->p->exec('CREATE TABLE event_user_access (event_id INT, user_id INT)');
        $this->p->exec('INSERT INTO event_user_access VALUES (10, 5), (11, 5), (10, 6)');
    }
    public function fetch($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); $r = $q->fetch(); return $r ?: null; }
    public function fetchAll($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); return $q->fetchAll(); }
}
$db = new BancoAcesso;
session_start();
function como($papel, $id) { $_SESSION = ['user_id' => $id, 'role' => $papel]; }

como('admin', 1);
vale('admin acessa qualquer evento', Auth::canAccessEvent(99, $db) === true && Auth::visibleEventIds($db) === null);
como('financeiro', 5);
vale('financeiro acessa só o liberado', Auth::canAccessEvent(10, $db) && Auth::canAccessEvent(11, $db) && !Auth::canAccessEvent(12, $db));
vale('lista de eventos liberados', Auth::visibleEventIds($db) === [10, 11]);
como('chefe', 6);
vale('chefe: na regra padrão precisa de liberação', Auth::canAccessEvent(10, $db) && !Auth::canAccessEvent(11, $db));
vale('chefe: onde a tela já o trata como admin, vê todos', Auth::canAccessEvent(11, $db, ['admin', 'chefe']));
como('financeiro', 6);
vale('financeiro continua restrito mesmo nessas telas', !Auth::canAccessEvent(11, $db, ['admin', 'chefe']));
como('user', 0);
vale('sem usuário não acessa', !Auth::canAccessEvent(10, $db));
como('financeiro', 5);
vale('id inválido nega', !Auth::canAccessEvent(0, $db) && !Auth::canAccessEvent(-3, $db));

// ações que gravam só por POST: a lista tem de cobrir todo bloco da API que escreve no banco ou na Meta
$raiz = dirname(__DIR__);
$ep = file_get_contents("$raiz/api/event_performance.php");
preg_match('/\$acoesDeEscrita = \[(.*?)\];/s', $ep, $m); preg_match_all("/'(\w+)'/", $m[1] ?? '', $m); $lista = $m[1];
$escrevem = [];
foreach (preg_split('/(?=if \(\$action === \')/', $ep) as $bloco) {
    if (!preg_match("/^if \(\\\$action === '(\w+)'/", $bloco, $a)) continue;
    if (preg_match('/"\s*(INSERT|UPDATE|DELETE|REPLACE)\s|CURLOPT_POST\b/i', $bloco)) $escrevem[] = $a[1];
}
vale('ações que escrevem fora da lista: ' . implode(', ', array_diff($escrevem, $lista)), count($escrevem) >= 9 && !array_diff($escrevem, $lista));
// o que a tela chama para gravar usa POST
$ev = file_get_contents("$raiz/event.php"); $errados = [];
foreach ($lista as $a) {
    if (preg_match_all("/api\/event_performance\.php\?action=" . preg_quote($a, '/') . "'[^)]*?\{(.{0,80})/s", $ev, $mm)) foreach ($mm[1] as $trecho) if (!preg_match("/method:\\s*'POST'/i", $trecho)) $errados[] = $a;
}
vale('event.php chama as ações de escrita por POST (' . implode(',', array_unique($errados)) . ')', !$errados);

ob_end_clean();
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
