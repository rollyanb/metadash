<?php
// includes/event_diagnostico.php — onde a contagem mais cai no funil do evento.
// Regras e textos: regras-diagnostico.md (Tráfego). Só campanhas de vendas (ver funilTotais).
require_once __DIR__ . '/funil.php';

/** Nomes das cinco etapas desenhadas, na ordem. */
const EV_ETAPAS = [
    ['Clique no link', 'cliques no anúncio'],
    ['Abriu a página', 'carregamentos da página'],
    ['Carrinho', 'adições ao carrinho'],
    ['Início do checkout', 'inícios de pagamento'],
    ['Compra', 'compras registradas'],
];

// Mínimos do evento (mesmos de event_performance.php)
const EV_MIN_DIAS = 3, EV_MIN_GASTO = 50, EV_MIN_CONV = 10;
const EV_MIN_ETAPA = 100;     // (proposta do Tráfego) etapa anterior mínima
const EV_PARECIDAS = 5;       // (proposta) pontos entre as duas maiores quedas
const EV_ABAIXO = 0.20;       // (proposta) taxa 20% menor que a anterior

/** Seis totais de funilTotais() → cinco etapas desenhadas ("viu o conteúdo" não entra). */
function evFunilCinco(array $totais): array {
    $out = [];
    foreach (['cliques', 'pagina', 'carrinho', 'checkout', 'compras'] as $k) $out[] = $totais[$k] ?? null;
    return $out;
}

/** Textos da passagem que chega na etapa $i (1..4). $n = quantos a cada 100. */
function evTextos(int $i, string $n): array {
    $t = [
        1 => ["De cada 100 cliques no anúncio, $n carregaram a página.",
              'A página demora para abrir no celular; o link leva a um endereço que redireciona; o toque foi sem querer.',
              'Abrir o link do anúncio no celular, usando 4G, e contar quanto demora; ver se ele chega direto na página do evento.',
              'Deixar a página mais leve (imagens menores, menos elementos) e usar o endereço final no anúncio.'],
        2 => ["De cada 100 aberturas da página, $n colocaram ingresso no carrinho.",
              'Preço ou taxa acima do que o público esperava; faltam informações (data, local, atrações, setores); o botão de compra não aparece de cara; o anúncio trouxe um público com pouco interesse.',
              'Se a página mostra data, local, atrações, preço e taxas sem precisar rolar muito; se o anúncio promete o mesmo que a página entrega.',
              'Botão de compra no topo, informações essenciais visíveis, lote atual e quando vira (somente se for verdade).'],
        3 => ["De cada 100 carrinhos, $n começaram o pagamento.",
              'A taxa aparece só no carrinho e surpreende; o site exige cadastro antes de continuar; o botão para continuar não está claro.',
              'Fazer o caminho até o pagamento (sem concluir) e anotar onde aparecem a taxa e o cadastro.',
              'Mostrar o valor total antes; pedir menos dados.'],
        4 => ["De cada 100 pagamentos iniciados, $n viraram compra. As compras incluem as atribuídas após o anúncio ser apenas visto.",
              'Faltam formas de pagamento (Pix, parcelamento); pagamento recusado; Pix gerado e não pago; o formulário é longo; a compra aconteceu e o pixel não registrou.',
              'Quais formas de pagamento existem; pedir à plataforma de ingressos as recusas e os Pix não pagos; comparar com as vendas reais.',
              'Pix em destaque, parcelamento, lembrar quem gerou o Pix e não pagou (se a plataforma permitir).'],
    ];
    return [['Fato', [$t[$i][0]]], ['Pode ser', [$t[$i][1]]], ['O que conferir', [$t[$i][2]]], ['O que melhorar', [$t[$i][3]]]];
}

/** Passagem i-1 → i: taxa (0..1) se válida, senão o motivo: 'sem', 'poucos' ou 'fora'. */
function evPassagem(array $v, int $i) {
    $a = $v[$i - 1]; $b = $v[$i];
    if ($a === null || $b === null) return 'sem';
    // etapa menor que alguma posterior está fora do caminho: não vale a passagem que chega nem a que sai
    $depois = array_filter(array_slice($v, $i + 1), function ($x) use ($b) { return $x !== null && $x > $b; });
    if ($b > $a || $depois) return 'fora';
    if ($a < EV_MIN_ETAPA) return 'poucos';
    return $b / $a;
}

/** Passa no mínimo do evento? $c = ['dias','gasto'] e o funil de cinco etapas. */
function evMinimo(array $v, array $c): bool {
    return ($c['dias'] ?? 0) >= EV_MIN_DIAS && ($c['gasto'] ?? 0) >= EV_MIN_GASTO
        && max((int)($v[4] ?? 0), (int)($v[3] ?? 0)) >= EV_MIN_CONV;
}

