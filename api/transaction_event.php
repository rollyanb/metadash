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
$ids     = isset($body['ids']) && is_array($body['ids']) ? $body['ids'] : [$body['id'] ?? 0];   // um ou vários
$eventId = (int)($body['event_id'] ?? 0);
$db      = Database::getInstance();
if (!$ids || count($ids) > 500) sair('Selecione de 1 a 500 transações', 400);

if ($eventId) {
    if (!$db->fetch("SELECT id FROM events WHERE id = ?", [$eventId])) sair('Evento não encontrado', 404);
    if (!Auth::isAdmin() && !$db->fetch("SELECT 1 FROM event_user_access WHERE event_id = ? AND user_id = ?",
        [$eventId, Auth::getUserId()])) sair('Evento não liberado', 403);
}

txEventsEnsure($db);
// null = admin; os demais só mexem em cobrança cujo evento atual (e o novo) está liberado
$eventos = Auth::isAdmin() ? null : array_column(
    $db->fetchAll("SELECT event_id FROM event_user_access WHERE user_id = ?", [Auth::getUserId()]), 'event_id');
$r = txEventsSet($db, $ids, $eventId, Auth::getAllowedAccounts(), Auth::getUserId(), $eventos);
if (!$r['salvas']) sair('Nada alterado: sem permissão para a conta ou o evento da cobrança', 403);
echo json_encode(['success' => true] + $r);
