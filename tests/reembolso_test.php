<?php
// Reembolso das cobranças da Meta: leitura do valor, quitação da mais antiga para a mais nova, tudo ou nada, clique duplo e comprovante.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
require __DIR__ . '/../includes/dinheiro.php';
require __DIR__ . '/../includes/reembolso.php';

// ── valor digitado ──
foreach (['2.000,50' => 2000.5, '2000,50' => 2000.5, '2000.50' => 2000.5, 'R$ 2.000' => 2000.0, '2.000' => 2000.0, '2,000.50' => 2000.5, '1.234.567' => 1234567.0, '0,99' => 0.99, '50' => 50.0, ' 1 250,00 ' => 1250.0] as $t => $v)
    vale("\"$t\" é lido como $v (deu " . var_export(lerDinheiro((string)$t), true) . ')', lerDinheiro((string)$t) === $v);
foreach (['', 'abc', '-50', '1,2,3', '12..5', 'R$', '1e3'] as $t) vale("\"$t\" não é um valor", lerDinheiro($t) === null);
vale('número pronto passa direto', lerDinheiro(1500.5) === 1500.5 && lerDinheiro(3) === 3.0);

// ── comprovante ──
$move = function ($de, $para) { return copy($de, $para); }; $pasta = sys_get_temp_dir() . '/comprovantes_' . bin2hex(random_bytes(4)); $tmp = tempnam(sys_get_temp_dir(), 'cmp');
vale('sem arquivo não é erro', guardarComprovante(null, $pasta) === [null, null] && guardarComprovante(['error' => UPLOAD_ERR_NO_FILE], $pasta) === [null, null]);
vale('arquivo grande, incompleto ou de outro tipo é recusado', guardarComprovante(['error' => UPLOAD_ERR_INI_SIZE], $pasta)[1] !== null && guardarComprovante(['error' => UPLOAD_ERR_PARTIAL], $pasta)[1] !== null
    && guardarComprovante(['error' => 0, 'size' => 10, 'name' => 'x.php', 'tmp_name' => $tmp], $pasta, $move)[1] !== null);
list($nome, $erro) = guardarComprovante(['error' => 0, 'size' => 10, 'name' => 'Recibo.PDF', 'tmp_name' => $tmp], $pasta, $move);
vale('comprovante válido é guardado com nome próprio', $erro === null && preg_match('/^rcp_\d{8}_\d{6}_[0-9a-f]{8}\.pdf$/', $nome) && is_file("$pasta/$nome"));
vale('falha ao guardar vira erro', guardarComprovante(['error' => 0, 'size' => 10, 'name' => 'a.pdf', 'tmp_name' => $tmp], $pasta, function () { return false; })[1] !== null);
unlink("$pasta/$nome"); rmdir($pasta); unlink($tmp);

// ── pela tela ──
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO events (id, name) VALUES (1,'Festa Exemplo'),(2,'Festa Grande')");
// recibos do evento 1: R$ 112 (mídia 100 + imposto 12), R$ 224 e um sem subtotal, de R$ 50
foreach ([['T1', '2026-12-01', 112, 100, 12, 100], ['T2', '2026-12-02', 224, 200, 24, 200], ['T3', '2026-12-03', 50, 0, 0, 50]] as $i => $t) {
    $db->execute("INSERT INTO paid_transactions (transaction_id, paid_at, status, total, subtotal, taxes) VALUES (?,?,'Pago',?,?,?)", array_slice($t, 0, 5));
    $db->execute("INSERT INTO paid_transaction_items (id, transaction_id, campaign_name, value, event_id, match_source) VALUES (?,?,'Vendas',?,1,'manual')", [$i + 1, $t[0], $t[5]]);
}
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$campos = function ($corpo) { preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $corpo, $m); return array_map('html_entity_decode', array_combine($m[1], $m[2])); };
$form = function ($dados = [], $quem = 'dona') use ($p, $campos) { return $dados + ['add_refund' => '1', 'event_id' => 1, 'refund_date' => '2026-12-10', 'method' => 'PIX'] + $campos($p->ver($quem, 'refunds.php?event=1')['corpo']); };
$manda = function ($dados, $cab = [], $quem = 'dona') use ($p) { $r = $p->enviar($quem, 'refunds.php?event=1', $dados, $cab); return $r['status'] === 303 ? $p->ver($quem, 'refunds.php?event=1') : $r; };   // como o navegador
$envia = function ($dados) use ($form, $manda) { return $manda($form($dados)); };
$pago = function ($item) use ($db) { return round((float)$db->fetch('SELECT COALESCE(SUM(amount),0) s FROM refund_allocations WHERE item_id=?', [$item])['s'], 2); };
$qtd = function ($t) use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM $t")['n']; };
$resumo = function () use ($p) { return $p->api('dona', 'api/event_financial.php', ['action' => 'get_refund_summary', 'event_id' => 1])['json']; };
vale('em aberto: valor cheio com imposto, incluindo o recibo sem subtotal', ($resumo()['aberto'] ?? null) == 386);

