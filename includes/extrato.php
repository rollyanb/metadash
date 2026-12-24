<?php
// includes/extrato.php — confere as cobranças do extrato do banco com as transações do painel (api/match_transactions.php).

/**
 * Lê as linhas coladas. Aceita "21 de mai. 2026 FACEBK* ABC123 - R$ 608,14", "07/05 FACEBK *ABC123 3.415,83"
 * e "12/11/2026 FACEBK* ABC R$ 63,56". Linha sem data ou sem valor fica de fora.
 * $hoje (AAAA-MM-DD) resolve a data sem ano: extrato só tem passado, então dezembro lido em janeiro é do ano anterior.
 */
function lerExtrato(string $texto, string $hoje): array {
    $meses = ['jan' => 1, 'fev' => 2, 'mar' => 3, 'abr' => 4, 'mai' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'set' => 9, 'out' => 10, 'nov' => 11, 'dez' => 12];
    $itens = [];
    foreach (preg_split('/\r\n|\r|\n/', $texto) as $linha) {
        $linha = trim($linha);
        if (preg_match('/(\d{1,2})\s+de\s+(\w+)\.?\s+(?:de\s+)?(\d{4})/ui', $linha, $d)) {
            $mes = $meses[mb_strtolower(mb_substr($d[2], 0, 3))] ?? 0;
            $ano = (int)$d[3];
            $rotulo = $d[0];
            $valor = preg_match('/R\$\s*([\d.]+,\d{2})/', $linha, $v) ? $v[1] : null;
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})(?:\/(\d{4}|\d{2}))?\s+/', $linha, $d)) {
            $mes = (int)$d[2];
            $temAno = isset($d[3]) && $d[3] !== '';
            $ano = $temAno ? (int)(strlen($d[3]) === 2 ? '20' . $d[3] : $d[3]) : (int)substr($hoje, 0, 4);
            if (!$temAno && sprintf('%04d-%02d-%02d', $ano, $mes, $d[1]) > date('Y-m-d', strtotime($hoje . ' +1 day'))) $ano--;
            $rotulo = sprintf('%02d/%02d', $d[1], $mes) . ($temAno ? "/{$ano}" : '');
            $valor = preg_match('/([\d.]*\d,\d{2})\s*$/', $linha, $v) ? $v[1] : null;
        } else {
            continue;
        }
        if ($valor === null || !checkdate($mes, (int)$d[1], $ano)) continue;
        $itens[] = [
            'raw'      => $linha,
            'date'     => $rotulo,
            'date_sql' => sprintf('%04d-%02d-%02d', $ano, $mes, $d[1]),
            'code'     => preg_match('/FACEBK\s*\*?\s*([A-Z0-9]{6,})/i', $linha, $c) ? strtoupper($c[1]) : null,
            'amount'   => (float)str_replace(['.', ','], ['', '.'], $valor),
        ];
    }
    return $itens;
}

/**
 * Procura cada linha nas transações (mesmo valor, um dia de folga). $contas: null = todas.
 * Cada transação responde por uma linha só: duas cobranças iguais no banco e uma no painel deixam a segunda como não encontrada.
 * Linhas vindas da API têm o imposto calculado no painel e podem diferir 1 centavo da cobrança: servem para quem ficou sem nenhuma de valor igual.
 * Devolve, na ordem das linhas, as transações candidatas: nenhuma = não encontrada, mais de uma = ambígua.
 */
function casarExtrato($db, array $itens, ?array $contas): array {
    $filtro = ''; $doFiltro = [];
    if ($contas !== null) {
        $filtro = $contas ? ' AND t.account_id IN (' . implode(',', array_fill(0, count($contas), '?')) . ')' : ' AND 1=0';
        $doFiltro = array_values($contas);
    }
    $sql = "SELECT t.id, t.transaction_id, t.account_id, t.amount, t.transaction_date, a.account_name
            FROM transactions t LEFT JOIN ad_accounts a ON a.account_id = t.account_id
            WHERE t.transaction_date >= ? AND t.transaction_date < ? AND %s {$filtro}
            ORDER BY t.transaction_date, t.id LIMIT 50";
    $iguais = $quase = [];
    foreach ($itens as $i => $item) {
        $p = array_merge([date('Y-m-d', strtotime($item['date_sql'] . ' -1 day')), date('Y-m-d', strtotime($item['date_sql'] . ' +2 days')), $item['amount']], $doFiltro);
        $iguais[$i] = $db->fetchAll(sprintf($sql, 'ABS(t.amount - ?) < 0.005'), $p);
        $quase[$i]  = $db->fetchAll(sprintf($sql, "ABS(t.amount - ?) BETWEEN 0.005 AND 0.015 AND t.description = 'api_meta'"), $p);
    }
    $casadas = $usadas = [];
    $livres = function (array $lista) use (&$usadas) { return array_values(array_filter($lista, function ($t) use (&$usadas) { return !isset($usadas[$t['id']]); })); };
    // quem só tem uma candidata fica com ela; isso pode resolver as ambíguas que sobraram, até nada mais mudar.
    // As de 1 centavo entram uma por vez, para as de valor igual terem sempre a preferência.
    do {
        $mudou = false;
        foreach ([$iguais, $quase] as $folga => $candidatas) {
            if ($folga && $mudou) break;
            foreach ($itens as $i => $item) {
                if (isset($casadas[$i]) || ($folga && $livres($iguais[$i]))) continue;
                $lista = $livres($candidatas[$i]);
                if (count($lista) !== 1) continue;
                $casadas[$i] = $lista; $usadas[$lista[0]['id']] = true; $mudou = true;
                if ($folga) break;
            }
        }
    } while ($mudou);
    $pares = [];
    foreach ($itens as $i => $item) $pares[$i] = $casadas[$i] ?? ($livres($iguais[$i]) ?: $livres($quase[$i]));
    return $pares;
}
