<?php
// O banco derruba a conexão que fica parada enquanto o painel espera um serviço de fora. A tarefa não pode perder o que ia gravar.
// Aqui ele derruba depois de 1 segundo, e os serviços simulados demoram mais que isso. Nada sai para a internet.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $hoje = date('Y-m-d'); $ontem = date('Y-m-d', strtotime('-1 day'));
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio','2027-06-01 00:00:00')");
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency, status) VALUES ('act_1','Conta Exemplo','BRL','ACTIVE')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start, status) VALUES (1,'Festa Exemplo','act_1',?,?,'active')", [date('Y-m-d', strtotime('+10 days')), $ontem]);
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1')");
$db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status) VALUES (1,'9001','Vendas','OUTCOME_SALES','ACTIVE')");
$db->execute("INSERT INTO event_audience (event_id, tipo, valor, purchases) VALUES (1,'age','perfil anterior',1)");
$p->externoCodigo(<<<'EXT'
return function ($metodo, $caminho, $q) {
    if (preg_match('#telegram|/push/#', $caminho)) { usleep(1300000); return [strpos($caminho, 'push') ? 201 : 200, ['ok' => true]]; }
    if (isset($q['ids'])) return [200, ['9001' => ['id' => '9001', 'name' => 'Vendas', 'objective' => 'OUTCOME_SALES', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'account_id' => '1']]];
    if (!empty($q['breakdowns']) || ($q['level'] ?? '') === 'account') return [200, ['data' => [['age' => '18-24', 'gender' => 'female', 'region' => 'Bahia', 'publisher_platform' => 'instagram',
        'platform_position' => 'feed', 'impressions' => '100', 'reach' => '80', 'clicks' => '5', 'spend' => '10', 'actions' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '7', '7d_click' => '6']]]]]];
    if (strpos($caminho, '/insights') === false) return null;
    usleep(1300000);
    return [200, ['data' => [['campaign_id' => '9001', 'date_start' => json_decode($q['time_range'], true)['since'], 'spend' => '50', 'impressions' => '10', 'clicks' => '2',
        'actions' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '2']], 'action_values' => [['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '200']]]]]];
};
EXT);
$p->bancoDerrubaApos(1);

// ── perfil de público: uma dúzia de pedidos seguidos, sem falar com o banco ──
$saida = $p->tarefa('cron/sync_audience.php');
$perfil = array_column($db->fetchAll("SELECT valor, purchases FROM event_audience WHERE event_id=1 AND tipo='age'"), 'purchases', 'valor');
vale('público: o perfil novo é gravado mesmo com a coleta demorando (' . trim($saida) . ')', $perfil == ['18-24' => 7]);

// ── fila de gasto por campanha: a segunda volta vem depois de uma execução demorada ──
$fila = function () use ($db, $ontem, $hoje) { $db->execute("INSERT INTO event_sync_runs (event_id, status, date_start, date_end) VALUES (1,'queued',?,?)", [$ontem, $hoje]); };
$fila(); $fila();
$saida = $p->tarefa('cron/process_event_sync_queue.php');
vale('fila: as duas execuções terminam na mesma rodada, na primeira tentativa (' . trim($saida) . ')', $db->fetchAll('SELECT status, attempts FROM event_sync_runs ORDER BY id') == array_fill(0, 2, ['status' => 'succeeded', 'attempts' => 1]));
vale('fila: a rodada acaba sem erro', strpos($saida, 'Worker finalizado — 2 execução(ões): 2 ok, 0 com erro.') !== false);
vale('fila: o gasto do dia é gravado', (float)($db->fetch("SELECT spend s FROM campaign_snapshots WHERE campaign_id='9001' AND snapshot_date=?", [$ontem])['s'] ?? 0) === 50.0);

// ── gravação que falha no meio: o que havia continua, e a execução seguinte não herda a transação aberta ──
$db->getConnection()->exec("CREATE TRIGGER falha BEFORE INSERT ON campaign_snapshots BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");
$fila(); $saida = $p->tarefa('cron/process_event_sync_queue.php');
vale('fila: falha ao gravar mantém o gasto anterior', (float)($db->fetch("SELECT spend s FROM campaign_snapshots WHERE campaign_id='9001' AND snapshot_date=?", [$ontem])['s'] ?? 0) === 50.0);
vale('fila: e a falha fica registrada', ($db->fetch('SELECT status FROM event_sync_runs ORDER BY id DESC LIMIT 1')['status'] ?? '') === 'failed');
$db->getConnection()->exec('DROP TRIGGER falha');

// ── avisos: o que já foi enviado tem de ficar anotado, senão vai de novo ──
$db->execute('INSERT INTO conversion_snapshots (account_id, snapshot_date, purchases, revenue, leads, spend) VALUES (?,?,3,300,0,10) ON DUPLICATE KEY UPDATE purchases=3', ['act_1', $hoje]);
$n = count($p->pedidosExternos('telegram')); $p->tarefa('cron/notify.php'); $p->tarefa('cron/notify.php');
vale('Telegram lento: a mesma venda é avisada uma vez só (foram ' . (count($p->pedidosExternos('telegram')) - $n) . ')', count($p->pedidosExternos('telegram')) - $n === 1);
$id = $p->pessoa('dona', 'admin'); $b64 = function ($x) { return rtrim(strtr(base64_encode($x), '+/', '-_'), '='); };
$db->execute('INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?,?,?,?)', [$id, $p->urlExterna . '/push/1', PainelFicticio::chaveEc()[1], $b64(random_bytes(16))]);
foreach (['push_mode' => 'evento', 'push_hour_start' => '0', 'push_hour_end' => '24'] as $k => $v) $db->execute('INSERT INTO system_settings (`key`, value) VALUES (?,?)', [$k, $v]);
$db->execute('INSERT INTO campaign_conversion_snapshots (campaign_id, snapshot_date, purchases, revenue, leads, spend) VALUES (?,?,2,200,0,10) ON DUPLICATE KEY UPDATE purchases=2', ['9001', $hoje]);
$p->tarefa('cron/push_notify_event.php'); $p->tarefa('cron/push_notify_event.php');
vale('celular lento: a mesma venda é avisada uma vez só (foram ' . count($p->pedidosExternos('/push/')) . ')', count($p->pedidosExternos('/push/')) === 1);

// ── a classe da conexão, sozinha: repetindo o comando que caiu dentro da transação, e devolvendo o erro, como no exemplo ──
unlink("{$p->pasta}/banco_derruba");   // daqui em diante só cai quando o teste manda
file_put_contents("{$p->pasta}/public_html/classe.php", <<<'PHP'
<?php
require __DIR__ . '/config/database.php'; $db = Database::getInstance(); $antes = $db->getConnection();
$tenta = function (string $sql) use ($db): string { try { $db->fetch($sql); return 'passou'; } catch (PDOException $e) { return 'erro'; } };
echo $tenta('SELECT 1 FROM tabela_que_nao_existe'), $db->getConnection() === $antes ? ' na mesma conexão; ' : ' em outra conexão; ';
// a queda ao executar aparece só na exceção: errorInfo() da conexão continua sem erro
$cai = new class(PF_PASTA . '/banco.sqlite') extends PfBanco {
    public function prepare($sql, $o = []) { throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'); }
    public function inTransaction(): bool { return true; }
};
$x = new ReflectionProperty('Database', 'pdo'); $x->setAccessible(true); $x->setValue($db, $cai);
echo $tenta('SELECT 1 AS viva'), ', depois ', $tenta('SELECT 1 AS viva'), '; ';
// no commit() é o contrário: a exceção vai para quem chamou, e à classe só resta o errorInfo()
$pdo = $db->getConnection(); $pdo->beginTransaction(); try { $pdo->commit(); echo 'COMMIT passou'; } catch (PDOException $e) { echo 'COMMIT caiu'; }
echo ', depois ', $tenta('SELECT 1 AS viva');
PHP);
foreach (['repete o comando' => 'passou', 'devolve o erro' => 'erro'] as $jeito => $quer) {
    if ($quer === 'erro') $p->bancoDevolveErro();
    $p->bancoCaiEm('/^COMMIT/'); $saida = $p->tarefa('classe.php');
    vale("classe que $jeito: erro comum não troca a conexão, e com ela a trava; depois de uma queda, a chamada seguinte passa ($saida)", $saida === "erro na mesma conexão; $quer, depois passou; COMMIT caiu, depois passou");
}

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
