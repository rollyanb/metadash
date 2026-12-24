<?php
// paid_transactions.php — Transações pagas (recibos do Business Manager) vinculadas a eventos.
// Importe o zip exportado em Business Manager › Faturamento › Transações › Baixar recibos.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/receipt_parser.php';
require_once __DIR__ . '/includes/tx_events.php';
require_once __DIR__ . '/includes/logger.php';

Auth::requireLogin();
if (!Auth::isAdmin()) { header('Location: index.php'); exit; } // página só do admin
$isAdmin = true;
$canImport = true;
$canAssign = true;
$db = Database::getInstance();

$message = ''; $msgType = 'success';

// ── AJAX: salvar várias atribuições de uma vez ────────────────
if (($_GET['ajax'] ?? '') === 'assign') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$canAssign) { echo json_encode(['error' => 'Sem permissão']); exit; }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $pairs = $in['pairs'] ?? [];
    $n = 0;
    foreach ($pairs as $pr) {
        $itemId = (int)($pr['item'] ?? 0);
        $eid    = (int)($pr['event'] ?? 0);
        if (!$itemId) continue;
        $db->execute("UPDATE paid_transaction_items SET event_id = ?, match_source = 'manual' WHERE id = ?",
            [$eid ?: null, $itemId]);
        $n++;
    }
    echo json_encode(['success' => true, 'saved' => $n]);
    exit;
}

function matchEvent($db, $campaignName, $campMap, $tagMap) {
    $key = mb_strtolower(preg_replace('/\s+/', ' ', trim($campaignName)));
    if (isset($campMap[$key])) return [$campMap[$key], 'campanha'];
    foreach ($tagMap as $tag => $eid) {
        if ($tag !== '' && mb_stripos($key, $tag) !== false) return [$eid, 'tag'];
    }
    return [null, ''];
}

function loadMaps($db) {
    $campMap = [];
    foreach ($db->fetchAll("SELECT campaign_name, event_id FROM event_campaigns") as $r) {
        $campMap[mb_strtolower(preg_replace('/\s+/', ' ', trim($r['campaign_name'])))] = (int)$r['event_id'];
    }
    $tagMap = [];
    foreach ($db->fetchAll("SELECT tag, event_id FROM event_tags") as $r) {
        $tagMap[mb_strtolower(trim($r['tag']))] = (int)$r['event_id'];
    }
    return [$campMap, $tagMap];
}

