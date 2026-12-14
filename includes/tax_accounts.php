<?php
// includes/tax_accounts.php — contas pagas em dólar, sobre as quais não há imposto da Meta.
// Conta com moeda USD na Meta entra sozinha; o admin ainda pode marcar em Configurações
// uma conta em real que seja paga em dólar. O nome da conta não vale.
require_once __DIR__ . '/tax_helper.php';

// Explicação ao cliente, junto ao valor investido (texto do dono).
const TEXTO_CONTA_DOLAR = 'Este é o valor investido nos anúncios. Como a conta é paga em dólar, não há imposto da Meta. O único imposto é o do seu cartão de crédito, cobrado diretamente na fatura.';
// Valor com uma parte em dólar e outra não: a frase vale só para a parte em dólar.
const TEXTO_CONTA_DOLAR_MISTO = 'Parte deste valor é paga em dólar. Sobre essa parte não há imposto da Meta: o único imposto é o do seu cartão de crédito, cobrado diretamente na fatura.';

/** $tax: retorno de calcMetaTaxParcial. $outraFonte: o valor soma gasto que não é da conta Meta (TikTok). '' = nada a explicar. */
function textoContaDolar(array $tax, bool $outraFonte = false): string {
    $todo = !empty($tax['sem_imposto']) || (($tax['isento'] ?? 0) > 0 && $tax['total'] <= 0);
    if (!empty($tax['cartao'])) {          // percentual do cartão informado pela agência
        $p = fmtPct($tax['pct']);
        return ($todo && !$outraFonte ? 'Este é o valor investido nos anúncios. Como a conta é paga em dólar, não há cobrança de imposto da Meta. '
                    : 'Parte deste valor é paga em dólar. Sobre essa parte não há cobrança de imposto da Meta. ')
            . "O imposto de $p é o do cartão de crédito, informado pela agência e calculado sobre o valor gasto em dólar; não é uma cobrança da Meta.";
    }
    if ($todo) return $outraFonte ? TEXTO_CONTA_DOLAR_MISTO : TEXTO_CONTA_DOLAR;
    return ($tax['isento'] ?? 0) > 0 ? TEXTO_CONTA_DOLAR_MISTO : '';
}

/** Quadro de investimento sem linha de imposto: tudo o que há nele é isento. */
function semQuadroImposto(array $tax): bool {
    if (!empty($tax['cartao'])) return false;          // há imposto do cartão a mostrar
    return !empty($tax['sem_imposto']) || (($tax['isento'] ?? 0) > 0 && ($tax['total'] ?? 0) <= 0);
}

/** "15", "15,5" ou "15.5" de 0 a 100; vazio = 0. null = inválido. */
function lerPercentual($texto): ?float {
    $t = trim((string)$texto);
    if ($t === '') return 0.0;
    if (!preg_match('/^\d{1,3}([.,]\d{1,2})?$/', $t)) return null;
    $v = (float)str_replace(',', '.', $t);
    return $v <= 100 ? $v : null;
}

function fmtPct($p): string {
    return rtrim(rtrim(number_format((float)$p, 2, ',', '.'), '0'), ',') . '%';
}

/** Percentual gravado em system_settings. Sem registro: $padrao. */
function pctSalvo($db, string $chave, float $padrao = 0.0): float {
    try {
        $r = $db->fetch("SELECT `value` AS v FROM system_settings WHERE `key`=?", [$chave]);
    } catch (PDOException $e) {
        if (preg_match('/no such table|doesn\'t exist/i', $e->getMessage())) return $padrao;
        throw $e;          // erro de banco não pode mudar o número do cliente em silêncio
    }
    return $r ? (float)$r['v'] : $padrao;
}

function salvarPct($db, string $chave, float $pct): void {
    // `key` é a chave primária: troca numa instrução só (MariaDB e SQLite)
    $db->execute("REPLACE INTO system_settings (`key`,`value`) VALUES (?,?)", [$chave, (string)$pct]);
}

