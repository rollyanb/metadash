<?php
// includes/sync_alvos.php — quem os crons ainda precisam sincronizar.
// A Meta atribui compras com atraso: o evento segue na fila por alguns dias depois do fim.

const SYNC_DIAS_APOS_FIM = 7;

/** Condição SQL (alias e) dos eventos em andamento ou recém-encerrados; usa 2 vezes a data de corte. */
function sqlEventoEmAndamento() {
    return "((e.status='active' AND (e.date_campaign_end IS NULL OR e.date_campaign_end >= ?))
         OR (e.status='finished' AND COALESCE(e.date_campaign_end, e.date_event) >= ?))";
}

function dataDeCorte($hoje = null) {
    return date('Y-m-d', strtotime(($hoje ?: date('Y-m-d')) . ' -' . SYNC_DIAS_APOS_FIM . ' days'));
}

/** Eventos com campanhas vinculadas que o cron de gastos deve enfileirar. */
function eventosParaSincronizar($db, $hoje = null) {
    $hoje = $hoje ?: date('Y-m-d');
    $corte = dataDeCorte($hoje);
    return $db->fetchAll(
        "SELECT e.* FROM events e WHERE " . sqlEventoEmAndamento() . "
           AND (e.date_campaign_start IS NULL OR e.date_campaign_start <= ?)
           AND EXISTS (SELECT 1 FROM event_campaigns ec WHERE ec.event_id=e.id)
         ORDER BY e.date_event", [$corte, $corte, $hoje]);
}

/** Contas de um evento: as vinculadas ou, sem vínculo, a principal. (contasDoEvento, em tax_accounts.php, sai das campanhas.) */
function contasASincronizar($db, array $evento): array {
    $contas = array_column($db->fetchAll('SELECT account_id FROM event_accounts WHERE event_id=?', [$evento['id']]), 'account_id');
    if (!$contas && !empty($evento['account_id'])) $contas = [$evento['account_id']];
    return array_values(array_unique($contas));
}

const SYNC_HORAS_APOS_FIM = 6;

/** Houve rodada terminada (com sucesso, parcial ou falha) nas últimas horas? Usa o relógio do banco. */
function sincronizadoHaPouco($db, $eventId) {
    $r = $db->fetch("SELECT created_at, NOW() AS agora FROM event_sync_runs
                     WHERE event_id=? AND status IN ('succeeded','partial','failed') ORDER BY id DESC LIMIT 1", [$eventId]);
    return $r && strtotime($r['agora']) - strtotime($r['created_at']) < SYNC_HORAS_APOS_FIM * 3600;
}

/** Depois do fim, basta sincronizar de poucas em poucas horas (poupa o limite da Meta). */
function eventoJaTerminou(array $event, $hoje = null) {
    $hoje = $hoje ?: date('Y-m-d');
    $fim = $event['date_campaign_end'] ?: (($event['status'] ?? '') === 'finished' ? $event['date_event'] : null);
    return $fim && substr($fim, 0, 10) < $hoje;
}

/** Contas dos eventos em andamento: as vinculadas e a principal de cada evento. */
function contasDeEventosEmAndamento($db, $hoje = null) {
    $corte = dataDeCorte($hoje);
    $onde = sqlEventoEmAndamento();
    $ids = array_column($db->fetchAll(
        "SELECT ea.account_id FROM event_accounts ea JOIN events e ON e.id=ea.event_id WHERE $onde", [$corte, $corte]), 'account_id');
    $ids = array_merge($ids, array_column($db->fetchAll(
        "SELECT e.account_id FROM events e WHERE $onde", [$corte, $corte]), 'account_id'));
    return array_values(array_unique(array_filter($ids)));
}

/** Põe na coleta de criativos toda conta de evento que ainda não está. */
function registrarContasDeCriativos($db, array $ids) {
    if (!$ids) return;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $contas = $db->fetchAll("SELECT account_id FROM ad_accounts WHERE status IN ('ACTIVE','PAYMENT_REQUIRED') AND account_id IN ($ph)
                             AND account_id NOT IN (SELECT account_id FROM creative_sync_accounts)", $ids);
    foreach ($contas as $c) $db->execute("INSERT INTO creative_sync_accounts (account_id) VALUES (?)", [$c['account_id']]);
}

const CRIATIVOS_A_CADA_MINUTOS = 3 * 24 * 60;

/** A coleta de criativos roda a cada 3 dias por conta. $minutos vem do relógio do banco; null = nunca coletou. Devolve [coletar, motivo de pular]. */
function precisaColetarCriativos($minutos, $forcar = false) {
    if ($forcar || $minutos === null || (int)$minutos > CRIATIVOS_A_CADA_MINUTOS) return [true, ''];
    return [false, 'sync há ' . round((int)$minutos / 60, 1) . 'h'];
}

/**
 * Contas do sync de conversões: ativas, com pagamento pendente e todas as de
 * eventos em andamento (essas primeiro, para não ficarem de fora se o tempo acabar).
 */
function contasParaConversoes($db, $hoje = null) {
    $ids = contasDeEventosEmAndamento($db, $hoje);

    $ou = $ids ? ' OR account_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : '';
    $contas = $db->fetchAll("SELECT account_id, account_name FROM ad_accounts
                             WHERE status IN ('ACTIVE','PAYMENT_REQUIRED'){$ou} ORDER BY account_id", $ids);
    $doEvento = []; $outras = [];
    foreach ($contas as $c) { if (in_array($c['account_id'], $ids, true)) $doEvento[] = $c; else $outras[] = $c; }
    return array_merge($doEvento, $outras);
}

/**
 * Anota que as conversões por campanha desta conta foram lidas por inteiro. A Meta não manda linha de quem não teve veiculação nem venda:
 * sem esta anotação, "não houve" e "não coletado" ficam iguais.
 */
function anotarContaEmDia($db, string $conta): void {
    $db->execute('REPLACE INTO system_settings (`key`, `value`) VALUES (?, ?)', ['conv_ok_' . $conta, date('Y-m-d H:i:s')]);
}

/** Destas contas, as que foram lidas por inteiro de $desde em diante. */
function contasEmDia($db, array $contas, string $desde): array {
    if (!$contas) return [];
    try {
        $r = $db->fetchAll('SELECT `key` AS k FROM system_settings WHERE `value` >= ? AND `key` IN (' . implode(',', array_fill(0, count($contas), '?')) . ')',
            array_merge([$desde], array_map(function ($c) { return 'conv_ok_' . $c; }, $contas)));
    } catch (Exception $e) { return []; }              // sem prova, vale como não coletada
    return array_map(function ($l) { return substr($l['k'], 8); }, $r);
}