function revincular($db) {
    // Reaplica campanha/tag em tudo que não foi atribuído manualmente
    list($campMap, $tagMap) = loadMaps($db);
    $items = $db->fetchAll("SELECT id, campaign_name FROM paid_transaction_items WHERE match_source IN ('', 'campanha', 'tag')");
    $n = 0;
    foreach ($items as $it) {
        list($eid, $src) = matchEvent($db, $it['campaign_name'], $campMap, $tagMap);
        $db->execute("UPDATE paid_transaction_items SET event_id = ?, match_source = ? WHERE id = ?", [$eid, $src, $it['id']]);
        if ($eid) $n++;
    }
    return $n;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ── Importar zip ──
    if ($canImport && isset($_FILES['receipts_zip']) && $_FILES['receipts_zip']['error'] === UPLOAD_ERR_OK) {
        list($txs, $errs) = ReceiptParser::parseZip($_FILES['receipts_zip']['tmp_name']);
        list($campMap, $tagMap) = loadMaps($db);
        $novos = 0; $repetidos = 0; $linhas = 0; $vinculadas = 0; $falhas = [];
        foreach ($txs as $tx) {
            $exists = $db->fetch("SELECT id FROM paid_transactions WHERE transaction_id = ?", [$tx['transaction_id']]);
            if ($exists) { $repetidos++; continue; }
            $pdo = $db->getConnection();   // a de agora: se o banco caiu no recibo anterior, a consulta acima já abriu outra
            // recibo e campanhas entram juntos: gravado pela metade, o próximo envio diria "já existia" e as linhas nunca viriam
            try {
                $pdo->beginTransaction();
                $db->execute("INSERT INTO paid_transactions
                    (transaction_id, account_name, billing_account, paid_at, status, payment_method, reference, total, subtotal, taxes)
                    VALUES (?,?,?,?,?,?,?,?,?,?)",
                    [$tx['transaction_id'], (string)$tx['account_name'], $tx['billing_account'], $tx['paid_at'],
                     $tx['status'], $tx['payment_method'], $tx['reference'], $tx['total'], $tx['subtotal'], $tx['taxes']]);
                $comEvento = 0;
                foreach ($tx['campaigns'] as $c) {
                    list($eid, $src) = matchEvent($db, $c['name'], $campMap, $tagMap);
                    $db->execute("INSERT INTO paid_transaction_items
                        (transaction_id, campaign_name, value, period_start, period_end, event_id, match_source)
                        VALUES (?,?,?,?,?,?,?)",
                        [$tx['transaction_id'], $c['name'], $c['value'], $c['period_start'], $c['period_end'], $eid, $src]);
                    if ($eid) $comEvento++;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $outro) {}   // com a conexão caída também falha; o erro que vale é o primeiro
                $falhas[] = (string)$tx['transaction_id'];
                app_log('error', 'Recibo não importado: ' . $e->getMessage(), ['transacao' => $tx['transaction_id']]);
                continue;
            }
            $novos++; $linhas += count($tx['campaigns']); $vinculadas += $comEvento;
        }
        $message = "✅ Importadas {$novos} transações novas ({$repetidos} já existiam). {$vinculadas}/{$linhas} linhas de campanha vinculadas a eventos automaticamente.";
        if ($errs) { $message .= ' ⚠️ Arquivos não reconhecidos: ' . count($errs) . ' (' . htmlspecialchars(implode(', ', array_slice($errs, 0, 3))) . '...)'; }
        if ($falhas) { $message .= ' ❌ Recibos com erro ao gravar: ' . count($falhas) . ' (' . htmlspecialchars(implode(', ', array_slice($falhas, 0, 3))) . '). Envie o mesmo zip de novo: só entra o que faltou.'; $msgType = 'error'; }
    }
    // ── Criar tag ──
    elseif ($canImport && isset($_POST['add_tag'], $_POST['tag'], $_POST['tag_event_id']) && trim($_POST['tag']) !== '') {
        $db->execute("INSERT INTO event_tags (tag, event_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE event_id = VALUES(event_id)",
            [trim($_POST['tag']), (int)$_POST['tag_event_id']]);
        $n = revincular($db);
        $message = "✅ Tag salva. Revinculação aplicada ({$n} linhas com evento).";
    }
    // ── Remover tag ──
    elseif ($canImport && isset($_POST['del_tag'])) {
        $db->execute("DELETE FROM event_tags WHERE id = ?", [(int)$_POST['del_tag']]);
        $n = revincular($db);
        $message = "✅ Tag removida. Revinculação aplicada ({$n} linhas com evento).";
    }
    // ── Atribuição manual de uma linha ──
    elseif ($canAssign && isset($_POST['assign_item'], $_POST['assign_event_id'])) {
        $eid = (int)$_POST['assign_event_id'];
        $db->execute("UPDATE paid_transaction_items SET event_id = ?, match_source = 'manual' WHERE id = ?",
            [$eid ?: null, (int)$_POST['assign_item']]);
        $message = $eid ? "✅ Linha atribuída manualmente." : "✅ Atribuição removida.";
    }
    // ── Revincular tudo ──
    elseif ($canImport && isset($_POST['relink_all'])) {
        $n = revincular($db);
        $message = "✅ Revinculação completa: {$n} linhas com evento.";
    }
}

// ── Filtros ──
$fEventRaw = isset($_GET['event']) ? (string)$_GET['event'] : '';
// "sem" é a fila de trabalho: só o que ainda não tem evento.
$semEvento = ($fEventRaw === 'sem');
$fEvent    = $semEvento ? 0 : (int)$fEventRaw;

// Um item conta como sem evento quando event_id é nulo OU aponta para um
// evento que não existe mais — apagar um evento não limpa esta tabela.
$SEM_EVENTO_SQL = '(i.event_id IS NULL OR e.id IS NULL)';
$fStatus = isset($_GET['status']) ? $_GET['status'] : 'Pago'; // padrão: só pagas
$fMonth  = isset($_GET['month'])  ? $_GET['month'] : '';

