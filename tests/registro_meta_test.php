<?php
// Registro das falhas da Meta: diz qual pedido falhou e não guarda os valores de acesso do endereço. A Meta é simulada.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO meta_token (access_token, expires_at) VALUES ('chave-ficticia-atual', ?)", [date('Y-m-d H:i:s', time() + 5 * 86400)]);   // vence em 5 dias: a rotina tenta renovar
$p->pessoa('dona', 'admin'); $p->entrar('dona');
// só na cópia: sem a espera entre uma tentativa e outra
$arq = $p->pasta . '/public_html/includes/meta_api.php';
file_put_contents($arq, preg_replace('/\bsleep\(\$try[^;]*\);/', '', $codigo = file_get_contents($arq), 1, $n)); vale('a espera saiu da cópia', $n === 1);

$valores = ['chave-ficticia-atual', 'chave-ficticia-colada', 'codigo-ficticio', 'segredo-ficticio-do-app'];
/** Com o registro vazio, faz o pedido e confere tabela e arquivo: as falhas esperadas estão lá, com os nomes e sem os valores. */
$confere = function (string $nome, int $falhas, array $nomes, callable $faz) use ($p, $db, $valores) {
    $db->execute('DELETE FROM app_errors'); file_put_contents($p->pasta . '/erros.log', '');
    $faz();
    $onde = ['tabela' => implode("\n", array_map(function ($l) { return $l['message'] . ' ' . $l['context']; }, $db->fetchAll('SELECT message, context FROM app_errors'))), 'arquivo' => file_get_contents($p->pasta . '/erros.log')];
    foreach ($onde as $lugar => $texto) {
        $tem = substr_count($texto, 'Meta API falhou') === $falhas && !array_filter($nomes, function ($x) use ($texto) { return strpos($texto, "$x=***") === false; });
        $sobra = array_filter($valores, function ($v) use ($texto) { return strpos($texto, $v) !== false; });
        vale("$nome, $lugar: $falhas falha(s) com o pedido e sem os valores" . ($sobra ? ' (' . count($sobra) . ' valor(es) no texto)' : ''), $tem && !$sobra);
    }
};
$p->externo([['.', 500, 'fora do ar']]);
foreach (['resposta que não se entende', 'sem conexão'] as $modo) {
    if ($modo === 'sem conexão') file_put_contents($arq, str_replace($p->urlExterna, 'http://127.0.0.1:9', file_get_contents($arq)));
    $confere("$modo, abrir Configurações", 1, ['input_token', 'access_token'], function () use ($p) { $p->ver('dona', 'settings.php'); });
    $confere("$modo, colar a chave", 3, ['client_secret', 'fb_exchange_token', 'input_token', 'access_token'], function () use ($p) { $p->enviar('dona', 'settings.php', ['manual_token' => 'chave-ficticia-colada']); });
    preg_match('/state=([0-9a-f]{32})/', $p->ver('dona', 'settings.php')['corpo'], $m);
    $confere("$modo, voltar do login da Meta", 1, ['client_secret', 'code'], function () use ($p, $m) { $p->ver('dona', 'settings.php?code=codigo-ficticio&state=' . ($m[1] ?? '')); });
    $confere("$modo, rotina de renovação", 2, ['input_token', 'access_token', 'client_secret', 'fb_exchange_token'], function () use ($p) { $p->tarefa('cron/refresh_token.php'); });
}
vale('a chave em uso não mudou', array_column($db->fetchAll('SELECT access_token FROM meta_token'), 'access_token') === ['chave-ficticia-atual']);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
