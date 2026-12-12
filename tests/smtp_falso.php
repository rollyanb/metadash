<?php
// Servidor SMTP falso para teste, só em 127.0.0.1. Atende UMA conexão e sai. Nada é entregue a ninguém.
// Uso: php smtp_falso.php <ok|535|550|timeout>   — imprime a porta escolhida.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$caso = $argv[1] ?? 'ok';
$s = stream_socket_server('tcp://127.0.0.1:0', $n, $t);
echo substr(strrchr(stream_socket_get_name($s, false), ':'), 1), "\n"; flush();
$c = @stream_socket_accept($s, 15);
if (!$c) exit;
$diz = function ($l) use ($c) { fwrite($c, $l . "\r\n"); };
$diz('220 falso');
$dados = false;
while (($l = fgets($c)) !== false) {
    if ($dados) {
        if (rtrim($l) === '.') {
            $dados = false;
            if ($caso === 'timeout') { sleep(8); break; }   // recebeu tudo e não responde
            $diz('250 aceito');
        }
        continue;
    }
    $cmd = strtoupper(substr($l, 0, 4));
    if ($cmd === 'EHLO') { $diz('250-falso'); $diz('250 AUTH LOGIN'); }
    elseif ($cmd === 'AUTH') {
        $diz('334 VXNlcm5hbWU6'); fgets($c); $diz('334 UGFzc3dvcmQ6'); fgets($c);
        $diz($caso === '535' ? '535 5.7.8 senha recusada' : '235 ok');
    }
    elseif ($cmd === 'MAIL') $diz('250 ok');
    elseif ($cmd === 'RCPT') $diz($caso === '550' ? '550 5.1.1 nao existe' : '250 ok');
    elseif ($cmd === 'DATA') { $diz('354 mande'); $dados = true; }
    elseif ($cmd === 'QUIT') { $diz('221 tchau'); break; }
    else $diz('250 ok');
}
