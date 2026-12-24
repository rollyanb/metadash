<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/vendas_do_dia.php';

$currentPage = 'vendas_do_dia';
Auth::requireLogin();
$db = Database::getInstance();

$hoje = date('Y-m-d');
$dia = vddDia($_GET['d'] ?? null, $hoje);
$evento = isset($_GET['e']) && ctype_digit((string)$_GET['e']) && (int)$_GET['e'] > 0 ? (int)$_GET['e'] : null;
$conta = isset($_GET['c']) && preg_match('/^(act_)?\d{5,30}$/', (string)$_GET['c']) ? vddConta($_GET['c']) : null;

try {
    $dados = vddDados($db, $dia, ['admin' => Auth::isAdmin(), 'uid' => (int)Auth::getUserId(), 'contas' => Auth::getAllowedAccounts()], $evento, $conta, $hoje);
} catch (Exception $e) {
    error_log('vendas-do-dia: ' . $e->getMessage());
    require_once __DIR__ . '/includes/aviso.php';
    telaAviso('Vendas do dia', 'Não foi possível carregar as vendas agora. Tente de novo em instantes.', 'index.php', 'Voltar ao painel', 500);
}
header('Content-Type: text/html; charset=utf-8');
echo renderVendasDoDia($dados, $hoje);
