<?php
// tools/recuperar_numeros.php — refaz números antigos que as rotinas não releem. Só pela linha de comando:
//
//   php tools/recuperar_numeros.php anuncios|publico|cambio [--eventos=12,15] [--gravar]
//
// Sem --gravar só mostra o que mudaria. Pode ser interrompido e rodado de novo: o que já está certo não é refeito.
//   anuncios  dias em que os anúncios não somam o mesmo que a campanha deles. Relê da Meta só as semanas desses dias.
//             A simulação compara o que está gravado, sem consultar a Meta.
//   publico   perfil de público de evento encerrado, que a rotina não refaz. A simulação consulta a Meta e não grava.
//   cambio    contas em outra moeda: o que ficou gravado sem converter. Não consulta a Meta.
// Para gravar, anuncios e publico exigem --eventos: só muda o evento citado.
// Ordem: cambio antes de anuncios, porque o dia que só está sem converter deixa de precisar da Meta.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Sao_Paulo');
set_time_limit(0);

$base = dirname(__DIR__);
require_once $base . '/config/database.php';
require_once $base . '/includes/meta_api.php';
require_once $base . '/includes/creative_coleta.php';
require_once $base . '/includes/publico_coleta.php';

const RECUPERAR_SEMANA = 7;   // dias por pedido: períodos longos por anúncio estouram o limite da Meta

/** O banco da simulação: lê e não grava. */
class BancoSoLeitura {
    private $db;
    public function __construct($db) { $this->db = $db; }
    public function fetch($sql, $p = []) { return $this->db->fetch($sql, $p); }
    public function fetchAll($sql, $p = []) { return $this->db->fetchAll($sql, $p); }
    public function execute($sql, $p = []) { throw new RuntimeException('a simulação não grava'); }
}

