<?php
// includes/billing_sync.php
// Importa as cobranças da Meta pelo registro de atividades da conta
// (act_X/activities?category=BUDGET). O PDF fica como contingência.
//
// - A API informa o valor SEM imposto; aqui entra o gross-up de 12,15%.
// - Só BRL: as telas somam transações sem converter moeda.
// - A API não informa o cartão: fica NULL e a tela usa o cartão atual da conta.
// - O ID gravado por PDFs antigos nem sempre bate (cortado ou deslocado de linha),
//   então a duplicidade é conferida por conta + data + valor.
// - Linhas criadas aqui levam description = 'api_meta' (permite desfazer).

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/meta_api.php';
require_once __DIR__ . '/tax_helper.php';

const BILLING_ORIGEM = 'api_meta';

// Retira do conjunto e devolve a linha com mesmo valor (±0,02) na data mais próxima (até 1 dia).
function billingPegarPar(array &$pool, string $data, float $valor) {
    foreach ([0, -1, 1] as $d) {
        $dia = date('Y-m-d', strtotime("$data $d day"));
        foreach ($pool as $i => $r) {
            if (substr($r['transaction_date'], 0, 10) === $dia && abs((float)$r['amount'] - $valor) <= 0.021) {
                unset($pool[$i]);
                return $r + ['_desvio' => $d];
            }
        }
    }
    return null;
}

function billingEventos(string $accountId, int $since, string $token): array {
    $url = 'https://graph.facebook.com/' . metaApiVersion() . "/$accountId/activities?"
         . http_build_query(['category' => 'BUDGET', 'fields' => 'event_type,event_time,extra_data',
                             'since' => $since, 'until' => time(), 'limit' => 500]);
    $todos = [];
    for ($pag = 0; $url && $pag < 20; $pag++) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
                               CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]]);
        $d = json_decode((string)curl_exec($c), true);
        curl_close($c);
        if (!is_array($d) || isset($d['error'])) {
            throw new RuntimeException($d['error']['message'] ?? 'sem resposta da Meta');
        }
        $todos = array_merge($todos, $d['data'] ?? []);
        $url = $d['paging']['next'] ?? null;
        if ($url) $url = preg_replace('/([?&])access_token=[^&]*&?/', '$1', $url);
    }
    if ($url) throw new RuntimeException('páginas demais; reduza o período');
    return $todos;
}

function billingSyncAccount($db, string $token, string $accountId, int $diasMax, bool $seco): array {
    $r = ['novas' => 0, 'valor' => 0.0, 'ja_existiam' => 0, 'id_diferente' => 0, 'data_vizinha' => 0,
          'estornos' => 0, 'outra_moeda' => 0, 'amostra' => []];

    // Relê 5 dias antes da última cobrança gravada; conta sem nada volta o limite inteiro.
    $ult = $db->fetch("SELECT MAX(transaction_date) d FROM transactions WHERE account_id = ?", [$accountId]);
    $limite = strtotime("-$diasMax days");
    $since = !empty($ult['d']) ? max($limite, strtotime($ult['d'] . ' -5 days')) : $limite;

    require_once __DIR__ . '/tax_accounts.php';
    $semImposto = in_array($accountId, contasSemImposto($db), true);   // conta paga em dólar: sem gross-up

    $cobr = []; $estornos = [];
    $fuso = new DateTimeZone('America/Sao_Paulo');
    foreach (billingEventos($accountId, $since, $token) as $e) {
        $x = json_decode($e['extra_data'] ?? '', true) ?: [];
        $tid = (string)($x['transaction_id'] ?? '');
        if ($e['event_type'] === 'ad_account_billing_refund') { $estornos[] = $x; continue; }
        if ($e['event_type'] !== 'ad_account_billing_charge' || $tid === '') continue;
        $moeda = strtoupper((string)($x['currency'] ?? 'BRL'));
        $liq = ((float)($x['new_value'] ?? 0)) / 100;
        if ($liq <= 0) continue;
        if ($moeda !== 'BRL') { $r['outra_moeda']++; continue; }
        $cobr[$tid] = [
            'valor' => round($semImposto ? $liq : calcMetaTax($liq)['total_geral'], 2),
            'moeda' => $moeda,
            'data'  => (new DateTime($e['event_time']))->setTimezone($fuso)->format('Y-m-d'),
        ];
    }

    $pool = $db->fetchAll(
        "SELECT id, transaction_id, amount, transaction_date FROM transactions
          WHERE account_id = ? AND transaction_date >= ?",
        [$accountId, date('Y-m-d 00:00:00', $since - 2 * 86400)]);

    // 1º passo: tira do conjunto o que já bate pelo ID completo
    foreach ($pool as $i => $p) {
        if (isset($cobr[$p['transaction_id']])) {
            unset($cobr[$p['transaction_id']], $pool[$i]);
            $r['ja_existiam']++;
        }
    }
    // 2º passo: o resto casa por data + valor, um para um
    foreach ($cobr as $tid => $c) {
        $par = billingPegarPar($pool, $c['data'], $c['valor']);
        if ($par) {
            $r['ja_existiam']++; $r['id_diferente']++;
            if ($par['_desvio'] !== 0) $r['data_vizinha']++;
            continue;
        }
        if ($db->fetch("SELECT id FROM transactions WHERE account_id = ? AND transaction_id = ?", [$accountId, $tid])) {
            $r['ja_existiam']++; continue;
        }
        if (!$seco) {
            $db->execute(
                "INSERT INTO transactions
                    (account_id, platform, transaction_id, amount, currency,
                     transaction_date, status, card_display, card_last4, description, fund_type)
                 VALUES (?, 'meta', ?, ?, ?, ?, 'SETTLED', NULL, NULL, ?, NULL)",
                [$accountId, $tid, $c['valor'], $c['moeda'], $c['data'] . ' 00:00:00', BILLING_ORIGEM]);
        }
        $r['novas']++; $r['valor'] += $c['valor'];
        if (count($r['amostra']) < 3) $r['amostra'][] = $c['data'] . ' ' . $c['moeda'] . ' ' . $c['valor'];
    }

    $r['estornos'] = count($estornos);
    $r['estorno_dados'] = $estornos;
    return $r;
}

// Todas as contas Meta. $orcamento = segundos; devolve o índice onde parou (ou null).
function billingSyncAll($db, int $diasMax, bool $seco, int $inicio = 0, int $orcamento = 240): array {
    $token = (new MetaAPI())->getTokenValue();
    if (!$token) throw new RuntimeException('Token Meta não configurado');
    $contas = $db->fetchAll("SELECT account_id FROM ad_accounts WHERE account_id LIKE 'act\\_%' ORDER BY account_id");
    $t0 = time(); $linhas = []; $erros = []; $novas = 0; $proximo = null;
    for ($i = $inicio; $i < count($contas); $i++) {
        if (time() - $t0 >= $orcamento) { $proximo = $i; break; }
        $id = $contas[$i]['account_id'];
        try {
            $linhas[$id] = billingSyncAccount($db, $token, $id, $diasMax, $seco);
            $novas += $linhas[$id]['novas'];
        } catch (Throwable $e) {
            $erros[$id] = mb_substr($e->getMessage(), 0, 120);
        }
    }
    return ['contas' => $linhas, 'erros' => $erros, 'novas' => $novas, 'total' => count($contas), 'proximo' => $proximo];
}
