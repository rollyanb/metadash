<?php
// Forma de pagamento das cobranças: nome legível e o mesmo cartão somado numa linha só. Contas e cartões inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
require __DIR__ . '/../includes/cartao.php';

foreach (['1 •••• 0000' => 'Cartão •••• 0000', '20 Saldo disponível' => 'Saldo disponível', 'MasterCard ···· 0000' => 'MasterCard •••• 0000', '1 Visa •••• 0000' => 'Visa •••• 0000', 'Visa **** 0000' => 'Visa •••• 0000',
          'Crédito para anúncio' => 'Crédito para anúncio', 'N/D' => 'N/D', '' => ''] as $de => $para) vale("\"$de\" vira \"$para\" (deu \"" . nomeCartao($de) . '")', nomeCartao($de) === $para);
vale('nome já arrumado não muda', nomeCartao(nomeCartao('1 •••• 0000')) === 'Cartão •••• 0000' && nomeCartao(null) === '');
foreach (['1 •••• 0000' => '💳 Cartão •••• 0000', 'Visa •••• 0000' => '💳 Visa •••• 0000', '20 Saldo disponível' => '💰 Saldo disponível', 'Saldo disponível' => '💰 Saldo disponível', 'Crédito da conta' => '💰 Crédito da conta'] as $de => $para)
    vale("ícone de \"$de\"", formaPagamento($de) === $para);
$nomes = function (...$c) { return array_column(nomearCartoes(array_map(function ($n) { return ['card_display' => $n]; }, $c)), 'card_display'); };
vale('o final que só tem uma bandeira ganha o nome dela', $nomes('1 •••• 0000', 'MasterCard ···· 0000', 'Mastercard •••• 0000', '1 •••• 9999') === ['MasterCard •••• 0000', 'MasterCard •••• 0000', 'MasterCard •••• 0000', 'Cartão •••• 9999']);
vale('duas bandeiras com o mesmo final não se misturam', $nomes('1 •••• 0000', 'MasterCard ···· 0000', 'Visa ···· 0000') === ['Cartão •••• 0000', 'MasterCard •••• 0000', 'Visa •••• 0000']);

