<?php
// Sessão, "manter logado" e revogação (auth.php). Banco SQLite em memória; nada toca produção.
ob_start();
session_save_path(sys_get_temp_dir());
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; fwrite(STDOUT, "FALHOU: $n\n"); } }
require __DIR__ . '/../includes/auth.php';

class BancoAuth {
    public $p;
    public function __construct() {
        $this->p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        foreach (['CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, password TEXT, role TEXT, theme TEXT)',
            'CREATE TABLE user_account_permissions (user_id INT, account_id TEXT)',
            'CREATE TABLE remember_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, token TEXT, expires_at TEXT)',
            'CREATE TABLE access_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, username TEXT, event TEXT, page TEXT, ip TEXT, user_agent TEXT, created_at TEXT)'] as $s) $this->p->exec($s);
        $this->execute("INSERT INTO users VALUES (1,'ana',?, 'user','dark'),(2,'admin',?,'admin','dark')", [password_hash('senha-ficticia-1', PASSWORD_DEFAULT), password_hash('senha-ficticia-2', PASSWORD_DEFAULT)]);
        $this->execute("INSERT INTO user_account_permissions VALUES (1,'act_1')");
    }
    public function fetch($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); $r = $q->fetch(); return $r ?: null; }
    public function fetchAll($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); return $q->fetchAll(); }
    public function execute($s, $a = []) { $q = $this->p->prepare($s); $q->execute($a); }
    public function insert($s, $a = []) { $this->execute($s, $a); return (int)$this->p->lastInsertId(); }
}
$db = new BancoAuth; Auth::useDb($db);
session_start();
function limpaSessao() { $_SESSION = []; unset($_COOKIE[Auth::REMEMBER_COOKIE]); }
// entrada sem passar pelo limite de tentativas (que usa funções do MySQL): mesmo estado que login() deixa na sessão
function entra($db, $user, $remember = false) {
    $u = $db->fetch('SELECT * FROM users WHERE username = ?', [$user]);
    $_SESSION = [];
    $pop = new ReflectionMethod('Auth', 'populateSession'); $pop->setAccessible(true); $pop->invoke(null, $u, $db);
    $fp = new ReflectionMethod('Auth', 'passwordFingerprint'); $fp->setAccessible(true);
    $_SESSION['_pw_fp'] = $fp->invoke(null, $u['password']); $_SESSION['_rev_at'] = $_SESSION['_visto'] = time(); $_SESSION['_keep'] = $remember;
}
function hash1() { return Auth::tokenHash('x'); }

// login preenche sessão e impressão da senha
entra($db, 'ana');
vale('sessão nasce com a impressão da senha', $_SESSION['user_id'] == 1 && isset($_SESSION['_pw_fp']));

// revalidação: cargo e contas mudam sem novo login
entra($db, 'ana');
$db->execute("UPDATE users SET role='marketing' WHERE id=1"); $db->execute("INSERT INTO user_account_permissions VALUES (1,'act_2')");
vale('dentro de 60 s a sessão ainda não relê o banco', Auth::revalidateSession() === true && $_SESSION['role'] === 'user');
vale('relendo (força): cargo e contas novos valem', Auth::revalidateSession(true) === true && $_SESSION['role'] === 'marketing' && $_SESSION['allowed_accounts'] === ['act_1', 'act_2']);
$_SESSION['_rev_at'] = time() - 61;
$db->execute("UPDATE users SET role='user' WHERE id=1");
vale('passado 1 minuto, a conferência acontece sozinha', Auth::revalidateSession() === true && $_SESSION['role'] === 'user');

// senha trocada derruba a sessão aberta
$db->execute("UPDATE users SET password=? WHERE id=1", [password_hash('nova-senha-ficticia', PASSWORD_DEFAULT)]);
vale('senha trocada invalida a sessão aberta', Auth::revalidateSession(true) === false);
// quem troca a própria senha continua dentro
entra($db, 'ana');
$novo = password_hash('outra-senha-ficticia', PASSWORD_DEFAULT); $db->execute("UPDATE users SET password=? WHERE id=1", [$novo]); Auth::refreshOwnFingerprint($novo);
vale('troca da própria senha mantém a sessão atual', Auth::revalidateSession(true) === true);
// usuário removido
$db->execute("DELETE FROM users WHERE id=1");
vale('usuário removido invalida a sessão', Auth::revalidateSession(true) === false);
// sessão sem impressão não tem como ser conferida: só o "manter logado" a retoma
$db->execute("INSERT INTO users VALUES (3,'beto',?, 'user','dark')", [password_hash('senha-ficticia-3', PASSWORD_DEFAULT)]);
$_SESSION = ['user_id' => 3, 'username' => 'beto', 'role' => 'user'];
vale('sessão sem impressão da senha não é adotada', Auth::revalidateSession(true) === false && !isset($_SESSION['_pw_fp']));
vale('sem "manter logado" ela termina, e o resto da sessão fica', ($_SESSION['_csrf'] = 'x') && Auth::isLoggedIn() === false && !isset($_SESSION['user_id']) && $_SESSION['_csrf'] === 'x');
// parada: 12 horas sem "manter logado"; com ele, não há esse limite
foreach ([[false, 11, true], [false, 13, false], [true, 13, true]] as list($manter, $horas, $segue)) {
    entra($db, 'beto', $manter); $_SESSION['_visto'] = time() - $horas * 3600;
    vale("parada há $horas h " . ($manter ? 'com' : 'sem') . ' "manter logado": ' . ($segue ? 'segue' : 'entra de novo'), Auth::isLoggedIn() === $segue);
}