/** Imposto do cartão sobre a parte paga em dólar (a isenta da Meta). 0% ou sem dólar: nada muda. */
function aplicarImpostoCartao(array $tax, float $pct): array {
    $cartao = round((float)($tax['isento'] ?? 0) * $pct / 100, 2);
    if ($cartao <= 0) return $tax;
    $tax['pct'] = $pct;
    $tax['cartao'] = $cartao;
    $tax['total_geral'] = round($tax['total_geral'] + $cartao, 2);
    return $tax;
}

/** Cartões de investimento com imposto do cartão: [rótulo, valor, explicação] já em texto. */
function cartoesImpostoCartao(array $tax, float $gasto, bool $tiktok = false): array {
    $r = function ($v) { return 'R$ ' . number_format((float)$v, 2, ',', '.'); };
    $p = fmtPct($tax['pct']);
    $total = 'Valor gasto em anúncios + imposto';
    if (($tax['total'] ?? 0) > 0) return [
        ['Anúncios em dólar', $r($tax['isento']), 'Sem cobrança de imposto da Meta'],
        ['Anúncios em real', $r($gasto - $tax['isento']), 'Parte com imposto da Meta'],
        ['Imposto da Meta', $r($tax['total']), 'Só sobre a parte em real'],
        ["Imposto do cartão ($p)", $r($tax['cartao']), 'Só sobre a parte em dólar'],
        ['Anúncios + imposto', $r($tax['total_geral']), $tiktok ? 'Dólar + real + TikTok + impostos' : 'Dólar + real + impostos'],   // rótulo curto: são 5 cartões lado a lado
    ];
    return [
        ['Valor gasto em anúncios', $r($gasto), 'Tráfego pago'],
        [$total, $r($tax['total_geral']), 'Inclui ' . $r($tax['cartao']) . " de imposto do cartão ($p)"],
    ];
}

/** Caixa desabilitada (USD) não vai no envio: a marcação manual que já existe segue em campo oculto. */
function marcacaoPreservada(array $contas): string {
    $h = '';
    foreach ($contas as $c)
        if (strtoupper((string)($c['currency'] ?? '')) === 'USD' && !empty($c['sem_imposto_meta']))
            $h .= '<input type="hidden" name="sem_imposto[]" value="' . htmlspecialchars($c['account_id']) . '">';
    return $h;
}

/**
 * Quadro ROAS e ROI. $gasto = anúncios, sem imposto; 'total_geral' de $tax = anúncios + imposto.
 * Devolve ['cartoes' => [[rótulo, valor, explicação]], 'nota' => texto]. Sem faturamento ou gasto: só a nota, nunca 0x.
 */
function quadroRetorno(float $faturamento, float $gasto, array $tax): array {
    if ($faturamento <= 0) return ['cartoes' => [], 'nota' => 'ROAS e ROI: sem faturamento informado.'];
    if ($gasto <= 0) return ['cartoes' => [], 'nota' => 'ROAS e ROI: sem gasto em anúncios no período.'];
    $n = function ($v, $c) { return number_format($v, $c, ',', '.'); };
    $roas = function ($g) use ($faturamento, $n) { return $n($faturamento / $g, 2) . 'x'; };
    $roi = function ($g) use ($faturamento, $n) { return $n(($faturamento - $g) / $g * 100, 1) . '%'; };
    $eRoas = 'Quanto voltou para cada R$ 1,00 gasto';
    $eRoi = 'Quanto sobrou, em %, sobre o gasto';
    $origem = 'Faturamento de R$ ' . $n($faturamento, 2) . ', atribuído pela Meta.';
    if (semQuadroImposto($tax)) return [
        'cartoes' => [['ROAS', $roas($gasto), $eRoas], ['ROI', $roi($gasto), $eRoi]],
        'nota' => $origem . ' O ROI desconta só a mídia, não outros custos do evento.'];
    $com = (float)$tax['total_geral'];
    return ['cartoes' => [
            ['ROAS sem imposto', $roas($gasto), $eRoas], ['ROAS com imposto', $roas($com), $eRoas],
            ['ROI sem imposto', $roi($gasto), $eRoi], ['ROI com imposto', $roi($com), $eRoi]],
        'nota' => $origem . ' ROI = (faturamento - gasto) ÷ gasto; com imposto, o gasto soma o imposto'
            . (!empty($tax['cartao'])
                ? ' do cartão (' . fmtPct($tax['pct']) . ' sobre a parte em dólar)' . ($tax['total'] > 0 ? ' e o da Meta sobre a parte em real' : '')
                : (($tax['isento'] ?? 0) > 0 ? ', que incide só sobre a parte em real' : ''))
            . '. Desconta só mídia e imposto, não outros custos do evento.'];
}