// ── pelas telas ──
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db; $d = date('Y-m-d', strtotime('-2 days')) . ' 10:00:00';
$db->execute("INSERT INTO ad_accounts (account_id, account_name, status, card_display, card_last4) VALUES ('act_1','Conta A','ACTIVE','1 •••• 0000','0000'),('act_2','Conta B','ACTIVE','20 Saldo disponível',NULL)");
foreach ([['r1', 'act_1', 100, 'MasterCard ···· 0000', '0000'], ['a1', 'act_1', 50, null, null], ['s1', 'act_2', 30, null, null]] as $t)
    $db->execute("INSERT INTO transactions (transaction_id, account_id, amount, transaction_date, status, card_display, card_last4) VALUES (?,?,?,'$d','SETTLED',?,?)", $t);
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$linhas = function ($corpo) { preg_match_all('#<span class="bd-name">(.*?)</span>\s*<span class="bd-val">(.*?)</span>#s', $corpo, $m); return array_combine(array_map(function ($n) { return trim(preg_replace('/^\W+ /u', '', $n)); }, $m[1]), $m[2]); };
$tela = $p->ver('dona', 'transactions.php')['corpo'];
vale('o mesmo cartão soma numa linha só: ' . json_encode($linhas($tela), JSON_UNESCAPED_UNICODE), $linhas($tela) === ['MasterCard •••• 0000' => 'R$ 150,00', 'Saldo disponível' => 'R$ 30,00']);
vale('o filtro mostra cada cartão uma vez', preg_match_all('#<option value="0000"#', $tela) === 1);
vale('filtrar pelo cartão traz o mesmo total da linha dele', $linhas($p->ver('dona', 'transactions.php?card=0000')['corpo']) === ['MasterCard •••• 0000' => 'R$ 150,00']);
$pagina = function ($end) use ($p) { return $p->ver('dona', $end)['corpo']; };
foreach (['Transações' => $tela, 'relatório de cobranças' => $pagina('transactions.php?view=relatorio&formato=html'), 'Contas' => $pagina('accounts.php'), 'Usuários' => $pagina('admin/users.php')] as $n => $c) {
    $c = html_entity_decode(preg_replace_callback('/\\\\u([0-9a-f]{4})/i', function ($m) { return mb_chr(hexdec($m[1])); }, $c));
    vale("$n: sem o código da Meta na frente", strpos($c, '•••• 0000') !== false && strpos($c, 'Saldo disponível') !== false && !preg_match('/\b1 •{4}|\b20 Saldo/u', $c));
}
foreach (['transactions.php', 'accounts.php', 'admin/users.php'] as $t) vale("$t: saldo com ícone de dinheiro, cartão com o de cartão", preg_match('/💰 Saldo disponível/u', $c = $pagina($t)) && preg_match('/💳 [^<"]+•••• 0000/u', $c) && !preg_match('/💳 Saldo/u', $c));
vale('sem filtro de cartão, a opção é "Todos"', preg_match('#<select name="card">\s*<option value="">Todos</option>#', $tela) === 1);
foreach (['SETTLED' => 'Pago', 'CARTAO' => 'Pago no cartão', 'SALDO' => 'Pago com crédito', 'DEPOSITO' => 'Depósitos'] as $valor => $nome) {
    $c = [strip_tags($pagina("transactions.php?view=relatorio&formato=html&platform=meta&status=$valor")), $pagina("transactions.php?platform=meta&status=$valor")];
    vale("filtro $valor sai como \"$nome\" no relatório e no texto copiado", strpos($c[0], "Status: $nome") !== false && strpos($c[0], 'Plataforma: Meta') !== false && strpos($c[1], "Status: $nome") !== false && strpos($c[1], 'Plataforma: Meta') !== false && strpos($c[0] . $c[1], "Status: $valor") === false);
}
$c = [strip_tags($pagina('transactions.php?view=relatorio&formato=html&account=act_2')), $pagina('transactions.php?account=act_2')];
vale('filtro de conta sai com o nome dela no relatório e no texto copiado', strpos($c[0], 'Conta: Conta B') !== false && strpos($c[1], 'Conta: Conta B') !== false && strpos($c[0] . $c[1], 'Conta: act_2') === false);
$p->pessoa('ana', 'financeiro', [], ['act_1']); $p->entrar('ana');
vale('conta que não é da pessoa: nem o nome aparece', strpos($a = $p->ver('ana', 'transactions.php?account=act_2')['corpo'], 'Conta B') === false && strpos($a, 'Conta A') !== false);
// o cartão escolhido segue na lista mesmo sem movimento no período, mas só o das contas da pessoa
$velho = date('Y-m-d', strtotime('-90 days')) . ' 10:00:00';
foreach ([['v1', 'act_1', '1111'], ['v2', 'act_2', '2222']] as $t) $db->execute("INSERT INTO transactions (transaction_id, account_id, amount, transaction_date, status, card_display, card_last4) VALUES (?,?,10,'$velho','SETTLED','Visa •••• $t[2]',?)", $t);
$p->pessoa('semconta', 'financeiro'); $p->entrar('semconta');
$noFiltro = function ($quem, $final) use ($p) { $r = $p->ver($quem, "transactions.php?card=$final"); return $r['status'] === 200 ? strpos($r['corpo'], "Visa •••• $final") !== false : null; };
vale('cartão sem movimento no período: aparece o da própria conta', $noFiltro('ana', '1111') === true && $noFiltro('dona', '1111') === true && $noFiltro('dona', '2222') === true);
vale('e não o das outras contas', $noFiltro('ana', '2222') === false && $noFiltro('semconta', '1111') === false);
vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
