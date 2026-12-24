<?php
// includes/publico_coleta.php — coleta e gravação do perfil de público de um evento.
require_once __DIR__ . '/publico_fases.php';
require_once __DIR__ . '/meta_leads.php';
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/fx.php';
require_once __DIR__ . '/sync_alvos.php';

/** O $pede das funções abaixo: consulta a Meta e lança exceção se ela falhar. */
function publicoPedeMeta(string $versao, string $token): callable {
    return function (string $caminho) use ($versao, $token) {
        $ch = curl_init();
        curl_setopt_array($ch, [CURLOPT_URL => "https://graph.facebook.com/{$versao}/{$caminho}&access_token={$token}",
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_SSL_VERIFYPEER => true]);
        $raw = curl_exec($ch);
        $errC = curl_error($ch);
        curl_close($ch);
        usleep(400000);
        $r = $raw !== false ? json_decode($raw, true) : null;
        if (!$r || isset($r['error'])) throw new RuntimeException(str_replace($token, '***', $r['error']['message'] ?? ($errC ?: 'resposta inválida da Meta')));
        return $r;
    };
}

/** Perfil de um evento, do início da campanha até hoje. Vazio se ele não tem conta ou campanha vinculada. */
function publicoDoEvento($db, callable $pede, array $ev): array {
    $linhas = $db->fetchAll("SELECT campaign_id, objective FROM event_campaigns WHERE event_id=?", [$ev['id']]);
    $campanhas = array_column($linhas, 'campaign_id');
    $contas = $campanhas ? contasASincronizar($db, $ev) : [];
    if (!$contas) return [];
    $taxas = [];
    foreach ($contas as $c) $taxas[$c] = publicoTaxa($db, $c, $campanhas);
    return publicoColetar($pede, $contas, $linhas, $campanhas, $ev['date_campaign_start'] ?: date('Y-m-d', strtotime('-60 days')), date('Y-m-d'), $taxas);
}

/**
 * Quantos reais vale uma unidade da moeda da conta. O perfil soma o período inteiro, então usa a média do gasto
 * já convertido dia a dia nessas campanhas; sem esse gasto, a cotação de hoje.
 */
function publicoTaxa($db, string $conta, array $campanhas): float {
    $moeda = FX::moedaDaConta($db, $conta);
    if ($moeda === 'BRL') return 1.0;
    $r = $db->fetch("SELECT SUM(spend) AS reais, SUM(spend_original) AS original FROM campaign_snapshots
                     WHERE account_id=? AND spend_original > 0 AND campaign_id IN (" . implode(',', array_fill(0, count($campanhas), '?')) . ")",
        array_merge([$conta], $campanhas));
    return (float)($r['original'] ?? 0) > 0 ? (float)$r['reais'] / (float)$r['original'] : (float)FX::rate($db, $moeda);
}

/**
 * $pede(caminho) devolve a resposta da Meta e lança exceção se a chamada falhar.
 * Qualquer falha interrompe: perfil pela metade é pior que o anterior.
 * $taxas: conta => reais por unidade da moeda dela (publicoTaxa); conta fora da lista é em real.
 * Devolve tipo => valor => métricas.
 */
