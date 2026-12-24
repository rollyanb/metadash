<?php
// Avisos de vendas (Telegram e celular): só conta como avisado o que chegou. Telegram e push simulados; nada sai para a internet.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $hoje = date('Y-m-d');
$db->execute("INSERT INTO ad_accounts (account_id, account_name) VALUES ('act_1','Som & Luz <Matriz>'),('act_2','Conta B')");
$db->execute("INSERT INTO events (id, name) VALUES (1,'Festa Exemplo'),(2,'Outra')");
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1'),(1,'act_2')");
$conv = function ($conta, $compras, $receita) use ($db, $hoje) { $db->execute('INSERT INTO conversion_snapshots (account_id, snapshot_date, purchases, revenue, leads, spend) VALUES (?,?,?,?,0,10) ON DUPLICATE KEY UPDATE purchases=VALUES(purchases), revenue=VALUES(revenue)', [$conta, $hoje, $compras, $receita]); };
$sim = ['POST /api.telegram.org/', 200, ['ok' => true]]; $nao = ['POST /api.telegram.org/', 400, ['ok' => false, 'description' => 'motivo fictício']];
$avisado = function () use ($db) { return array_map('intval', array_column($db->fetchAll('SELECT account_id, purchases FROM notify_last_sent'), 'purchases', 'account_id')); };
$manda = function ($regra) use ($p) { $p->externo([$regra]); $p->tarefa('cron/notify.php'); return $p->pedidosExternos('telegram'); };

$conv('act_1', 3, 300);
vale('Telegram recusou: a venda não fica como avisada', count($manda($nao)) === 1 && $avisado() === []);
vale('e o motivo fica registrado', (int)$db->fetch("SELECT COUNT(*) n FROM sync_log WHERE sync_type='telegram' AND status='error' AND message LIKE '%motivo fictício%'")['n'] === 1);
$conv('act_1', 5, 500); $m = $manda($sim);
vale('no próximo aviso vai o acumulado', count($m) === 1 && strpos($m[0], '5 novas compras') !== false && $avisado() === ['act_1' => 5]);
vale('nome com & e < não quebra a mensagem', strpos($m[0], 'Som &amp; Luz &lt;Matriz&gt;') !== false);
vale('sem novidade, sem mensagem', $manda($sim) === []);
$db->fetch("SELECT GET_LOCK('metadash_notify', 0) AS got"); $conv('act_2', 1, 100);
vale('com outra execução em andamento, não manda de novo', $manda($sim) === []);
@unlink($p->pasta . '/trava_metadash_notify');
vale('depois que ela termina, manda', count($manda($sim)) === 1 && $avisado() === ['act_1' => 5, 'act_2' => 1]);

// mensagens longas
if (is_file($f = __DIR__ . '/../includes/telegram.php')) {
    require $f; $blocos = []; for ($i = 0; $i < 60; $i++) $blocos["c$i"] = "<b>Conta $i</b>\n" . str_repeat('x', 200) . "\n";
    $l = telegramMensagens("cabeçalho\n", $blocos, 'rodapé'); $contas = array_merge(...array_column($l, 1));
    vale('muitas contas viram várias mensagens, sem perder nem repetir', count($l) > 1 && $contas === array_keys($blocos) && max(array_map(function ($x) { return mb_strlen($x[0]); }, $l)) < 4096);
    vale('cabeçalho na primeira e rodapé na última', strpos($l[0][0], 'cabeçalho') === 0 && substr(end($l)[0], -7) === 'rodapé' && substr_count(implode('', array_column($l, 0)), 'rodapé') === 1);
}

// ── celular ──
$id = $p->pessoa('dona', 'admin'); $b64 = function ($x) { return rtrim(strtr(base64_encode($x), '+/', '-_'), '='); };
$aparelho = function ($n) use ($db, $id, $p, $b64) { $db->execute('INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?,?,?,?)', [$id, $p->urlExterna . "/push/$n", PainelFicticio::chaveEc()[1], $b64(random_bytes(16))]); };
$aparelho(1); $aparelho(2);
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id) VALUES (1,'c1'),(2,'c2')");
foreach (['push_mode' => 'evento', 'push_hour_start' => '0', 'push_hour_end' => '24'] as $k => $v) $db->execute('INSERT INTO system_settings (`key`, value) VALUES (?,?)', [$k, $v]);
$vende = function ($c, $n) use ($db, $hoje) { $db->execute('INSERT INTO campaign_conversion_snapshots (campaign_id, snapshot_date, purchases, revenue, leads, spend) VALUES (?,?,?,?,0,10) ON DUPLICATE KEY UPDATE purchases=VALUES(purchases)', [$c, $hoje, $n, $n * 100]); };
$gravado = function () use ($db) { return array_map('intval', array_column($db->fetchAll('SELECT event_id, purchases FROM push_event_last_sent ORDER BY event_id'), 'purchases', 'event_id')); };
$push = function ($regras, $args = []) use ($p) { $p->externo($regras); return [$p->tarefa('cron/push_notify_event.php', $args), count($p->pedidosExternos('/push/'))]; };
$vende('c1', 2);
list($s, $n) = $push([['/push/', 201, '']], ['--seco']);
vale('teste seco: mostra, não envia e não grava', $n === 0 && $gravado() === [] && strpos($s, '2 envio(s) seriam feitos') !== false);
list(, $n) = $push([['/push/', 500, 'fora do ar']]);
vale('nenhum aparelho recebeu: não conta como avisado', $n === 2 && $gravado() === []);
list(, $n) = $push([['/push/1', 201, ''], ['/push/2', 410, '']]);
vale('chegou em um aparelho: conta como avisado; o que não existe mais sai da lista', $n === 2 && $gravado() === [1 => 2] && (int)$db->fetch('SELECT COUNT(*) n FROM push_subscriptions')['n'] === 1);
list(, $n) = $push([['/push/', 201, '']]); vale('sem venda nova, sem aviso', $n === 0);
$db->fetch("SELECT GET_LOCK('metadash_push_evento', 0) AS got"); $vende('c2', 1);
list(, $n) = $push([['/push/', 201, '']]); vale('com outra execução em andamento, não manda de novo', $n === 0);
@unlink($p->pasta . '/trava_metadash_push_evento');
list(, $n) = $push([['/push/', 201, '']]); vale('depois que ela termina, manda só o evento novo', $n === 1 && $gravado() === [1 => 2, 2 => 1]);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
