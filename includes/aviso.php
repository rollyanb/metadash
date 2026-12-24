<?php
// includes/aviso.php — página com um aviso e uma saída, para endereço que não tem o que mostrar.

/** Usa o visual de 404.html, trocando só o título, a frase e o botão. $status: código HTTP da resposta. */
function telaAviso(string $titulo, string $frase, string $link, string $botao, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $h = function ($t) { return htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); };
    $partes = ['title' => $h($titulo) . ' · MetaDash', 'h1' => $h($titulo), 'p' => $h($frase), 'nav' => '<a href="' . $h($link) . '">' . $h($botao) . '</a>'];
    echo preg_replace_callback('#<(title|h1|p|nav)>.*?</\1>#s', function ($m) use ($partes) { return "<{$m[1]}>{$partes[$m[1]]}</{$m[1]}>"; }, file_get_contents(dirname(__DIR__) . '/404.html'));
    exit;
}
