<?php
// Campanhas do evento: vínculo sem perda, ações na Meta com registro no histórico e token da Meta. A Meta é simulada.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO ad_accounts (account_id, account_name, currency) VALUES ('act_1','Conta A','BRL'),('act_2','Conta B','BRL')");
$db->execute("INSERT INTO events (id, name, account_id, date_event, date_campaign_start) VALUES (1,'Festa Exemplo','act_1','2026-12-30','2026-12-01'),(2,'Outra','act_1','2026-12-30','2026-12-01')");
$db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (1,'act_1'),(1,'act_2')");
foreach ([[1, 'c1', 'Vendas'], [1, 'c2', 'Alcance'], [2, 'c9', 'De outro evento']] as $c) $db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name, objective, status, effective_status) VALUES (?,?,?,'OUTCOME_SALES','ACTIVE','ACTIVE')", $c);
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('token-ficticio-atual','2027-02-01 00:00:00')");
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$api = 'api/event_performance.php';
$ids = function ($ev = 1) use ($db) { return implode(',', array_column($db->fetchAll('SELECT campaign_id FROM event_campaigns WHERE event_id=? ORDER BY campaign_id', [$ev]), 'campaign_id')); };
$camp = function ($id, $nome) { return ['id' => $id, 'name' => $nome, 'objective' => 'OUTCOME_SALES', 'status' => 'ACTIVE']; };
$salva = function ($extra) use ($p, $api) { return $p->api('dona', $api, ['action' => 'save_event_campaigns', 'event_id' => 1] + $extra)['json']; };

// ── vínculo ──
$r = $salva([]);
vale('pedido sem a lista não apaga nada e avisa', empty($r['success']) && $ids() === 'c1,c2');
$r = $salva(['campaigns' => [$camp('c1', 'Vendas'), ['name' => 'sem id']]]);
vale('lista com item sem código não apaga nada', empty($r['success']) && $ids() === 'c1,c2');
$db->getConnection()->exec("CREATE TRIGGER falha BEFORE INSERT ON event_campaigns WHEN NEW.campaign_id = 'c4' BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");
$r = $salva(['campaigns' => [$camp('c3', 'Nova'), $camp('c4', 'Quebra')]]);
vale('falha no meio mantém as campanhas que estavam', empty($r['success']) && !empty($r['error']) && $ids() === 'c1,c2');
$db->getConnection()->exec('DROP TRIGGER falha');
$db->execute("UPDATE event_campaigns SET effective_status='PAUSED' WHERE campaign_id='c1'");
$r = $salva(['campaigns' => [$camp('c1', 'Vendas'), $camp('c3', 'Nova')]]);
vale('salva a troca: sai a desmarcada, entra a nova', ($r['success'] ?? false) === true && $ids() === 'c1,c3' && $ids(2) === 'c9');
vale('quem ficou mantém o status real já sincronizado', $db->fetch("SELECT effective_status e FROM event_campaigns WHERE campaign_id='c1'")['e'] === 'PAUSED');
$r = $salva(['campaigns' => []]);
vale('lista vazia de propósito desvincula todas', ($r['success'] ?? false) === true && $ids() === '');
$p->bancoCaiEm('/COMMIT/'); $r = $salva(['campaigns' => [$camp('c1', 'Vendas')]]);
vale('o banco caiu no meio: a tela recebe a resposta e manda conferir', ($r['success'] ?? null) === false && strpos($r['error'] ?? '', 'recarregue a página e confira as campanhas') !== false);
$p->bancoCaiEm('/COMMIT/'); $r = $p->api('dona', 'api/events.php', ['action' => 'update_event', 'id' => 1, 'name' => 'Festa Exemplo', 'date_event' => '2026-12-30', 'date_campaign_start' => '2026-12-01', 'account_ids' => ['act_1', 'act_2']])['json'];
vale('na troca de contas também', ($r['success'] ?? false) === true && strpos($r['aviso'] ?? '', 'recarregue a página e confira') !== false);
$salva(['campaigns' => [$camp('c1', 'Vendas'), $camp('c2', 'Alcance')]]);