/** Gasto com parte em dólar e parte em real: os três valores a mostrar separados. null = não é misto. */
function partesContaMista(array $tax, float $gasto): ?array {
    $isento = (float)($tax['isento'] ?? 0);
    if ($isento <= 0 || ($tax['total'] ?? 0) <= 0) return null;
    return ['dolar' => round($isento, 2), 'real' => round($gasto - $isento, 2), 'imposto' => (float)$tax['total']];
}

/** IDs sem imposto: moeda USD ou marcados à mão. Sem a migração da marcação vale só a moeda. */
function contasSemImposto($db): array {
    try {
        $usd = [];
        try {
            $usd = array_column($db->fetchAll("SELECT account_id FROM ad_accounts WHERE UPPER(currency) = 'USD'"), 'account_id');
        } catch (PDOException $e) {
            if (!colunaInexistente($e)) throw $e;
        }
        $marcadas = [];
        try {
            $marcadas = array_column($db->fetchAll("SELECT account_id FROM ad_accounts WHERE sem_imposto_meta = 1"), 'account_id');
        } catch (PDOException $e) {
            if (!colunaInexistente($e)) throw $e;
        }
        return array_values(array_unique(array_merge($usd, $marcadas)));
    } catch (PDOException $e) {
        // Qualquer outro erro não pode virar imposto em silêncio: quem chamou fica sem resultado.
        error_log('contasSemImposto: ' . $e->getMessage());
        throw $e;
    }
}

/** MySQL: SQLSTATE 42S22 ("Unknown column"). SQLite (testes): "no such column". */
function colunaInexistente(PDOException $e): bool {
    return (string)$e->getCode() === '42S22' || strpos($e->getMessage(), 'no such column') !== false;
}

/** true só quando o escopo tem contas e TODAS estão marcadas (não depende de haver gasto). */
function escopoTodoSemImposto($db, array $contasDoEscopo): bool {
    $contasDoEscopo = array_filter(array_unique($contasDoEscopo));
    return $contasDoEscopo && !array_diff($contasDoEscopo, contasSemImposto($db));
}

/** Contas do evento: as das campanhas vinculadas; sem nenhum dado delas, as vinculadas ao evento. */
function contasDoEvento($db, int $eventId, array $campaignIds): array {
    $contas = [];
    if ($campaignIds) {
        $ph = implode(',', array_fill(0, count($campaignIds), '?'));
        $contas = array_column($db->fetchAll("SELECT DISTINCT account_id FROM campaign_snapshots WHERE campaign_id IN ($ph)", array_values($campaignIds)), 'account_id');
    }
    if (!$contas) $contas = array_column($db->fetchAll("SELECT account_id FROM event_accounts WHERE event_id=?", [$eventId]), 'account_id');
    if (!$contas) $contas = array_column($db->fetchAll("SELECT account_id FROM events WHERE id=?", [$eventId]), 'account_id');
    return $contas;
}

/**
 * Gasto das contas marcadas, por dia: [data => valor].
 * $tabela precisa ter campaign_id, account_id, snapshot_date e spend.
 */
