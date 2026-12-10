<?php
// api/process_invoice.php
// Recebe as transações já extraídas do PDF pelo navegador (import_invoice.php faz
// a leitura 100% local) e grava em `transactions`.
//
// A versão anterior deste arquivo era de outra geração do sistema: esperava o PDF
// em $_FILES['invoice'], extraía o texto chamando python por shell_exec e gravava
// numa tabela `invoice_transactions`. Nada disso funcionava — shell_exec está
// desabilitado nesta hospedagem (em PHP 8 isso é erro fatal, não aviso) e a tabela
// não existe. O cliente nunca enviou arquivo nenhum.

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/logger.php';
require_once __DIR__ . '/../includes/billing_sync.php';

Auth::requireLogin();   // também valida o CSRF, via startSession()
if (!Auth::isAdmin()) {   // mesma regra da tela import_invoice.php
    http_response_code(403);
    exit(json_encode(['error' => 'Acesso não autorizado']));
}

header('Content-Type: application/json; charset=utf-8');

function j($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (isset($_GET['debug'])) {
    if (!Auth::isAdmin()) j(['error' => 'Acesso não autorizado'], 403);
    j(['php' => PHP_VERSION, 'server' => php_uname()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    j(['error' => 'Método não permitido'], 405);
}

// ── Entrada ───────────────────────────────────────────────────────
$bruto = $_POST['parsed'] ?? '';
if ($bruto === '') {
    j(['error' => 'Nada recebido. Recarregue a página e envie o PDF de novo.']);
}

$p = json_decode($bruto, true);
if (!is_array($p)) {
    j(['error' => 'Dados ilegíveis: ' . json_last_error_msg()]);
}

$accountId = trim((string)($p['account_id'] ?? ''));
if (!preg_match('/^act_\d+$/', $accountId)) {
    j(['error' => 'Conta não identificada no PDF (' . ($accountId !== '' ? $accountId : 'vazio') . ').']);
}

$txs = $p['transactions'] ?? [];
if (!is_array($txs) || !$txs) {
    j(['error' => 'Nenhuma transação encontrada no arquivo.']);
}

$arquivo = (string)($p['filename'] ?? '');

// ── Gravação ──────────────────────────────────────────────────────
$db = Database::getInstance();
$importadas = $atualizadas = $ignoradas = 0;
$motivos = [];

// Cobranças já trazidas pela API: o PDF não duplica, só completa o cartão.
$daApi = $db->fetchAll(
    "SELECT id, transaction_id, amount, transaction_date FROM transactions
      WHERE account_id = ? AND description = ?", [$accountId, BILLING_ORIGEM]);

// Primeiro reserva as linhas que casam pelo ID, para outra transação do mesmo valor não consumi-las.
$idsPdf = array_flip(array_map(fn($t) => is_array($t) ? trim((string)($t['txnId'] ?? '')) : '', $txs));
$daApi = array_filter($daApi, fn($l) => !isset($idsPdf[$l['transaction_id']]));

foreach ($txs as $tx) {
    if (!is_array($tx)) { $ignoradas++; continue; }

    $txnId = trim((string)($tx['txnId'] ?? ''));
    $data  = trim((string)($tx['date'] ?? ''));

    // Sem identificador não há como evitar duplicata; sem data não há como ordenar.
    if ($txnId === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
        $ignoradas++;
        if (count($motivos) < 5) {
            $motivos[] = 'transação sem ' . ($txnId === '' ? 'identificador' : 'data válida');
        }
        continue;
    }

    $valor   = (float)($tx['value'] ?? 0);
    $status  = trim((string)($tx['status'] ?? 'SETTLED')) ?: 'SETTLED';
    // O cartão vem resolvido por transação pelo navegador, e o nulo é
    // intencional em "N/D" e em crédito para anúncio. Não preencher com o
    // cartão do cabeçalho: isso atribuiria gasto ao cartão errado.
    $card    = trim((string)($tx['card'] ?? ''));
    $last4   = trim((string)($tx['last4'] ?? ''));
    $last4   = preg_match('/^\d{4}$/', $last4) ? $last4 : null;
    // "Crédito para anúncio" não é cartão, é forma de fundo.
    $fund    = (stripos($card, 'crédito para anúncio') !== false) ? 'Crédito para anúncio' : null;

    try {
        $existe = $db->fetch(
            "SELECT id FROM transactions WHERE account_id = ? AND transaction_id = ?",
            [$accountId, $txnId]
        );

        $par = null;
        if (!$existe && $status === 'SETTLED' && $daApi) {
            $par = billingPegarPar($daApi, $data, $valor);
        }

        if ($par) {
            if ($last4 !== null || $fund !== null) {
                $db->execute("UPDATE transactions SET card_display = ?, card_last4 = ?, fund_type = ? WHERE id = ?",
                    [$card, $last4, $fund, $par['id']]);
            }
            $atualizadas++;
        } elseif ($existe) {
            $db->execute(
                "UPDATE transactions
                    SET amount = ?, transaction_date = ?, status = ?, card_display = ?,
                        card_last4 = ?, fund_type = ?
                  WHERE id = ?",
                [$valor, $data . ' 00:00:00', $status, $card, $last4, $fund, $existe['id']]
            );
            $atualizadas++;
        } else {
            $db->execute(
                "INSERT INTO transactions
                    (account_id, platform, transaction_id, amount, currency,
                     transaction_date, status, card_display, card_last4, description, fund_type)
                 VALUES (?, 'meta', ?, ?, 'BRL', ?, ?, ?, ?, ?, ?)",
                [$accountId, $txnId, $valor, $data . ' 00:00:00', $status, $card, $last4, $arquivo ?: null, $fund]
            );
            $importadas++;
        }
    } catch (Throwable $e) {
        $ignoradas++;
        if (count($motivos) < 5) $motivos[] = mb_substr($e->getMessage(), 0, 120);
    }
}

app_log('info', 'Fatura importada: ' . $accountId, [
    'arquivo'     => $arquivo,
    'importadas'  => $importadas,
    'atualizadas' => $atualizadas,
    'ignoradas'   => $ignoradas,
    'total'       => count($txs),
    'motivos'     => $motivos,
]);

// Os nomes abaixo são os que import_invoice.php lê — não renomear sem mexer lá.
j([
    'ok'         => true,
    'imported'   => $importadas,
    'updated'    => $atualizadas,
    'skipped'    => $ignoradas,
    'total'      => count($txs),
    'account_id' => $accountId,
    'motivos'    => $motivos,
]);