// ── verba ──
$db->execute('UPDATE events SET budget = 200 WHERE id = 1');
$db->execute("INSERT INTO campaign_snapshots (campaign_id, account_id, snapshot_date, spend) VALUES ('c1','act_1',?,250)", [date('Y-m-d')]);
$r = $p->api('dona', $api, ['action' => 'get_performance', 'event_id' => 1])['json'];
vale('verba estourada aparece como é, sem parar em 100%', ($r['budget_pct'] ?? null) == 125 && ($r['budget_left'] ?? null) == -50);

// ── lista para escolher: mais de 200 campanhas e conta com erro ──
$pag = function ($de, $ate) use ($camp) { return array_map(function ($i) use ($camp) { return $camp("x$i", "Campanha $i"); }, range($de, $ate)); };
$p->externo([['act_1/campaigns.*after=2', 200, ['data' => $pag(201, 230)]],
    ['act_1/campaigns', 200, ['data' => $pag(1, 200), 'paging' => ['next' => $p->urlExterna . '/graph.facebook.com/v0.0/act_1/campaigns?after=2']]],
    ['act_2/campaigns', 400, ['error' => ['message' => 'conta sem permissão', 'code' => 200]]]]);
$r = $p->api('dona', $api, ['action' => 'list_account_campaigns', 'event_id' => 1])['json'];
vale('a lista traz todas as páginas (deu ' . count($r['campaigns'] ?? []) . ')', count($r['campaigns'] ?? []) === 230);
vale('a conta que falhou é avisada', count($r['erros'] ?? []) === 1);
$tela = $p->ver('dona', 'event.php?id=1')['corpo'];
vale('a tela mantém a vinculada que não veio na lista', strpos($tela, 'naLista[c.campaign_id]') !== false);

// ── pausar e mudar orçamento: valeu na Meta, mas o histórico falhou ──
$p->externo([['POST /graph.facebook.com/v0.0/c1 .*status=PAUSED', 200, ['success' => true]], ['POST /graph.facebook.com/v0.0/c2 .*status=PAUSED', 400, ['error' => ['message' => 'recusado', 'code' => 100]]],
    ['POST /graph.facebook.com/v0.0/c1 .*daily_budget=12050', 200, ['success' => true]]]);
$pausa = function ($itens) use ($p, $api) { return $p->api('dona', $api, ['action' => 'apply_campaign_actions', 'event_id' => 1, 'items' => array_map(function ($c) { return ['campaign_id' => $c, 'action' => 'pause', 'reason' => 'teste']; }, $itens)])['json']; };
$r = $pausa(['c1', 'c2', 'c9']);
vale('pausa: uma aplicada, uma recusada pela Meta e uma de outro evento', ($r['aplicadas'] ?? null) === 1 && ($r['total'] ?? null) === 3 && empty($r['aviso']));
vale('campanha de outro evento nem chega à Meta', !$p->pedidosExternos('/c9'));
vale('o histórico guarda a aplicada e a recusada', (int)$db->fetch("SELECT COUNT(*) n FROM campaign_actions WHERE campaign_id IN ('c1','c2')")['n'] === 2);
$orc = function () use ($p, $api) { return $p->api('dona', $api, ['action' => 'set_campaign_budget', 'event_id' => 1, 'campaign_id' => 'c1', 'new_budget' => 120.5, 'previous_budget' => 100])['json']; };
$r = $orc(); vale('orçamento aplicado sem aviso', ($r['success'] ?? false) === true && empty($r['aviso']));
$db->getConnection()->exec("CREATE TRIGGER falha BEFORE INSERT ON campaign_actions BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");
$r = $orc(); vale('orçamento: histórico falhou, a tela sabe que a Meta mudou', ($r['success'] ?? false) === true && !empty($r['aviso']));
$r = $pausa(['c1']); vale('pausa: histórico falhou, a tela sabe que a Meta mudou', ($r['aplicadas'] ?? null) === 1 && !empty($r['aviso']));
$r = $pausa(['c2']); vale('recusada pela Meta não ganha aviso de que valeu', ($r['aplicadas'] ?? null) === 0 && empty($r['aviso']));
$db->getConnection()->exec('DROP TRIGGER falha');
vale('a falha do histórico fica registrada', (int)$db->fetch("SELECT COUNT(*) n FROM app_errors WHERE message LIKE '%sem registro no histórico%'")['n'] >= 2);
vale('aumento acima de 3 vezes é barrado antes da Meta', !empty($p->api('dona', $api, ['action' => 'set_campaign_budget', 'event_id' => 1, 'campaign_id' => 'c1', 'new_budget' => 500, 'previous_budget' => 100])['json']['error']));

