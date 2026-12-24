<?php
// Importação do zip de recibos: recibo e campanhas entram juntos, e um envio que falhou pode ser repetido. Recibos inventados.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
if (!class_exists('ZipArchive')) { echo "PULADO: PHP sem zip\n0 passou, 0 falhou\n"; exit; }

$recibo = function ($id, $campanhas) {
    $total = array_sum($campanhas);
    $linhas = ['Recibo para Conta Exemplo', 'Número de identificação da conta: 123', 'Data de pagamento', '10 de dez. de 2026 08:30', 'Forma de pagamento', 'Cartão fictício', 'Número de referência: REF' . $id,
        'Identificação da transação', $id, 'Pago', 'R$' . number_format($total * 1.12, 2, ',', '.'), 'Subtotal: R$' . number_format($total, 2, ',', '.'), 'ISS: R$' . number_format($total * 0.12, 2, ',', '.'), 'Campanhas'];
    foreach ($campanhas as $nome => $v) array_push($linhas, $nome, 'De 1 de dez. de 2026 00:00 a 9 de dez. de 2026 23:59', 'R$' . number_format($v, 2, ',', '.'));
    // PDF mínimo: uma página, uma linha de texto por linha
    $texto = "BT /F1 9 Tf 40 800 Td 14 TL\n"; foreach ($linhas as $l) $texto .= '(' . addcslashes(mb_convert_encoding($l, 'Windows-1252', 'UTF-8'), '\\()') . ") Tj T*\n"; $texto .= 'ET';
    $partes = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Kids[3 0 R]/Count 1>>', '<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
        '<</Length ' . strlen($texto) . ">>\nstream\n$texto\nendstream", '<</Type/Font/Subtype/Type1/BaseFont/Helvetica/Encoding/WinAnsiEncoding>>'];
    $pdf = "%PDF-1.4\n"; $pos = []; foreach ($partes as $i => $c) { $pos[] = strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n$c\nendobj\n"; }
    $inicio = strlen($pdf); $pdf .= "xref\n0 6\n0000000000 65535 f \n"; foreach ($pos as $x) $pdf .= sprintf("%010d 00000 n \n", $x);
    return $pdf . "trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n$inicio\n%%EOF";
};
$zipar = function (array $arquivos) { $f = sys_get_temp_dir() . '/recibos_' . bin2hex(random_bytes(4)) . '.zip'; $z = new ZipArchive; $z->open($f, ZipArchive::CREATE); foreach ($arquivos as $n => $c) $z->addFromString($n, $c); $z->close(); return $f; };

$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO events (id, name) VALUES (1,'Festa Exemplo')"); $db->execute("INSERT INTO event_campaigns (event_id, campaign_id, campaign_name) VALUES (1,'c1','Vendas da festa')");
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$zip = $zipar(['A #111-1.pdf' => $recibo('111-1', ['Vendas da festa' => 1000, 'Alcance' => 50.5]), 'B #222-2.pdf' => $recibo('222-2', ['Vendas da festa' => 10, 'Quebra aqui' => 20]), 'C #333-3.pdf' => $recibo('333-3', ['Vendas da festa' => 5]), 'leia.pdf' => 'não é um recibo']);
$envia = function () use ($p, $zip) { return $p->enviar('dona', 'paid_transactions.php', ['receipts_zip' => new CURLFile($zip, 'application/zip', 'recibos.zip')]); };
$manda = function () use ($envia) { return $envia()['corpo']; };
$itens = function ($id) use ($db) { return array_map('floatval', array_column($db->fetchAll('SELECT value FROM paid_transaction_items WHERE transaction_id=? ORDER BY id', [$id]), 'value')); };
$recibos = function () use ($db) { return array_column($db->fetchAll('SELECT transaction_id FROM paid_transactions ORDER BY transaction_id'), 'transaction_id'); };

$db->getConnection()->exec("CREATE TRIGGER falha BEFORE INSERT ON paid_transaction_items WHEN NEW.campaign_name = 'Quebra aqui' BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");
$h = $manda();
$r = $db->fetch("SELECT total, subtotal, taxes, paid_at, status FROM paid_transactions WHERE transaction_id='111-1'");
vale('recibo lido: total, mídia, imposto e data', $r && (float)$r['total'] === 1176.56 && (float)$r['subtotal'] === 1050.5 && (float)$r['taxes'] === 126.06 && $r['paid_at'] === '2026-12-10 08:30:00' && $r['status'] === 'Pago');
vale('campanha conhecida já entra no evento', (int)$db->fetch("SELECT event_id FROM paid_transaction_items WHERE transaction_id='111-1' AND campaign_name='Vendas da festa'")['event_id'] === 1 && $itens('111-1') === [1000.0, 50.5]);
vale('recibo que falhou não fica pela metade e não derruba os outros', $recibos() === ['111-1', '333-3'] && $itens('222-2') === [] && $itens('333-3') === [5.0]);
vale('a tela diz o que falhou e o que fazer', strpos($h, 'Importadas 2 transações novas') !== false && strpos($h, '222-2') !== false && strpos($h, 'Envie o mesmo zip de novo') !== false && strpos($h, 'leia.pdf') !== false);
$db->getConnection()->exec('DROP TRIGGER falha'); $h = $manda();
vale('mandar o mesmo zip completa só o que faltou', $recibos() === ['111-1', '222-2', '333-3'] && $itens('222-2') === [10.0, 20.0] && $itens('111-1') === [1000.0, 50.5] && strpos($h, 'Importadas 1 transações novas (2 já existiam)') !== false);

// a conexão cai num recibo: a tela abre, os outros entram, e o mesmo zip completa o que faltou
$db->getConnection()->exec("CREATE TRIGGER so_com_recibo BEFORE INSERT ON paid_transaction_items WHEN NOT EXISTS (SELECT 1 FROM paid_transactions WHERE transaction_id = NEW.transaction_id) BEGIN SELECT RAISE(ABORT, 'falha simulada'); END");   // no banco de verdade é a chave estrangeira
foreach (['ao abrir a gravação' => 'BEGIN', 'no recibo' => 'INSERT INTO paid_transactions\s', 'na campanha' => 'INSERT INTO paid_transaction_items', 'ao confirmar' => 'COMMIT'] as $onde => $regra) {
    $db->execute('DELETE FROM paid_transaction_items'); $db->execute('DELETE FROM paid_transactions'); $p->bancoCaiEm("/$regra/"); $r = $envia();
    vale("banco caiu $onde: a tela diz qual recibo falhou e que é só mandar o mesmo zip", $r['status'] === 200 && strpos($r['corpo'], 'Recibos com erro ao gravar: 1 (111-1). Envie o mesmo zip de novo: só entra o que faltou.') !== false);
    vale("banco caiu $onde: os outros recibos entram", $itens('222-2') === [10.0, 20.0] && $itens('333-3') === [5.0]);
    $manda(); vale("banco caiu $onde: o mesmo zip completa, sem repetir", $recibos() === ['111-1', '222-2', '333-3'] && $itens('111-1') === [1000.0, 50.5] && $itens('222-2') === [10.0, 20.0] && $itens('333-3') === [5.0]);
}
unlink($zip);
vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = array_values(array_filter($p->erros(), function ($l) { return strpos($l, 'falha simulada') === false; })), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