function reais($v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function parar(string $motivo): void { echo $motivo . PHP_EOL; exit(1); }

/** Eventos pedidos em --eventos ou, sem ele, os que atendem a $onde. */
function eventosARecuperar($db, ?array $pedidos, string $onde, array $args): array {
    if ($pedidos === null) return $db->fetchAll("SELECT e.* FROM events e WHERE {$onde} ORDER BY e.id", $args);
    $achados = $db->fetchAll('SELECT * FROM events WHERE id IN (' . implode(',', $pedidos) . ') ORDER BY id');
    $faltam = array_diff($pedidos, array_map('intval', array_column($achados, 'id')));
    if ($faltam) parar('Evento não encontrado: ' . implode(', ', $faltam));
    return $achados;
}
const COM_LINK_ATIVO = 'EXISTS (SELECT 1 FROM report_tokens t WHERE t.event_id = e.id AND t.active = 1)';

/**
 * Dias de campanha (uma campanha num dia) em que os anúncios não somam o mesmo gasto, faturamento, compras ou cadastros, do início da
 * campanha até o fim dela ou até ontem: o dia de hoje ainda está correndo.
 */
function diasQueNaoBatem($db, array $ev): array {
    $antesDe = date('Y-m-d');
    if (dataValida($ev['date_campaign_end'] ?? '')) $antesDe = min($antesDe, date('Y-m-d', strtotime($ev['date_campaign_end'] . ' +1 day')));
    return $db->fetchAll(
        "SELECT c.campaign_id, c.account_id, c.snapshot_date AS dia, c.spend AS gasto, c.revenue AS receita, c.purchases AS compras, c.leads AS cadastros,
                COALESCE(n.gasto, 0) AS gasto_anuncios, COALESCE(n.receita, 0) AS receita_anuncios, COALESCE(n.compras, 0) AS compras_anuncios, COALESCE(n.cadastros, 0) AS cadastros_anuncios
         FROM campaign_snapshots c JOIN event_campaigns ec ON ec.campaign_id = c.campaign_id AND ec.event_id = ?
         LEFT JOIN (SELECT a.campaign_id, s.snapshot_date, SUM(s.spend) AS gasto, SUM(s.revenue) AS receita, SUM(s.purchases) AS compras, SUM(s.leads) AS cadastros
                    FROM ad_creative_snapshots s
                    JOIN ad_creatives a ON a.ad_id = s.ad_id AND a.account_id = s.account_id
                    JOIN event_campaigns e2 ON e2.campaign_id = a.campaign_id AND e2.event_id = ?
                    WHERE s.snapshot_date >= ? AND s.snapshot_date < ? GROUP BY a.campaign_id, s.snapshot_date) n
                ON n.campaign_id = c.campaign_id AND n.snapshot_date = c.snapshot_date
         WHERE c.snapshot_date >= ? AND c.snapshot_date < ? AND (c.spend > 0 OR c.purchases > 0 OR c.leads > 0)
           AND (n.campaign_id IS NULL OR ABS(c.spend - n.gasto) > 0.05 + c.spend * 0.01 OR ABS(c.revenue - n.receita) > 0.05 + c.revenue * 0.01
                OR c.purchases <> n.compras OR c.leads <> n.cadastros)
         ORDER BY c.campaign_id, c.snapshot_date",
        [$ev['id'], $ev['id'], $ev['date_campaign_start'], $antesDe, $ev['date_campaign_start'], $antesDe]);
}

/** Semanas de campanha que contêm esses dias, contadas do início da campanha: [campanha, conta, primeiro dia, último dia]. */
function semanasAReler(array $dias, array $ev, string $fim): array {
    $semanas = []; $inicio = $ev['date_campaign_start'];
    foreach ($dias as $d) {
        $n = intdiv((int)round((strtotime($d['dia']) - strtotime($inicio)) / 86400), RECUPERAR_SEMANA) * RECUPERAR_SEMANA;
        $de = date('Y-m-d', strtotime("$inicio +$n days"));
        $semanas["{$d['campaign_id']}|$de"] = [$d['campaign_id'], 'act_' . preg_replace('/^act_/', '', $d['account_id'] ?: (string)$ev['account_id']), $de,
            min($fim, date('Y-m-d', strtotime($de . ' +' . (RECUPERAR_SEMANA - 1) . ' days')))];
    }
    return array_values($semanas);
}

function resumoDosDias(array $dias): string {
    $s = function ($c) use ($dias) { return array_sum(array_column($dias, $c)); };
    return 'gasto ' . reais($s('gasto')) . ' nas campanhas e ' . reais($s('gasto_anuncios')) . ' nos anúncios; compras ' . $s('compras') . ' e ' . $s('compras_anuncios')
        . '; cadastros ' . $s('cadastros') . ' e ' . $s('cadastros_anuncios') . '; faturamento ' . reais($s('receita')) . ' e ' . reais($s('receita_anuncios'));
}

function recuperarAnuncios($db, array $eventos, bool $gravar, array $meta): int {
    $todos = []; $falhas = $seguidas = $semanasTotal = 0;
    foreach ($eventos as $ev) {
        $nome = "Evento {$ev['id']} ({$ev['name']})";
        if (!dataValida($ev['date_campaign_start'] ?? '')) { echo "{$nome}: sem data de início da campanha, não dá para refazer" . PHP_EOL; continue; }
        $dias = diasQueNaoBatem($db, $ev);
        if (!$dias) { echo "{$nome}: tudo confere" . PHP_EOL; continue; }
        $fim = dataValida($ev['date_campaign_end'] ?? '') ? min($ev['date_campaign_end'], date('Y-m-d')) : date('Y-m-d');
        $semanas = semanasAReler($dias, $ev, $fim);
        $datas = array_unique(array_column($dias, 'dia')); sort($datas);
        echo "{$nome}: " . count($datas) . ' dia(s) não batem, de ' . date('d/m', strtotime($datas[0])) . ' a ' . date('d/m', strtotime(end($datas))) . ' (' . count($dias)
            . ' dia(s) de campanha, ' . count($semanas) . ' semana(s) a reler). Nesses dias: ' . resumoDosDias($dias) . PHP_EOL;
        $semanasTotal += count($semanas);
        if (!$gravar) { $todos = array_merge($todos, $dias); continue; }

        $linhas = 0;
        foreach ($semanas as list($campanha, $conta, $de, $ate)) {
            $cursor = "JANELA:{$de}|{$ate}|0|";
            do {
                $r = coletarDiasDosAnuncios($db, ['no' => $campanha, 'conta' => $conta, 'evento' => (int)$ev['id'], 'campanha' => $campanha,
                    'dias' => RECUPERAR_SEMANA, 'limite' => 200, 'espera' => 55] + $meta, $cursor);
                $linhas += (int)($r['saved'] ?? 0);
                $cursor = !empty($r['success']) && !empty($r['has_more']) ? $r['next_cursor'] : null;
                usleep(200000);
            } while ($cursor);
            if (!empty($r['success'])) { $seguidas = 0; continue; }
            echo "  FALHOU a campanha {$campanha} de {$de} a {$ate}: {$r['message']}" . PHP_EOL;
            $falhas++;
            // limite de uso ou acesso vencido: insistir só gastaria mais pedidos
            if (++$seguidas === 3) { echo 'Três falhas seguidas: parei. Rode de novo mais tarde; o que já foi refeito não é pedido outra vez.' . PHP_EOL; return $falhas; }
        }
        $dias = diasQueNaoBatem($db, $ev);
        echo "  gravado: {$linhas} linha(s) de anúncio por dia. " . ($dias ? 'Ainda não batem ' . count($dias) . ' dia(s) de campanha: ' . resumoDosDias($dias) : 'Tudo confere') . PHP_EOL;
        $todos = array_merge($todos, $dias);
    }
    echo PHP_EOL . ($gravar ? 'Depois da gravação' : 'Total') . ': ' . count($todos) . ' dia(s) de campanha não batem' . ($gravar ? '' : ", {$semanasTotal} semana(s) a reler")
        . ($todos ? '. ' . resumoDosDias($todos) : '') . PHP_EOL;
    return $falhas;
}

function recuperarPublico($db, array $eventos, bool $gravar, callable $pede): int {
    $falhas = 0;
    foreach ($eventos as $ev) {
        $nome = "Evento {$ev['id']} ({$ev['name']})";
        try { $novo = publicoDoEvento($db, $pede, $ev); }
        catch (Exception $e) { echo "{$nome}: FALHOU, o perfil gravado continua. " . $e->getMessage() . PHP_EOL; $falhas++; continue; }
        if (empty($novo['age'])) { echo "{$nome}: a Meta não devolveu o público, o perfil gravado continua" . PHP_EOL; $falhas++; continue; }

        // pela idade, que soma cada compra uma vez; o evento conta do início da campanha até hoje, como o perfil e o link do cliente
        $refeito = array_sum(array_column($novo['age'], 'purchases'));
        $atual = (int)$db->fetch("SELECT SUM(purchases) AS n FROM event_audience WHERE event_id = ? AND tipo = 'age'", [$ev['id']])['n'];
        $doEvento = (int)$db->fetch('SELECT SUM(c.purchases) AS n FROM campaign_conversion_snapshots c JOIN event_campaigns ec ON ec.campaign_id = c.campaign_id AND ec.event_id = ?
            WHERE c.snapshot_date >= ?', [$ev['id'], $ev['date_campaign_start'] ?: date('Y-m-d', strtotime('-60 days'))])['n'];
        echo "{$nome}: compras no perfil gravado {$atual}, no refeito {$refeito}, no evento {$doEvento}: " . ($refeito === $doEvento ? 'confere' : 'NÃO CONFERE') . PHP_EOL;
        if (!$gravar) continue;
        try { echo '  gravado: ' . publicoGravar($db, (int)$ev['id'], $novo) . ' linha(s) de perfil' . PHP_EOL; }
        catch (Exception $e) { echo '  FALHOU a gravação, o perfil anterior continua: ' . $e->getMessage() . PHP_EOL; $falhas++; }
    }
    return $falhas;
}

/**
 * Mostra e, se $gravar, faz a troca. $sql traz por linha as colunas de $chave, o valor de hoje (spend, revenue) e o novo de cada coluna que
 * muda (novo_<coluna>). A mesma consulta serve à simulação e à gravação: muda exatamente o que foi mostrado.
 */
function trocarValores($db, bool $gravar, string $oQue, string $tabela, array $chave, string $sql, array $args): int {
    $linhas = $db->fetchAll($sql, $args);
    if (!$linhas) return 0;
    $novas = array_values(array_filter(array_keys($linhas[0]), function ($c) { return strpos($c, 'novo_') === 0; }));
    $colunas = array_map(function ($c) { return substr($c, 5); }, $novas);
    $partes = [];
    foreach (['spend' => 'gasto', 'revenue' => 'faturamento'] as $c => $rotulo) {
        if (in_array($c, $colunas, true)) $partes[] = "{$rotulo} de " . reais(array_sum(array_column($linhas, $c))) . ' para ' . reais(array_sum(array_column($linhas, "novo_{$c}")));
    }
    echo "  {$tabela}, {$oQue}: " . count($linhas) . ' linha(s), ' . implode('; ', $partes) . PHP_EOL;
    if ($gravar) foreach ($linhas as $l) {
        $db->execute("UPDATE {$tabela} SET " . implode(' = ?, ', $colunas) . ' = ? WHERE ' . implode(' = ? AND ', $chave) . ' = ?',
            array_merge(array_map(function ($c) use ($l) { return $l[$c]; }, $novas), array_map(function ($c) use ($l) { return $l[$c]; }, $chave)));
    }
    return count($linhas);
}

function recuperarCambio($db, bool $gravar): int {
    $contas = $db->fetchAll("SELECT account_id, account_name, currency FROM ad_accounts WHERE currency IS NOT NULL AND currency NOT IN ('', 'BRL') ORDER BY account_name");
    if (!$contas) echo 'Nenhuma conta em outra moeda' . PHP_EOL;
    $total = 0;
    foreach ($contas as $c) {
        $conta = $c['account_id']; $antes = $total;
        echo "{$c['account_name']} ({$c['currency']})" . PHP_EOL;
        $fica = function ($oQue, $sql, $args) use ($db) {
            $r = $db->fetch($sql, $args);
            if ((int)$r['n']) echo "  fica como está: {$oQue}, {$r['n']} linha(s), " . reais($r['v']) . PHP_EOL;
        };
        foreach (['ad_creative_snapshots' => [['ad_id', 'account_id', 'snapshot_date'], 'snapshot_date'],
                  'ad_creative_assets' => [['ad_id', 'asset_id', 'date_start', 'date_end'], 'date_end']] as $tabela => list($chave, $dia)) {
            $colunas = 't.' . implode(', t.', $chave) . ', t.spend, t.revenue';
            $total += trocarValores($db, $gravar, 'nunca convertido', $tabela, $chave,
                "SELECT {$colunas}, t.spend AS novo_spend_original, f.currency AS novo_currency, ROUND(t.spend * f.rate, 2) AS novo_spend, ROUND(t.revenue * f.rate, 2) AS novo_revenue
                 FROM {$tabela} t JOIN fx_rates f ON f.currency = ? AND f.rate_date = t.{$dia}
                 WHERE t.account_id = ? AND t.spend_original IS NULL AND (t.spend > 0 OR t.revenue > 0)", [$c['currency'], $conta]);
            // Gasto em real e faturamento ainda na moeda da conta. O ROAS gravado saiu dos valores originais e mostra em qual moeda o faturamento
            // está; a cotação é a da própria linha (gasto ÷ gasto original).
            $total += trocarValores($db, $gravar, 'faturamento sem converter', $tabela, $chave,
                "SELECT {$colunas}, ROUND(t.revenue * t.spend / t.spend_original, 2) AS novo_revenue FROM {$tabela} t
                 WHERE t.account_id = ? AND t.revenue > 0 AND t.spend > 0 AND t.spend_original > 0
                   AND ABS(t.revenue / t.spend_original - t.roas) < ABS(t.revenue / t.spend - t.roas)", [$conta]);
            $fica("{$tabela} sem cotação do dia", "SELECT COUNT(*) AS n, SUM(t.spend) AS v FROM {$tabela} t LEFT JOIN fx_rates f ON f.currency = ? AND f.rate_date = t.{$dia}
                 WHERE t.account_id = ? AND t.spend_original IS NULL AND (t.spend > 0 OR t.revenue > 0) AND f.rate IS NULL", [$c['currency'], $conta]);
            $fica("{$tabela} com faturamento e sem gasto, não dá para saber em que moeda está", "SELECT COUNT(*) AS n, SUM(t.revenue) AS v FROM {$tabela} t
                 WHERE t.account_id = ? AND t.revenue > 0 AND t.spend = 0 AND t.spend_original IS NOT NULL", [$conta]);
        }
        // spend_snapshots não guarda o original: compara com o mesmo dia em conversion_snapshots, que tem os dois valores
        $total += trocarValores($db, $gravar, 'gasto sem converter', 'spend_snapshots', ['account_id', 'snapshot_date'],
            'SELECT s.account_id, s.snapshot_date, s.spend, ROUND(s.spend * c.spend / c.spend_original, 2) AS novo_spend
             FROM spend_snapshots s JOIN conversion_snapshots c ON c.account_id = s.account_id AND c.snapshot_date = s.snapshot_date
             WHERE s.account_id = ? AND s.spend > 0 AND c.spend > 0 AND c.spend_original > 0 AND ABS(s.spend - c.spend_original) < ABS(s.spend - c.spend)', [$conta]);
        $fica('spend_snapshots sem o mesmo dia em conversion_snapshots, não dá para saber em que moeda está', 'SELECT COUNT(*) AS n, SUM(s.spend) AS v FROM spend_snapshots s
             LEFT JOIN conversion_snapshots c ON c.account_id = s.account_id AND c.snapshot_date = s.snapshot_date AND c.spend > 0 AND c.spend_original > 0
             WHERE s.account_id = ? AND s.spend > 0 AND c.account_id IS NULL', [$conta]);
        if ($total === $antes) echo '  nada a converter' . PHP_EOL;
    }
    echo PHP_EOL . ($gravar ? 'Gravado: ' : 'Total: ') . "{$total} linha(s)" . PHP_EOL;
    return 0;
}

// ── início ──
$acao = $argv[1] ?? ''; $gravar = false; $pedidos = null;
if (!in_array($acao, ['anuncios', 'publico', 'cambio'], true)) parar('Uso: php tools/recuperar_numeros.php anuncios|publico|cambio [--eventos=12,15] [--gravar]');
foreach (array_slice($argv, 2) as $a) {
    if ($a === '--gravar') $gravar = true;
    elseif (preg_match('/^--eventos=(\d+(?:,\d+)*)$/', $a, $m)) $pedidos = array_values(array_unique(array_map('intval', explode(',', $m[1]))));
    else parar("Parâmetro desconhecido: {$a}. Nada foi feito.");
}
if ($acao === 'cambio' && $pedidos !== null) parar('O câmbio é corrigido por conta: tire o --eventos.');
if ($acao !== 'cambio' && $gravar && $pedidos === null) parar('Para gravar, diga quais eventos: --eventos=12,15. Nada foi feito.');

$db = Database::getInstance();
if ($gravar) {
    $trava = fopen(__FILE__, 'r');
    if (!flock($trava, LOCK_EX | LOCK_NB)) parar('Já há uma recuperação gravando. Nada foi feito.');
} else {
    $db = new BancoSoLeitura($db);
}
$api = new MetaAPI();
$versao = function_exists('metaApiVersion') ? metaApiVersion() : 'v21.0'; $token = (string)$api->getTokenValue();
if ($token === '' && ($acao === 'publico' || ($acao === 'anuncios' && $gravar))) parar('Token da Meta não configurado');
echo ($gravar ? 'GRAVANDO' : 'SIMULAÇÃO, nada é gravado') . PHP_EOL . PHP_EOL;

$corte = dataDeCorte();
if ($acao === 'cambio') $falhas = recuperarCambio($db, $gravar);
elseif ($acao === 'anuncios') $falhas = recuperarAnuncios($db, eventosARecuperar($db, $pedidos, sqlEventoEmAndamento() . ' OR ' . COM_LINK_ATIVO, [$corte, $corte]), $gravar, ['versao' => $versao, 'token' => $token]);
else $falhas = recuperarPublico($db, eventosARecuperar($db, $pedidos, 'NOT ' . sqlEventoEmAndamento() . ' AND ' . COM_LINK_ATIVO . ' AND EXISTS (SELECT 1 FROM event_audience p WHERE p.event_id = e.id)', [$corte, $corte]),
    $gravar, publicoPedeMeta($versao, $token));
if ($falhas) echo "Falhas: {$falhas}" . PHP_EOL;
exit($falhas ? 1 : 0);