/**
 * $v: cinco etapas (int|null). $c: ['incompleto'=>bool, 'dias'=>int, 'gasto'=>float, 'bilheteria'=>?int,
 * 'sem_vendas'=>bool, 'semana'=>?['v'=>cinco,'dias','gasto','incompleto'], 'anterior'=>idem].
 * 'parcial' na volta: alguma passagem ficou de fora do cálculo.
 * Devolve ['etapas'=>[índices 1..4], 'perdas'=>[['etapa','titulo','blocos']], 'frases'=>[...]].
 */
function eventDiagnostico(array $v, array $c): array {
    $nada = function (array $frases) { return ['etapas' => [], 'perdas' => [], 'frases' => $frases, 'parcial' => false]; };
    if (!empty($c['sem_vendas'])) return $nada(['Este evento não tem campanhas de vendas vinculadas. Sem diagnóstico.']);
    // sem clique ou página no período não se aponta queda só entre as etapas que sobraram
    if (!empty($c['incompleto']) || $v[0] === null || $v[1] === null) return $nada(['Dados incompletos neste período. Sem diagnóstico.']);
    $poucos = 'Poucos dados para apontar um gargalo. Aparece quando houver mais movimento.';
    if (!evMinimo($v, $c)) return $nada([$poucos]);

    $quedas = []; $frases = [];
    for ($i = 1; $i <= 4; $i++) {
        $p = evPassagem($v, $i);
        $nome = EV_ETAPAS[$i - 1][0] . ' → ' . EV_ETAPAS[$i][0];
        if ($p === 'fora') $frases[] = "$nome: a contagem desta etapa não segue o caminho do comprador.";
        elseif ($p === 'poucos') $frases[] = "$nome: poucos dados.";
        elseif ($p === 'sem') $frases[] = "$nome: sem dado.";
        else $quedas[$i] = (1 - $p) * 100;
    }
    if (!$quedas) return $nada(array_merge($frases, [$poucos]));
    $parcial = count($quedas) < 4;
    if ($parcial) $frases[] = 'Há passagens fora do cálculo: a indicação vale só entre as avaliadas.';
    arsort($quedas);
    $ordem = array_keys($quedas);
    $etapas = [$ordem[0]];
    if (isset($ordem[1]) && $quedas[$ordem[0]] - $quedas[$ordem[1]] < EV_PARECIDAS) { $etapas[] = $ordem[1]; sort($etapas); }

    $perdas = [];
    foreach ($etapas as $i) {
        $blocos = evTextos($i, number_format($v[$i] / $v[$i - 1] * 100, 0, ',', '.'));
        // vendas lançadas são ingressos e compras são pedidos: não se comparam, só lembra de conferir
        if ($i === 4 && ($c['bilheteria'] ?? 0) > 0)
            $blocos[2][1][] = 'Há ' . number_format($c['bilheteria'], 0, ',', '.') . ' vendas lançadas no período (em ingressos, não em pedidos).';
        // comparação com o próprio evento: últimos 7 dias contra os 7 anteriores
        $comp = 'Sem base de comparação: é onde a contagem mais cai' . ($parcial ? ' entre as passagens avaliadas.' : '.');
        $s = $c['semana'] ?? null; $a = $c['anterior'] ?? null;
        if ($s && $a && empty($s['incompleto']) && empty($a['incompleto']) && evMinimo($s['v'], $s) && evMinimo($a['v'], $a)) {
            $ps = evPassagem($s['v'], $i); $pa = evPassagem($a['v'], $i);
            if (is_numeric($ps) && is_numeric($pa) && $pa > 0)
                $comp = 'Nos últimos 7 dias, ' . ($ps <= $pa * (1 - EV_ABAIXO) ? 'abaixo do' : ($ps >= $pa * (1 + EV_ABAIXO) ? 'acima do' : 'parecido com o'))
                      . ' seu histórico (os 7 dias anteriores).';
        }
        $blocos[0][1][] = $comp;
        $perdas[] = ['etapa' => $i, 'titulo' => EV_ETAPAS[$i - 1][0] . ' → ' . EV_ETAPAS[$i][0], 'blocos' => $blocos];
    }
    return ['etapas' => array_column($perdas, 'etapa'), 'perdas' => $perdas, 'frases' => $frases, 'parcial' => $parcial];
}

