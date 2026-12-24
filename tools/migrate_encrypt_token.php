<?php
// tools/migrate_encrypt_token.php — cifra o token da Meta que já está no banco (rodar uma vez).
// Só por linha de comando: php tools/migrate_encrypt_token.php. Se já estiver cifrado, não faz nada.
require_once __DIR__ . '/../includes/cli_guard.php';
exigirLinhaDeComando(__FILE__);
require_once __DIR__ . '/../config/database.php';

if (!Crypto::enabled()) { echo "ERRO: chave de cifragem não encontrada (config/.enc_key). Nada feito.\n"; exit(1); }

$db  = Database::getInstance();
$row = $db->fetch("SELECT id, access_token FROM meta_token ORDER BY id DESC LIMIT 1");
if (!$row) { echo "Nenhum token no banco.\n"; exit; }
if (Crypto::isEncrypted($row['access_token'])) { echo "Token já está cifrado. OK.\n"; exit; }

$enc = Crypto::encrypt($row['access_token']);
if (Crypto::decrypt($enc) !== $row['access_token']) { echo "ERRO: a cifragem não volta ao valor original. Nada gravado.\n"; exit(1); }

// o texto cifrado é maior: só fica se o banco guardou inteiro
$pdo = $db->getConnection(); $pdo->beginTransaction();
$db->execute("UPDATE meta_token SET access_token = ? WHERE id = ?", [$enc, $row['id']]);
$gravado = $db->fetch("SELECT access_token FROM meta_token WHERE id = ?", [$row['id']]);
if (Crypto::decrypt($gravado['access_token']) !== $row['access_token']) {
    $pdo->rollBack();
    echo "ERRO: o banco não guardou o token inteiro. O token de antes continua em uso.\n"; exit(1);
}
$pdo->commit();
echo "Token cifrado com sucesso.\n";
