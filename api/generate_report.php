<?php
// api/generate_report.php — relatório de performance do evento (tela, HTML ou PDF).
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/event_report.php';
require_once __DIR__ . '/../includes/event_report_html.php';
require_once __DIR__ . '/../includes/aviso.php';

Auth::requireLogin();

$db      = Database::getInstance();
$isAdmin = in_array(Auth::getRole(), ['admin','chefe']);
$eventId = intval($_GET['event_id'] ?? 0);
$type    = ($_GET['type'] ?? '') === 'final' ? 'final' : 'parcial';

$event = $db->fetch("SELECT * FROM events WHERE id=?", [$eventId]);
if ($event && !$isAdmin && !$db->fetch("SELECT 1 FROM event_user_access WHERE event_id=? AND user_id=?", [$eventId, Auth::getUserId()])) $event = null;
if (!$event) telaAviso('Evento não encontrado', 'Ele pode ter sido removido, ou você não tem acesso a ele.', '/events.php', 'Ver eventos', 404);
if ($type === 'final' && $event['status'] !== 'finished') {
    telaAviso('Relatório final ainda não disponível', 'Ele fica pronto depois que o evento é encerrado. Até lá, use o relatório parcial.', '/event.php?id=' . $eventId, 'Voltar ao evento');
}

sendReport(eventReportData($db, $event, $type, $_GET['date_start'] ?? null, $_GET['date_end'] ?? null), 'perf', $_GET);
