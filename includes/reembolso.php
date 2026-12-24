<?php
// includes/reembolso.php — regras dos reembolsos das cobranças da Meta (refunds.php e api/event_financial.php).

/**
 * Valor cheio de um item de cobrança (i) do recibo (t): a mídia mais a parte dela no imposto. Recibo sem subtotal entra
 * pelo valor do item. Multiplica antes de dividir: o MySQL corta casas na divisão e o total não bateria com itemGross().
 */
const REEMBOLSO_BRUTO = "ROUND(CASE WHEN COALESCE(t.subtotal, 0) > 0
    THEN i.value + i.value * COALESCE(t.taxes, 0) / t.subtotal ELSE i.value END, 2)";

/** A mesma conta de REEMBOLSO_BRUTO, em PHP. */
function itemGross(array $item): float {
    $valor = (float)$item['value']; $sub = (float)$item['subtotal'];
    return round($sub > 0 ? $valor + $valor * (float)$item['taxes'] / $sub : $valor, 2);
}

/**
 * Grava o reembolso e quita as cobranças em aberto do evento, da mais antiga para a mais recente, até o valor acabar.
 * Tudo ou nada. $r: event_id (ou null), amount, refund_date, method, receipt_url, receipt_file, notes, created_by.
 * Devolve [id do reembolso, cobranças quitadas, quanto sobrou].
 */
function registrarReembolso($db, array $r): array {
    $pdo = $db->getConnection();
    $pdo->beginTransaction();
    try {
        // um reembolso por vez no evento: dois juntos quitariam a mesma cobrança
        if ($r['event_id']) $db->fetchAll("SELECT id FROM events WHERE id = ? FOR UPDATE", [$r['event_id']]);
        $id = $db->insert(
            "INSERT INTO refunds (event_id, amount, refund_date, method, receipt_url, receipt_file, notes, created_by)
             VALUES (?,?,?,?,?,?,?,?)",
            [$r['event_id'], $r['amount'], $r['refund_date'], $r['method'], $r['receipt_url'], $r['receipt_file'], $r['notes'], $r['created_by']]);
        $restante = $r['amount']; $quitadas = 0;
        $abertas = !$r['event_id'] ? [] : $db->fetchAll("
            SELECT i.id, i.value, t.subtotal, t.taxes,
                   COALESCE((SELECT SUM(a.amount) FROM refund_allocations a WHERE a.item_id = i.id), 0) AS pago
            FROM paid_transaction_items i
            JOIN paid_transactions t ON t.transaction_id = i.transaction_id AND t.status = 'Pago'
            WHERE i.event_id = ? AND i.refund_exempt = 0
            ORDER BY t.paid_at ASC, i.id ASC", [$r['event_id']]);
        foreach ($abertas as $item) {
            if ($restante <= 0.001) break;
            $aberto = round(itemGross($item) - (float)$item['pago'], 2);
            if ($aberto <= 0.001) continue;
            $usar = min($aberto, $restante);
            $db->execute("INSERT INTO refund_allocations (refund_id, item_id, amount) VALUES (?,?,?)", [$id, $item['id'], $usar]);
            $restante = round($restante - $usar, 2);
            if ($usar >= $aberto - 0.001) $quitadas++;
        }
        $pdo->commit();
        return [$id, $quitadas, $restante];
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $outro) {}   // com a conexão caída também falha; o erro que vale é o primeiro
        throw $e;
    }
}

/**
 * O reembolso que este formulário já registrou nesta sessão, ou null se ele ainda não foi usado. Clique duplo e "voltar" repetem a chave.
 * Sem chave (tela aberta antes desta versão) vale como novo.
 */
function envioUsado($chave): ?array {
    return is_string($chave) ? ($_SESSION['_envios'][$chave] ?? null) : null;
}

/** Anota o formulário como usado. A sessão atende um pedido por vez: o segundo clique só chega aqui depois do primeiro. */
function anotarEnvio($chave, array $dados): void {
    if (is_string($chave) && $chave !== '') $_SESSION['_envios'] = array_slice(($_SESSION['_envios'] ?? []) + [$chave => $dados], -50, null, true);
}

/**
 * Esta pessoa já registrou um reembolso igual depois que a tela foi aberta? $ultimo: o último reembolso que existia na abertura.
 * Pega o mesmo envio quando a sessão que guardava a chave dele já terminou. Com arquivo anexado não serve: o comprovante pode ser de outro.
 */
function reembolsoRepetido($db, array $r, int $ultimo): bool {
    return (bool)$db->fetch("SELECT id FROM refunds WHERE id > ? AND created_by = ? AND COALESCE(event_id, 0) = ? AND refund_date = ? AND ABS(amount - ?) < 0.005
                               AND COALESCE(method, '') = ? AND COALESCE(notes, '') = ? AND COALESCE(receipt_url, '') = ? LIMIT 1",
        [$ultimo, $r['created_by'], (int)$r['event_id'], $r['refund_date'], $r['amount'], (string)$r['method'], (string)$r['notes'], (string)$r['receipt_url']]);
}

/**
 * Guarda o comprovante enviado em $pasta. Devolve [nome do arquivo ou null, mensagem de erro ou null];
 * sem arquivo no formulário, [null, null].
 */
function guardarComprovante($arquivo, string $pasta, ?callable $mover = null): array {
    $erro = $arquivo['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($erro === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($erro === UPLOAD_ERR_INI_SIZE || $erro === UPLOAD_ERR_FORM_SIZE || ($arquivo['size'] ?? 0) > 8 * 1024 * 1024) return [null, 'Comprovante acima de 8MB.'];
    if ($erro !== UPLOAD_ERR_OK) return [null, 'O comprovante não chegou inteiro. Tente enviar de novo.'];
    $ext = strtolower(pathinfo((string)$arquivo['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) return [null, 'Comprovante deve ser PDF, JPG, PNG ou WEBP.'];
    if (!is_dir($pasta)) @mkdir($pasta, 0750, true);
    $nome = 'rcp_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!($mover ?: 'move_uploaded_file')($arquivo['tmp_name'], $pasta . '/' . $nome)) return [null, 'O servidor não conseguiu guardar o comprovante.'];
    return [$nome, null];
}
