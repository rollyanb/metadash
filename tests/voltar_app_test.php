<?php
// "Voltar" no app instalado do iPhone, nas páginas de verdade: o do Vendas do dia, o que cada endereço responde (página ou arquivo),
// o link do cliente e o .html baixado sem botão novo, e nenhum código abrindo outra aba por fora de mdAbrir().
// Painel e dados fictícios, sem rede. Só CLI. A camada em si é testada em voltar_app_test.js.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/painel_ficticio.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
$arvore = getenv('PAINEL_ARVORE') ?: dirname(__DIR__);
$p = new PainelFicticio($arvore); $db = $p->db; $pdo = $db->getConnection();
$d = function ($n) { return date('Y-m-d', strtotime("$n days")); };
$poe = function ($tabela, array $l) use ($db) { $db->execute("INSERT INTO $tabela (`" . implode('`,`', array_keys($l)) . '`) VALUES (' . implode(',', array_fill(0, count($l), '?')) . ')', array_values($l)); };

$poe('ad_accounts', ['account_id' => 'act_11111', 'account_name' => 'Conta Exemplo', 'status' => 'ACTIVE', 'card_last4' => '0000']);
$poe('events', ['id' => 1, 'name' => 'Festival Exemplo', 'date_event' => $d(20), 'date_campaign_start' => $d(-4), 'account_id' => 'act_11111', 'created_by' => 1]);
$poe('event_accounts', ['event_id' => 1, 'account_id' => 'act_11111']);
$poe('event_campaigns', ['event_id' => 1, 'campaign_id' => 'c1', 'campaign_name' => 'Vendas Lote 1', 'objective' => 'OUTCOME_SALES', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE']);
foreach ([-3, -2, -1, 0] as $n) {
    $poe('campaign_snapshots', ['campaign_id' => 'c1', 'account_id' => 'act_11111', 'snapshot_date' => $d($n), 'impressions' => 900, 'clicks' => 20, 'spend' => 100, 'spend_original' => 100, 'purchases' => 3, 'revenue' => 270, 'currency' => 'BRL']);
    $poe('campaign_conversion_snapshots', ['campaign_id' => 'c1', 'account_id' => 'act_11111', 'snapshot_date' => $d($n), 'campaign_name' => 'Vendas Lote 1', 'purchases' => 3, 'revenue' => 270, 'spend' => 100]);
    $poe('conversion_snapshots', ['account_id' => 'act_11111', 'snapshot_date' => $d($n), 'purchases' => 3, 'revenue' => 270, 'spend' => 100]);
    $poe('spend_snapshots', ['account_id' => 'act_11111', 'snapshot_date' => $d($n), 'spend' => 100, 'impressions' => 900, 'clicks' => 20]);
}
$poe('transactions', ['account_id' => 'act_11111', 'transaction_id' => 'T1', 'amount' => 112, 'transaction_date' => $d(-1) . ' 10:00:00', 'status' => 'completed']);
$poe('report_tokens', ['event_id' => 1, 'token' => str_repeat('a', 32), 'label' => 'Cliente', 'active' => 1, 'created_by' => 1]);
$poe('report_tokens', ['account_id' => 'act_11111', 'token' => str_repeat('b', 32), 'label' => 'Conta', 'active' => 1, 'created_by' => 1]);
mkdir($p->pasta . '/refund_receipts'); imagepng(imagecreatetruecolor(4, 4), $p->pasta . '/refund_receipts/r.png'); file_put_contents($p->pasta . '/refund_receipts/r.pdf', '%PDF-ficticio');
foreach (['r.png', 'r.pdf'] as $f) $poe('refunds', ['event_id' => 1, 'amount' => 10, 'refund_date' => $d(-1), 'method' => 'PIX', 'receipt_file' => $f, 'created_by' => 1]);
// o relatório mensal tem tabelas próprias, que o painel fictício não cria
$poe('local_clients', ['id' => 1, 'name' => 'Loja Exemplo', 'segment' => 'Loja', 'created_by' => 1]); $poe('local_client_accounts', ['client_id' => 1, 'account_id' => 'act_11111']);
foreach (['local_report_notes (client_id INT, month TEXT, fizemos TEXT, proximo TEXT, precisamos TEXT, vendas INT)', 'local_report_config (client_id INT, report_email TEXT, report_auto INT)', 'local_report_queue (id INTEGER PRIMARY KEY, client_id INT, kind TEXT)',
    'local_ads (account_id, ad_id, name, piece_key, piece_approx, media, destination, conv_goal, thumb_url, created_date)', 'local_month_reach (account_id, month, reach, synced_at)',
    'local_ad_daily (account_id, ad_id, snapshot_date, spend, impressions, conversations, first_replies, interactions, ig_follows, video_p25, video_p100, fx_ok)'] as $t) $pdo->exec("CREATE TABLE $t");
$pdo->exec("INSERT INTO local_ads VALUES ('act_11111','1','Pão','p1',0,'video','whatsapp',1,NULL,'" . $d(-50) . "')");
for ($n = -45; $n < 0; $n++) $pdo->exec("INSERT INTO local_ad_daily VALUES ('act_11111','1','" . $d($n) . "',20,1000,4,3,30,5,60,20,1)");
$p->pessoa('dona', 'admin'); $p->entrar('dona');

// ── Vendas do dia ──
$botao = '<a class="voltar" href="index.php" aria-label="Voltar ao painel">‹ Voltar</a>';
foreach (['vendas-do-dia.php', 'vendas-do-dia.php?d=' . $d(-1) . '&e=1', 'vendas-do-dia.php?c=11111'] as $u) {
    $r = $p->ver('dona', $u); $c = $r['corpo'];
    vale("$u: Voltar é a primeira coisa da faixa azul e leva ao painel", $r['status'] === 200 && strpos($c, '<header class="hero"><div class="marca">' . $botao) !== false);
    vale("$u: um Voltar só, sem depender do histórico", preg_match_all('/Voltar</', $c) === 1 && !preg_match('/history\.(back|go)/', $c));
}
preg_match('/\.hero \.voltar\{([^}]*)\}/', $c, $m); preg_match('/min-height:(\d+)px/', $m[1] ?? '', $altura);
vale('Vendas do dia: área de toque de 44 px ou mais', (int)($altura[1] ?? 0) >= 44 && strpos($m[1], 'display:flex') !== false);
vale('Vendas do dia: no iPhone, e só nele, o campo da data obedece à largura', preg_match('/@supports\(-webkit-touch-callout:none\)\{\.dias input\{-webkit-appearance:none;appearance:none\}\}/', $c) === 1 && preg_match_all('/\.dias input[^{}]*\{[^}]*appearance/', $c) === 1);
vale('Vendas do dia: a página fica na área segura do iPhone', preg_match('/<meta name="viewport"[^>]*>/', $c, $m) && strpos($m[0], 'viewport-fit') === false);

// ── cada endereço que abre por cima do painel: a camada tem de saber se vem página ou arquivo ──
$pwa = file_get_contents("$arvore/includes/pwa.php");
$regra = preg_match('~function ehArquivo\(url\) \{ return (/.+/)\.test\(url\); \}~', $pwa, $m) ? $m[1] : '/(?!)/';
/** Links da página que abrem em outra aba ($todos: os demais também), da mesma origem, com o endereço completo. */
$links = function (string $html, string $pagina, bool $todos = false) use ($p) {
    preg_match_all('/<a\b[^>]*>/', $html, $m); $l = [];
    foreach ($m[0] as $a) if (($todos || strpos($a, 'target="_blank"') !== false) && preg_match('/href="([^"#]+)"/', $a, $h)) {
        $u = str_replace($p->url . '/', '', html_entity_decode($h[1], ENT_QUOTES, 'UTF-8'));
        if (!preg_match('/^(\w+:|\/\/)/', $u)) $l[] = $u[0] === '?' ? strtok($pagina, '?') . $u : $u;
    }
    return $l;
};
// os que a tela monta por script, e depois os que estão na página
$fila = ['api/generate_report.php?event_id=1&type=parcial&format=pdf', 'api/generate_report.php?event_id=1&type=parcial&format=html&date_start=' . $d(-3) . '&date_end=' . $d(0), 'api/generate_financial_report.php?event_id=1&format=pdf', 'api/generate_financial_report.php?event_id=1&format=html',
    'transactions.php?account_id=act_11111&view=relatorio&formato=pdf', 'transactions.php?account_id=act_11111&view=relatorio&obs=format%3Dpdf'];
foreach (['clientes.php', 'cliente.php?id=1', 'relatorio_local.php?id=1', 'refunds.php?event=1', 'report_tokens.php'] as $t) {
    $l = $links($p->ver('dona', $t)['corpo'], $t); vale("$t: tem o que abrir", $l); $fila = array_merge($fila, $l);
}
$visto = []; $tipos = []; $paginas = [];
while ($fila) {
    $u = array_shift($fila); if (isset($visto[$u])) continue; $visto[$u] = true;
    $r = $p->ver('dona', $u); preg_match('/^Content-Type: *([^;\r\n]+)/mi', $r['cab'], $m); $tipo = strtolower($m[1] ?? '');
    $baixa = (bool)preg_match('/^Content-Disposition: *attachment/mi', $r['cab']); $arquivo = $tipo !== 'text/html' || $baixa;
    vale("$u: " . ($arquivo ? 'arquivo' : 'página') . ', como a camada espera', $r['status'] === 200 && (bool)preg_match($regra, $u) === $arquivo && (bool)preg_match($regra, "$p->url/$u") === $arquivo);
    if ($arquivo) vale("$u: o arquivo tem nome para enviar", (bool)preg_match('/^Content-Disposition:.*filename="[^"]+\.(pdf|html|png)"/mi', $r['cab']));
    $tipos[$tipo . ($baixa ? ' baixado' : '')] = true;
    if ($tipo !== 'text/html') continue;
    $paginas[$u] = $r['corpo'];
    if (!$baixa) $fila = array_merge($fila, $links($r['corpo'], $u, true));   // o que se toca dentro da moldura
}
ksort($tipos); vale('conferidos: página, .html baixado, PDF e imagem (' . implode(', ', array_keys($tipos)) . ')', array_keys($tipos) === ['application/pdf', 'image/png', 'text/html', 'text/html baixado']);
$tem = function ($de) use ($visto) { return (bool)array_filter(array_keys($visto), function ($u) use ($de) { return (bool)preg_match($de, $u); }); };
vale('conferidos: Baixar PDF e outro período dos dois links do cliente', $tem('/^report\.php\?token=a+&.*format=pdf/') && $tem('/^report\.php\?token=b+&.*format=pdf/') && $tem('/^report\.php\?token=a+&period=7$/') && $tem('/^report\.php\?token=b+&period=7$/'));

// ── link do cliente, relatório em tela e .html baixado: nada novo na página ──
foreach ($paginas as $u => $html) vale("$u: sem Voltar e sem o script do app", !preg_match('/Voltar|md-camada|mdAbrir|class="volta/u', $html));
// a camada reconhece o login e as telas do painel por esta marca; relatório e aviso não podem ter
vale('só o painel e o login têm a marca de tela do painel', strpos($p->ver('dona', 'event.php?id=1')['corpo'], '<meta name="csrf-token"') !== false && strpos($p->ver('visita', 'login.php')['corpo'], '<meta name="csrf-token"') !== false && !preg_grep('/csrf-token/', $paginas));
$r = $p->ver('dona', 'api/generate_report.php?event_id=1&type=final&format=pdf');
vale('relatório final fora de hora: responde uma página, com volta para o evento', $r['status'] < 500 && stripos($r['cab'], 'Content-Type: text/html') !== false && strpos($r['corpo'], 'event.php?id=1') !== false && strpos($r['corpo'], 'csrf-token') === false);
vale('nenhum erro do PHP', !$p->erros());
$pdo->exec('DROP TABLE event_campaigns'); $r = $p->ver('dona', 'vendas-do-dia.php');
vale('Vendas do dia com o banco fora do ar: diz que não carregou e tem volta', $r['status'] === 500 && strpos($r['corpo'], 'Não foi possível carregar as vendas') !== false && strpos($r['corpo'], '<a href="index.php">Voltar ao painel</a>') !== false);

// ── a barra da camada ──
/** O que o CSS da camada manda para este elemento, juntando as regras em que ele aparece. */
$css = function (string $de) use ($pwa) { preg_match_all('/^(\.md-camada\b[^{]*)\{([^}]*)\}/m', $pwa, $m, PREG_SET_ORDER); $r = ''; foreach ($m as $l) if (in_array($de, array_map('trim', explode(',', $l[1])), true)) $r .= $l[2]; return $r; };
vale('camada: tela cheia, dentro da área segura, sem contorno', preg_match('/position: fixed; inset: 0;.*outline: none;/s', $css('.md-camada')) && substr_count($css('.md-camada'), 'env(safe-area-inset-') === 4);
foreach (['volta', 'envia'] as $b) { preg_match_all('/height: (\d+)px/', $css(".md-camada .$b"), $altura); vale("camada: .$b com 44 px ou mais, na mesma letra e cor", (int)end($altura[1]) >= 44 && strpos($css(".md-camada .$b"), 'color: var(--accent2); font: inherit; font-size: 17px; font-weight: 600;') !== false); }
vale('camada: Voltar e Enviar numa linha só, e o recado entre eles pode quebrar', strpos($css('.md-camada .barra'), 'display: flex') !== false && strpos($css('.md-camada .recado'), 'flex: 1; min-width: 0;') !== false && strpos($css('.md-camada .recado'), 'nowrap') === false);
foreach (['iframe', 'embed'] as $b) vale("camada: <$b> ocupa o corpo todo", strpos($css(".md-camada $b"), 'display: block; width: 100%; height: 100%;') !== false && strpos($css('.md-camada .corpo'), 'flex: 1; min-height: 0;') !== false);
vale('camada: o PDF muda de tamanho na hora, mesmo com "Reduzir movimento"', strpos($css('.md-camada embed'), 'transition: none;') !== false);
vale('camada: o que está escondido não aparece', strpos($css('.md-camada [hidden]'), 'display: none') !== false && strpos($css('.md-camada .envia'), 'display:') === false && strrpos($pwa, '.md-camada [hidden]') > strrpos($pwa, '.md-camada .aviso {'));

// ── nada abre outra aba por fora ──
/** O que, neste código, abriria por cima do app sem o "Voltar". $temScript: a tela carrega includes/pwa.php, que cuida dos links. */
function porFora(string $codigo, bool $temScript): array {
    $l = [];
    if (preg_match_all('/\b(?:window|top|parent|self|globalThis)\s*\.\s*open\s*\(|(?<![\w.$>])open\s*\(\s*["\'`]/', $codigo, $m)) $l = $m[0];
    if (preg_match_all('/<(?!a\b)\w+\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\starget\s*=|\.target\s*=(?!=)|setAttribute\(\s*["\']target["\']/', $codigo, $m)) $l = array_merge($l, $m[0]);   // só link comum passa pelo script
    if (preg_match_all('/<a\b(?:[^>"]|"[^"]*")*?\btarget\s*=\s*\\\\?["\']?(\w*)/', $codigo, $m, PREG_SET_ORDER)) foreach ($m as $a)
        if ($a[1] !== '_blank' || (!$temScript && !preg_match('/href=\\\\?["\']https?:\/\//', $a[0]))) $l[] = $a[0];   // link escrito para outro site fica como está
    if (!$temScript && preg_match_all('/\bmd(?:Abrir|NoApp)\s*\(/', $codigo, $m)) $l = array_merge($l, $m[0]);
    return $l;
}
foreach (['window.open(u)', "open('x.php')", '<form target="_blank">', "a.target = '_blank'", '<a target="nova" href="x">', "a.setAttribute('target', '_blank')"] as $c) vale("a varredura acusa: $c", porFora($c, true));
vale('a varredura acusa link em outra aba e mdAbrir numa tela sem o script', porFora('<a class="b" href="x.php" target="_blank">', false) && porFora('mdAbrir(u)', false));
vale('a varredura aceita o que já passa pelo script, e link para outro site', !porFora('<a href="x.php?a=<?= $a ?>" target="_blank">', true) && !porFora('<a href="https://exemplo.test" target="_blank">', false) && !porFora('fopen("x"); $z->open("y"); if (a.target === "_blank") modal.open();', false));

// quem pode, e quantas vezes: a própria função, só fora do app, e a aba que espera gravar o percentual
$podem = ['includes/pwa.php' => 1, 'event.php' => 1, 'includes/event_report_html.php' => 1];   // o último só aparece dentro da moldura, que também tem o script
$arquivos = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($arvore, FilesystemIterator::SKIP_DOTS), function ($f) use ($arvore) {
    return !in_array(substr($f->getPathname(), strlen($arvore) + 1), ['tests', 'lib', 'config', '.git'], true); }));
$achados = []; $lidos = 0;
foreach ($arquivos as $f) if (preg_match('/\.(php|js|html)$/', $f->getFilename())) {
    $s = file_get_contents($f->getPathname()); $nome = substr($f->getPathname(), strlen($arvore) + 1); $lidos++;
    if ($a = porFora($s, $nome === 'includes/pwa.php' || strpos($s, 'echoThemeAssets(') !== false)) $achados[$nome] = $a;
}
$fora = array_filter($achados, function ($a, $nome) use ($podem) { return count($a) !== ($podem[$nome] ?? 0); }, ARRAY_FILTER_USE_BOTH);
vale("$lidos arquivos: nada abre outra aba por fora de mdAbrir(): " . json_encode($fora, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $lidos > 60 && !$fora && count($achados) === count($podem));

$p->fechar();
echo "$ok passou, $falhou falhou\n"; exit($falhou ? 1 : 0);
