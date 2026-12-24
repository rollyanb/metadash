<?php
// includes/event_accounts.php — vínculo entre evento e contas de anúncios.
// Regra: o vínculo só é trocado quando chega pelo menos uma conta marcada.

/** Contas para as "Configurações" do evento: usáveis + todas as já vinculadas. */
function contasParaConfiguracao($db, $eventId) {
    $vinculadas = [];
    try {
        $vinculadas = array_column($db->fetchAll("SELECT account_id FROM event_accounts WHERE event_id=?", [$eventId]), 'account_id');
    } catch (Exception $e) {}
    $ev = $db->fetch("SELECT account_id FROM events WHERE id=?", [$eventId]);
    if (!empty($ev['account_id'])) $vinculadas[] = $ev['account_id'];
    $vinculadas = array_values(array_unique($vinculadas));

    $ou = $vinculadas ? ' OR account_id IN (' . implode(',', array_fill(0, count($vinculadas), '?')) . ')' : '';
    $contas = $db->fetchAll("SELECT account_id, account_name, status FROM ad_accounts
                             WHERE status IN ('ACTIVE','INACTIVE','PAYMENT_REQUIRED'){$ou}
                             ORDER BY account_name", $vinculadas);
    // conta vinculada que sumiu do cadastro também precisa aparecer marcada
    foreach (array_diff($vinculadas, array_column($contas, 'account_id')) as $id) {
        $contas[] = ['account_id' => $id, 'account_name' => $id, 'status' => ''];
    }
    return $contas;
}

/**
 * Troca as contas do evento pelas marcadas (a primeira vira a principal).
 * Lista vazia ou ausente não mexe em nada. Devolve true se trocou.
 */
function salvarContasDoEvento($db, $eventId, $contas) {
    if (!is_array($contas)) return false;
    $contas = array_values(array_unique(array_filter(array_map('trim', $contas))));
    if (!$contas) return false;

    $pdo = $db->getConnection();
    $pdo->beginTransaction();
    try {
        $db->execute("DELETE FROM event_accounts WHERE event_id=?", [$eventId]);
        foreach ($contas as $c) {
            $db->execute("INSERT IGNORE INTO event_accounts (event_id, account_id) VALUES (?,?)", [$eventId, $c]);
        }
        $db->execute("UPDATE events SET account_id=? WHERE id=?", [$contas[0], $eventId]);
        $pdo->commit();
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $outro) {}   // com a conexão caída também falha; o erro que vale é o primeiro
        throw $e;
    }
    return true;
}

/** Edita o budget; a conta principal só muda se vier uma conta preenchida. */
function salvarBudgetDoEvento($db, $eventId, $budget, $conta = null) {
    $db->execute("UPDATE events SET budget=? WHERE id=?", [$budget, $eventId]);
    if (is_string($conta) && trim($conta) !== '') {
        $db->execute("UPDATE events SET account_id=? WHERE id=?", [trim($conta), $eventId]);
    }
}
