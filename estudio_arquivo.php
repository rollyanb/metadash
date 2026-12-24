<?php
// estudio_arquivo.php — entrega um material da biblioteca do Estúdio, só a quem o enviou. A pasta uploads/ não abre pelo endereço direto.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
Auth::requireLogin();
if (!Auth::isAdmin() && !Auth::isChefe() && !Auth::isMarketing()) { http_response_code(403); exit('Acesso não autorizado.'); }

$f = $_GET['f'] ?? '';
$m = is_string($f) ? Database::getInstance()->fetch('SELECT stored_path, mime_type FROM studio_media WHERE stored_path=? AND user_id=?', [$f, Auth::getUserId()]) : null;
$pasta = realpath(__DIR__ . '/uploads/estudio');
$arquivo = $m ? realpath(__DIR__ . '/' . $m['stored_path']) : false;
if (!$arquivo || !$pasta || strpos($arquivo, $pasta . DIRECTORY_SEPARATOR) !== 0 || !is_file($arquivo)) { http_response_code(404); exit('Material não encontrado'); }

session_write_close();                      // um vídeo demora a sair, e a sessão aberta seguraria as outras telas
while (ob_get_level()) ob_end_clean();
$tamanho = filesize($arquivo); $ini = 0; $fim = $tamanho - 1;
// o navegador pede o vídeo em pedaços; sem isso o Safari não toca
if (preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $r) && $r[1] . $r[2] !== '') {
    if ($r[1] === '') $ini = max(0, $tamanho - (int)$r[2]);
    else { $ini = (int)$r[1]; if ($r[2] !== '') $fim = min($fim, (int)$r[2]); }
    if ($ini > $fim) { http_response_code(416); header("Content-Range: bytes */{$tamanho}"); exit; }
    http_response_code(206);
    header("Content-Range: bytes {$ini}-{$fim}/{$tamanho}");
}
header('Content-Type: ' . $m['mime_type']);
header('Content-Length: ' . ($fim - $ini + 1));
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');   // o nome do arquivo é único: o conteúdo nunca muda
header_remove('Pragma'); header_remove('Expires');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
set_time_limit(0);
$h = fopen($arquivo, 'rb'); fseek($h, $ini);
for ($falta = $fim - $ini + 1; $falta > 0 && !feof($h) && !connection_aborted(); $falta -= strlen($parte)) {
    $parte = fread($h, (int)min(262144, $falta));
    if ($parte === false || $parte === '') break;
    echo $parte; flush();
}
fclose($h);
