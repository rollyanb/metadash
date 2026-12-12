<?php
// Envio com a PHPMailer de verdade contra o servidor falso em 127.0.0.1. Nenhum e-mail real. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('TOKEN_ENC_KEY', 'chave-de-teste');
require __DIR__ . '/../includes/local_report_mail.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
if (!lrBibliotecaInstalada()) { echo "PHPMailer ausente: não testado\n0 passou, 1 falhou\n"; exit(1); }

$db = new class {
    public $v = [];
    function fetch($s, $p = []) { return isset($this->v[$p[0]]) ? ['value' => $this->v[$p[0]]] : null; }
};
$db->v = ['lr_smtp_host' => '127.0.0.1', 'lr_smtp_from' => 'de@exemplo.test', 'lr_smtp_pass' => Crypto::encrypt('segredo-falso')];

function envia($db, $caso, &$saida) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/smtp_falso.php', $caso], [1 => ['pipe', 'w']], $tubos);
    $db->v['lr_smtp_port'] = trim(fgets($tubos[1]));
    ob_start();
    $r = lrEnviadorSmtp($db, function ($m) {          // servidor local sem TLS e espera curta
        $m->SMTPSecure = ''; $m->SMTPAutoTLS = false; $m->Timeout = 2;
    })('para@exemplo.test', 'Teste', 'Texto', '%PDF-falso', 'r.pdf');
    $saida = ob_get_clean();
    proc_terminate($p); proc_close($p);
    return $r;
}

$r = envia($db, 'ok', $s1);       vale('sucesso', $r['ok'] && !$r['incerto']);
$r = envia($db, '535', $s2);      vale('535: erro claro, pode repetir', !$r['ok'] && !$r['incerto'] && strpos($r['erro'], 'senha') !== false);
$r = envia($db, '550', $s3);      vale('550: endereço recusado, pode repetir', !$r['ok'] && !$r['incerto'] && strpos($r['erro'], 'endereço') !== false);
$r = envia($db, 'timeout', $s4);  vale('silêncio depois do DATA: incerto', !$r['ok'] && $r['incerto']);
vale('nada da conversa é impresso', $s1 . $s2 . $s3 . $s4 === '');
$db->v['lr_smtp_port'] = '1';
ob_start(); $r = lrEnviadorSmtp($db, function ($m) { $m->Timeout = 2; })('para@exemplo.test', 's', 't', 'p', 'r.pdf'); ob_end_clean();
vale('sem conexão (sem código): incerto', !$r['ok'] && $r['incerto']);

// lib/ acessada direto pela web não faz nada
foreach (['Exception', 'SMTP', 'PHPMailer'] as $f) {
    $saida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . "/../lib/phpmailer/$f.php") . ' 2>&1');
    vale("$f.php aberto sozinho não produz nada", trim((string)$saida) === '');
}
vale('.htaccess nega PHP de lib/', strpos(file_get_contents(__DIR__ . '/../.htaccess'), 'RewriteRule ^lib/.*\.php') !== false);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