foreach (['abc', '', '0', '-10'] as $v) $envia(['amount' => $v]);
$envia(['amount' => '100', 'refund_date' => '31/12/2026']);
vale('valor ou data inválidos não gravam nada', $qtd('refunds') === 0);
$envia(['amount' => '150.50']);
vale('150.50 entra como cento e cinquenta e cinquenta', $qtd('refunds') === 1 && (float)$db->fetch('SELECT amount FROM refunds')['amount'] === 150.5);
vale('quita a cobrança mais antiga e abate o resto da seguinte', $pago(1) === 112.0 && $pago(2) === 38.5 && $pago(3) === 0.0);
vale('o resumo do evento bate com a conta', ($resumo()['aberto'] ?? null) == 235.5);

// falha no meio: nada fica pela metade
$db->getConnection()->exec("CREATE TRIGGER falha BEFORE INSERT ON refund_allocations WHEN NEW.item_id = 3 BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");
$r = $envia(['amount' => '1.000,00', 'envio' => 'chave-1']);
vale('falha no meio desfaz tudo e avisa', $qtd('refunds') === 1 && $pago(2) === 38.5 && strpos($r['corpo'], '❌') !== false);
$db->getConnection()->exec('DROP TRIGGER falha');
$r = $envia(['amount' => '1.000,00', 'envio' => 'chave-1']);
vale('a mesma tela pode tentar de novo; o que passa vira crédito', $qtd('refunds') === 2 && $pago(3) === 50.0 && $pago(2) === 224.0 && strpos($r['corpo'], '764,50') !== false);

// clique duplo
$antes = $qtd('refunds'); $p->ver('dona', 'refunds.php');
$p->juntos('dona', 'refunds.php', ['add_refund' => '1', 'event_id' => 1, 'amount' => '10,00', 'refund_date' => '2026-12-11', 'method' => 'PIX', 'envio' => 'chave-dupla'], 3);
vale('três cliques juntos gravam um reembolso', $qtd('refunds') === $antes + 1);

// atualizar a página, voltar e enviar outra vez
$antes = $qtd('refunds'); $f = $form(['amount' => '20,00', 'refund_date' => '2026-12-12']);
$r = $p->enviar('dona', 'refunds.php?event=1', $f);
vale('depois de gravar, volta à tela por outro pedido', $r['status'] === 303 && preg_match('/^Location: refunds\.php\?event=1\r?$/mi', $r['cab']) === 1);
vale('o aviso aparece uma vez', strpos($p->ver('dona', 'refunds.php?event=1')['corpo'], 'Reembolso de R$ 20,00 registrado') !== false && strpos($p->ver('dona', 'refunds.php?event=1')['corpo'], '20,00 registrado') === false);
vale('o mesmo formulário de novo não grava', strpos($manda($f)['corpo'], 'já tinha sido registrado') !== false && $qtd('refunds') === $antes + 1);
$r = $manda(['amount' => '35,00'] + $f)['corpo'];
vale('o mesmo formulário com outro valor: diz qual entrou e qual não entrou', strpos($r, 'usado para registrar R$ 20,00') !== false && strpos($r, 'R$ 35,00 não entrou') !== false && $qtd('refunds') === $antes + 1);
foreach (['outro evento' => ['event_id' => 2], 'outra data' => ['refund_date' => '2026-12-13'], 'outra forma' => ['method' => 'Dinheiro'], 'outra observação' => ['notes' => 'sócio 2'], 'outro link' => ['receipt_url' => 'https://exemplo.com/2']] as $texto => $muda) {
    $r = $manda($muda + $f)['corpo'];
    vale("o mesmo formulário com $texto: diz que esse não entrou", strpos($r, 'usado para registrar R$ 20,00') !== false && strpos($r, "$texto não entrou") !== false && strpos($r, 'já tinha sido registrado') === false && $qtd('refunds') === $antes + 1);
}
$envia(['amount' => '20,00', 'refund_date' => '2026-12-12']);
vale('outro reembolso igual, em formulário novo, entra', $qtd('refunds') === $antes + 2);
vale('o formulário pede para o navegador não devolver os campos preenchidos', preg_match('#<form [^>]*enctype="multipart/form-data"[^>]* autocomplete="off"#', $p->ver('dona', 'refunds.php')['corpo']) === 1);

