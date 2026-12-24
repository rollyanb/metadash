<?php
// Conferência do extrato do banco com as transações do painel. Contas e cobranças inventadas.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
require __DIR__ . '/../includes/extrato.php';

// ── leitura ──
$ler = function ($l, $hoje = '2027-01-05') { $r = lerExtrato($l, $hoje); return $r ? [$r[0]['date_sql'], $r[0]['amount'], $r[0]['code']] : null; };
vale('por extenso', $ler('21 de mai. 2026 FACEBK* ABC123 - R$ 608,14') === ['2026-05-21', 608.14, 'ABC123']);
vale('dezembro lido em janeiro é do ano que passou', $ler('30/12 FACEBK *XYZ789 3.415,83') === ['2026-12-30', 3415.83, 'XYZ789']);
vale('janeiro lido em janeiro é deste ano', $ler('04/01 FACEBK *XYZ789 10,00') === ['2027-01-04', 10.0, 'XYZ789']);
vale('com ano de 2 ou 4 dígitos vale o ano escrito', $ler('12/11/2026 FACEBK* ABCDEF R$ 63,56')[0] === '2026-11-12' && $ler('12/11/26 FACEBK* ABCDEF 63,56')[0] === '2026-11-12');
vale('data que não existe, linha sem valor ou sem data ficam de fora', lerExtrato("31/02 FACEBK 10,00\n10/12 FACEBK\nsaldo anterior 50,00\n", '2027-01-05') === []);
vale('linhas do Windows também', count(lerExtrato("01/12 A 1,00\r\n02/12 B 2,00\r\n", '2027-01-05')) === 2);

// ── casamento ──
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO ad_accounts (account_id, account_name) VALUES ('act_1','Conta A'),('act_2','Conta B')");
$t = function ($id, $conta, $valor, $dia, $desc = 'cobrança') use ($db) { $db->execute('INSERT INTO transactions (transaction_id, account_id, amount, transaction_date, description) VALUES (?,?,?,?,?)', [$id, $conta, $valor, $dia, $desc]); };
$t('unica', 'act_1', 100, '2026-12-10 22:30:00');
$t('X', 'act_1', 200, '2026-12-01 10:00:00'); $t('Y', 'act_1', 200, '2026-12-03 10:00:00');
$t('g1', 'act_1', 300, '2026-12-05 08:00:00'); $t('g2', 'act_2', 300, '2026-12-05 09:00:00');
$t('api', 'act_2', 99.99, '2026-12-15 08:00:00', 'api_meta'); $t('mao', 'act_2', 149.99, '2026-12-15 08:00:00');
$casa = function ($texto, $contas = null) use ($db) { return array_map(function ($l) { return implode('+', array_column($l, 'transaction_id')); }, casarExtrato($db, lerExtrato($texto, '2026-12-23'), $contas)); };
vale('duas cobranças iguais no banco e uma no painel: a segunda não é encontrada', $casa("10/12 FACEBK 100,00\n11/12 FACEBK 100,00") === ['unica', '']);
vale('quem só serve para uma linha libera a outra', $casa("02/12 FACEBK 200,00\n04/12 FACEBK 200,00") === ['X', 'Y'] && $casa("04/12 FACEBK 200,00\n02/12 FACEBK 200,00") === ['Y', 'X']);
vale('duas transações possíveis continuam em dúvida', $casa('05/12 FACEBK 300,00') === ['g1+g2']);
vale('a permissão por conta resolve e limita', $casa('05/12 FACEBK 300,00', ['act_2']) === ['g2'] && $casa('05/12 FACEBK 300,00', []) === ['']);
vale('um centavo de diferença só para cobrança calculada pelo painel', $casa("15/12 FACEBK 100,00\n15/12 FACEBK 150,00") === ['api', '']);
$t('igual', 'act_1', 63.56, '2026-12-08 09:00:00'); $t('quase', 'act_1', 63.57, '2026-12-08 08:00:00', 'api_meta');
vale('duas linhas iguais: a segunda fica com a cobrança de 1 centavo de diferença', $casa("08/12 FACEBK 63,56\n08/12 FACEBK 63,56") === ['igual', 'quase']);
vale('valor igual tem preferência, em qualquer ordem', $casa("08/12 FACEBK 63,57\n08/12 FACEBK 63,56") === ['quase', 'igual'] && $casa("08/12 FACEBK 63,56\n08/12 FACEBK 63,56\n08/12 FACEBK 63,57") === ['igual', '', 'quase']);
$t(null, 'act_1', 45.10, '2026-12-07 08:00:00'); $t(null, 'act_1', 46.20, '2026-12-07 09:00:00');
vale('cobranças sem número no painel não se confundem', array_map('count', casarExtrato($db, lerExtrato("07/12 FACEBK 45,10\n07/12 FACEBK 46,20", '2026-12-23'), null)) === [1, 1]);
vale('dois dias de distância não casa', $casa('12/12 FACEBK 100,00') === ['']);

// ── pela tela ──
$p->pessoa('dona', 'admin'); $p->entrar('dona'); $d = date('Y-m-d', strtotime('-2 days')); $br = date('d/m/Y', strtotime($d));
$t('hoje', 'act_1', 77.5, "$d 12:00:00");
$r = $p->enviar('dona', 'api/match_transactions.php', ['raw_list' => "$br FACEBK *AAA111 77,50\n$br FACEBK *BBB222 77,50"])['json'];
$t('perto', 'act_2', 88.49, "$d 12:00:00", 'api_meta');
$c = $p->enviar('dona', 'api/match_transactions.php', ['raw_list' => "$br FACEBK *AAA111 77,50\n$br FACEBK *CCC333 88,50\n$br FACEBK *DDD444 99,00"])['json']['results'] ?? [];
vale('a tela avisa a linha achada com 1 centavo de diferença, e só ela', array_column($c, 'found') === [true, true, false] && array_column($c, 'one_cent_off') === [false, true, false]
    && preg_match("/if \\(r\\.one_cent_off\\).*1 centavo de diferença/", $p->ver('dona', 'transactions.php')['corpo']) === 1);
vale('o total da conta não soma a mesma cobrança duas vezes', !empty($r['success']) && (float)$r['grouped'][0]['total'] === 77.5 && array_column($r['results'] ?? $r['items'] ?? [], 'found') === [true, false]);
vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
