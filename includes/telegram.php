<?php
// includes/telegram.php — envio de mensagem pelo bot do Telegram (cron/notify.php).

/** Devolve null quando o Telegram confirma a entrega; senão, o motivo. */
function telegramEnviar(string $token, string $chat, string $texto): ?string {
    $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['chat_id' => $chat, 'text' => $texto, 'parse_mode' => 'HTML']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resposta = curl_exec($ch);
    curl_close($ch);
    $r = is_string($resposta) ? json_decode($resposta, true) : null;
    if (!empty($r['ok'])) return null;
    return is_array($r) ? (string)($r['description'] ?? 'recusado sem motivo') : 'sem resposta';
}

/**
 * Junta os blocos (conta => texto) em mensagens que cabem no limite de 4096 caracteres do Telegram, sem cortar conta ao meio.
 * Devolve [[texto, contas da mensagem], …]; o cabeçalho vai na primeira e o rodapé na última.
 */
function telegramMensagens(string $cabecalho, array $blocos, string $rodape, int $limite = 3500): array {
    $mensagens = []; $texto = $cabecalho; $contas = [];
    foreach ($blocos as $conta => $bloco) {
        if ($contas && mb_strlen($texto . $bloco) > $limite) { $mensagens[] = [$texto, $contas]; $texto = ''; $contas = []; }
        $texto .= $bloco . "\n"; $contas[] = (string)$conta;
    }
    $mensagens[] = [$texto . $rodape, $contas];
    return $mensagens;
}
