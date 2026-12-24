<?php
// Tarefas de cron só rodam por linha de comando.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
$raiz = dirname(__DIR__);
require $raiz . '/includes/cli_guard.php';

// cron: decisão de bloqueio
$tarefa = $raiz . '/cron/notify.php';
vale('linha de comando passa', cronDeveBloquear('cli', null, $tarefa) === false);
vale('navegador pedindo a própria tarefa é bloqueado', cronDeveBloquear('fpm-fcgi', $tarefa, $tarefa) === true);
vale('navegador com caminho desconhecido é bloqueado', cronDeveBloquear('apache2handler', null, $tarefa) === true);
vale('página que inclui a tarefa não é bloqueada (settings.php → sync_fx)', cronDeveBloquear('fpm-fcgi', $raiz . '/settings.php', $raiz . '/cron/sync_fx.php') === false);

// toda tarefa que dispara trabalho tem a trava (as demais já tinham a sua)
foreach (['notify', 'refresh_token', 'sync_audience', 'sync_local', 'sync_fx'] as $n) {
    $s = file_get_contents("$raiz/cron/$n.php");
    vale("cron/$n.php chama a trava antes de carregar a configuração", preg_match('/exigirLinhaDeComando\(__FILE__\);.*config\/(database|config)\.php/s', $s) === 1);
}
// o navegador não chega em cron/: proteção também no servidor web
vale('cron/.htaccess nega acesso web', is_file($raiz . '/cron/.htaccess') && strpos(file_get_contents($raiz . '/cron/.htaccess'), 'Require all denied') !== false);
vale('.htaccess da raiz bloqueia cron e pastas internas', preg_match('/RewriteRule \^\(config\|includes\|migrations\|tests\|cron\|tools\)/', file_get_contents($raiz . '/.htaccess')) === 1);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
