<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/extrato.php';

Auth::requireLogin();
// mesma regra da tela de transações (transactions.php): marketing e usuário comum não veem cobranças
if (!in_array(Auth::getRole(), ['admin', 'chefe', 'financeiro'], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Sem permissão']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$db = Database::getInstance();
$allowedAccounts = Auth::getAllowedAccounts();

$raw = $_POST['raw_list'] ?? '';
if (!is_string($raw) || trim($raw) === '') {
    echo json_encode(['success' => false, 'error' => 'Lista vazia']);
    exit;
}

$items = lerExtrato($raw, date('Y-m-d'));
if (!$items) {
    echo json_encode(['success' => false, 'error' => 'Nenhuma linha reconhecida. Verifique o formato (data e valor).']);
    exit;
}

$results = []; $grouped = []; $naoAchadas = 0;
foreach (casarExtrato($db, $items, $allowedAccounts) as $i => $matches) {
    $item = $items[$i];
    if (!$matches) $naoAchadas++;
    if (count($matches) === 1) {   // só o par sem dúvida entra no total da conta
        $m = $matches[0];
        $accId = $m['account_id'];
        $grouped[$accId] = $grouped[$accId] ?? ['account_id' => $accId, 'account_name' => $m['account_name'] ?? $accId, 'items' => [], 'total' => 0];
        $grouped[$accId]['items'][] = $item['raw'];
        $grouped[$accId]['total'] += (float)$m['amount'];
    }
    $results[] = [
        'raw'       => $item['raw'],
        'code'      => $item['code'],
        'amount'    => $item['amount'],
        'date'      => $item['date'],
        'found'     => (bool)$matches,
        'ambiguous' => count($matches) > 1,
        'one_cent_off' => $matches && abs((float)$matches[0]['amount'] - $item['amount']) > 0.005,   // achada pela folga de casarExtrato()
        'matches'   => array_map(function ($m) {
            return ['account_id' => $m['account_id'], 'account_name' => $m['account_name'] ?? $m['account_id'], 'amount' => (float)$m['amount'],
                    'transaction_date' => $m['transaction_date'], 'transaction_id' => $m['transaction_id']];
        }, array_slice($matches, 0, 5)),
    ];
}
$groupedList = array_values($grouped);
usort($groupedList, function ($a, $b) { return $b['total'] <=> $a['total']; });

echo json_encode([
    'success'   => true,
    'total'     => count($items),
    'found'     => count($items) - $naoAchadas,
    'not_found' => $naoAchadas,
    'results'   => $results,
    'grouped'   => $groupedList,
], JSON_UNESCAPED_UNICODE);