function publicoColetar(callable $pede, array $contas, array $linhas, array $campaignIds, string $desde, string $ate, array $taxas = []): array {
    $cortes = ['age' => 'age', 'gender' => 'gender', 'region' => 'region',
               'hour' => 'hourly_stats_aggregated_by_advertiser_time_zone', 'platform' => 'publisher_platform,platform_position'];

    $filtro = json_encode([[
        'field' => 'campaign.id', 'operator' => 'IN', 'value' => $campaignIds,
    ]]);

    $acumulado = [];   // tipo => valor => métricas

    foreach (publicoGrupos($linhas) as $prefixo => $idsGrupo) {
      $filtroGrupo = publicoFiltro($idsGrupo);
      foreach ($cortes as $corte => $breakdown) {
        if ($prefixo !== '' && !in_array($corte, ['age', 'gender', 'region', 'platform'], true)) continue;
        $tipo = $prefixo . $corte;
        foreach ($contas as $acc) {
            try {
                $r = $pede("{$acc}/insights"
                    . "?fields=impressions,reach,clicks,spend,actions"
                    . "&level=account"
                    . "&breakdowns=" . urlencode($breakdown)
                    . "&time_range=" . urlencode(json_encode(['since' => $desde, 'until' => $ate]))
                    . "&filtering=" . urlencode($filtroGrupo)
                    . "&limit=500");
            } catch (Exception $e) { throw new RuntimeException("{$tipo}: " . $e->getMessage()); }

            foreach ($r['data'] ?? [] as $linha) {
                // identifica o valor do corte
                if ($corte === 'age')        $valor = $linha['age'] ?? '?';
                elseif ($corte === 'gender') $valor = $linha['gender'] ?? '?';
                elseif ($corte === 'region') $valor = $linha['region'] ?? '?';
                elseif ($corte === 'hour')   $valor = substr((string)($linha['hourly_stats_aggregated_by_advertiser_time_zone'] ?? '00'), 0, 2);
                else $valor = trim(($linha['publisher_platform'] ?? '?') . ' · ' . ($linha['platform_position'] ?? ''), ' ·');

                $leads = metaLeads($linha['actions'] ?? []);
                $compras = 0;   // só a do pixel, como nas outras coletas: 'purchase' é a mesma compra com outro nome
                foreach ($linha['actions'] ?? [] as $a) {
                    if (($a['action_type'] ?? '') === 'offsite_conversion.fb_pixel_purchase') $compras += (int)$a['value'];
                }

                if (!isset($acumulado[$tipo][$valor])) {
                    $acumulado[$tipo][$valor] = ['impressions'=>0,'reach'=>0,'clicks'=>0,'spend'=>0,'purchases'=>0,'leads'=>0];
                }
                $acc2 = &$acumulado[$tipo][$valor];
                $acc2['impressions'] += (int)($linha['impressions'] ?? 0);
                $acc2['reach']       += (int)($linha['reach'] ?? 0);
                $acc2['clicks']      += (int)($linha['clicks'] ?? 0);
                $acc2['spend']       += (float)($linha['spend'] ?? 0) * ($taxas[$acc] ?? 1.0);
                $acc2['purchases']   += $compras;
                $acc2['leads']       += $leads;
                unset($acc2);
            }
        }
      }

      // alcance não se soma entre contas: só grava quando o evento usa uma conta
      if (count($contas) === 1) {
          $rR = $pede("{$contas[0]}/insights?fields=reach,impressions&level=account"
              . "&time_range=" . urlencode(json_encode(['since' => $desde, 'until' => $ate]))
              . "&filtering=" . urlencode($filtroGrupo));
          if (!empty($rR['data'][0]['reach']))
              $acumulado['alcance'][$prefixo === '' ? 'total' : rtrim($prefixo, ':')] = ['impressions'=>(int)($rR['data'][0]['impressions'] ?? 0),
                  'reach'=>(int)$rR['data'][0]['reach'], 'clicks'=>0, 'spend'=>0, 'purchases'=>0, 'leads'=>0];
      }
    }

    // ── Janelas de atribuição (compra por origem) ────────────────
    // Sem breakdown demográfico a Meta devolve conversão normalmente, então
    // aqui dá para saber quanto veio de clique recente, clique antigo ou view.
    foreach ($contas as $acc) {
        $rA = $pede("{$acc}/insights"
            . "?fields=actions,action_values,spend"
            . "&level=account"
            . "&action_attribution_windows=" . urlencode('["1d_click","7d_click","1d_view"]')
            . "&time_range=" . urlencode(json_encode(['since' => $desde, 'until' => $ate]))
            . "&filtering=" . urlencode($filtro)
            . "&limit=100");

        foreach ($rA['data'] ?? [] as $linha) {
            foreach ($linha['actions'] ?? [] as $a) {
                if (($a['action_type'] ?? '') !== 'offsite_conversion.fb_pixel_purchase') continue;
                foreach (['1d_click' => 'Clique (1 dia)', '7d_click' => 'Clique (7 dias)', '1d_view' => 'Visualização (1 dia)'] as $jan => $rot) {
                    if (!isset($a[$jan])) continue;
                    if (!isset($acumulado['atribuicao'][$rot])) {
                        $acumulado['atribuicao'][$rot] = ['impressions'=>0,'reach'=>0,'clicks'=>0,'spend'=>0,'purchases'=>0,'leads'=>0];
                    }
                    $acumulado['atribuicao'][$rot]['purchases'] += (int)$a[$jan];
                    $acumulado['atribuicao'][$rot]['impressions'] += (int)$a[$jan]; // usado só para ordenar/proporção
                }
            }
        }
    }

    // ── Funil completo (etapas que a Meta devolve sem breakdown) ──
    foreach ($contas as $acc) {
        $rF = $pede("{$acc}/insights"
            . "?fields=actions,action_values"
            . "&level=account"
            . "&time_range=" . urlencode(json_encode(['since' => $desde, 'until' => $ate]))
            . "&filtering=" . urlencode($filtro)
            . "&limit=100");

        $mapaFunil = [
            'offsite_conversion.fb_pixel_view_content'      => 'Visualizou',
            'landing_page_view'                             => 'Abriu a página',
            'offsite_conversion.fb_pixel_add_to_cart'       => 'Carrinho',
            'offsite_conversion.fb_pixel_initiate_checkout' => 'Checkout',
            'offsite_conversion.fb_pixel_add_payment_info'  => 'Pagamento',
            'offsite_conversion.fb_pixel_purchase'          => 'Compra',
        ];
        foreach ($rF['data'] ?? [] as $linha) {
            foreach ($linha['actions'] ?? [] as $a) {
                $rot = $mapaFunil[$a['action_type'] ?? ''] ?? null;
                if (!$rot) continue;
                if (!isset($acumulado['funil'][$rot])) {
                    $acumulado['funil'][$rot] = ['impressions'=>0,'reach'=>0,'clicks'=>0,'spend'=>0,'purchases'=>0,'leads'=>0];
                }
                $acumulado['funil'][$rot]['purchases']   += (int)$a['value'];
                $acumulado['funil'][$rot]['impressions'] += (int)$a['value'];
            }
        }
    }

    return $acumulado;
}

/** Troca o perfil do evento numa transação: se a gravação falhar, o anterior continua. */
function publicoGravar($db, int $eventId, array $acumulado): int {
    $pdo = conexaoViva($db);   // a coleta acabou de passar minutos falando com a Meta
    $pdo->beginTransaction();
    $n = 0;
    try {
        $db->execute("DELETE FROM event_audience WHERE event_id=?", [$eventId]);
        foreach ($acumulado as $tipo => $valores) {
            foreach ($valores as $valor => $m) {
                $db->execute("INSERT INTO event_audience
                    (event_id, tipo, valor, impressions, reach, clicks, spend, purchases, leads)
                    VALUES (?,?,?,?,?,?,?,?,?)",
                    [$eventId, $tipo, mb_substr((string)$valor, 0, 60), $m['impressions'], $m['reach'],
                     $m['clicks'], round($m['spend'], 2), $m['purchases'], $m['leads']]);
                $n++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        // se o banco já desfez, ou a conexão caiu, desfazer também falha; o motivo que interessa é o primeiro
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $outro) {}
        throw new RuntimeException($e->getMessage());
    }
    return $n;
}
