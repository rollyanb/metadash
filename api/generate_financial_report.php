<?php
// api/generate_financial_report.php — relatório financeiro do evento (tela, HTML ou PDF).
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/event_report.php';
require_once __DIR__ . '/../includes/event_report_html.php';
require_once __DIR__ . '/../includes/aviso.php';

Auth::requireLogin();
if (!in_array(Auth::getRole(), ['admin','chefe','financeiro'])) { header('Location: ../index.php'); exit; }

$db    = Database::getInstance();
$event = $db->fetch("SELECT * FROM events WHERE id=?", [intval($_GET['event_id'] ?? 0)]);
if (!$event) telaAviso('Evento não encontrado', 'Ele pode ter sido removido.', '/events.php', 'Ver eventos', 404);
Auth::assertEventAccess($event['id'], false, $db, ['admin', 'chefe']);   // mesma regra de event.php, a tela que abre este arquivo

sendReport(eventFinancialData($db, $event), 'fin', $_GET);
