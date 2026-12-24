<?php
// Quem vê e quem grava o quê, pelo caminho real (login, tela e API) no painel fictício.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;

$db->execute("INSERT INTO ad_accounts (account_id, account_name) VALUES ('act_1','Conta A'),('act_2','Conta B')");
foreach ([1 => 'Festa liberada', 2 => 'Festa fechada'] as $id => $nome) {
    $db->execute("INSERT INTO events (id, name, date_event, date_campaign_start, budget, account_id, created_by) VALUES (?,?,?,?,1000,?,99)", [$id, $nome, date('Y-m-d', time() + 864000), date('Y-m-d', time() - 864000), "act_$id"]);
    $db->execute("INSERT INTO event_accounts (event_id, account_id) VALUES (?,?)", [$id, "act_$id"]);
    $db->execute("INSERT INTO projection_cache (event_id, payload) VALUES (?,?)", [$id, json_encode(['success' => true, 'moedas' => ['BRL'], 'spent_all' => 70000 + $id])]);
    $db->execute("INSERT INTO event_financial_entries (id, event_id, type, category_id, description, amount, entry_date) VALUES (?,?,'despesa',1,'Som',100,'2026-12-01')", [$id, $id]);
    $db->execute("INSERT INTO paid_transactions (transaction_id, paid_at, status, total, subtotal, taxes) VALUES (?, '2026-12-05 10:00:00', 'Pago', 112, 100, 12)", ["T$id"]);
    $db->execute("INSERT INTO paid_transaction_items (id, transaction_id, campaign_name, value, event_id, match_source) VALUES (?,?,'Vendas',100,?,'manual')", [$id, "T$id", $id]);
}
$db->execute("INSERT INTO financial_categories (id, name, type, is_default) VALUES (1,'Estrutura','despesa',1)");
$fin = $p->pessoa('fina', 'financeiro', [1], ['act_1']);
$p->pessoa('bruno', 'chefe', [], ['act_1']); $p->pessoa('dona', 'admin'); $p->pessoa('maria', 'marketing', [1], ['act_1']); $p->pessoa('ulisses', 'user', [1], ['act_1']);
foreach (['fina', 'bruno', 'dona', 'maria', 'ulisses'] as $q) vale("$q entra no painel", $p->entrar($q)['status'] === 302 && $p->ver($q, 'index.php')['status'] === 200);
$qtd = function ($sql, $a = []) use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM $sql", $a)['n']; };

// ── financeiro do evento ──
$api = 'api/event_financial.php';
foreach (['get_financial_summary', 'get_refund_summary'] as $a) {
    vale("$a: evento liberado abre", ($p->api('fina', $api, ['action' => $a, 'event_id' => 1])['json']['success'] ?? false) === true);
    vale("$a: evento de outra pessoa é negado", $p->api('fina', $api, ['action' => $a, 'event_id' => 2])['status'] === 403);
    vale("$a: chefe continua vendo todos", ($p->api('bruno', $api, ['action' => $a, 'event_id' => 2])['json']['success'] ?? false) === true);
}
$novo = ['action' => 'save_entry', 'type' => 'despesa', 'category_id' => 1, 'description' => 'Palco', 'amount' => 50, 'entry_date' => '2026-12-02'];
vale('lançar em evento fechado é negado e nada fica gravado', $p->api('fina', $api, $novo + ['event_id' => 2])['status'] === 403 && $qtd('event_financial_entries WHERE event_id=2') === 1);
vale('lançar em evento liberado grava', ($p->api('fina', $api, $novo + ['event_id' => 1])['json']['success'] ?? false) === true && $qtd('event_financial_entries WHERE event_id=1') === 2);
vale('apagar lançamento de evento fechado é negado', $p->api('fina', $api, ['action' => 'delete_entry', 'id' => 2])['status'] === 403 && $qtd('event_financial_entries WHERE id=2') === 1);
vale('relatório financeiro: evento fechado é negado, liberado abre', $p->ver('fina', 'api/generate_financial_report.php?event_id=2&format=html')['status'] === 403
    && $p->ver('fina', 'api/generate_financial_report.php?event_id=1&format=html')['status'] === 200);

// relatório que não tem o que mostrar: aviso com saída, no visual da página de endereço não encontrado
foreach ([['ulisses', 'generate_report.php?event_id=2', 404, 'Evento não encontrado', '/events.php'], ['dona', 'generate_report.php?event_id=999', 404, 'Evento não encontrado', '/events.php'],
          ['dona', 'generate_report.php', 404, 'Evento não encontrado', '/events.php'], ['dona', 'generate_financial_report.php?event_id=999', 404, 'Evento não encontrado', '/events.php'],
          ['dona', 'generate_report.php?event_id=1&type=final', 200, 'Relatório final ainda não disponível', '/event.php?id=1']] as [$q, $end, $st, $titulo, $volta]) {
    $r = $p->ver($q, "api/$end");
    vale("$end ($q): aviso com saída", $r['status'] === $st && strpos($r['corpo'], "<h1>$titulo</h1>") !== false && strpos($r['corpo'], "<title>$titulo · MetaDash</title>") !== false && strpos($r['corpo'], 'href="' . $volta . '"') !== false && strpos($r['corpo'], 'Página não encontrada') === false && strpos($r['corpo'], 'Festa fechada') === false);
}

