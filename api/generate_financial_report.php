<?php
// api/generate_financial_report.php — relatório financeiro do evento (tela, HTML ou PDF).
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/event_report.php';
require_once __DIR__ . '/../includes/event_report_html.php';

Auth::requireLogin();
if (!in_array(Auth::getRole(), ['admin','chefe','financeiro'])) { header('Location: ../index.php'); exit; }

$db    = Database::getInstance();
$event = $db->fetch("SELECT * FROM events WHERE id=?", [intval($_GET['event_id'] ?? 0)]);
if (!$event) { die('Evento não encontrado.'); }

sendReport(eventFinancialData($db, $event), 'fin', $_GET);