// manter logado: hash no banco, cookie com o valor
$db->execute("DELETE FROM remember_tokens"); $_SESSION = [];
// em CLI o cookie não é enviado: simulamos o valor guardado
$orig = bin2hex(random_bytes(32)); $db->execute("DELETE FROM remember_tokens");
$db->execute("INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (3, ?, ?)", [Auth::tokenHash($orig), date('Y-m-d H:i:s', time() + 86400)]);
vale('banco não guarda o valor do cookie', $db->fetch("SELECT 1 AS x FROM remember_tokens WHERE token = ?", [$orig]) === null);
$_SESSION = []; $_COOKIE[Auth::REMEMBER_COOKIE] = $orig;
$r = new ReflectionMethod('Auth', 'tryRememberToken'); $r->setAccessible(true);
vale('cookie válido restaura a sessão', $r->invoke(null) === true && $_SESSION['user_id'] == 3);
$novoToken = $db->fetchAll("SELECT token, expires_at FROM remember_tokens WHERE user_id=3 ORDER BY id");
vale('token foi trocado e o novo também é hash', count($novoToken) === 2 && strlen($novoToken[1]['token']) === 64 && $novoToken[1]['token'] !== Auth::tokenHash($orig));
// duas chamadas juntas com o mesmo cookie: a segunda ainda entra (tolerância de 1 minuto)
$_SESSION = []; $_COOKIE[Auth::REMEMBER_COOKIE] = $orig;
vale('segunda chamada com o cookie antigo ainda entra no minuto seguinte', $r->invoke(null) === true && $_SESSION['user_id'] == 3);
// passado o minuto, o cookie antigo morre
$db->execute("UPDATE remember_tokens SET expires_at = ? WHERE token = ?", [date('Y-m-d H:i:s', time() - 5), Auth::tokenHash($orig)]);
$_SESSION = []; $_COOKIE[Auth::REMEMBER_COOKIE] = $orig;
vale('cookie antigo, depois da tolerância, não entra', $r->invoke(null) === false && empty($_SESSION['user_id']));
// token antigo guardado sem hash ainda vale uma vez e é trocado
$legado = bin2hex(random_bytes(32)); $db->execute("INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (3, ?, ?)", [$legado, date('Y-m-d H:i:s', time() + 86400)]);
$_SESSION = []; $_COOKIE[Auth::REMEMBER_COOKIE] = $legado;
vale('token legado (sem hash) entra uma vez', $r->invoke(null) === true);
$_SESSION = []; $_COOKIE[Auth::REMEMBER_COOKIE] = $legado; $db->execute("UPDATE remember_tokens SET expires_at = ? WHERE token = ?", [date('Y-m-d H:i:s', time() - 5), $legado]);
vale('token legado trocado deixa de valer após a tolerância', $r->invoke(null) === false);
// token expirado e inexistente
$_SESSION = []; $_COOKIE[Auth::REMEMBER_COOKIE] = 'nao-existe';
vale('token inexistente não entra', $r->invoke(null) === false);
// revogação: troca de senha e remoção apagam todos
$db->execute("INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (3, ?, ?), (3, ?, ?)", [hash1(), date('Y-m-d H:i:s', time() + 999), 'b' . hash1(), date('Y-m-d H:i:s', time() + 999)]);
Auth::revokeRememberTokens($db, 3);
vale('revogar apaga todos os "manter logado" do usuário', (int)$db->fetch("SELECT COUNT(*) AS n FROM remember_tokens WHERE user_id=3")['n'] === 0);

// tela de reenvio: devolve o digitado, escapado, com token novo e sem o antigo
$_SESSION['_csrf'] = 'tokenfixo';
$html = Auth::retryPage(['_csrf' => 'velho', 'nome' => '"><script>alert(1)</script>', 'lista' => ['a', 'b'], 'x' => 'ok']);
vale('reenvio mantém o digitado, escapado', strpos($html, 'value="&quot;&gt;&lt;script&gt;') !== false && strpos($html, '<script>alert') === false && strpos($html, 'name="lista[0]"') !== false && strpos($html, 'value="velho"') === false && strpos($html, 'value="tokenfixo"') !== false);

vale('reenvio não garante que o anterior deixou de entrar', strpos($html, 'pode já ter sido gravado') !== false && strpos($html, 'ainda não foi enviado') === false);

// cadastro de usuários usa a revogação e a lista de cargos
$u = file_get_contents(__DIR__ . '/../admin/users.php');
vale('trocar senha e remover usuário revogam o "manter logado"', substr_count($u, 'Auth::revokeRememberTokens') >= 2);
vale('cargo novo só aceita a lista conhecida', strpos($u, "in_array(\$_POST['role'] ?? 'user'") !== false);

ob_end_clean();
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
