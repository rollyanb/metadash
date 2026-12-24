<?php
// tools/recuperar_numeros.php — refaz números antigos que as rotinas não releem. Só pela linha de comando:
//
//   php tools/recuperar_numeros.php anuncios|publico [--eventos=12,15] [--gravar]
//
// Sem --gravar só mostra o que mudaria. Pode ser interrompido e rodado de novo: o que já está certo não é refeito.
//   anuncios  dias em que os anúncios não somam o mesmo que a campanha deles. Relê da Meta só as semanas desses dias.
//             A simulação compara o que está gravado, sem consultar a Meta.
//   publico   perfil de público de evento encerrado, que a rotina não refaz. A simulação consulta a Meta e não grava.
// Para gravar é preciso dizer quais eventos. Campanha ligada a dois eventos muda nos dois.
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
           AND (n.campaign_id IS NULL OR NOT (" . DIA_BATE . "))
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
    $todos = $seguidas = $paradas = []; $falhas = $semanasTotal = 0;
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

        $linhas = $puladas = 0;
        foreach ($semanas as list($campanha, $conta, $de, $ate)) {
            if (isset($paradas[$conta])) { $puladas++; continue; }
            $cursor = "JANELA:{$de}|{$ate}|0|0|"; $antes = $linhas; $faltou = [];
            do {
                $r = coletarDiasDosAnuncios($db, ['no' => $campanha, 'conta' => $conta, 'evento' => (int)$ev['id'], 'campanha' => $campanha,
                    'dias' => RECUPERAR_SEMANA, 'limite' => 200, 'espera' => 55] + $meta, $cursor);
                $linhas += (int)($r['saved'] ?? 0);
                if (empty($r['success'])) $faltou[$r['message']] = 1;
                $cursor = $r['next_cursor'] ?? null;   // vem também na falha: o que não veio não impede o resto
                usleep(200000);
            } while ($cursor);
            $veio = $linhas > $antes;   // uma resposta sem linha nenhuma, como a dos apagados, não quer dizer que a semana veio
            $seguidas[$conta] = $faltou && !$veio ? ($seguidas[$conta] ?? 0) + 1 : 0;
            if (!$faltou) continue;
            echo '  ' . ($veio ? 'FALTOU PARTE da' : 'FALHOU a') . " campanha {$campanha} de {$de} a {$ate}: " . implode('; ', array_keys($faltou)) . PHP_EOL;
            $falhas++;
            // limite de uso, acesso vencido ou três semanas sem nada: insistir só gastaria mais pedidos
            if (empty($r['parar']) && $seguidas[$conta] < 3) continue;
            $paradas[$conta] = true;
            echo "  Parei a conta {$conta}" . (empty($r['parar']) ? ' depois de três semanas seguidas sem resposta' : '') . '. Rode de novo mais tarde; o que já foi refeito não é pedido outra vez.' . PHP_EOL;
        }
        $dias = diasQueNaoBatem($db, $ev);
        echo '  ' . ($puladas === count($semanas) ? 'não foi pedido: a conta já tinha parado' : "gravado: {$linhas} linha(s) de anúncio por dia" . ($puladas ? " e {$puladas} semana(s) não pedida(s)" : '')) . '. ' . ($dias ? 'Ainda não batem ' . count($dias) . ' dia(s) de campanha: ' . resumoDosDias($dias) : 'Tudo confere') . PHP_EOL;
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

// ── início ──
$acao = $argv[1] ?? ''; $gravar = false; $pedidos = null;
if (!in_array($acao, ['anuncios', 'publico'], true)) parar('Uso: php tools/recuperar_numeros.php anuncios|publico [--eventos=12,15] [--gravar]');
foreach (array_slice($argv, 2) as $a) {
    if ($a === '--gravar') $gravar = true;
    elseif (preg_match('/^--eventos=(\d+(?:,\d+)*)$/', $a, $m)) $pedidos = array_values(array_unique(array_map('intval', explode(',', $m[1]))));
    else parar("Parâmetro desconhecido: {$a}. Nada foi feito.");
}
if ($gravar && $pedidos === null) parar('Para gravar, diga quais eventos: --eventos=12,15. Nada foi feito.');

$db = Database::getInstance();
if ($gravar) {
    $trava = fopen(__FILE__, 'r');
    if (!flock($trava, LOCK_EX | LOCK_NB)) parar('Já há uma recuperação gravando. Nada foi feito.');
} else {
    $db = new BancoSoLeitura($db);
}
$api = new MetaAPI();
$versao = function_exists('metaApiVersion') ? metaApiVersion() : 'v21.0'; $token = (string)$api->getTokenValue();
if ($token === '' && ($acao === 'publico' || $gravar)) parar('Token da Meta não configurado');
echo ($gravar ? 'GRAVANDO' : 'SIMULAÇÃO, nada é gravado') . PHP_EOL . PHP_EOL;

$corte = dataDeCorte();
if ($acao === 'anuncios') $falhas = recuperarAnuncios($db, eventosARecuperar($db, $pedidos, sqlEventoEmAndamento() . ' OR ' . COM_LINK_ATIVO, [$corte, $corte]), $gravar, ['versao' => $versao, 'token' => $token]);
else $falhas = recuperarPublico($db, eventosARecuperar($db, $pedidos, 'NOT ' . sqlEventoEmAndamento() . ' AND ' . COM_LINK_ATIVO . ' AND EXISTS (SELECT 1 FROM event_audience p WHERE p.event_id = e.id)', [$corte, $corte]),
    $gravar, publicoPedeMeta($versao, $token));
if ($falhas) echo "Falhas: {$falhas}" . PHP_EOL;
exit($falhas ? 1 : 0);
