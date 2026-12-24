<?php
// Biblioteca do Estúdio: o material enviado abre no painel, só para quem o enviou. Arquivos e pessoas inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
foreach (['ana' => 'marketing', 'bia' => 'marketing', 'caixa' => 'financeiro'] as $n => $papel) { $id[$n] = $p->pessoa($n, $papel); $p->entrar($n); }

// ── envia pela tela e abre o endereço que a tela mostra ──
$png = $p->pasta . '/logo.png'; $i = imagecreatetruecolor(40, 20); imagefill($i, 0, 0, imagecolorallocate($i, 20, 120, 110)); imagepng($i, $png);
$p->ver('ana', 'estudio.php');
$h = $p->enviar('ana', 'estudio.php', ['upload_media' => '1', 'title' => 'Logo da casa', 'category' => 'logo_casa', 'media' => new CURLFile($png, 'image/png', 'logo.png')])['corpo'];
$m = $db->fetch('SELECT stored_path, mime_type FROM studio_media') ?: ['stored_path' => ''];
vale('o envio guarda o material', strpos($m['stored_path'], 'uploads/estudio/') === 0 && is_file($p->pasta . '/public_html/' . $m['stored_path']));
preg_match('/<div class="asset".*?<img src="([^"]+)"/s', $h, $src); $src = html_entity_decode($src[1] ?? '');
vale('a miniatura não aponta para a pasta fechada', $src !== '' && strpos($src, 'uploads/') !== 0);
$r = $p->ver('ana', $src);
vale('a miniatura abre, igual ao que foi enviado', $r['status'] === 200 && $r['corpo'] === file_get_contents($png) && stripos($r['cab'], 'Content-Type: image/png') !== false);
vale('fica guardada só no navegador dela', stripos($r['cab'], 'Cache-Control: private') !== false && stripos($r['cab'], 'no-store') === false);
vale('outra pessoa não abre', $p->ver('bia', $src)['status'] === 404);
vale('cargo sem acesso ao Estúdio não abre', $p->ver('caixa', $src)['status'] === 403);
$r = $p->ver('ninguem', $src);
vale('sem login não abre', $r['status'] !== 200 || strpos($r['corpo'], 'password') !== false);

// ── vídeo em pedaços ──
$bytes = random_bytes(3000); $video = 'uploads/estudio/2026/12/video.mp4'; @mkdir(dirname($p->pasta . '/public_html/' . $video), 0755, true);
file_put_contents($p->pasta . '/public_html/' . $video, $bytes);
$guarda = function ($caminho, $tipo = 'video/mp4') use ($db, $id) { $db->execute("INSERT INTO studio_media (user_id, title, original_name, stored_path, mime_type, file_size, category, is_default) VALUES (?,'V','v',?,?,3000,'fundo_video',0)", [$id['ana'], $caminho, $tipo]); };
$guarda($video); $url = 'estudio_arquivo.php?f=' . rawurlencode($video);
$pedaco = function ($faixa) use ($p, $url) { $r = $p->ver('ana', $url, ["Range: bytes=$faixa"]); preg_match('/^Content-Range: (.+?)\r/mi', $r['cab'], $c); return [$r['status'], $c[1] ?? '', $r['corpo']]; };
vale('começo do vídeo', $pedaco('0-99') === [206, 'bytes 0-99/3000', substr($bytes, 0, 100)]);
vale('do meio até o fim', $pedaco('2500-') === [206, 'bytes 2500-2999/3000', substr($bytes, 2500)]);
vale('últimos bytes', $pedaco('-10') === [206, 'bytes 2990-2999/3000', substr($bytes, -10)]);
vale('fim além do arquivo é ajustado', $pedaco('2990-9999')[1] === 'bytes 2990-2999/3000');
vale('começo além do arquivo é recusado', $pedaco('5000-')[0] === 416);
vale('sem pedido de pedaço, vem inteiro', $p->ver('ana', $url)['corpo'] === $bytes);

// ── só a pasta da biblioteca ──
foreach (['config/config.php', 'uploads/estudio/../../config/config.php', 'uploads/estudio/2026/12/nao-existe.png', ''] as $c) { $guarda($c, 'text/plain'); $s = $p->ver('ana', 'estudio_arquivo.php?f=' . rawurlencode($c))['status']; vale("fora da biblioteca não abre: '$c'", $s === 404); }
vale('campo em formato de lista não quebra', $p->ver('ana', 'estudio_arquivo.php?f[]=x')['status'] === 404);

// ── endereços guardados em modelos antigos ──
preg_match('/^function arquivoDaBiblioteca.*$/m', (string)file_get_contents(($e = getenv('PAINEL_ARVORE')) ? "$e/estudio.php" : __DIR__ . '/../estudio.php'), $f);
$casos = ['uploads/estudio/2026/12/a.png', 'https://painel.exemplo/uploads/estudio/2026/12/a.png', '/uploads/estudio/2026/12/a.png', 'https://painel.exemplo/estudio_arquivo.php?f=uploads/estudio/2026/12/a.png', 'blob:https://painel.exemplo/1', 'data:image/png;base64,AAAA', 'https://outro.exemplo/foto.png', ''];
$js = ($f[0] ?? 'function arquivoDaBiblioteca(u){return u}') . "\nconsole.log(JSON.stringify(" . json_encode($casos) . '.map(arquivoDaBiblioteca)))';
file_put_contents($p->pasta . '/t.js', $js); $sai = json_decode((string)shell_exec('node ' . escapeshellarg($p->pasta . '/t.js')), true);
$novo = 'estudio_arquivo.php?f=uploads/estudio/2026/12/a.png';
vale('modelo salvo com endereço antigo volta a abrir', array_slice($sai ?: [], 0, 3) === [$novo, $novo, $novo]);
vale('os outros endereços ficam como estão', array_slice($sai ?: [], 3) === array_slice($casos, 3));

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
