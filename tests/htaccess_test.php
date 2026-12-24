<?php
// Regras do .htaccess num Apache local: o que é interno não abre pelo navegador, o que é página ou arquivo público abre.
// A hospedagem usa LiteSpeed, que lê o mesmo arquivo; aqui só o Apache é conferido.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
$httpd = '/usr/sbin/httpd'; $mods = '/usr/libexec/apache2';
if (!is_executable($httpd) || !is_dir($mods)) { echo "PULADO: sem Apache nesta máquina\n0 passou, 0 falhou\n"; exit; }
$raiz = getenv('PAINEL_ARVORE') ?: dirname(__DIR__);
$t = sys_get_temp_dir() . '/htaccess_' . bin2hex(random_bytes(5)); $web = "$t/web"; mkdir($web, 0755, true);
// uma cópia vazia de cada arquivo do projeto: o Apache só decide se entrega, e nada real fica exposto
exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' ls-files', $lista);
$lista = array_merge($lista, ['config/config.php', 'config/database.php', 'config/.enc_key', '.env', '.git/config', '.well-known/acme-challenge/x', 'api/.env', 'error_log', 'api/error_log', 'admin/error_log']);
foreach ($lista as $f) { if (!is_dir(dirname("$web/$f"))) mkdir(dirname("$web/$f"), 0755, true); file_put_contents("$web/$f", substr($f, -9) === '.htaccess' && is_file("$raiz/$f") ? file_get_contents("$raiz/$f") : "arquivo de teste: $f"); }
foreach (['cron/.htaccess', 'config/.htaccess'] as $f) if (!is_file("$raiz/$f")) @unlink("$web/$f");
$s = stream_socket_server('tcp://127.0.0.1:0'); $porta = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s);
$conf = "ServerRoot \"$t\"\nServerName 127.0.0.1\nListen 127.0.0.1:$porta\nPidFile \"$t/pid\"\nErrorLog \"$t/erro.log\"\nDocumentRoot \"$web\"\nTypesConfig /etc/apache2/mime.types\nDirectoryIndex index.php\nStartServers 1\n";
foreach (['mpm_prefork', 'unixd', 'authz_core', 'mime', 'dir', 'headers', 'rewrite', 'setenvif', 'expires', 'deflate', 'filter', 'access_compat', 'authz_host'] as $m) if (is_file("$mods/mod_$m.so")) $conf .= "LoadModule {$m}_module $mods/mod_$m.so\n";
file_put_contents("$t/httpd.conf", $conf . "<Directory \"$web\">\nAllowOverride All\nOptions FollowSymLinks\nRequire all granted\n</Directory>\n");
// NO_DETACH dá ao Apache um grupo de processos próprio: ao sair, ele encerra o grupo inteiro
$proc = proc_open([$httpd, '-f', "$t/httpd.conf", '-DNO_DETACH'], [1 => ['file', "$t/saida", 'w'], 2 => ['file', "$t/saida", 'w']], $canos);
register_shutdown_function(function () use ($proc, $t) { proc_terminate($proc); proc_close($proc); if (strpos($t, sys_get_temp_dir() . '/htaccess_') === 0) exec('rm -rf ' . escapeshellarg($t)); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $porta, $e, $e2, 0.1); $i++) usleep(100000);
$pede = function ($caminho, $metodo = 'GET') use ($porta) {
    $c = curl_init("http://127.0.0.1:$porta$caminho"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_PATH_AS_IS => true, CURLOPT_TIMEOUT => 5]);
    $r = (string)curl_exec($c); return [curl_getinfo($c, CURLINFO_HTTP_CODE), $r];
};
if ($pede('/manifest.json')[0] !== 200) { echo 'FALHOU: o Apache local não respondeu — ' . trim((string)@file_get_contents("$t/saida") . ' ' . @file_get_contents("$t/erro.log")) . "\n0 passou, 1 falhou\n"; exit(1); }