// duas telas abertas antes do primeiro envio: só o reembolso igual em tudo é recusado
$arq = tempnam(sys_get_temp_dir(), 'cmp'); file_put_contents($arq, '%PDF-1.4 ficticio'); $pdf = function ($nome) use ($arq) { return ['receipt' => new CURLFile($arq, 'application/pdf', $nome)]; };
$p->pessoa('fina', 'financeiro', [1]); $p->entrar('fina');
$duas = function ($a, $b, $quem = 'dona') use ($form, $manda, $qtd) {
    $x = $form($a + ['amount' => '40,00']); $y = $form($b + ['amount' => '40,00'], $quem); $antes = $qtd('refunds'); $manda($x); $r = $manda($y, [], $quem)['corpo'];
    return [$qtd('refunds') - $antes, strpos($r, 'já tinha sido registrado') !== false];
};
vale('duas telas, tudo igual: entra um, e a segunda avisa', $duas(['notes' => 'sócio 1'], ['notes' => ' sócio 1 ']) === [1, true]);
foreach (['valor' => ['amount' => '41,00'], 'evento' => ['event_id' => 2], 'data' => ['refund_date' => '2026-12-13'], 'forma' => ['method' => 'Dinheiro'], 'observação' => ['notes' => 'sócio 2'], 'link' => ['receipt_url' => 'https://exemplo.com/2'], 'comprovante' => $pdf('b.pdf')] as $campo => $muda)
    vale("duas telas, muda só $campo: entram os dois", $duas($campo === 'comprovante' ? $pdf('a.pdf') : [], $muda) === [2, false]);
vale('duas pessoas, tudo igual: entram os dois', $duas([], [], 'fina') === [2, false]);

// a sessão termina, o "manter logado" segue valendo, e o navegador repete o envio que já tinha entrado
$p->entrar('dona', true); $antes = $qtd('refunds'); $f = $form(['amount' => '30,00']); $manda($f);
$semSessao = function () use ($p) { $p->comCookies('dona', array_diff_key($p->cookies('dona'), ['PHPSESSID' => 1])); };
$semSessao(); $r = $manda($f, $origem = ['Origin: ' . $p->url]);
vale('a tela de reenvio avisa que pode já ter sido gravado', strpos($r['corpo'], 'pode já ter sido gravado') !== false && $qtd('refunds') === $antes + 1);
$r = $manda($campos($r['corpo']), $origem);
vale('reenviar o que já tinha entrado não duplica', $qtd('refunds') === $antes + 1 && strpos($r['corpo'], 'já tinha sido registrado') !== false);
$f = $form(['amount' => '31,00']); $semSessao(); $manda($campos($manda($f, $origem)['corpo']), $origem);
vale('reenviar o que não tinha entrado grava uma vez', $qtd('refunds') === $antes + 2);
$f = $form(['amount' => '32,00', 'notes' => ' parcela 1 ', 'receipt_url' => 'drive.google.com/x']); $manda($f); $semSessao(); $r = $manda($campos($manda($f, $origem)['corpo']), $origem);
vale('o que tinha entrado com observação e link também não duplica', $qtd('refunds') === $antes + 3 && strpos($r['corpo'], 'já tinha sido registrado') !== false);
$f = $form($pdf('nota.pdf') + ['amount' => '33,00']); $manda($f); $manda($f); $semSessao(); $manda($f, $origem);
vale('o mesmo envio com arquivo entra uma vez, com a sessão e sem ela', $qtd('refunds') === $antes + 4);
$antes = (int)$db->fetch('SELECT refund_exempt e FROM paid_transaction_items WHERE id=1')['e'];
vale('marcar cobrança como não reembolsável também volta por outro pedido', $p->enviar('dona', 'refunds.php?event=1', ['toggle_exempt' => 1])['status'] === 303 && (int)$db->fetch('SELECT refund_exempt e FROM paid_transaction_items WHERE id=1')['e'] === 1 - $antes);
$p->enviar('dona', 'refunds.php?event=1', ['toggle_exempt' => 1]);

// comprovante que foi digitado e não é endereço
$db->execute("INSERT INTO events (id, name) VALUES (3,'Festa Paga')");
$db->execute("INSERT INTO paid_transactions (transaction_id, paid_at, status, total, subtotal, taxes) VALUES ('P1', ?, 'Pago', 10, 10, 0)", [date('Y-m-d', time() - 86400)]);
$db->execute("INSERT INTO paid_transaction_items (id, transaction_id, campaign_name, value, event_id, match_source) VALUES (900,'P1','Vendas',10,3,'manual')");
$ref = $db->insert("INSERT INTO refunds (event_id, amount, refund_date, receipt_url, created_by) VALUES (3, 10, ?, 'no grupo do <b>financeiro</b>', 1)", [date('Y-m-d')]);
$db->execute('INSERT INTO refund_allocations (refund_id, item_id, amount) VALUES (?, 900, 10)', [$ref]);
foreach (['refunds.php?event=3', 'refunds.php?tab=quitado'] as $tela) vale("comprovante que não é endereço aparece como texto em $tela", strpos($p->ver('dona', $tela)['corpo'], 'no grupo do &lt;b&gt;financeiro&lt;/b&gt;') !== false);