$where = []; $params = [];
if ($fStatus !== '' && $fStatus !== 'todos') { $where[] = "t.status = ?"; $params[] = $fStatus; }
if ($fMonth !== '' && preg_match('/^\d{4}-\d{2}$/', $fMonth)) { $where[] = "DATE_FORMAT(t.paid_at, '%Y-%m') = ?"; $params[] = $fMonth; }
if ($semEvento) {
    $where[] = "t.transaction_id IN (SELECT i.transaction_id FROM paid_transaction_items i
                                     LEFT JOIN events e ON e.id = i.event_id
                                     WHERE $SEM_EVENTO_SQL)";
} elseif ($fEvent) {
    $where[] = "t.transaction_id IN (SELECT transaction_id FROM paid_transaction_items WHERE event_id = ?)"; $params[] = $fEvent;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$txs = $db->fetchAll("SELECT t.* FROM paid_transactions t $whereSql ORDER BY t.paid_at DESC LIMIT 300", $params);
$eventsByTx = [];
$itemsByTx = [];
if ($txs) {
    $tids = array_column($txs, 'transaction_id');
    $ph = implode(',', array_fill(0, count($tids), '?'));
    $rows = $db->fetchAll("SELECT i.*, e.name AS event_name FROM paid_transaction_items i
                           LEFT JOIN events e ON e.id = i.event_id
                           WHERE i.transaction_id IN ($ph) ORDER BY i.value DESC", $tids);
    foreach ($rows as $r) {
        $itemsByTx[$r['transaction_id']][] = $r;
        if ($r['event_id'] && $r['event_name']) {
            $eventsByTx[$r['transaction_id']][$r['event_id']]['name'] = $r['event_name'];
            $eventsByTx[$r['transaction_id']][$r['event_id']]['value'] =
                ($eventsByTx[$r['transaction_id']][$r['event_id']]['value'] ?? 0) + $r['value'];
        }
    }
}

// Resumo pago por evento (respeita filtro de mês)
$sumWhere = "t.status = 'Pago'"; $sumParams = [];
if ($fMonth !== '' && preg_match('/^\d{4}-\d{2}$/', $fMonth)) { $sumWhere .= " AND DATE_FORMAT(t.paid_at, '%Y-%m') = ?"; $sumParams[] = $fMonth; }
$porEvento = $db->fetchAll("
    SELECT COALESCE(e.name, '(sem evento)') AS ev, e.id AS event_id, SUM(i.value) AS pago
    FROM paid_transaction_items i
    JOIN paid_transactions t ON t.transaction_id = i.transaction_id
    LEFT JOIN events e ON e.id = i.event_id
    WHERE $sumWhere
    GROUP BY e.id, e.name ORDER BY pago DESC", $sumParams);

$eventos = $db->fetchAll("SELECT id, name FROM events ORDER BY name");

// ── TikTok importado (tiktok_import.php): não tem recibo; o vínculo é por cobrança ──
$tiktok = [];
$ttCortada = false;
try {
    txEventsEnsure($db);
    // O import só grava cobrança paga, então Falha/Pendente não têm TikTok.
    if (in_array($fStatus, ['Pago', 'todos', ''], true)) {
        $ttWhere = "t.platform = 'tiktok' AND t.status = 'SETTLED'"; $ttParams = [];
        if ($fMonth !== '' && preg_match('/^\d{4}-\d{2}$/', $fMonth)) { $ttWhere .= " AND DATE_FORMAT(t.transaction_date, '%Y-%m') = ?"; $ttParams[] = $fMonth; }
        $ttFrom = "FROM transactions t
            LEFT JOIN transaction_events te ON te.transaction_id = t.id
            LEFT JOIN events e ON e.id = te.event_id
            LEFT JOIN tiktok_accounts ta ON ta.account_id = t.account_id
            WHERE $ttWhere";
        // Somas por evento (sem LIMIT), antes do filtro da lista; mesma regra do total do evento.
        foreach ($db->fetchAll("SELECT e.id AS event_id, e.name AS ev, SUM(t.amount) AS pago $ttFrom
                AND e.id IS NOT NULL AND COALESCE(NULLIF(t.currency, ''), 'BRL') = 'BRL' GROUP BY e.id, e.name", $ttParams) as $s) {
            $achou = false;
            foreach ($porEvento as &$pe) {
                if ((int)$pe['event_id'] === (int)$s['event_id']) { $pe['pago'] += $s['pago']; $pe['tiktok'] = $s['pago']; $achou = true; }
            }
            unset($pe);
            if (!$achou) $porEvento[] = $s + ['tiktok' => $s['pago']];
        }
        usort($porEvento, function ($a, $b) { return $b['pago'] <=> $a['pago']; });

        $ttFiltro = $semEvento ? ' AND e.id IS NULL' : ($fEvent ? ' AND e.id = ' . (int)$fEvent : '');
        $tiktok = $db->fetchAll("SELECT t.id, t.account_id, t.transaction_id, t.amount, t.currency, t.transaction_date,
                ta.name AS conta, e.id AS event_id $ttFrom $ttFiltro ORDER BY t.transaction_date DESC LIMIT 301", $ttParams);
        $ttCortada = count($tiktok) > 300;
        $tiktok = array_slice($tiktok, 0, 300);
    }
} catch (Exception $e) { error_log('paid_transactions.php TikTok: ' . $e->getMessage()); }
$tags    = $db->fetchAll("SELECT et.*, e.name AS event_name FROM event_tags et JOIN events e ON e.id = et.event_id ORDER BY et.tag");
// Mesmo recorte de $porEvento, senão o contador e a lista discordam.
$pendentes = $db->fetch("SELECT COUNT(*) c, COALESCE(SUM(i.value),0) v
                         FROM paid_transaction_items i
                         JOIN paid_transactions t ON t.transaction_id = i.transaction_id
                         LEFT JOIN events e ON e.id = i.event_id
                         WHERE $SEM_EVENTO_SQL AND $sumWhere", $sumParams);

// Link da fila de trabalho, preservando o mês escolhido.
$urlSemEvento = '?' . http_build_query(array_filter([
    'event'  => 'sem',
    'status' => 'Pago',
    'month'  => $fMonth,
]));
// Sugestão automática pela tag do nome da campanha (usa a tabela event_tags)
$tagMapAll = [];
foreach ($db->fetchAll("SELECT et.tag, et.event_id FROM event_tags et") as $tg) {
    $tagMapAll[mb_strtolower(trim($tg['tag']))] = (int)$tg['event_id'];
}
function sugerirEvento($campaignName, $tagMapAll) {
    $n = mb_strtolower($campaignName);
    foreach ($tagMapAll as $tag => $eid) {
        if ($tag !== '' && mb_strpos($n, $tag) !== false) return $eid;
    }
    return 0;
}

$statusBadge = function($s) {
    $map = ['Pago' => 'success', 'Falha' => 'error', 'Pendente' => 'warning'];
    $cls = $map[$s] ?? 'warning';
    return '<span class="badge badge-' . $cls . '">' . htmlspecialchars($s) . '</span>';
};
$fmt = function($v) { return 'R$' . number_format((float)$v, 2, ',', '.'); };
?>
<!DOCTYPE html>
<html lang="pt-BR" data-theme="<?= getTheme() ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Transações pagas — MetaDash</title>
<?php echoThemeAssets(); ?>
<style>
.tx-card{background:var(--sf);border:1px solid var(--bd);border-radius:12px;padding:14px 16px;margin-bottom:12px}
.tx-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.tx-items{margin-top:10px;border-top:1px solid var(--bd);padding-top:8px}
.tx-item{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:5px 0;font-size:12px}
.tx-item .ev{color:var(--ac);font-weight:600}
.tx-item .noev{color:var(--mt)}
.filters{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px}
.filters select,.filters input{width:auto;min-width:150px}
.tx-camp{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tx-valor{min-width:90px;text-align:right;font-weight:600}.tx-ev{min-width:220px;text-align:right}
@media(max-width:768px){
  /* filtros ocupam a largura; o nome comprido de um evento empurrava o campo para fora da tela */
  .filters>div{flex:1 1 100%;min-width:0}.filters select,.filters input{width:100%}
  /* cobrança: campanha e valor em cima, evento embaixo */
  .tx-item{flex-wrap:wrap}.tx-ev{flex:1 1 100%;min-width:0;text-align:left}.tx-ev select{width:100% !important}
}
.sum-table td{padding:5px 10px 5px 0;font-size:13px}
.tagchip{display:inline-flex;align-items:center;gap:6px;background:var(--s2);border:1px solid var(--bd);border-radius:20px;padding:3px 10px;font-size:12px;margin:3px 4px 0 0}
</style>
</head>
<body>
<?php $currentPage = 'paid_transactions'; $sidebarBase = ''; require __DIR__ . '/includes/sidebar.php'; ?>
<main class="main">
  <h1 class="page-title">💳 Transações pagas</h1>
  <p style="color:var(--mt);font-size:13px;margin-bottom:16px">Recibos do Business Manager vinculados aos eventos pelo desmembramento por campanha de cada cobrança.</p>

  <?php if ($message): ?><div class="alert alert-<?= $msgType ?>"><?= $message ?></div><?php endif; ?>

  <?php if ($canImport): ?>
  <div class="card">
    <div class="card-title">📥 Importar recibos</div>
    <p style="font-size:12px;color:var(--mt);margin-bottom:10px">Business Manager › Faturamento › Transações › selecione o período › <b>Baixar recibos</b> (zip). Pode importar o mesmo zip mais de uma vez — transações repetidas são ignoradas. Cobranças com status <b>Falha</b> são guardadas mas nunca somadas.</p>
    <form method="POST" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <?= Auth::csrfField() ?>
      <input type="file" name="receipts_zip" accept=".zip" required>
      <button type="submit" class="btn btn-p">Importar</button>
      <button type="submit" name="relink_all" value="1" class="btn btn-o" formnovalidate title="Reaplica o vínculo por campanha/tag em tudo que não foi atribuído manualmente">🔁 Revincular tudo</button>
    </form>
  </div>

  <div class="card">
    <div class="card-title">🏷️ Tags de evento (vínculo automático)</div>
    <p style="font-size:12px;color:var(--mt);margin-bottom:8px">Campanha sem correspondência exata é vinculada se o nome contiver uma tag. Ex.: tag <code>[BL RP]</code> → evento Baile Lotadão RP.</p>
    <div style="margin-bottom:10px">
      <?php foreach ($tags as $tg): ?>
      <span class="tagchip"><b><?= htmlspecialchars($tg['tag']) ?></b> → <?= htmlspecialchars($tg['event_name']) ?>
        <form method="POST" style="display:inline"><?= Auth::csrfField() ?><button type="submit" name="del_tag" value="<?= $tg['id'] ?>" style="background:none;border:none;color:var(--mt);cursor:pointer;padding:0">✕</button></form>
      </span>
      <?php endforeach; if (!$tags): ?><span style="font-size:12px;color:var(--mt)">Nenhuma tag ainda.</span><?php endif; ?>
    </div>
    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
      <?= Auth::csrfField() ?>
      <input type="text" name="tag" placeholder="[BL RP]" style="width:140px" required>
      <select name="tag_event_id" required>
        <option value="">Evento…</option>
        <?php foreach ($eventos as $ev): ?><option value="<?= $ev['id'] ?>"><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
      </select>
      <button type="submit" name="add_tag" value="1" class="btn btn-o">Adicionar tag</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($porEvento): ?>
  <div class="card">
    <div class="card-title">💰 Pago por evento<?= $fMonth ? ' — ' . htmlspecialchars($fMonth) : '' ?></div>
    <table class="sum-table">
      <?php foreach ($porEvento as $pe): ?>
      <tr>
        <td><?php if ($pe['event_id']): ?>
            <span style="color:var(--ac);font-weight:600"><?= htmlspecialchars($pe['ev']) ?></span>
          <?php else: ?>
            <a href="<?= htmlspecialchars($urlSemEvento) ?>" style="color:var(--mt);text-decoration:underline" title="Mostrar só estas linhas para atribuir">(sem evento) →</a>
          <?php endif; ?></td>
        <td style="text-align:right;font-weight:700"><?= $fmt($pe['pago']) ?><?php if (!empty($pe['tiktok'])): ?><div style="font-size:10px;font-weight:400;color:var(--mt)">inclui TikTok <?= $fmt($pe['tiktok']) ?></div><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php if ($pendentes && $pendentes['c'] > 0): ?>
    <div style="margin-top:8px;font-size:12px;color:var(--mt)">⚠️ <?= $pendentes['c'] ?> linhas pagas sem evento (<?= $fmt($pendentes['v']) ?>) —
      <a href="<?= htmlspecialchars($urlSemEvento) ?>" style="color:var(--ac);font-weight:600">mostrar só elas para atribuir →</a>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <form method="GET" class="filters">
    <div><label style="font-size:11px;color:var(--mt);display:block">Evento</label>
      <select name="event" onchange="this.form.submit()">
        <option value="">Todos</option>
        <option value="sem" <?= $semEvento ? 'selected' : '' ?>>⚠️ Só os sem evento<?= $pendentes && $pendentes['c'] ? ' (' . $pendentes['c'] . ')' : '' ?></option>
        <?php foreach ($eventos as $ev): ?><option value="<?= $ev['id'] ?>" <?= $fEvent == $ev['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div><label style="font-size:11px;color:var(--mt);display:block">Status</label>
      <select name="status" onchange="this.form.submit()">
        <?php foreach (['Pago','Falha','Pendente'] as $st): ?><option <?= $fStatus === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
        <option value="todos" <?= $fStatus === 'todos' ? 'selected' : '' ?>>Todas</option>
      </select></div>
    <div><label style="font-size:11px;color:var(--mt);display:block">Mês</label>
      <input type="month" name="month" value="<?= htmlspecialchars($fMonth) ?>" onchange="this.form.submit()"></div>
  </form>

  <?php if ($tiktok): ?>
  <div class="card">
    <div class="card-title">🎵 TikTok (importado)</div>
    <p style="font-size:12px;color:var(--mt);margin-bottom:8px">Escolha o evento de cada cobrança, ou "sem evento" para desvincular. Sem recibo, entra sem imposto.</p>
    <?php if ($ttCortada): ?>
    <p style="font-size:12px;color:var(--yw,#fbbf24);margin-bottom:8px">⚠️ Mostrando só as 300 cobranças mais recentes. "Marcar todos" não pega as demais; filtre por mês.</p>
    <?php endif; ?>
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:8px 10px;background:var(--s2);border-radius:9px;margin-bottom:8px">
      <label style="font-size:12px;display:flex;align-items:center;gap:6px"><input type="checkbox" id="ttTodos" onchange="marcarTiktok(this.checked)"> Marcar todos</label>
      <span id="ttResumo" style="font-size:12px;color:var(--mt)" aria-live="polite">Nada marcado</span>
      <span style="flex:1"></span>
      <select id="ttEvento" aria-label="Evento para as cobranças marcadas" onchange="resumoTiktok()" style="width:190px;font-size:11.5px;padding:4px 7px">
        <option value="">aplicar às marcadas…</option>
        <option value="0">— sem evento —</option>
        <?php foreach ($eventos as $ev): ?><option value="<?= $ev['id'] ?>"><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
      </select>
      <button type="button" id="ttAplicar" class="btn btn-p btn-sm" style="font-size:11.5px;padding:4px 12px" onclick="aplicarTiktok()" disabled>Aplicar</button>
    </div>
    <div class="tx-items">
      <?php foreach ($tiktok as $tt): $moeda = $tt['currency'] ?: 'BRL'; ?>
      <div class="tx-item">
        <input type="checkbox" class="tt-check" value="<?= (int)$tt['id'] ?>" data-valor="<?= (float)$tt['amount'] ?>" data-moeda="<?= htmlspecialchars($moeda) ?>" onchange="resumoTiktok()" aria-label="Marcar cobrança TikTok">
        <div class="tx-camp" title="ID <?= htmlspecialchars($tt['transaction_id']) ?>">
          <?= $tt['transaction_date'] ? date('d/m/Y H:i', strtotime($tt['transaction_date'])) : '—' ?> · <?= htmlspecialchars($tt['conta'] ?: $tt['account_id']) ?>
        </div>
        <div class="tx-valor"><?= $moeda === 'BRL' ? $fmt($tt['amount']) : htmlspecialchars($moeda) . ' ' . number_format($tt['amount'], 2, ',', '.') ?></div>
        <div class="tx-ev">
          <select aria-label="Evento desta cobrança TikTok" data-tx="<?= (int)$tt['id'] ?>" data-atual="<?= (int)$tt['event_id'] ?>" onchange="vincularTiktok(this)" style="width:190px;font-size:11px;padding:3px 6px">
            <option value="0">— sem evento —</option>
            <?php foreach ($eventos as $ev): ?><option value="<?= $ev['id'] ?>" <?= (int)$tt['event_id'] === (int)$ev['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!$txs && !$tiktok): ?>
    <?php if ($semEvento): ?>
      <div style="color:var(--mt);text-align:center;padding:40px 0">✅ Nada pendente<?= $fMonth ? ' em ' . htmlspecialchars($fMonth) : '' ?> — todas as linhas já têm evento.</div>
    <?php else: ?>
      <div style="color:var(--mt);text-align:center;padding:40px 0">Nenhuma transação<?= $fEvent || $fStatus || $fMonth ? ' com esses filtros' : ' importada ainda' ?>.</div>
    <?php endif; ?>
  <?php endif; ?>

  <?php foreach ($txs as $t): ?>
  <?php
      // Sem event_name = sem evento, cobrindo também o id que aponta para evento apagado.
      $semEventoItem = function($i) { return empty($i['event_id']) || empty($i['event_name']); };
      $itensDoCard   = $itemsByTx[$t['transaction_id']] ?? [];
      $itensAbertos  = array_filter($itensDoCard, $semEventoItem);
      // Na fila de trabalho o card mostra só o que falta atribuir.
      $itensVisiveis = $semEvento ? $itensAbertos : $itensDoCard;
      $totalAberto   = 0; foreach ($itensAbertos as $ia) { $totalAberto += (float)$ia['value']; }
      $temSugestao = false;
      foreach ($itensAbertos as $ia) { if (sugerirEvento($ia['campaign_name'], $tagMapAll)) { $temSugestao = true; break; } }
    ?>
  <div class="tx-card">
    <div class="tx-head">
      <div>
        <div style="font-weight:700;font-size:14px"><?= $fmt($t['total']) ?> <?= $statusBadge($t['status']) ?>
          <?php if ($semEvento && $totalAberto > 0): ?>
            <span style="display:inline-block;background:var(--s2);border:1px solid var(--bd);color:var(--yw,#fbbf24);border-radius:20px;padding:2px 10px;font-size:11px;font-weight:600;margin-left:4px"><?= $fmt($totalAberto) ?> sem evento</span>
          <?php endif; ?>
          <?php foreach ($eventsByTx[$t['transaction_id']] ?? [] as $evx): ?>
            <span style="display:inline-block;background:var(--s2);border:1px solid var(--bd);color:var(--ac);border-radius:20px;padding:2px 10px;font-size:11px;font-weight:600;margin-left:4px">🎪 <?= htmlspecialchars($evx['name']) ?> · <?= $fmt($evx['value']) ?></span>
          <?php endforeach; ?>
          <?php if (empty($eventsByTx[$t['transaction_id']]) && !empty($itemsByTx[$t['transaction_id']])): ?>
            <span style="display:inline-block;background:var(--s2);border:1px solid var(--bd);color:var(--mt);border-radius:20px;padding:2px 10px;font-size:11px;margin-left:4px">sem evento</span>
          <?php endif; ?>
        </div>
        <div style="font-size:11px;color:var(--mt);margin-top:2px">
          <?= $t['paid_at'] ? date('d/m/Y H:i', strtotime($t['paid_at'])) : '—' ?> ·
          <?= htmlspecialchars($t['account_name']) ?> ·
          <?= htmlspecialchars((string)$t['payment_method']) ?> ·
          #<?= htmlspecialchars((string)$t['reference']) ?>
        </div>
      </div>
      <div style="font-size:11px;color:var(--mt);text-align:right">
        Subtotal <?= $fmt($t['subtotal']) ?><?= $t['taxes'] > 0.005 ? ' · Impostos ' . $fmt($t['taxes']) : '' ?><br>
        <span style="font-size:10px">ID <?= htmlspecialchars(substr($t['transaction_id'], 0, 22)) ?>…</span>
      </div>
    </div>

    <?php if ($canAssign && $itensAbertos): ?>
    <div class="tx-bulk" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:10px;padding:8px 10px;background:var(--s2);border-radius:9px">
      <span style="font-size:11.5px;color:var(--mt)"><?= count($itensAbertos) ?> sem evento:</span>
      <select class="bulk-event" style="width:190px;font-size:11.5px;padding:4px 7px">
        <option value="">atribuir tudo a…</option>
        <?php foreach ($eventos as $ev): ?><option value="<?= $ev['id'] ?>"><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
      </select>
      <button type="button" class="btn btn-o btn-sm" style="font-size:11.5px;padding:4px 10px"
              onclick="aplicarTudo(this)">Aplicar a todos</button>
      <?php if ($temSugestao): ?>
      <button type="button" class="btn btn-o btn-sm" style="font-size:11.5px;padding:4px 10px"
              onclick="sugerirTags(this)" title="Preenche pelos prefixos [ ] das campanhas">✨ Sugerir pelas tags</button>
      <?php endif; ?>
      <span style="flex:1"></span>
      <span class="bulk-msg" style="font-size:11.5px;color:var(--mt)"></span>
      <button type="button" class="btn btn-p btn-sm" style="font-size:11.5px;padding:4px 12px"
              onclick="salvarBloco(this)">💾 Salvar</button>
    </div>
    <?php endif; ?>
    <div class="tx-items">
      <?php foreach ($itensVisiveis as $it): ?>
      <div class="tx-item">
        <div class="tx-camp" title="<?= htmlspecialchars($it['campaign_name']) ?>"><?= htmlspecialchars($it['campaign_name']) ?></div>
        <div class="tx-valor"><?= $fmt($it['value']) ?></div>
        <div class="tx-ev">
          <?php if ($it['event_id'] && $it['event_name']): ?>
            <span class="ev">→ <?= htmlspecialchars($it['event_name']) ?></span>
            <span style="font-size:10px;color:var(--mt)">(<?= $it['match_source'] ?>)</span>
          <?php elseif ($canAssign): $sug = sugerirEvento($it['campaign_name'], $tagMapAll); ?>
            <select class="item-event" data-item="<?= $it['id'] ?>" data-sug="<?= $sug ?>"
                    onchange="marcarAlterado(this)" style="width:190px;font-size:11px;padding:3px 6px">
              <option value="">Sem evento…</option>
              <?php foreach ($eventos as $ev): ?><option value="<?= $ev['id'] ?>"><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
            </select>
          <?php else: ?><span class="noev">sem evento</span><?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endforeach; ?>
</main>

<script>
var SEM_MODE = <?= $semEvento ? 'true' : 'false' ?>;

function bloco(el) { return el.closest('.tx-card'); }

function ttMarcadas() { return [...document.querySelectorAll('.tt-check:checked')]; }

function marcarTiktok(v) {
  document.querySelectorAll('.tt-check').forEach(function(c){ c.checked = v; });
  resumoTiktok();
}

function resumoTiktok() {
  var m = ttMarcadas(), todas = document.querySelectorAll('.tt-check').length;
  var brl = 0, outras = 0;
  m.forEach(function(c){ if (c.dataset.moeda === 'BRL') brl += +c.dataset.valor; else outras++; });
  document.getElementById('ttResumo').textContent = m.length
    ? m.length + ' marcada(s) · ' + brl.toLocaleString('pt-BR', {style:'currency', currency:'BRL'}) + (outras ? ' + ' + outras + ' em outra moeda' : '')
    : 'Nada marcado';
  document.getElementById('ttTodos').checked = todas > 0 && m.length === todas;
  document.getElementById('ttTodos').indeterminate = m.length > 0 && m.length < todas;
  document.getElementById('ttAplicar').disabled = !m.length || document.getElementById('ttEvento').value === '';
}

async function aplicarTiktok() {
  if ([...document.querySelectorAll('.item-event')].some(function(s){ return s.value; })) {
    alert('Salve as atribuições pendentes antes de vincular o TikTok.');
    return;
  }
  var btn = document.getElementById('ttAplicar'), sel = document.getElementById('ttEvento'), ev = sel.value;
  var destino = ev === '0' ? 'Desvincular (sem evento)' : 'Vincular ao evento "' + sel.options[sel.selectedIndex].text + '"';
  if (!confirm(destino + ':\n' + document.getElementById('ttResumo').textContent + '\n\nConfirmar?')) return;
  btn.disabled = true;
  try {
    const r = await fetch('api/transaction_event.php', {method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ids: ttMarcadas().map(function(c){ return +c.value; }), event_id: +ev})});
    const d = await r.json();
    if (!d.success) throw new Error(d.error || 'Erro ao salvar');
    if (d.recusadas) alert(d.salvas + ' salva(s), ' + d.recusadas + ' sem permissão.');
    location.reload();
  } catch (e) {
    alert(e.message);
    btn.disabled = false;
  }
}

async function vincularTiktok(sel) {
  // Recarregar descartaria atribuições da Meta ainda não salvas.
  if ([...document.querySelectorAll('.item-event')].some(function(s){ return s.value; })) {
    alert('Salve as atribuições pendentes antes de vincular o TikTok.');
    sel.value = sel.dataset.atual;
    return;
  }
  sel.disabled = true;
  try {
    const r = await fetch('api/transaction_event.php', {method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({id: +sel.dataset.tx, event_id: +sel.value})});
    const d = await r.json();
    if (!d.success) throw new Error(d.error || 'Erro ao salvar');
    location.reload();
  } catch (e) {
    alert(e.message);
    sel.value = sel.dataset.atual;
    sel.disabled = false;
  }
}

function marcarAlterado(sel) {
  sel.style.borderColor = sel.value ? 'var(--ac)' : '';
  var b = bloco(sel);
  var msg = b.querySelector('.bulk-msg');
  if (msg) { msg.textContent = 'alterações não salvas'; msg.style.color = 'var(--yw, #fbbf24)'; }
}

function aplicarTudo(btn) {
  var b = bloco(btn);
  var ev = b.querySelector('.bulk-event').value;
  if (!ev) { alert('Escolha o evento antes de aplicar.'); return; }
  b.querySelectorAll('.item-event').forEach(function(s){ s.value = ev; marcarAlterado(s); });
}

function sugerirTags(btn) {
  var b = bloco(btn), n = 0;
  b.querySelectorAll('.item-event').forEach(function(s){
    var sug = s.dataset.sug;
    if (sug && sug !== '0') { s.value = sug; marcarAlterado(s); n++; }
  });
  var msg = b.querySelector('.bulk-msg');
  msg.textContent = n ? n + ' preenchido(s) pela tag — confira e salve' : 'nenhuma tag correspondeu';
  msg.style.color = n ? 'var(--yw, #fbbf24)' : 'var(--mt)';
}

async function salvarBloco(btn) {
  var b = bloco(btn);
  var msg = b.querySelector('.bulk-msg');
  var pairs = [];
  b.querySelectorAll('.item-event').forEach(function(s){
    if (s.value) pairs.push({item: parseInt(s.dataset.item), event: parseInt(s.value)});
  });
  if (!pairs.length) { msg.textContent = 'nada para salvar'; msg.style.color = 'var(--mt)'; return; }

  btn.disabled = true; msg.textContent = 'salvando…'; msg.style.color = 'var(--mt)';
  try {
    var res = await fetch('paid_transactions.php?ajax=assign', {
      method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({pairs: pairs})
    });
    var d = await res.json();
    if (!d.success) throw new Error(d.error || 'erro');
    msg.textContent = '✅ ' + d.saved + ' vinculada(s)';
    msg.style.color = 'var(--gn, #34d399)';
    b.querySelectorAll('.item-event').forEach(function(s){
      if (s.value) {
        var nome = s.options[s.selectedIndex].text;
        var td = s.parentNode;
        td.innerHTML = '<span class="ev">→ ' + nome + '</span> <span style="font-size:10px;color:var(--mt)">(manual)</span>';
      }
    });
    var bulk = b.querySelector('.tx-bulk');
    if (!b.querySelector('.item-event')) setTimeout(function(){
      bulk.style.display = 'none';
      // Na fila de trabalho o card já não tem o que atribuir: sai da tela.
      if (SEM_MODE) { b.style.transition='opacity .4s'; b.style.opacity='0';
                      setTimeout(function(){ b.remove(); }, 400); }
    }, 1200);
  } catch (e) {
    msg.textContent = '❌ erro ao salvar'; msg.style.color = 'var(--rd)';
  }
  btn.disabled = false;
}
</script>
</body>
</html>