function gastoSemImpostoPorDia($db, array $campaignIds, $inicio = null, $fim = null, $tabela = 'campaign_snapshots'): array {
    $contas = contasSemImposto($db);
    if (!$contas || !$campaignIds) return [];
    $tabela = $tabela === 'campaign_conversion_snapshots' ? $tabela : 'campaign_snapshots';
    $sql = "SELECT snapshot_date, SUM(spend) total FROM $tabela WHERE campaign_id IN ("
         . implode(',', array_fill(0, count($campaignIds), '?')) . ") AND account_id IN ("
         . implode(',', array_fill(0, count($contas), '?')) . ")";
    $args = array_merge(array_values($campaignIds), $contas);
    if ($inicio !== null && $fim !== null) {
        $sql .= " AND snapshot_date BETWEEN ? AND ?";
        array_push($args, $inicio, $fim);
    }
    $out = [];
    foreach ($db->fetchAll($sql . " GROUP BY snapshot_date", $args) as $r) $out[$r['snapshot_date']] = (float)$r['total'];
    return $out;
}

/**
 * Imposto quando parte do gasto é isenta: incide só sobre o resto.
 * 'total_geral' sempre inclui a parte isenta; 'sem_imposto' = nada foi tributado.
 */
function calcMetaTaxParcial(float $gasto, float $isento, bool $escopoIsento = false): array {
    $isento = max(0, min($isento, $gasto));
    $t = calcMetaTax(round($gasto - $isento, 2));
    $t['total_geral'] += $isento;
    $t['isento'] = round($isento, 2);
    $t['sem_imposto'] = $escopoIsento && $t['total'] <= 0;
    return $t;
}

/** Grava a lista completa de contas isentas (as demais voltam a ter imposto). */
function salvarContasSemImposto($db, array $ids): void {
    $ids = array_values(array_filter(array_map('strval', $ids), 'strlen'));
    if (!$ids) { $db->execute("UPDATE ad_accounts SET sem_imposto_meta = 0"); return; }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $db->execute("UPDATE ad_accounts SET sem_imposto_meta = CASE WHEN account_id IN ($ph) THEN 1 ELSE 0 END", $ids);
}

/**
 * Valores em dólar gravados (spend_original, revenue_original) e a cotação de cada dia.
 * Só lê o que o sync guardou; não cria cotação. null = nada em dólar ou banco sem as colunas.
 */