// comprovante recusado não deixa reembolso sem ele
$antes = $qtd('refunds');
$envia(['amount' => '10,00', 'receipt' => new CURLFile($arq, 'text/plain', 'nota.txt')]);
vale('comprovante de tipo errado: nada é gravado', $qtd('refunds') === $antes);
$envia(['amount' => '10,00'] + $pdf('nota.pdf'));
$ult = $db->fetch('SELECT id, receipt_file FROM refunds ORDER BY id DESC');
vale('comprovante válido fica fora da pasta pública e abre pela tela', $qtd('refunds') === $antes + 1 && is_file($p->pasta . '/refund_receipts/' . $ult['receipt_file']) && $p->ver('dona', 'refund_receipt.php?id=' . $ult['id'])['status'] === 200);
$envia(['amount' => '10,00', 'receipt_url' => 'javascript:alert(1)']);
vale('link que não é http não é aceito', $qtd("refunds WHERE receipt_url LIKE 'javascript%'") === 0);

// contagem em aberto: todas, não só as 60 da página
for ($i = 0; $i < 75; $i++) {
    $db->execute("INSERT INTO paid_transactions (transaction_id, paid_at, status, total, subtotal, taxes) VALUES (?, '2026-12-05', 'Pago', 11.2, 10, 1.2)", ["G$i"]);
    $db->execute("INSERT INTO paid_transaction_items (transaction_id, campaign_name, value, event_id, match_source) VALUES (?,'Vendas',10,2,'manual')", ["G$i"]);
}
preg_match('/([\d.]+) cobrança\(s\) em aberto/', $p->ver('dona', 'refunds.php')['corpo'], $m);
vale('cobranças em aberto conta todas (deu ' . ($m[1] ?? '?') . ')', ($m[1] ?? '') === '75');

// a conexão cai no meio e o comando é repetido: ele fica gravado, então a tela não pode garantir que nada entrou
$db->execute('DELETE FROM app_errors'); $antes = $qtd('refunds'); $p->bancoCaiEm('/INSERT INTO refunds/');
$r = $envia(['amount' => '12,00'] + $pdf('nota.pdf'))['corpo'];
$ult = $db->fetch('SELECT id, receipt_file FROM refunds ORDER BY id DESC');
vale('caiu e ficou gravado: a tela manda conferir a lista, e o comprovante continua abrindo', $qtd('refunds') === $antes + 1 && strpos($r, 'confira a lista de reembolsos registrados antes de tentar de novo') !== false && strpos($r, 'Nada foi registrado') === false
    && $p->ver('dona', 'refund_receipt.php?id=' . $ult['id'])['status'] === 200);
$db->getConnection()->exec("CREATE TRIGGER so_com_reembolso BEFORE INSERT ON refund_allocations WHEN NOT EXISTS (SELECT 1 FROM refunds WHERE id = NEW.refund_id) BEGIN SELECT RAISE(ABORT, 'abatimento sem reembolso'); END");   // no banco de verdade é a chave estrangeira
$antes = [$qtd('refunds'), $qtd('refund_allocations')]; $p->bancoCaiEm('/INSERT INTO refund_allocations/'); $r = $envia(['amount' => '13,00', 'event_id' => 2])['corpo'];
vale('caiu antes do abatimento: nada fica pela metade, e a tela manda conferir', [$qtd('refunds'), $qtd('refund_allocations')] === $antes && strpos($r, 'confira a lista de reembolsos registrados') !== false);
vale('o registro guarda o erro de verdade, não o de desfazer', strpos($db->fetch('SELECT message FROM app_errors ORDER BY id DESC LIMIT 1')['message'] ?? '', 'abatimento sem reembolso') !== false);
$db->getConnection()->exec('DROP TRIGGER so_com_reembolso'); unlink($arq);
// a conexão cai no meio e o erro volta: nada fica gravado, e a tela manda conferir do mesmo jeito
$p->bancoDevolveErro(); $antes = $qtd('refunds'); $p->bancoCaiEm('/INSERT INTO refunds/'); $r = $envia(['amount' => '12,00'])['corpo'];
vale('caiu no meio e o erro voltou: nada entra, e a tela manda conferir', $qtd('refunds') === $antes && strpos($r, 'confira a lista de reembolsos registrados antes de tentar de novo') !== false);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