$abertos = [];
foreach (['/config/config.php', '/config/.enc_key', '/includes/auth.php', '/includes', '/includes/', '/cron/notify.php', '/cron/', '/CRON/../cron/notify.php', '/tests/painel_ficticio.php', '/migrations/', '/tools/', '/.git/config', '/.gitignore', '/.env', '/api/.env', '/error_log', '/api/error_log', '/admin/error_log', '/uploads/x.mp4', '/LEIA-ME.md', '/LEIA-ME.txt', '//cron/notify.php', '/%63ron/notify.php'] as $c) { $s = $pede($c)[0]; if (!in_array($s, [403, 404], true)) $abertos[] = "$c ($s)"; }
vale('internos fechados: ' . implode(', ', $abertos), !$abertos);
// vale para o que entrar no projeto depois: só página, api, script, estilo, imagem e fonte são públicos
$abertos = [];
foreach ($lista as $f) if (preg_match('#(^|/)\.|\.(md|txt|sql|sh|py|log|json5?|lock|ya?ml|bak|example)$#i', $f) && !preg_match('#^(manifest\.json|robots\.txt|\.well-known/)|(^|/)LICENSE#', $f) && !in_array($pede('/' . $f)[0], [403, 404], true)) $abertos[] = $f;
vale('nenhum arquivo de projeto fica público: ' . implode(', ', array_slice($abertos, 0, 8)), !$abertos);
$abertos = []; foreach ($lista as $f) if (preg_match('#^lib/.*\.php$#', $f) && !in_array($pede("/$f")[0], [403, 404], true)) $abertos[] = $f;
vale('php de biblioteca não roda sozinho: ' . implode(', ', array_slice($abertos, 0, 5)), !$abertos);

$fechados = []; $js = array_values(array_filter($lista, function ($f) { return preg_match('#^(lib|assets)/.*\.(js|css|png|svg|woff2?)$#', $f); }));
foreach (array_merge(['/manifest.json', '/sw.js', '/login', '/event?id=1', '/report?token=x', '/eventreport?token=x', '/admin/users', '/api/events.php?action=x', '/', '/.well-known/acme-challenge/x'], array_map(function ($f) { return "/$f"; }, array_slice($js, 0, 12))) as $c) { $s = $pede($c)[0]; if ($s !== 200) $fechados[] = "$c ($s)"; }
vale('páginas, api, scripts e imagens abrem: ' . implode(', ', $fechados), !$fechados && count($js) > 0);
$r = $pede('/event.php?id=7'); vale('endereço com .php vai para o curto, com os parâmetros', $r[0] === 302 && preg_match('#^Location: \S*/event\?id=7\r?$#m', $r[1]));
$r = $pede('/estudio_arquivo.php?f=uploads/estudio/2026/12/a.png');
vale('material do Estúdio: o caminho passa inteiro, e a pasta continua fechada', $r[0] === 302 && preg_match('#^Location: \S*/estudio_arquivo\?f=uploads/estudio/2026/12/a\.png\r?$#m', $r[1]) && $pede('/uploads/estudio/2026/12/a.png')[0] === 403);
$r = $pede('/pagina-que-nao-existe'); vale('endereço que não existe mostra a página do painel, com o código certo', $r[0] === 404 && strpos($r[1], 'arquivo de teste: 404.html') !== false);
vale('formulário enviado para .php não é redirecionado', $pede('/login.php', 'POST')[0] === 200);
foreach (['/login' => 'página', '/cron/notify.php' => 'recusa', '/sw.js' => 'script'] as $c => $n) {
    $r = $pede($c)[1]; $falta = [];
    foreach (['Strict-Transport-Security: max-age=2592000', 'X-Content-Type-Options: nosniff', 'X-Frame-Options: SAMEORIGIN', "Content-Security-Policy: frame-ancestors 'self'"] as $h) if (substr_count($r, $h) !== 1) $falta[] = $h;
    vale("cabeçalhos de segurança uma vez só ($n): " . implode(', ', $falta), !$falta);
}
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