// ── token da Meta ──
$token = function () use ($db) { $t = $db->fetchAll('SELECT access_token, expires_at FROM meta_token'); return [count($t), $t[0]['access_token'] ?? '', $t[0]['expires_at'] ?? '']; };
$cola = function ($regras) use ($p) { $p->externo($regras); return $p->enviar('dona', 'settings.php', ['manual_token' => 'token-ficticio-novo'])['corpo']; };
$atual = $token();
$h = $cola([['oauth/access_token', 400, ['error' => ['message' => 'x', 'code' => 190]]], ['debug_token', 200, ['data' => ['is_valid' => false, 'error' => ['message' => 'expirado']]]]]);
vale('token recusado pela Meta não substitui o atual', $token() === $atual && strpos($h, 'recusou este token') !== false);
$h = $cola([['oauth/access_token', 500, 'fora do ar'], ['debug_token', 500, 'fora do ar']]);
vale('Meta sem resposta: o atual continua e a tela não afirma validade', $token() === $atual && strpos($h, 'sem data de expiração') === false && strpos($h, 'não respondeu') !== false);
$vence = time() + 50 * 86400;
$boas = [['oauth/access_token', 200, ['access_token' => 'token-ficticio-longo']], ['debug_token', 200, ['data' => ['is_valid' => true, 'expires_at' => $vence]]]];
$db->getConnection()->exec("CREATE TRIGGER falha BEFORE INSERT ON meta_token BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");
$cola($boas); vale('falha ao gravar não deixa o painel sem token', $token() === $atual);
$db->getConnection()->exec('DROP TRIGGER falha'); $p->erros();
$cola($boas); $t = $token();
vale('token válido entra no lugar do antigo, com a validade da Meta', $t[0] === 1 && $t[1] !== $atual[1] && $t[2] === date('Y-m-d H:i:s', $vence));
$atual = $token(); $p->externo($boas);
$p->ver('dona', 'settings.php?code=codigo-de-outra-pessoa&state=inventado');
vale('retorno de login da Meta que esta sessão não pediu é ignorado', $token() === $atual && !$p->pedidosExternos('code=codigo'));
preg_match('/state=([0-9a-f]{32})/', $p->ver('dona', 'settings.php')['corpo'], $m);
$p->externo(array_merge([['code=codigo-certo', 200, ['access_token' => 'token-ficticio-curto']]], $boas));
$volta = 'settings.php?code=codigo-certo&state=' . ($m[1] ?? ''); $r = $p->ver('dona', $volta);
vale('retorno do login pedido aqui é aceito', count($p->pedidosExternos('code=codigo-certo')) === 1 && $token()[0] === 1);
vale('e a página sai do endereço de retorno', $r['status'] === 303 && preg_match('/^Location: settings\.php\r?$/m', $r['cab']) === 1);
$h1 = $p->ver('dona', 'settings.php')['corpo']; $h2 = $p->ver('dona', 'settings.php')['corpo'];
vale('o aviso de salvo aparece uma vez, e atualizar não vira erro', strpos($h1, 'Token salvo com sucesso') !== false && strpos($h2, 'Token salvo') === false && strpos($h2, 'Erro ao obter token') === false);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
