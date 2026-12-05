<?php
// api/generate_report.php — relatório de performance do evento (tela, HTML ou PDF).
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/event_report.php';
require_once __DIR__ . '/../includes/event_report_html.php';

Auth::requireLogin();

$db      = Database::getInstance();
$isAdmin = in_array(Auth::getRole(), ['admin','chefe']);
$eventId = intval($_GET['event_id'] ?? 0);
$type    = ($_GET['type'] ?? '') === 'final' ? 'final' : 'parcial';

if (!$eventId) { die('Evento não encontrado.'); }
if (!$isAdmin && !$db->fetch("SELECT 1 FROM event_user_access WHERE event_id=? AND user_id=?", [$eventId, Auth::getUserId()])) {
    die('Sem permissão.');
}
$event = $db->fetch("SELECT * FROM events WHERE id=?", [$eventId]);
if (!$event) { die('Evento não encontrado.'); }
if ($type === 'final' && $event['status'] !== 'finished') {
    die('Relatório final disponível apenas após encerramento do evento.');
}

sendReport(eventReportData($db, $event, $type, $_GET['date_start'] ?? null, $_GET['date_end'] ?? null), 'perf', $_GET);
