<?php
// Fila e travas do envio. Nenhum e-mail sai: transporte simulado, endereços fictícios. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
define('TOKEN_ENC_KEY', 'chave-de-teste');
require __DIR__ . '/../includes/local_report_mail.php';
require __DIR__ . '/local_report_ficticio.php';
$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

$db = lrBancoFicticio();
foreach (['CREATE TABLE system_settings (`key` TEXT, `value` TEXT)', 'CREATE TABLE local_clients (id INT, name TEXT, status TEXT)',
    'CREATE TABLE local_client_accounts (client_id INT, account_id TEXT)', 'CREATE TABLE local_report_notes (client_id, month, fizemos, proximo, precisamos, vendas)',
    'CREATE TABLE local_report_config (client_id INT, report_email TEXT, report_auto INT DEFAULT 0)',
    "CREATE TABLE local_report_queue (id INTEGER PRIMARY KEY, client_id INT, month TEXT, kind TEXT, recipient TEXT, status TEXT DEFAULT 'pendente', attempts INT DEFAULT 0, error TEXT, claim TEXT, claimed_at TEXT, created_by INT, created_at TEXT, sent_at TEXT, envio_key TEXT UNIQUE)",
    "INSERT INTO local_clients VALUES (1,'Padaria Exemplo','active')", "INSERT INTO local_client_accounts VALUES (1,'act_1')",
    "INSERT INTO local_report_config VALUES (1,'cliente@exemplo.test',0)"] as $s) $db->execute($s);

$hoje = '2026-12-10';
$enviados = []; $resposta = ['ok'=>true, 'incerto'=>false, 'erro'=>''];
$enviar = function ($para) use (&$enviados, &$resposta) { $enviados[] = $para; return $resposta; };
$gerar = function () { return ['%PDF', 'a', 't', 'r.pdf']; };
$fila = function () use ($db) { return $db->fetchAll('SELECT * FROM local_report_queue ORDER BY id'); };

vale('tudo desligado por padrão', lrEnfileirarAutomatico($db, '2026-12-10') === 0);
lrSalvarConfig($db, 'auto_geral', '1');
vale('cliente desligado: nada', lrEnfileirarAutomatico($db, '2026-12-10') === 0);
$db->execute('UPDATE local_report_config SET report_auto=1');
vale('antes do dia marcado: nada', lrEnfileirarAutomatico($db, '2026-12-04') === 0);
vale('um só por cliente e mês', lrEnfileirarAutomatico($db, '2026-12-10') === 1 && lrEnfileirarAutomatico($db, '2026-12-11') === 0 && count($fila()) === 1);
lrSalvarConfig($db, 'auto_geral', '0'); lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('desligar depois cancela e solta a chave', $enviados === [] && $fila()[0]['status'] === 'cancelado' && $fila()[0]['envio_key'] === null);
lrSalvarConfig($db, 'auto_geral', '1');
vale('religado, entra de novo', lrEnfileirarAutomatico($db, $hoje) === 1);
$db->execute("DELETE FROM local_report_queue WHERE status='cancelado'");
$resposta = ['ok'=>false, 'incerto'=>false, 'erro'=>'connect failed'];
lrProcessarFila($db, $gerar, $enviar, null, $hoje); lrProcessarFila($db, $gerar, $enviar, null, $hoje); lrProcessarFila($db, $gerar, $enviar, null, $hoje); lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('falha antes de entregar: 3 tentativas e para', count($enviados) === 3 && $fila()[0]['status'] === 'erro');
$db->execute("UPDATE local_report_queue SET status='pendente', attempts=0"); $enviados = [];
$resposta = ['ok'=>false, 'incerto'=>true, 'erro'=>'sem resposta'];
lrProcessarFila($db, $gerar, $enviar, null, $hoje); lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('sem confirmação: não repete', count($enviados) === 1 && $fila()[0]['status'] === 'incerto');
$db->execute("UPDATE local_report_queue SET status='enviando', claimed_at='2026-01-01 00:00:00'"); $enviados = [];
lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('interrompido no meio vira incerto', $enviados === [] && $fila()[0]['status'] === 'incerto');

vale('teste sem e-mail do dono não entra', !lrEnfileirarTeste($db, 1, '2026-11', 9));
lrSalvarConfig($db, 'email_dono', 'dono@exemplo.test');
$resposta = ['ok'=>true, 'incerto'=>false, 'erro'=>'']; $enviados = [];
vale('teste entra e pode repetir', lrEnfileirarTeste($db, 1, '2026-11', 9) && lrEnfileirarTeste($db, 1, '2026-11', 9));
lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('teste vai só para o dono', $enviados === ['dono@exemplo.test', 'dono@exemplo.test']);
vale('e-mail com quebra de linha ou lista é recusado', !lrEmailValido("a@b.com\nBcc: x@y.com") && !lrEmailValido('a@b.com,c@d.com'));