// ── projeções e lista de eventos ──
$r = $p->api('ulisses', 'api/events.php', ['action' => 'list_projections'])['corpo'];
vale('projeções: só as dos eventos liberados', strpos($r, '70001') !== false && strpos($r, '70002') === false);
$r = $p->api('dona', 'api/events.php', ['action' => 'list_projections'])['corpo'];
vale('projeções: admin vê todas', strpos($r, '70001') !== false && strpos($r, '70002') !== false);
$r = $p->api('ulisses', 'api/events.php', ['action' => 'list_events'])['corpo'];
vale('lista de eventos: só os liberados', strpos($r, 'Festa liberada') !== false && strpos($r, 'Festa fechada') === false);

// ── conferência do extrato ──
foreach (['maria', 'ulisses'] as $q) vale("extrato: $q não consulta cobranças", $p->enviar($q, 'api/match_transactions.php', ['raw_list' => '05/12 FACEBK 112,00'])['status'] === 403);
foreach (['fina', 'bruno', 'dona'] as $q) vale("extrato: $q consulta", ($p->enviar($q, 'api/match_transactions.php', ['raw_list' => '05/12 FACEBK 112,00'])['json']['success'] ?? false) === true);

// ── reembolso: "não reembolsável" e comprovante ──
$p->esquecerToken('fina'); $p->ver('fina', 'refunds.php');
$p->enviar('fina', 'refunds.php', ['toggle_exempt' => 2]); $p->enviar('fina', 'refunds.php', ['toggle_exempt' => 1]);
vale('"não reembolsável" só muda cobrança de evento liberado', $qtd('paid_transaction_items WHERE id=2 AND refund_exempt=0') === 1 && $qtd('paid_transaction_items WHERE id=1 AND refund_exempt=1') === 1);
mkdir($p->pasta . '/refund_receipts'); file_put_contents($p->pasta . '/refund_receipts/r.pdf', '%PDF-ficticio');
foreach ([[1, 1, 99], [2, 2, 99], [3, null, 99], [4, null, $fin]] as [$id, $evento, $autor]) $db->execute("INSERT INTO refunds (id, event_id, amount, refund_date, receipt_file, created_by) VALUES (?,?,10,'2026-12-05','r.pdf',?)", [$id, $evento, $autor]);
$st = function ($quem, $id) use ($p) { return $p->ver($quem, "refund_receipt.php?id=$id")['status']; };
vale('comprovante: evento liberado abre, fechado não', $st('fina', 1) === 200 && $st('fina', 2) === 403);
vale('comprovante sem evento: só quem lançou ou o admin', $st('fina', 3) === 403 && $st('fina', 4) === 200 && $st('dona', 3) === 200);
vale('comprovante: marketing não abre', $st('maria', 1) === 403);

// ── gravar só por POST ──
preg_match('/\$acoesDeEscrita = \[(.*?)\];/s', file_get_contents(__DIR__ . '/../api/event_performance.php'), $m);
preg_match_all("/'(\w+)'/", $m[1] ?? '', $m); $acoes = $m[1];
$abertas = array_filter($acoes, function ($a) use ($p) { return $p->ver('dona', "api/event_performance.php?action=$a&event_id=1&budget=1&id=1")['status'] !== 405; });
vale('ação que grava recusa abrir por link: ' . implode(', ', $abertas), $acoes && !$abertas);
vale('por link nada mudou', (float)$db->fetch('SELECT budget FROM events WHERE id=1')['budget'] === 1000.0);
vale('pela tela a mesma ação grava', ($p->api('dona', 'api/event_performance.php', ['action' => 'update_budget', 'event_id' => 1, 'budget' => '2.500,50'])['json']['success'] ?? false) === true && (float)$db->fetch('SELECT budget FROM events WHERE id=1')['budget'] === 2500.5);

// ── sem login e com pedido de outro site ──
vale('API sem login não devolve dados', strpos($p->api('ninguem', $api, ['action' => 'get_financial_summary', 'event_id' => 1])['corpo'], 'success":true') === false);
$r = $p->enviar('dona', 'nova-demanda.php', ['_csrf' => 'errado', 'event_id' => 1, 'title' => 'Forjada']);
vale('formulário com chave errada é recusado', $r['status'] === 403 && $qtd("event_tasks WHERE title='Forjada'") === 0);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
