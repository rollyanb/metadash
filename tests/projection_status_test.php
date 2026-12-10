<?php
// Projeção de gasto: status real com Meta e banco simulados (dados fictícios). Só CLI.
// Roda o calcularProjecao de verdade, numa cópia com namespace para trocar o curl por um falso.
namespace T {
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$dir = sys_get_temp_dir() . '/md_proj_' . getmypid();
mkdir("$dir/includes", 0700, true);
foreach (['meta_api', 'fx', 'event_campaign_sync'] as $f) file_put_contents("$dir/includes/$f.php", "<?php\n");
file_put_contents("$dir/includes/projection.php",
    preg_replace('/^<\?php/', '<?php namespace T;', file_get_contents(__DIR__ . '/../includes/projection.php')));

class Meta { static $campanhas = []; static $conjuntos = []; static $pedidos = []; }
class MetaAPI { function getTokenValue() { return 'ficticio'; } }
class FX { static function moedaDaConta() { return 'BRL'; } static function rate() { return 1.0; } }
function metaApiVersion() { return 'v0'; }
function eventCampaignDateRange() { return ['2026-01-01', '2026-01-31']; }

function curl_init() { return new \stdClass; }
function curl_setopt_array($h, $o) { $h->url = $o[CURLOPT_URL]; Meta::$pedidos[] = $h->url; }
function resposta($url) {
    if (strpos($url, '?ids=') !== false) return Meta::$campanhas === null ? false : json_encode(Meta::$campanhas);
    preg_match('#/(\d+)/adsets#', $url, $m);
    $r = Meta::$conjuntos[$m[1]] ?? false;
    return $r === false ? false : json_encode($r);
}
function curl_exec($h) { return resposta($h->url); }
function curl_close($h) {}
function curl_multi_init() { return new \stdClass; }
function curl_multi_add_handle() {}
function curl_multi_exec($m, &$running) { $running = 0; }
function curl_multi_select() {}
function curl_multi_getcontent($h) { return resposta($h->url); }
function curl_multi_remove_handle() {}
function curl_multi_close() {}

class Banco {
    public $linhas;
    function fetch($sql) { return strpos($sql, 'FROM events') !== false ? ['id' => 1, 'budget' => 1000, 'date_event' => '2099-01-01'] : false; }
    function fetchAll($sql) { return strpos($sql, 'FROM event_campaigns') !== false ? $this->linhas : []; }
    function execute() {}
}

require "$dir/includes/projection.php";

$ok = 0; $falhou = 0;
function vale($nome, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }

/** Uma campanha ligada no último sync; devolve a linha calculada. */
function rodar($vivo, $conjuntos) {
    $db = new Banco; $db->linhas = [['campaign_id' => '10', 'campaign_name' => 'Ficticia', 'objective' => 'X', 'status' => 'ACTIVE',
        'effective_status' => 'ACTIVE', 'stop_time' => null, 'spent_real' => 100]];
    Meta::$campanhas = $vivo === null ? null : ['10' => $vivo];
    Meta::$conjuntos = ['10' => $conjuntos]; Meta::$pedidos = [];
    return calcularProjecao($db, 1)['campaigns'][0];
}
$ligada = ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'];
$aset = function ($eff, $extra = []) { return ['status' => 'ACTIVE', 'effective_status' => $eff, 'daily_budget' => '1000'] + $extra; };

$r = rodar($ligada, ['data' => [$aset('PAUSED'), $aset('PAUSED')]]);
vale('conjuntos todos pausados: PAUSADA', !$r['is_active'] && $r['status_label'] === 'PAUSADA');
vale('e projeção = gasto', $r['projected'] == 100 && $r['no_budget_reason'] === null);

$r = rodar($ligada, ['data' => [$aset('ACTIVE', ['end_time' => '2020-01-01T00:00:00-0300'])]]);
vale('prazo vencido: ENCERRADA', !$r['is_active'] && $r['status_label'] === 'ENCERRADA' && $r['budget_meta'] === null);

$r = rodar($ligada, ['data' => [$aset('PAUSED'), $aset('ACTIVE')]]);
vale('um conjunto entregando: ATIVA com orçamento', $r['is_active'] && $r['budget_meta'] == 10 && $r['budget_type'] === 'daily (ABO)');

// Caso real: campanha pausada hoje, ABO com 2 conjuntos lifetime ligados
$aberto = ['lifetime_budget' => '10000', 'daily_budget' => '0', 'end_time' => '2099-01-01T23:59:00-0300'];
$cp = $aset('CAMPAIGN_PAUSED', $aberto);
$r = rodar(['status' => 'PAUSED', 'effective_status' => 'PAUSED'], ['data' => [$cp, $cp]]);
vale('pausada depois do sync: PAUSADA', !$r['is_active'] && $r['status_label'] === 'PAUSADA' && $r['status'] === 'PAUSED');
vale('orçamento ABO reconhecido', $r['budget_meta'] == 200 && $r['budget_type'] === 'lifetime (ABO)' && $r['no_budget_reason'] === null);
vale('pausada não projeta o orçamento', $r['projected'] == 100);

$r = rodar(null, ['data' => [$cp, $cp]]);
vale('sem a consulta da campanha, conjuntos mostram a pausa', !$r['is_active'] && $r['budget_meta'] == 200 && $r['projected'] == 100);

$r = rodar($ligada, false);
vale('falha nos conjuntos: status mantido', $r['is_active'] && $r['status_label'] === 'ATIVA');
vale('e avisa que não consultou', strpos($r['no_budget_reason'], 'não consultado') !== false);

$r = rodar($ligada, ['error' => ['message' => 'limite']]);
vale('erro da Meta: status mantido', $r['is_active']);

$r = rodar(null, false);
vale('Meta fora do ar: status do último sync', $r['is_active'] && $r['status_label'] === 'ATIVA' && $r['budget_meta'] === null);

$r = rodar($ligada, ['data' => [$aset('WITH_ISSUES')]]);
vale('conjunto com problema: não afirma pausada', $r['is_active']);

$r = rodar($ligada, ['data' => [$aset('PAUSED')], 'paging' => ['next' => 'x']]);
vale('lista incompleta: não afirma pausada', $r['is_active']);

$r = rodar($ligada + ['lifetime_budget' => '50000'], false);
vale('orçamento na campanha: segue ATIVA', $r['is_active'] && $r['budget_meta'] == 500);

$r = rodar($ligada, ['data' => []]);
vale('campanha sem nenhum conjunto: PAUSADA', !$r['is_active'] && $r['status_label'] === 'PAUSADA');

foreach (glob("$dir/includes/*") as $f) unlink($f); rmdir("$dir/includes"); rmdir($dir);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
}
