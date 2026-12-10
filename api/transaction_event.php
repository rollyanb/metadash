<?php
// api/transaction_event.php — vincula (ou desvincula, com event_id = 0) uma transação TikTok a um evento.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/tx_events.php';

Auth::requireLogin();   // também valida o CSRF
header('Content-Type: application/json; charset=utf-8');

function sair($msg, $code) { http_response_code($code); echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') sair('Método não permitido', 405);
if (!in_array(Auth::getRole(), ['admin', 'chefe', 'financeiro'])) sair('Sem permissão', 403);

$body    = json_decode(file_get_contents('php://input'), true) ?: [];
$txId    = (int)($body['id'] ?? 0);
$eventId = (int)($body['event_id'] ?? 0);
$db      = Database::getInstance();

$tx = $db->fetch("SELECT id, account_id FROM transactions WHERE id = ? AND platform = 'tiktok'", [$txId]);
if (!$tx) sair('Transação TikTok não encontrada', 404);
$contas = Auth::getAllowedAccounts();
if ($contas !== null && !in_array($tx['account_id'], $contas)) sair('Conta não liberada', 403);

if ($eventId) {
    if (!$db->fetch("SELECT id FROM events WHERE id = ?", [$eventId])) sair('Evento não encontrado', 404);
    if (!Auth::isAdmin() && !$db->fetch("SELECT 1 FROM event_user_access WHERE event_id = ? AND user_id = ?",
        [$eventId, Auth::getUserId()])) sair('Evento não liberado', 403);
}

txEventsEnsure($db);
if ($eventId) {
    $db->execute("INSERT INTO transaction_events (transaction_id, event_id, created_by) VALUES (?,?,?)
                  ON DUPLICATE KEY UPDATE event_id = VALUES(event_id), created_by = VALUES(created_by)",
        [$txId, $eventId, Auth::getUserId()]);
} else {
    $db->execute("DELETE FROM transaction_events WHERE transaction_id = ?", [$txId]);
}
echo json_encode(['success' => true]);
