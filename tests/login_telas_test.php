<?php
// Login, "manter logado" e fim de sessão pelo caminho real, no painel fictício.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO events (id, name) VALUES (1,'Festa Exemplo')");
$ana = $p->pessoa('ana', 'user', [1]); $dona = $p->pessoa('dona', 'admin');
$dentro = function ($quem) use ($p) { return $p->ver($quem, 'index.php')['status'] === 200; };   // fora, a tela manda para o login
$qtd = function ($sql, $a = []) use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM $sql", $a)['n']; };
$semSessao = function ($quem, $como = null) use ($p) { $c = $p->cookies($quem); unset($c['PHPSESSID']); $p->comCookies($como ?: $quem, $c); };
// a conferência com o banco acontece uma vez por minuto: "passa" esse minuto em todas as sessões
$passaMinuto = function () use ($p) { foreach (glob($p->pasta . '/sessoes/sess_*') as $f) file_put_contents($f, preg_replace('/_rev_at\|i:\d+/', '_rev_at|i:1', file_get_contents($f))); };

// ── entrar ──
vale('senha errada não entra', $p->entrar('ana', false, 'errada')['status'] === 200 && !$dentro('ana'));
vale('senha certa entra', $p->entrar('ana')['status'] === 302 && $dentro('ana'));
for ($i = 0; $i < 12; $i++) $p->entrar('ana', false, 'errada');
vale('muitas senhas erradas bloqueiam até a senha certa', $p->entrar('ana')['status'] === 200 && !$dentro('ana'));
$db->execute("UPDATE login_attempts SET locked_until = '2020-01-01 00:00:00'");
vale('passado o bloqueio, a senha certa entra', $p->entrar('ana')['status'] === 302 && $dentro('ana'));