/** Lê do banco o que as verificações precisam, só das campanhas de vendas. */
function evContexto($db, int $eventId, string $de, string $ate): array {
    $camps = $db->fetchAll("SELECT campaign_id FROM event_campaigns WHERE event_id=? AND objective IN (" . FUNIL_VENDAS . ")", [$eventId]);
    if (!$camps) return ['sem_vendas' => true];
    $ids = array_values(array_unique(array_column($camps, 'campaign_id')));
    $ph = implode(',', array_fill(0, count($ids), '?'));

    // hoje fica de fora da conferência de buraco (as duas coletas rodam em horas diferentes)
    $fechado = date('Y-m-d', strtotime('-1 day'));
    $periodo = function (string $ini, string $fim) use ($db, $ids, $ph, $fechado) {
        $r = $db->fetch("SELECT COUNT(DISTINCT snapshot_date) dias, SUM(spend) gasto FROM campaign_snapshots
                         WHERE campaign_id IN ($ph) AND spend > 0 AND snapshot_date BETWEEN ? AND ?", array_merge($ids, [$ini, $fim]));
        // dia com gasto e sem registro de conversão é buraco na coleta
        $falta = $db->fetch("SELECT COUNT(*) n FROM campaign_snapshots s WHERE s.campaign_id IN ($ph) AND s.spend > 0
                             AND s.snapshot_date BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM campaign_conversion_snapshots k
                             WHERE k.campaign_id = s.campaign_id AND k.snapshot_date = s.snapshot_date)", array_merge($ids, [$ini, min($fim, $fechado)]));
        return ['dias' => (int)($r['dias'] ?? 0), 'gasto' => (float)($r['gasto'] ?? 0), 'incompleto' => (int)($falta['n'] ?? 0) > 0];
    };
    $c = $periodo($de, $ate);

    try {
        $r = $db->fetch("SELECT SUM(total_sales) t FROM event_daily_sales WHERE event_id=? AND sale_date BETWEEN ? AND ?", [$eventId, $de, $ate]);
        $c['bilheteria'] = (int)($r['t'] ?? 0);
    } catch (Throwable $e) {}

    $dia = function (int $n) use ($ate) { return date('Y-m-d', strtotime("$ate -$n day")); };
    foreach (['semana' => [$dia(6), $ate], 'anterior' => [$dia(13), $dia(7)]] as $k => $p)
        $c[$k] = $periodo($p[0], $p[1]) + ['v' => evFunilCinco(funilTotais($db, $p[0], $p[1], ['evento' => $eventId]))];
    return $c;
}

/** Funil (seis totais) e diagnóstico do evento no período. */
function evFunilEvento($db, int $eventId, string $de, string $ate): array {
    try {
        $funil = funilTotais($db, $de, $ate, ['evento' => $eventId]);
        return [$funil, eventDiagnostico(evFunilCinco($funil), evContexto($db, $eventId, $de, $ate))];
    } catch (Throwable $e) {
        return [array_fill_keys(array_keys(FUNIL_ETAPAS), null), ['etapas' => [], 'perdas' => [], 'frases' => ['Sem dados de funil para este evento.']]];
    }
}

/** Frase de abertura do relatório (capa do PDF e topo do HTML): [número, frase, complemento, rótulo já usado]. */
function evFraseGrande(array $d): array {
    $m = $d['m'];
    if ($d['hasRevenue']) return [$m['purchases'], $m['purchases'] == 1 ? 'compra veio dos seus anúncios' : 'compras vieram dos seus anúncios',
        'somando ' . rMoney($m['revenue']) . ' em faturamento', 'Faturamento'];
    if ($m['leads'] > 0) return [$m['leads'], $m['leads'] == 1 ? 'cadastro veio dos seus anúncios' : 'cadastros vieram dos seus anúncios', '', 'Leads'];
    return [$m['impressions'], $m['impressions'] == 1 ? 'vez seus anúncios apareceram' : 'vezes seus anúncios apareceram', '', 'Impressões'];
}

function evTitulo(array $diag): string {
    $p = $diag['perdas'];
    $t = count($p) > 1 ? 'Quedas parecidas' : 'Onde a contagem mais cai';
    return $t . (!empty($diag['parcial']) ? ' (entre as avaliadas)' : '') . ': ' . implode(' e ', array_column($p, 'titulo'));
}

/** Opção 'gargalo' do funil em tela (mdFunil), ou null. */
function evGargaloTela(array $diag): ?array {
    $p = $diag['perdas'] ?? [];
    if (!$p) return null;
    $duas = count($p) > 1; $blocos = [];
    foreach ($p as $x) foreach ($x['blocos'] as $b) $blocos[] = [($duas ? EV_ETAPAS[$x['etapa']][0] . ' · ' : '') . $b[0], $b[1]];
    return ['etapa' => $p[0]['etapa'], 'etapas' => array_column($p, 'etapa'), 'blocos' => $blocos,
        'titulo' => evTitulo($diag)];
}
