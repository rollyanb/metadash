<?php
// includes/fx.php — conversão de moeda para BRL.
//
// Contas de anúncio podem estar em USD, EUR etc. Como o sistema soma dinheiro
// de várias contas no mesmo número (evento com 2 contas, dashboard, relatório),
// converter só na exibição daria resultado errado. Então convertemos na
// GRAVAÇÃO: as colunas de dinheiro guardam sempre BRL, e o valor original
// fica ao lado para auditoria.
//
// Ordem de preferência da cotação:
//   1. cotação fixa definida em Configurações (modo manual)
//   2. cotação do dia já salva em fx_rates
//   3. cotação buscada na API pública (e salva)
//   4. última cotação conhecida
//   5. valor de segurança embutido
require_once __DIR__ . '/logger.php';

class FX {

    const FALLBACK = ['USD' => 5.40, 'EUR' => 5.90, 'GBP' => 6.90, 'ARS' => 0.0055];

    /** Memória da requisição: evita repetir a mesma busca (e o mesmo timeout) linha a linha. */
    private static $cache = [];
    private static $avisouFallback = [];

    /** Cotação de 1 unidade da moeda em BRL, na data informada. */
    public static function rate($db, $currency, $date = null) {
        $currency = strtoupper(trim((string)$currency));
        if ($currency === '' || $currency === 'BRL') return 1.0;
        $date = $date ?: date('Y-m-d');
        if ($date > date('Y-m-d')) $date = date('Y-m-d');

        $ck = $currency . '|' . $date;
        if (isset(self::$cache[$ck])) return self::$cache[$ck];

        // 1) cotação fixa configurada
        try {
            $modo = $db->fetch("SELECT `value` v FROM system_settings WHERE `key`='fx_mode'");
            if ($modo && $modo['v'] === 'manual') {
                $chave = 'fx_fixed_' . strtolower($currency);
                $fix = $db->fetch("SELECT `value` v FROM system_settings WHERE `key`=?", [$chave]);
                $val = $fix ? (float)str_replace(',', '.', $fix['v']) : 0;
                if ($val > 0) return self::$cache[$ck] = $val;
            }
        } catch (Exception $e) {}

        // 2) já temos a cotação do dia
        try {
            $r = $db->fetch("SELECT rate FROM fx_rates WHERE currency=? AND rate_date=?", [$currency, $date]);
            if ($r && (float)$r['rate'] > 0) return self::$cache[$ck] = (float)$r['rate'];
        } catch (Exception $e) {}

        // 3) busca na API e salva
        //
        // Só gravamos sob a data pedida quando a resposta é daquela data, ou
        // quando a data pedida já passou (fim de semana e feriado resolvem no
        // último dia útil, e isso é definitivo). Para HOJE antes das ~12h o BCE
        // ainda não publicou e a resposta vem de ontem: usar o número serve,
        // gravá-lo sob hoje cravaria um atraso de um dia para sempre.
        list($novo, $dataResposta) = self::buscarApi($currency, $date);
        if ($novo > 0) {
            $hoje = date('Y-m-d');
            $podeGravar = ($dataResposta === $date) || ($date < $hoje);
            if ($podeGravar) {
                try {
                    $db->execute("INSERT INTO fx_rates (currency, rate_date, rate, source) VALUES (?,?,?,'api')
                                  ON DUPLICATE KEY UPDATE rate=VALUES(rate), source='api'",
                        [$currency, $date, $novo]);
                } catch (Exception $e) {}
            }
            return self::$cache[$ck] = $novo;
        }

        // 4) última cotação conhecida
        try {
            // "<= data": sem isso, um buraco em setembro receberia a cotação de dezembro.
            $u = $db->fetch("SELECT rate FROM fx_rates WHERE currency=? AND rate_date <= ?
                             ORDER BY rate_date DESC LIMIT 1", [$currency, $date]);
            if ($u && (float)$u['rate'] > 0) return self::$cache[$ck] = (float)$u['rate'];
        } catch (Exception $e) {}

        // 5) valor de segurança — nunca deveria ser alcançado em produção.
        // Entre agosto e dezembro de 2026 TODO valor em USD foi convertido aqui,
        // a 5,40 fixo, porque as duas APIs usadas morreram (429 e 401) e nada
        // reclamava. Agora reclama.
        $fb = self::FALLBACK[$currency] ?? 1.0;
        if (empty(self::$avisouFallback[$currency]) && function_exists('app_log')) {
            self::$avisouFallback[$currency] = true;
            app_log('error', "Câmbio {$currency}: nenhuma fonte respondeu, usando valor fixo {$fb}", [
                'moeda' => $currency, 'data' => $date, 'taxa_fixa' => $fb,
            ]);
        }
        return self::$cache[$ck] = $fb;
    }

    /** Converte para BRL. Devolve [valorBRL, cotação]. */
    public static function paraBRL($db, $valor, $currency, $date = null) {
        $taxa = self::rate($db, $currency, $date);
        return [round((float)$valor * $taxa, 2), $taxa];
    }

    /** Moeda de uma conta de anúncios (padrão BRL). */
    public static function moedaDaConta($db, $accountId) {
        static $cache = [];
        if (isset($cache[$accountId])) return $cache[$accountId];
        $m = 'BRL';
        try {
            $r = $db->fetch("SELECT currency FROM ad_accounts WHERE account_id=?", [$accountId]);
            if ($r && !empty($r['currency'])) $m = strtoupper($r['currency']);
        } catch (Exception $e) {}
        return $cache[$accountId] = $m;
    }

    /**
     * Moeda da campanha. Num evento com contas em moedas diferentes (uma em
     * BRL e outra em USD, por exemplo), pegar "a primeira conta do evento"
     * acerta uma campanha e erra todas as outras. A campanha carrega a conta
     * dela nos próprios snapshots — essa é a fonte certa.
     *
     * @return array [moeda, taxa] — ['BRL', 1.0] quando não há conversão.
     */
    public static function moedaDaCampanha($db, $campaignId, $eventIdFallback = null) {
        static $cache = [];
        $k = (string)$campaignId;
        if (isset($cache[$k])) return $cache[$k];

        $m = '';
        try {
            // currency do snapshot é o que o sync_fx realmente aplicou ao gasto
            $r = $db->fetch(
                "SELECT COALESCE(NULLIF(cs.currency,''), a.currency) AS moeda
                 FROM campaign_snapshots cs
                 LEFT JOIN ad_accounts a ON a.account_id = cs.account_id
                 WHERE cs.campaign_id = ?
                   AND COALESCE(NULLIF(cs.currency,''), a.currency) IS NOT NULL
                 ORDER BY cs.snapshot_date DESC LIMIT 1", [$campaignId]);
            if ($r && !empty($r['moeda'])) $m = strtoupper($r['moeda']);
        } catch (Exception $e) {}

        // Campanha nova, ainda sem snapshot: usa a moeda não-BRL do evento.
        if ($m === '' && $eventIdFallback) {
            try {
                $r = $db->fetch("SELECT a.currency FROM event_accounts ea
                                 JOIN ad_accounts a ON a.account_id = ea.account_id
                                 WHERE ea.event_id = ? AND a.currency IS NOT NULL
                                   AND a.currency <> '' AND UPPER(a.currency) <> 'BRL'
                                 LIMIT 1", [$eventIdFallback]);
                if ($r && !empty($r['currency'])) $m = strtoupper($r['currency']);
            } catch (Exception $e) {}
        }

        if ($m === '' || $m === 'BRL') return $cache[$k] = ['BRL', 1.0];
        $t = self::rate($db, $m);
        if (!$t || $t <= 0) $t = 1.0;
        return $cache[$k] = [$m, $t];
    }

    /**
     * Cotação de fechamento do dia. Devolve [taxa, dataDaResposta].
     *
     * A data de volta importa: fora de dia útil (e hoje antes da publicação do
     * BCE, ~12h BRT) a resposta é do último dia útil. Quem chama decide se
     * grava aquilo sob a data pedida.
     *
     * Fontes, nesta ordem — todas gratuitas e sem chave:
     *   1. Frankfurter (BCE): tem histórico e resolve dia não útil sozinha
     *   2. open.er-api.com: só "hoje", usada apenas quando a data pedida é hoje
     *   3. AwesomeAPI: era a principal; hoje devolve 429 (cota). Fica por último
     *      caso volte a funcionar.
     *
     * A exchangerate.host saiu: passou a exigir chave e responde 401.
     */
    private static function buscarApi($currency, $date) {
        $hoje = date('Y-m-d');

        // 1) Frankfurter — histórico, segue redirecionamento
        $j = self::http("https://api.frankfurter.app/{$date}?base={$currency}&symbols=BRL");
        if ($j && isset($j['rates']['BRL']) && (float)$j['rates']['BRL'] > 0) {
            return [(float)$j['rates']['BRL'], (string)($j['date'] ?? $date)];
        }

        // 2) open.er-api — só serve para hoje; gravá-la sob data passada seria errado
        if ($date === $hoje) {
            $j2 = self::http("https://open.er-api.com/v6/latest/{$currency}");
            if ($j2 && isset($j2['rates']['BRL']) && (float)$j2['rates']['BRL'] > 0) {
                return [(float)$j2['rates']['BRL'], $hoje];
            }
        }

        // 3) AwesomeAPI, se um dia voltar
        $ymd = str_replace('-', '', $date);
        $j3 = self::http("https://economia.awesomeapi.com.br/json/daily/{$currency}-BRL/1?start_date={$ymd}&end_date={$ymd}");
        if ($j3 && isset($j3[0]['bid']) && (float)$j3[0]['bid'] > 0) {
            $d = !empty($j3[0]['timestamp']) ? date('Y-m-d', (int)$j3[0]['timestamp']) : $date;
            return [(float)$j3[0]['bid'], $d];
        }

        return [0.0, ''];
    }

    private static function http($url) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_SSL_VERIFYPEER => true,
            // Sem isto a Frankfurter morre num 301 e o sistema cai no valor fixo.
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        ]);
        $raw = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code < 200 || $code >= 300) return null;
        $j = json_decode($raw, true);
        return is_array($j) ? $j : null;
    }
}