// ── manter logado ──
$p->entrar('ana', true);
$cookie = $p->cookies('ana'); $nome = array_values(array_diff(array_keys($cookie), ['PHPSESSID']))[0] ?? '';
$valor = $cookie[$nome] ?? ''; $guardado = $db->fetch('SELECT * FROM remember_tokens WHERE user_id = ?', [$ana]);
vale('o banco não guarda o valor do cookie', $valor !== '' && $guardado && $guardado['token'] !== $valor);
$p->comCookies('curioso', [$nome => $guardado['token']]);
vale('o que está no banco não serve como cookie', !$dentro('curioso'));
$semSessao('ana', 'aba1'); $semSessao('ana', 'aba2');
vale('sem sessão, o cookie devolve o acesso', $dentro('aba1'));
$linhas = $qtd('remember_tokens'); $prazo = $db->fetch('SELECT expires_at FROM remember_tokens WHERE id = ?', [$guardado['id']])['expires_at'] ?? '';
vale('o cookie é trocado a cada uso', ($p->cookies('aba1')[$nome] ?? '') !== $valor);
vale('duas abas juntas: a segunda também entra', $dentro('aba2'));
vale('no minuto de folga não nasce outro cookie nem prazo novo', $qtd('remember_tokens') === $linhas && ($db->fetch('SELECT expires_at FROM remember_tokens WHERE id = ?', [$guardado['id']])['expires_at'] ?? '') === $prazo && strtotime($prazo) <= time() + 61);
$db->execute('UPDATE remember_tokens SET expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 5), $guardado['id']]);
$p->comCookies('atrasado', [$nome => $valor]);
vale('depois do minuto o cookie antigo morre', !$dentro('atrasado'));
$semSessao('aba1'); vale('o cookie novo segue valendo', $dentro('aba1'));

// ── formulário enviado com a sessão vencida ──
$semSessao('aba1'); $origem = ['Origin: ' . $p->url, 'Referer: ' . $p->url . '/nova-demanda.php'];
$dados = ['_csrf' => 'vencida', 'criar' => '1', 'event_id' => '1', 'titulo' => 'Peça do palco', 'prazo' => date('Y-m-d', time() + 86400)];
$r = $p->enviar('aba1', 'nova-demanda.php', $dados, $origem);
vale('sessão vencida: o digitado volta para reenviar e nada é gravado antes', $r['status'] === 200 && strpos($r['corpo'], 'Peça do palco') !== false && $qtd('event_tasks') === 0);
preg_match_all('/name="([^"]+)" value="([^"]*)"/', $r['corpo'], $m); $devolvido = array_combine($m[1], array_map('html_entity_decode', $m[2]));
$p->enviar('aba1', 'nova-demanda.php', $devolvido, $origem);
vale('reenviar grava uma vez só', $qtd("event_tasks WHERE title = 'Peça do palco'") === 1);
$db->execute('DELETE FROM event_tasks'); $semSessao('aba1');
$r = $p->enviar('aba1', 'nova-demanda.php', $dados, ['Origin: https://outro-site.example']);
vale('envio que veio de outro site não ganha reenvio', $r['status'] === 403 && strpos($r['corpo'], 'Peça do palco') === false && $qtd('event_tasks') === 0);

// ── sessão parada, e sessão aberta antes de existir a conferência da senha ──
$arq = function ($quem) use ($p) { return $p->pasta . '/sessoes/sess_' . ($p->cookies($quem)['PHPSESSID'] ?? ''); };
$parada = function ($quem, $horas) use ($arq) { file_put_contents($arq($quem), preg_replace('/_visto\|i:\d+/', '_visto|i:' . (time() - $horas * 3600), file_get_contents($arq($quem)))); };
$visto = function ($quem) use ($arq) { return preg_match('/_visto\|i:(\d+)/', file_get_contents($arq($quem)), $m) ? (int)$m[1] : null; };
$antiga = function ($quem) use ($arq) { file_put_contents($arq($quem), preg_replace('/_(pw_fp\|s:\d+:"[^"]*"|rev_at\|i:\d+|visto\|i:\d+|keep\|b:\d);/', '', file_get_contents($arq($quem)))); };
$p->entrar('ana'); $parada('ana', 11);
vale('sem "manter logado", parada há 11 horas segue dentro', $dentro('ana'));
$parada('ana', 11); $antes = $visto('ana'); $sino = $p->api('ana', 'api/events.php', ['action' => 'get_notifications']);
vale('a consulta automática do sino responde e não conta como uso', ($sino['json']['success'] ?? false) === true && $antes !== null && $visto('ana') === $antes);
$dentro('ana'); vale('abrir uma tela conta como uso', $visto('ana') > $antes);
$parada('ana', 13); vale('sem "manter logado", parada há 13 horas entra de novo', !$dentro('ana'));
$p->entrar('ana', true); $parada('ana', 13); $sessao = $p->cookies('ana')['PHPSESSID'];
vale('com "manter logado", parada há 13 horas segue na mesma sessão', $dentro('ana') && $p->cookies('ana')['PHPSESSID'] === $sessao);
$p->ver('ana', 'nova-demanda.php'); $antiga('ana'); $db->execute('DELETE FROM event_tasks');
$r = $p->juntos('ana', 'nova-demanda.php', ['titulo' => 'Escrita antes da atualização'] + array_diff_key($dados, ['_csrf' => 1]), 2);
vale('sessão de antes, com "manter logado": o formulário aberto e os pedidos que saíram juntos valem', array_column($r, 'status') === [200, 200] && $qtd("event_tasks WHERE title = 'Escrita antes da atualização'") === 2 && $dentro('ana'));
$p->entrar('ana'); $antiga('ana'); vale('sessão de antes, sem "manter logado", entra de novo', !$dentro('ana'));
$db->execute('DELETE FROM event_tasks');

// ── a volta pelo "manter logado": quando a sessão segue com o mesmo número e quando ganha outro ──
$p->pessoa('rui', 'user', [1]);
$vencida = function ($quem) use ($p, $parada) { $p->entrar($quem); $parada($quem, 13); return $p->cookies($quem)['PHPSESSID']; };
$retoma = function ($numero, $senha = 'senha-ficticia') use ($p, $dentro) {   // [entrou?, número da sessão, o número anterior entra sozinho?]
    $p->entrar('rui', true, $senha); $p->comCookies('rui', ['PHPSESSID' => $numero] + $p->cookies('rui')); $entrou = $dentro('rui');
    $p->comCookies('anterior', ['PHPSESSID' => $numero]);
    return [$entrou, $p->cookies('rui')['PHPSESSID'] === $numero ? 'o mesmo' : 'outro', $dentro('anterior')];
};
vale('sessão da própria pessoa, com a senha de agora: o mesmo número', $retoma($vencida('rui')) === [true, 'o mesmo', true]);
$p->comCookies('visita', []); $p->ver('visita', 'login.php');
vale('sessão sem login: outro número', $retoma($p->cookies('visita')['PHPSESSID']) === [true, 'outro', false]);
vale('sessão de outra pessoa: outro número', $retoma($vencida('ana')) === [true, 'outro', false]);
$numero = $vencida('rui'); $db->execute("UPDATE users SET password = ? WHERE username = 'rui'", [password_hash('senha-nova-ficticia', PASSWORD_BCRYPT, ['cost' => 4])]);
vale('sessão aberta com a senha anterior: outro número', $retoma($numero, 'senha-nova-ficticia') === [true, 'outro', false]);

// ── sair, trocar senha, mudar cargo, remover ──
$p->entrar('ana', true); $antes = $p->cookies('ana'); $p->ver('ana', 'logout.php'); $p->comCookies('volta', $antes);
vale('sair encerra a sessão e o "manter logado" daquele aparelho', !$dentro('volta'));
$p->entrar('dona'); $p->entrar('ana', true); $semSessao('ana', 'celular');
vale('segundo aparelho entra pelo cookie', $dentro('celular'));
$p->enviar('dona', 'admin/users.php', ['action' => 'change_role', 'user_id' => $ana, 'new_role' => 'financeiro']); $passaMinuto(); $dentro('ana');
vale('cargo novo vale sem sair e entrar de novo', $p->ver('ana', 'refunds.php')['status'] === 200);
// cargo trocado com a tela de links aberta
$dono = $p->pessoa('socio', 'admin'); $p->entrar('socio'); $p->ver('socio', 'report_tokens.php');
$db->execute("INSERT INTO report_tokens (event_id, token, label) VALUES (1, 'link-ficticio', 'Link do evento')"); $link = (int)$db->fetch('SELECT id FROM report_tokens')['id'];
$p->enviar('dona', 'admin/users.php', ['action' => 'change_role', 'user_id' => $dono, 'new_role' => 'user']); $passaMinuto();
$r = [];
foreach ([['action' => 'list'], ['action' => 'create', 'account_id' => 'act_1', 'label' => 'Outro'], ['action' => 'toggle', 'id' => $link], ['action' => 'delete', 'id' => $link]] as $pedido) { $r[] = $p->api('socio', 'api/tokens.php', $pedido)['json']['error'] ?? null; $passaMinuto(); }
vale('links de relatório seguem o cargo atual', $r === array_fill(0, 4, 'Acesso negado') && $qtd('report_tokens WHERE active = 1') === 1);
vale('e quem é administrador continua usando', count($p->api('dona', 'api/tokens.php', ['action' => 'list'])['json']['tokens'] ?? []) === 1);
$acoes = file_get_contents(__DIR__ . '/../admin/users.php');
preg_match("/action'\\] === '(\\w*(?:senha|password)\\w*)'/i", $acoes, $m);
$p->enviar('dona', 'admin/users.php', ['action' => $m[1] ?? '', 'user_id' => $ana, 'new_password' => 'outra-senha-ficticia', 'password' => 'outra-senha-ficticia']); $passaMinuto();
vale('trocar a senha derruba as sessões e os cookies antigos', !$dentro('ana') && !$dentro('celular') && $qtd('remember_tokens WHERE user_id = ?', [$ana]) === 0);
vale('a senha nova entra', $p->entrar('ana', true, 'outra-senha-ficticia')['status'] === 302 && $dentro('ana'));
$p->enviar('dona', 'admin/users.php', ['action' => 'delete', 'user_id' => $ana]); $passaMinuto();
vale('usuário removido perde o acesso na hora', !$dentro('ana') && $qtd('users WHERE id = ?', [$ana]) === 0);
vale('quem administra segue dentro', $dentro('dona'));
// a própria senha: este navegador continua, com o "manter logado" refeito; os outros aparelhos caem
$eu = $qtd("users WHERE username = 'dona'") ? (int)$db->fetch("SELECT id FROM users WHERE username = 'dona'")['id'] : 0;
$p->entrar('dona', true); $semSessao('dona', 'tablet'); $dentro('tablet');
$p->enviar('dona', 'admin/users.php', ['action' => 'change_password', 'user_id' => $eu, 'new_password' => 'terceira-senha-ficticia']); $passaMinuto();
vale('trocar a própria senha não derruba este navegador', $dentro('dona'));
$semSessao('dona'); vale('e o "manter logado" dele continua valendo', $dentro('dona'));
vale('o outro aparelho precisa da senha nova', !$dentro('tablet'));
$p->entrar('dona', false, 'terceira-senha-ficticia'); $p->enviar('dona', 'admin/users.php', ['action' => 'change_password', 'user_id' => $eu, 'new_password' => 'quarta-senha-ficticia']);
vale('quem não usa "manter logado" não ganha um ao trocar a senha', $dentro('dona') && $qtd('remember_tokens WHERE user_id = ?', [$eu]) === 0);

// quem olha o cargo confere a sessão antes, para o cargo ser o de agora
$arvore = getenv('PAINEL_ARVORE') ?: dirname(__DIR__); $soltas = [];
foreach (glob($arvore . '/{,api/,admin/}*.php', GLOB_BRACE) as $f) {
    $c = file_get_contents($f);
    if (!preg_match('/Auth::(isAdmin|isChefe|getRole|getUserId|canAccess|getAllowedAccounts)\b/', $c, $cargo, PREG_OFFSET_CAPTURE)) continue;
    if (!preg_match('/Auth::(requireLogin|requireAdmin|isLoggedIn)\b/', $c, $sessao, PREG_OFFSET_CAPTURE) || $sessao[0][1] > $cargo[0][1]) $soltas[] = basename($f);
}
vale('toda página confere a sessão antes de olhar o cargo: ' . implode(', ', $soltas), !$soltas);

vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
