<?php
// includes/tx_events.php
// Vínculo opcional entre uma transação do TikTok (tabela transactions) e um evento.
// As cobranças da Meta continuam vinculadas pelos recibos (paid_transaction_items).
// TikTok entra sem imposto, e só em BRL (o total do evento não converte moeda).

function txEventsEnsure($db): void {
    static $feito = false;
    if ($feito) return;
    $db->execute("CREATE TABLE IF NOT EXISTS transaction_events (
        transaction_id INT NOT NULL PRIMARY KEY,
        event_id INT UNSIGNED NOT NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_event (event_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $feito = true;
}

const TX_EVENTS_TIKTOK = "FROM transaction_events te
    JOIN transactions t ON t.id = te.transaction_id AND t.platform = 'tiktok' AND t.status = 'SETTLED'
         AND COALESCE(NULLIF(t.currency, ''), 'BRL') = 'BRL'";

/** Total de TikTok vinculado ao evento (todo o período). Falha não derruba o financeiro. */
function tiktokEventSpend($db, int $eventId): float {
    try {
        txEventsEnsure($db);
        $r = $db->fetch("SELECT COALESCE(SUM(t.amount), 0) total " . TX_EVENTS_TIKTOK . " WHERE te.event_id = ?", [$eventId]);
        return round((float)($r['total'] ?? 0), 2);
    } catch (Throwable $e) {
        error_log('tiktokEventSpend: ' . $e->getMessage());
        return 0.0;
    }
}

/** TikTok vinculado ao evento, por dia: ['AAAA-MM-DD' => valor]. Sem datas = tudo. */
function tiktokEventDaily($db, int $eventId, ?string $de = null, ?string $ate = null): array {
    try {
        txEventsEnsure($db);
        $sql = "SELECT DATE(t.transaction_date) dia, SUM(t.amount) total " . TX_EVENTS_TIKTOK . " WHERE te.event_id = ?";
        $p = [$eventId];
        if ($de !== null) { $sql .= " AND DATE(t.transaction_date) BETWEEN ? AND ?"; $p[] = $de; $p[] = $ate; }
        $dias = [];
        foreach ($db->fetchAll($sql . " GROUP BY DATE(t.transaction_date)", $p) as $r) $dias[$r['dia']] = (float)$r['total'];
        return $dias;
    } catch (Throwable $e) {
        error_log('tiktokEventDaily: ' . $e->getMessage());
        return [];
    }
}

/** Soma o TikTok nas linhas diárias do link do cliente (cria o dia se a Meta não teve gasto). */
function tiktokMergeDaily(array $daily, array $dias): array {
    if (!$dias) return $daily;
    $porDia = [];
    foreach ($daily as $d) $porDia[$d['snapshot_date']] = $d;
    foreach ($dias as $dia => $v) {
        if (!isset($porDia[$dia])) $porDia[$dia] = ['snapshot_date' => $dia, 'purchases' => 0, 'revenue' => 0, 'spend' => 0,
            'leads' => 0, 'views' => 0, 'add_to_cart' => 0, 'checkout' => 0, 'impressions' => 0, 'clicks' => 0, 'reach' => 0];
        $porDia[$dia]['spend'] += $v;
        $porDia[$dia]['tiktok'] = $v;
    }
    ksort($porDia);
    return array_values($porDia);
}

/**
 * Vincula (ou desvincula, com $eventId = 0) várias transações TikTok. Cada item é conferido:
 * tem de ser TikTok, de uma conta liberada, e o usuário precisa ter acesso ao evento atual
 * da cobrança e ao novo. $contas e $eventos: null = todos (admin).
 * Retorna ['salvas' => n, 'recusadas' => n].
 */
function txEventsSet($db, array $ids, int $eventId, ?array $contas, $userId, ?array $eventos): array {
    $contas  = $contas  === null ? null : array_map('strval', $contas);
    $eventos = $eventos === null ? null : array_map('intval', $eventos);
    $salvas = 0; $recusadas = 0;
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        $tx = $db->fetch("SELECT account_id FROM transactions WHERE id = ? AND platform = 'tiktok'", [$id]);
        if (!$tx || ($contas !== null && !in_array((string)$tx['account_id'], $contas, true))) { $recusadas++; continue; }
        if ($eventos !== null) {
            $atual = $db->fetch("SELECT event_id FROM transaction_events WHERE transaction_id = ?", [$id]);
            if (($atual && !in_array((int)$atual['event_id'], $eventos, true))
                || ($eventId && !in_array($eventId, $eventos, true))) { $recusadas++; continue; }
        }
        if ($eventId) {
            $db->execute("INSERT INTO transaction_events (transaction_id, event_id, created_by) VALUES (?,?,?)
                          ON DUPLICATE KEY UPDATE event_id = VALUES(event_id), created_by = VALUES(created_by)",
                [$id, $eventId, $userId]);
        } else {
            $db->execute("DELETE FROM transaction_events WHERE transaction_id = ?", [$id]);
        }
        $salvas++;
    }
    return ['salvas' => $salvas, 'recusadas' => $recusadas];
}
