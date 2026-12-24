<?php
// includes/cartao.php — forma de pagamento das cobranças da Meta (transações, PDF de cobranças, contas e usuários).

/** "N/D", "-", "ND" e vazio significam que não houve cartão. */
function temCartao($v) {
    $v = strtoupper(trim((string)$v));
    return $v !== '' && !in_array($v, ['N/D', 'ND', 'N/A', '-', '—', 'NULL']);
}

/**
 * A forma de pagamento como a pessoa lê. A API da Meta manda um código na frente: "1 •••• 1234" é cartão e "20 Saldo disponível" é o
 * saldo da conta. O recibo traz a bandeira: "MasterCard ···· 1234".
 */
function nomeCartao($v): string {
    $v = trim((string)$v);
    if (!temCartao($v)) return $v;
    if (preg_match('/^(.*?)[\s·•*]+(\d{4})$/u', $v, $m)) return (trim(preg_replace('/^\d+\b/', '', $m[1])) ?: 'Cartão') . ' •••• ' . $m[2];
    return preg_replace('/^\d+\s+/', '', $v);
}

/** O nome com o ícone certo: cartão termina com os 4 últimos números; "Saldo disponível" e crédito da conta, não. */
function formaPagamento($v): string { $n = nomeCartao($v); return (preg_match('/\d{4}$/', $n) ? '💳 ' : '💰 ') . $n; }

/**
 * Põe em cada linha (card_display) o nome da forma de pagamento. O mesmo cartão vem com a bandeira no recibo e só com o final na API:
 * fica um nome só, a não ser que haja duas bandeiras com o mesmo final.
 */
function nomearCartoes(array $linhas): array {
    $marcas = []; $final = '/^(.+) •••• (\d{4})$/u';
    foreach ($linhas as $i => $l) {
        $linhas[$i]['card_display'] = $nome = nomeCartao($l['card_display']);
        if (preg_match($final, $nome, $m) && $m[1] !== 'Cartão') $marcas[$m[2]][mb_strtolower($m[1])] = $marcas[$m[2]][mb_strtolower($m[1])] ?? $nome;
    }
    foreach ($linhas as $i => $l) {
        if (!preg_match($final, $l['card_display'], $m) || empty($marcas[$m[2]])) continue;
        $m1 = mb_strtolower($m[1]);
        if ($m[1] !== 'Cartão') $linhas[$i]['card_display'] = $marcas[$m[2]][$m1];
        elseif (count($marcas[$m[2]]) === 1) $linhas[$i]['card_display'] = reset($marcas[$m[2]]);
    }
    return $linhas;
}
