<?php
// Todas as telas e leituras da API, por cargo: abrem sem erro do PHP e mostram nomes com aspas e sinais como texto.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$arvore = getenv('PAINEL_ARVORE') ?: dirname(__DIR__);
$p = new PainelFicticio($arvore); $db = $p->db;
$X = "Nome \"'></script><i data-furo>&";   // se aparecer como marcação fora de um <script>, a tela não tratou o texto
$d = function ($n) { return date('Y-m-d', strtotime("$n days")); };
$poe = function ($tabela, array $linha) use ($db) { $db->execute("INSERT INTO $tabela (`" . implode('`,`', array_keys($linha)) . '`) VALUES (' . implode(',', array_fill(0, count($linha), '?')) . ')', array_values($linha)); };
$poe('ad_accounts', ['account_id' => 'act_1', 'account_name' => $X, 'status' => 'ACTIVE', 'card_display' => $X, 'card_brand' => $X, 'card_last4' => '0000']);
$poe('ad_accounts', ['account_id' => 'act_2', 'account_name' => 'Conta Dólar', 'status' => 'ACTIVE', 'currency' => 'USD']);
$poe('events', ['id' => 1, 'name' => $X, 'description' => $X, 'date_event' => $d(10), 'date_campaign_start' => $d(-20), 'budget' => 5000, 'account_id' => 'act_1', 'created_by' => 1]);
foreach (['act_1', 'act_2'] as $c) $poe('event_accounts', ['event_id' => 1, 'account_id' => $c]);
$poe('event_campaigns', ['event_id' => 1, 'campaign_id' => 'c1', 'campaign_name' => $X, 'objective' => 'OUTCOME_SALES', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE']);
$poe('event_lots', ['event_id' => 1, 'name' => $X, 'lot_date' => $d(3), 'price' => 50, 'type' => 'lote', 'material_name' => $X]);
$poe('event_materials', ['event_id' => 1, 'name' => $X, 'link' => 'https://example.com/?a="\'>', 'due_date' => $d(2), 'status' => 'pendente', 'created_by' => 1]);
$poe('event_tasks', ['event_id' => 1, 'title' => $X, 'category' => 'criativo', 'notes' => $X, 'due_date' => $d(1), 'created_by' => 1]);
$poe('event_suggestions', ['event_id' => 1, 'content' => $X, 'created_by' => 1]);
$poe('event_daily_sales', ['event_id' => 1, 'sale_date' => $d(-1), 'total_sales' => 5, 'revenue' => 500, 'notes' => $X, 'created_by' => 1]);
$poe('event_audience', ['event_id' => 1, 'tipo' => 'region', 'valor' => $X, 'impressions' => 10, 'reach' => 8, 'clicks' => 1, 'spend' => 5]);
$poe('financial_categories', ['id' => 1, 'name' => $X, 'type' => 'expense', 'icon' => '💰']);
$poe('event_financial_entries', ['event_id' => 1, 'type' => 'expense', 'category_id' => 1, 'description' => $X, 'amount' => 10, 'entry_date' => $d(-1), 'created_by' => 1]);
foreach ([-3, -2, -1, 0] as $n) {
    $poe('campaign_snapshots', ['campaign_id' => 'c1', 'account_id' => 'act_1', 'snapshot_date' => $d($n), 'impressions' => 1000, 'clicks' => 50, 'spend' => 100, 'spend_original' => 100, 'purchases' => 3, 'leads' => 2, 'revenue' => 300, 'roas' => 3, 'currency' => 'BRL']);
    $poe('campaign_conversion_snapshots', ['campaign_id' => 'c1', 'account_id' => 'act_1', 'snapshot_date' => $d($n), 'campaign_name' => $X, 'purchases' => 3, 'leads' => 2, 'revenue' => 300, 'spend' => 100, 'checkout' => 5, 'add_to_cart' => 9]);
    $poe('conversion_snapshots', ['account_id' => 'act_1', 'snapshot_date' => $d($n), 'purchases' => 3, 'leads' => 2, 'revenue' => 300, 'spend' => 100]);
    $poe('spend_snapshots', ['account_id' => 'act_1', 'snapshot_date' => $d($n), 'spend' => 100, 'impressions' => 1000, 'clicks' => 50]);
    $poe('ad_creative_snapshots', ['ad_id' => 'a1', 'account_id' => 'act_1', 'snapshot_date' => $d($n), 'spend' => 100, 'revenue' => 300, 'purchases' => 3, 'impressions' => 1000]);
}
$poe('ad_creatives', ['account_id' => 'act_1', 'ad_id' => 'a1', 'campaign_id' => 'c1', 'ad_name' => $X, 'title' => $X, 'body' => $X, 'is_dynamic' => 1]);
$poe('ad_creative_assets', ['ad_id' => 'a1', 'account_id' => 'act_1', 'asset_id' => 'h1', 'asset_type' => 'image', 'asset_name' => $X, 'spend' => 10, 'date_start' => $d(-3), 'date_end' => $d(0)]);
$poe('campaign_actions', ['event_id' => 1, 'campaign_id' => 'c1', 'campaign_name' => $X, 'action' => 'pause', 'reason' => $X, 'result' => 'ok', 'created_by' => 1]);
$poe('transactions', ['account_id' => 'act_1', 'transaction_id' => 'T1', 'amount' => 112, 'transaction_date' => $d(-1) . ' 10:00:00', 'status' => 'completed', 'description' => $X, 'card_display' => $X]);
$poe('paid_transactions', ['transaction_id' => 'T1', 'account_name' => $X, 'billing_account' => $X, 'paid_at' => $d(-1), 'status' => 'Pago', 'payment_method' => $X, 'reference' => $X, 'total' => 112, 'subtotal' => 100, 'taxes' => 12]);
$poe('paid_transaction_items', ['transaction_id' => 'T1', 'campaign_name' => $X, 'value' => 100, 'event_id' => 1, 'match_source' => 'manual']);
$poe('refunds', ['event_id' => 1, 'amount' => 10, 'refund_date' => $d(-1), 'method' => $X, 'notes' => $X, 'receipt_url' => 'https://example.com/?a="\'>', 'created_by' => 1]);
$poe('report_tokens', ['event_id' => 1, 'token' => str_repeat('a', 32), 'label' => $X, 'active' => 1, 'created_by' => 1]);
$poe('studio_media', ['user_id' => 1, 'title' => $X, 'original_name' => $X, 'stored_path' => 'x.mp4', 'mime_type' => 'video/mp4', 'file_size' => 10, 'category' => 'geral']);
$poe('companies', ['id' => 1, 'name' => $X, 'icon' => '🏢', 'created_by' => 1]); $poe('company_accounts', ['company_id' => 1, 'account_id' => 'act_1', 'platform' => 'meta']);
$poe('local_clients', ['id' => 1, 'name' => $X, 'segment' => $X, 'icon' => '🏪', 'created_by' => 1]); $poe('local_client_accounts', ['client_id' => 1, 'account_id' => 'act_1']);
$poe('sync_log', ['sync_type' => 'spend', 'status' => 'error', 'message' => $X]); $poe('cron_log', ['ran_at' => date('Y-m-d H:i:s'), 'status' => 'error', 'notes' => $X]);
$poe('tiktok_accounts', ['account_id' => 'tt1', 'name' => $X]); $poe('app_errors', ['level' => 'error', 'message' => $X, 'context' => $X, 'script' => $X]);
$poe('meta_token', ['access_token' => 'token-ficticio', 'expires_at' => $d(40) . ' 00:00:00', 'updated_at' => date('Y-m-d H:i:s')]);
$poe('projection_cache', ['event_id' => 1, 'payload' => '{}']);

$cargos = ['dona' => 'admin', 'gerente' => 'chefe', 'contas' => 'financeiro', 'midia' => 'marketing', 'pessoa' => 'user'];
foreach ($cargos as $nome => $papel) $p->pessoa($nome, $papel, [1], ['act_1']);
$poe('users', ['username' => $X, 'password' => '-', 'role' => 'user']);
$poe('notifications', ['user_id' => 1, 'title' => $X, 'message' => $X, 'link' => 'event.php?id=1']);
$poe('access_log', ['user_id' => 1, 'username' => $X, 'event' => 'login_falhou', 'page' => $X, 'ip' => '127.0.0.1', 'user_agent' => $X]);

$telas = array_map('basename', glob("$arvore/*.php")); $telas = array_values(array_diff($telas, ['logout.php', 'login.php', 'refund_receipt.php', 'event.php', 'cliente.php', 'relatorio_local.php', 'report.php']));
$telas = array_merge($telas, ['admin/users.php', 'admin/companies.php', 'event.php?id=1', 'cliente.php?id=1', 'relatorio_local.php?id=1', 'accounts.php?conta=act_1', 'refunds.php?event=1', 'transactions.php?account_id=act_1']);
// ações de leitura das APIs, tiradas do próprio código
$leituras = [];
foreach (['event_performance' => 'event_id=1', 'event_financial' => 'event_id=1', 'events' => 'id=1&event_id=1', 'creatives' => 'event_id=1&account_id=act_1&ad_id=a1', 'companies' => 'id=1', 'tokens' => 'event_id=1'] as $api => $q) {
    preg_match_all("/(?:\\\$action\s*===?\s*|case\s+)'([a-z_]+)'/", file_get_contents("$arvore/api/$api.php"), $m);
    foreach (array_unique($m[1]) as $a) if (preg_match('/^(get|list|load|overview|summary|daily|funnel|projection|history|campaigns|audience|assets|unread|check|status)/', $a)) $leituras[] = "api/$api.php?action=$a&$q";
}
$semCodigo = function ($h) { return preg_replace('#<(script|style)\b.*?</\1>#is', '', $h); };
$porCargo = [];
foreach ($cargos as $nome => $papel) {
    $p->entrar($nome); $ruins = []; $furos = []; $abriu = 0;
    foreach ($telas as $t) {
        $r = $p->ver($nome, $t); $e = $p->erros();
        if ($e || !in_array($r['status'], [200, 302, 403, 404], true)) $ruins[] = "$t ({$r['status']}) " . ($e ? preg_replace('/^\[[^\]]+\] /', '', str_replace($p->pasta, '', $e[0])) : '');
        if ($r['status'] === 200) { $abriu++; if (strpos($semCodigo($r['corpo']), '<i data-furo>') !== false) $furos[] = $t; }
    }
    foreach ($leituras as $l) {
        $r = $p->ver($nome, $l); $e = $p->erros();
        if ($e || $r['status'] >= 500 || ($r['status'] === 200 && $r['json'] === null)) $ruins[] = "$l ({$r['status']}) " . ($e ? preg_replace('/^\[[^\]]+\] /', '', str_replace($p->pasta, '', $e[0])) : '');
    }
    $porCargo[$papel] = $abriu;
    vale("$papel: telas e leituras sem erro — " . mb_substr(implode(' | ', $ruins), 0, 700), !$ruins);
    vale("$papel: nomes com sinais aparecem como texto — " . implode(', ', $furos), !$furos);
}
vale('o admin abre todas as telas (' . $porCargo['admin'] . ' de ' . count($telas) . ')', $porCargo['admin'] >= count($telas) - 3);
vale('nenhum cargo abre mais telas que o admin', max($porCargo) === $porCargo['admin']);
vale('as leituras foram achadas no código (' . count($leituras) . ')', count($leituras) >= 25);
$r = $p->ver('visita', 'report.php?token=' . str_repeat('a', 32)); $e = $p->erros();
vale('link do cliente abre sem login e sem erro ' . implode(' ', array_slice($e, 0, 1)), $r['status'] === 200 && !$e && strpos($semCodigo($r['corpo']), '<i data-furo>') === false);
foreach (['', '?token=', '?token=errado', '?token[]=x'] as $q) { $r = $p->ver('visita', "report.php$q"); $e = $p->erros(); vale("link do cliente com endereço \"$q\" não quebra", in_array($r['status'], [200, 302, 403, 404], true) && !$e); }
preg_match('/name="_csrf" value="([^"]+)"/', $p->ver('visita', 'login.php')['corpo'], $m);
$r = $p->enviar('visita', 'login.php', ['_csrf' => $m[1] ?? '', 'username[]' => 'x', 'password[]' => 'x']); $e = $p->erros(); vale('login com campo malformado não quebra', $r['status'] === 200 && !$e);
$r = $p->api('dona', 'api/push_subscribe.php', ['action' => 'subscribe', 'endpoint' => 'http://127.0.0.1/x', 'keys' => ['p256dh' => 'x', 'auth' => 'x']]);
vale('aparelho só é aceito com endereço https, e a api não libera outros sites', !empty($r['json']['error']) && stripos($r['cab'], 'Access-Control-Allow-Origin') === false && (int)$db->fetch('SELECT COUNT(*) n FROM push_subscriptions')['n'] === 0);
// dois arquivos com a mesma função derrubam a tela que carregar os dois
$donos = [];
foreach (glob($arvore . '/includes/*.php') as $f) if (preg_match_all('/^function\s+&?(\w+)/m', file_get_contents($f), $m)) foreach ($m[1] as $nome) $donos[$nome][] = basename($f);
$repetidas = array_filter($donos, function ($a) { return count($a) > 1; });
vale('cada função de includes/ tem um nome só ' . ($repetidas ? json_encode($repetidas) : ''), count($donos) > 100 && !$repetidas);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