vale('salva SMTP cifrando a senha', lrSalvarSmtp($db, ['smtp_host'=>'smtp.exemplo.test', 'smtp_pass'=>'segredo123']) === null && strpos(lrConfig($db, 'smtp_pass'), 'enc:v1:') === 0 && strpos(lrConfig($db, 'smtp_pass'), 'segredo') === false);
$antes = lrConfig($db, 'smtp_pass'); lrSalvarSmtp($db, ['smtp_host'=>'smtp.exemplo.test', 'smtp_pass'=>'']);
vale('senha em branco mantém a atual', lrConfig($db, 'smtp_pass') === $antes);
vale('erro nunca carrega a senha', strpos(lrLimparErro('AUTH segredo123 ' . base64_encode('segredo123'), 'segredo123'), 'segredo') === false && strpos(lrLimparErro(base64_encode('segredo123'), 'segredo123'), base64_encode('segredo123')) === false);
vale('sem a biblioteca nada é enviado', lrBibliotecaInstalada() || lrEnviadorSmtp($db)('a@exemplo.test', 's', 't', 'p', 'r.pdf')['ok'] === false);
// ── revisão independente ──
lrSalvarConfig($db, 'auto_geral', '1');
$zera = function () use ($db, &$enviados) { $db->execute('DELETE FROM local_report_queue'); $enviados = []; };
vale('timeout sem código SMTP: incerto', lrResultadoFalha('')['incerto'] && lrResultadoFalha('250')['incerto']);
vale('recusa 4xx/5xx: pode repetir', !lrResultadoFalha('451')['incerto'] && !lrResultadoFalha('550')['incerto']);
$zera(); lrEnfileirarAutomatico($db, $hoje);
$db->execute("UPDATE local_report_config SET report_email='novo@exemplo.test'");
lrEnfileirarAutomatico($db, $hoje); lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('troca de e-mail recria o item', $enviados === ['novo@exemplo.test'] && $fila()[0]['status'] === 'cancelado');
$zera(); lrEnfileirar($db, 1, '2026-11', 'cliente', 'novo@exemplo.test', null); $db->execute("UPDATE local_report_queue SET status='erro'");
$db->execute("UPDATE local_report_config SET report_email='outro@exemplo.test'");
vale('erro definitivo solta a chave quando o e-mail muda', lrEnfileirarAutomatico($db, $hoje) === 1);
$zera(); lrEnfileirar($db, 1, '2026-10', 'cliente', 'outro@exemplo.test', null); lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('mês antigo expira', $enviados === [] && $fila()[0]['error'] === 'prazo vencido');
$zera(); for ($k = 100; $k < 140; $k++) lrEnfileirar($db, $k, '2026-11', 'cliente', 'x@exemplo.test', null);
lrEnfileirar($db, 1, '2026-11', 'cliente', 'outro@exemplo.test', null); lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('40 itens presos não travam os demais', $enviados === ['outro@exemplo.test']);
$zera(); lrEnfileirar($db, 1, '2026-11', 'cliente', 'outro@exemplo.test', null);
$db->execute("INSERT INTO local_clients VALUES (2,'Outro Exemplo','active')"); $db->execute("INSERT INTO local_client_accounts VALUES (2,'act_1')");
lrProcessarFila($db, $gerar, $enviar, null, $hoje);
vale('conta em dois clientes: fila e automático bloqueados', $enviados === [] && $fila()[0]['status'] === 'cancelado' && lrEnfileirarAutomatico($db, $hoje) === 0);
$db->execute('DELETE FROM local_client_accounts WHERE client_id=2');
$db->execute("UPDATE local_ad_daily SET fx_ok=0 WHERE snapshot_date='2026-11-03'");
$d = lrDadosDoCliente($db, 1, '2026-11');
vale('sem cotação real: sem valor em reais e sem envio', !$d['cambio_ok'] && $d['investido'] === null && $d['custo'] === null && $d['anuncios'][0]['custo'] === null && lrEnfileirarAutomatico($db, $hoje) === 0);
$db->execute('UPDATE local_ad_daily SET fx_ok=1');
$zera(); lrSalvarConfig($db, 'dia_envio', '1');
vale('dia mínimo 8', lrEnfileirarAutomatico($db, '2026-12-07') === 0 && lrEnfileirarAutomatico($db, '2026-12-08') === 1);
lrSalvarSmtp($db, ['dia_envio'=>'2']);
vale('dia gravado nunca abaixo de 8', lrConfig($db, 'dia_envio') === '8');
vale('peça aproximada: não afirma a contagem', (function () use ($db) {
    $db->execute('UPDATE local_ads SET piece_approx=1'); $r = lrDadosDoCliente($db, 1, '2026-11')['novas']; $db->execute('UPDATE local_ads SET piece_approx=0'); return $r === null; })());
vale('texto grande avisa em vez de cortar', lrExcessoDeTexto(['fizemos'=>str_repeat('a', 71)]) !== null && lrExcessoDeTexto(['proximo'=>"1\n2\n3\n4"]) !== null && lrExcessoDeTexto(['fizemos'=>str_repeat('á', 70)]) === null);
vale('.enc_key fora do git', strpos(file_get_contents(__DIR__ . '/../.gitignore'), "config/.enc_key") !== false);
vale('cron de envio confere a migração das coletas', strpos(file_get_contents(__DIR__ . '/../cron/send_local_reports.php'), 'lrTabelasProntas') !== false);

$s = file_get_contents(__DIR__ . '/../relatorio_local.php');
vale('tela só de admin e sem envio manual a cliente', strpos($s, "if (!Auth::isAdmin())") < strpos($s, "REQUEST_METHOD") && strpos($s, "lrEnfileirar(\$") === false);
vale('a senha nunca volta para a tela', strpos(file_get_contents(__DIR__ . '/../settings.php'), 'name="smtp_pass" value=""') !== false);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
