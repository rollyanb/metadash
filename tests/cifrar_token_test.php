<?php
// Cifrar o token da Meta que já está no banco: só por linha de comando e sem perder o token. Token e chave inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $web = $p->pasta . '/public_html';
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$rodar = function () use ($p) { return $p->tarefa('tools/migrate_encrypt_token.php'); };
$gravado = function () use ($db) { return $db->fetch('SELECT access_token FROM meta_token')['access_token']; };
file_put_contents("$web/ler.php", "<?php require __DIR__ . '/includes/meta_api.php'; require_once __DIR__ . '/config/database.php'; echo (new MetaAPI())->getTokenValue();");

vale('sem a chave de cifragem: avisa e não mexe', strpos($rodar(), 'Nada feito') !== false && $gravado() === 'token-ficticio');

file_put_contents("$web/config/.enc_key", 'chave-inventada');
$db->getConnection()->exec('CREATE TRIGGER corta AFTER UPDATE ON meta_token BEGIN UPDATE meta_token SET access_token = substr(access_token, 1, 20) WHERE id = NEW.id; END');
$s = $rodar();
vale('se o banco cortar o texto cifrado, o token de antes continua', strpos($s, 'continua em uso') !== false && $gravado() === 'token-ficticio');
$db->getConnection()->exec('DROP TRIGGER corta');

$s = $rodar(); $cifrado = $gravado();
vale('pela linha de comando cifra o token', strpos($s, 'sucesso') !== false && strpos($cifrado, 'enc:v1:') === 0 && strpos($cifrado, 'ficticio') === false);
vale('o painel continua usando o mesmo token', $p->tarefa('ler.php') === 'token-ficticio');
vale('rodar de novo não muda nada', strpos($rodar(), 'já está cifrado') !== false && $gravado() === $cifrado);
vale('o token não aparece na saída', strpos($s, 'token-ficticio') === false);
vale('pela internet é recusado', $p->ver('ninguem', 'tools/migrate_encrypt_token.php')['status'] === 403);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