function dolarValores($db, string $tabela, string $onde, array $args): ?array {
    // ad_creative_snapshots guarda só o gasto original: sem faturamento em dólar nem cotação
    $cols = $tabela === 'ad_creative_snapshots' ? '0 AS revenue, 0 AS revenue_original, NULL AS fx_rate' : 'revenue, revenue_original, fx_rate';
    try {
        $linhas = $db->fetchAll("SELECT account_id, snapshot_date, spend, spend_original, currency, {$cols}
                                 FROM {$tabela} WHERE {$onde}", $args);
    } catch (PDOException $e) {
        if (preg_match('/no such column|Unknown column|no such table|doesn\'t exist/i', $e->getMessage())) return null;
        throw $e;
    }
    $moedas = [];
    foreach ($db->fetchAll("SELECT account_id, currency FROM ad_accounts") as $c) $moedas[$c['account_id']] = $c['currency'];
    $v = ['gasto_brl' => 0.0, 'gasto_usd' => 0.0, 'receita_brl' => 0.0, 'receita_usd' => 0.0, 'pendentes' => [], 'dias' => [], 'outra_moeda' => false];
    foreach ($linhas as $l) {
        $moeda = strtoupper($l['currency'] ?: ($moedas[$l['account_id']] ?? ''));
        if ($moeda !== 'USD') { if ($l['spend'] > 0) $v['outra_moeda'] = true; continue; }
        if ($l['spend_original'] === null) {
            if ($l['spend'] > 0 || $l['revenue'] > 0) $v['pendentes'][$l['snapshot_date']] = true;
            continue;
        }
        $v['gasto_brl'] += $l['spend']; $v['gasto_usd'] += $l['spend_original'];
        $v['receita_brl'] += $l['revenue']; $v['receita_usd'] += $l['revenue_original'];
        if ($l['spend'] > 0 || $l['revenue'] > 0) $v['dias'][$l['snapshot_date']][(string)(float)$l['fx_rate']] = (float)$l['fx_rate'];   // todas as taxas do dia
    }
    if (!$v['dias'] && !$v['pendentes']) return null;
    $v['fontes'] = fontesDoCambio($db, $v['dias']);
    return $v;
}

/** De onde veio a cotação de cada dia: confere o valor do snapshot com o de fx_rates e das Configurações. */
function fontesDoCambio($db, array $dias): array {
    if (!$dias) return [];
    $rotulo = ['api' => 'busca automática de câmbio (API)', 'manual' => 'cotação informada manualmente',
               'fallback' => 'última cotação repetida (fim de semana ou feriado)'];
    $gravadas = []; $fixa = 0.0;
    try {
        foreach ($db->fetchAll("SELECT rate_date, rate, source FROM fx_rates WHERE currency='USD' AND rate_date BETWEEN ? AND ?",
                [min(array_keys($dias)), max(array_keys($dias))]) as $r) $gravadas[$r['rate_date']] = $r;
    } catch (PDOException $e) {}
    try {
        $c = [];
        foreach ($db->fetchAll("SELECT `key` k, `value` v FROM system_settings WHERE `key` IN ('fx_mode','fx_fixed_usd')") as $r) $c[$r['k']] = $r['v'];
        if (($c['fx_mode'] ?? '') === 'manual') $fixa = (float)str_replace(',', '.', $c['fx_fixed_usd'] ?? '0');
    } catch (PDOException $e) {}
    $fontes = [];
    foreach ($dias as $dia => $taxas) {
        $r = $gravadas[$dia] ?? null;
        $doDia = [];
        foreach ((array)$taxas as $taxa) {
            if ($fixa > 0 && abs($taxa - $fixa) < 0.00005) $f = 'cotação fixa definida nas Configurações';
            elseif ($r && abs($taxa - (float)$r['rate']) < 0.00005) $f = $rotulo[$r['source']] ?? $r['source'];
            else $f = 'fonte não registrada';
            $doDia[$f] = true;
        }
        foreach ($doDia as $f => $x) $fontes[$f] = ($fontes[$f] ?? 0) + 1;
    }
    return $fontes;
}

/** Frase do relatório com US$, R$ e cotação. '' = nada a mostrar. */
function frasesDolar(?array $v): string {
    if (!$v) return '';
    if ($v['pendentes']) return 'Câmbio pendente em ' . count($v['pendentes']) . ' dia(s): o valor desses dias ainda não foi convertido para real. '
        . 'Os totais em real podem estar errados até a conversão, por isso os valores em dólar não aparecem.';
    $n = function ($x, $c = 2) { return number_format($x, $c, ',', '.'); };
    $t = ($v['outra_moeda'] ? 'Parte em dólar' : 'Conta em dólar') . ': gasto US$ ' . $n($v['gasto_usd']) . ' = R$ ' . $n($v['gasto_brl']);
    if ($v['receita_usd'] > 0) $t .= '; faturamento US$ ' . $n($v['receita_usd']) . ' = R$ ' . $n($v['receita_brl']);
    $todas = [];
    foreach ($v['dias'] as $doDia) foreach ((array)$doDia as $x) $todas[] = $x;
    $taxas = array_filter($todas);
    if (!$taxas) return $t . '. Cotação usada não registrada.';
    $a = $n(min($taxas), 4); $b = $n(max($taxas), 4);
    // só afirma "cotação daquele dia" quando todos os dias têm registro próprio em fx_rates
    $comprovado = count($taxas) === count($todas)
        && !array_diff(array_keys($v['fontes']), ['busca automática de câmbio (API)', 'cotação informada manualmente']);
    $t .= ($comprovado ? '. Cada dia foi convertido pela cotação registrada para aquele dia: ' : '. Cotação usada na conversão: ')
        . ($a === $b ? "R$ $a por US$." : "de R$ $a a R$ $b por US$.");
    if (count($taxas) < count($todas)) $t .= ' Há dias sem cotação registrada.';
    $f = [];
    foreach ($v['fontes'] as $nome => $q) $f[] = count($v['fontes']) > 1 ? "$nome ($q dia(s))" : $nome;
    return $t . ' Fonte da cotação: ' . implode('; ', $f) . '.';
}
