<?php
// relatorio_local.php — relatório mensal de um negócio local: textos, prévia, e-mail e teste. Só admin.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/local_report_mail.php';

Auth::requireLogin();
if (!Auth::isAdmin()) { header('Location: clientes.php'); exit; }
$db = Database::getInstance();
$id = (int)($_GET['id'] ?? 0);
$cliente = $db->fetch("SELECT * FROM local_clients WHERE id=?", [$id]);
if (!$cliente) { header('Location: clientes.php'); exit; }
$mes = lrMesValido($_GET['mes'] ?? null) ? $_GET['mes'] : lrMesAnterior(date('Y-m'));

$temDolar = false;
try { $temDolar = (bool)array_intersect(lrContasDoCliente($db, $id), contasSemImposto($db)); } catch (Throwable $e) {}

$pronto = true;
try {
    foreach (['local_report_notes', 'local_report_config', 'local_report_queue', 'local_ad_daily'] as $t) $db->fetchAll("SELECT 1 FROM $t LIMIT 1");
} catch (Throwable $e) { $pronto = false; }

// PDF de um período livre (ano, datas, últimos dias): só a prévia, nunca e-mail.
if ($pronto && ($_GET['previa'] ?? '') === '1' && isset($_GET['p'])) {
    $per = lrPeriodo($_GET);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="relatorio-' . $per['de'] . '-a-' . $per['ate'] . ($per['parcial'] ? '-parcial' : '') . '.pdf"');
    header('Cache-Control: private, no-store');
    echo lrPdfComImagens(lrDadosDoPeriodo($db, $id, $per)); exit;
}
if ($pronto && ($_GET['previa'] ?? '') === '1') {
    try {
        list($pdf, , , $nome) = lrGeradorPadrao($db)($id, $mes);
    } catch (RuntimeException $e) {
        require_once __DIR__ . '/includes/local_report_pdf.php';
        $pdf = renderLocalReportPdf(lrDadosDoCliente($db, $id, $mes)); $nome = "relatorio-$mes.pdf";
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nome . '"');
    header('Cache-Control: private, no-store');
    echo $pdf; exit;
}

$msg = '';
if ($pronto && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireAdmin();
    if (isset($_POST['salvar'])) {
        $excesso = lrExcessoDeTexto($_POST);
        $itens = function ($k) { return implode("\n", array_filter(array_map('trim', preg_split('/\R/u', (string)($_POST[$k] ?? ''))), 'strlen')); };
        $vendas = trim($_POST['vendas'] ?? '');
        $email = trim($_POST['report_email'] ?? '');
        $pct = isset($_POST['pct_cartao']) ? lerPercentual($_POST['pct_cartao']) : false;
        if ($pct === null) $msg = 'Imposto do cartão: informe um percentual de 0 a 100. Nada foi salvo.';
        elseif ($excesso !== null) $msg = $excesso . ' Nada foi salvo.';
        elseif ($email !== '' && !lrEmailValido($email)) $msg = 'E-mail do cliente inválido.';
        elseif ($vendas !== '' && !ctype_digit($vendas)) $msg = 'Vendas: informe um número inteiro, ou deixe em branco.';
        else {
            $db->execute("DELETE FROM local_report_notes WHERE client_id=? AND month=?", [$id, $mes]);
            $db->execute("INSERT INTO local_report_notes (client_id,month,fizemos,proximo,precisamos,vendas) VALUES (?,?,?,?,?,?)",
                [$id, $mes, $itens('fizemos'), $itens('proximo'), $itens('precisamos'), $vendas === '' ? null : (int)$vendas]);
            $db->execute("DELETE FROM local_report_config WHERE client_id=?", [$id]);
            $db->execute("INSERT INTO local_report_config (client_id,report_email,report_auto) VALUES (?,?,?)",
                [$id, $email ?: null, !empty($_POST['report_auto']) && $email !== '' ? 1 : 0]);
            if ($pct !== false) { salvarPct($db, "pct_dolar_local_$id", $pct); salvarPct($db, "pct_dolar_local_{$id}_$mes", $pct); }
            $msg = 'Salvo.';
        }
    } elseif (isset($_POST['testar'])) {
        if (!lrEnfileirarTeste($db, $id, $mes, (int)Auth::getUserId())) $msg = 'Cadastre o e-mail do dono em Configurações.';
        else {
            $novo = $db->fetch("SELECT MAX(id) AS id FROM local_report_queue WHERE client_id=? AND kind='teste'", [$id]);
            $r = lrProcessarFila($db, lrGeradorPadrao($db), lrEnviadorSmtp($db), (int)$novo['id']);
            $msg = $r['enviado'] ? 'Teste enviado para o e-mail do dono.' : 'O teste não saiu. Veja o registro abaixo.';
        }
    }
}

$notas = []; $cfg = []; $registro = []; $dados = null;
if ($pronto) {
    $notas = $db->fetch("SELECT * FROM local_report_notes WHERE client_id=? AND month=?", [$id, $mes]) ?: [];
    $cfg = $db->fetch("SELECT * FROM local_report_config WHERE client_id=?", [$id]) ?: [];
    $registro = $db->fetchAll("SELECT * FROM local_report_queue WHERE client_id=? ORDER BY id DESC LIMIT 20", [$id]);
    $dados = lrDadosDoCliente($db, $id, $mes);
    if (isset($_POST['salvar']) && $msg !== 'Salvo.') {   // não perder o que foi digitado
        foreach (['fizemos', 'proximo', 'precisamos', 'vendas'] as $k) $notas[$k] = (string)($_POST[$k] ?? '');
        $cfg = ['report_email' => (string)($_POST['report_email'] ?? ''), 'report_auto' => !empty($_POST['report_auto'])];
    }
}
$avisos = [];
if ($pronto) {
    if (lrContasCompartilhadas($db, $id)) $avisos[] = 'Uma conta de anúncio deste cliente também está em outro cliente. O envio fica bloqueado até corrigir.';
    if (!$dados['cambio_ok']) $avisos[] = 'Falta a cotação real do dólar em algum dia do mês: os valores em reais ficam fora do PDF e o envio fica bloqueado.';
    if (mb_strlen($cliente['name']) > 40) $avisos[] = 'O nome passa de 40 letras e aparece cortado, com "…", na capa do PDF.';
}
$h = function ($v) { return htmlspecialchars((string)$v); };
?>
<!DOCTYPE html>
<html lang="pt-BR" class="<?= getThemeClass() ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Relatório mensal — <?= $h($cliente['name']) ?></title>
<?php echoThemeAssets(''); ?>
<style>
.rm .voltar { font-size:12.5px; color:var(--mt); text-decoration:none; display:inline-block; margin-bottom:8px }
.rm .col { max-width:760px }
.rm .panel { padding:20px 22px }
.rm textarea, .rm input[type=email], .rm input[type=month], .rm input[type=text] { width:100%; padding:9px 12px; background:var(--s2); border:1px solid var(--bd); border-radius:8px; color:var(--tx); font:inherit; font-size:13px }
.rm textarea { resize:vertical; line-height:1.5 }
.rm label { display:block; font-size:12px; font-weight:600; color:var(--mt2); margin:14px 0 5px }
.rm .apoio { font-size:11.5px; color:var(--mt); margin:5px 0 0 }
.rm .cab { display:flex; justify-content:space-between; align-items:flex-end; gap:12px; flex-wrap:wrap; margin:16px 0 }
.rm .cab label { margin-top:0 }
.rm .sw { display:flex; align-items:center; gap:10px; font-size:13px; font-weight:500; color:var(--tx); min-height:44px; cursor:pointer }
.rm .sw input { -webkit-appearance:none; appearance:none; flex:none; width:40px; height:22px; margin:0; border-radius:99px; background:var(--bd2); position:relative; cursor:pointer }
.rm .sw input::after { content:""; position:absolute; width:16px; height:16px; top:3px; left:3px; border-radius:50%; background:#fff; transition:left .15s }
.rm .sw input:checked { background:var(--ac) }
.rm .sw input:checked::after { left:21px }
.rm .sw .est::after { content:"Desligado"; font-size:11.5px; color:var(--mt) }
.rm .sw input:checked ~ .est::after { content:"Ligado"; color:var(--ac) }
.rm .acoes { display:flex; gap:10px; flex-wrap:wrap; align-items:center }
.rm .acoes form { margin:0 }
.rm .salvar { margin-top:8px }
.rm .aviso { border-left:3px solid var(--ac) }
.rm table .st-enviado { background:color-mix(in srgb,var(--gn) 14%,transparent); color:var(--gn) }
.rm table .st-erro { background:color-mix(in srgb,var(--rd) 12%,transparent); color:var(--rd) }
.rm table .st-incerto { background:color-mix(in srgb,var(--yw) 14%,transparent); color:var(--yw) }
.rm table .st-cancelado, .rm table .st-pendente, .rm table .st-enviando { background:color-mix(in srgb,var(--mt) 12%,transparent); color:var(--mt2) }
.rm td { overflow-wrap:anywhere }
@media (max-width:700px) { .rm .acoes, .rm .acoes form, .rm .acoes .btn, .rm .salvar { width:100%; justify-content:center; min-height:44px } }
</style>
</head>
<body>
<div class="app-wrap">
<?php $currentPage = 'clientes'; require __DIR__ . '/includes/sidebar.php'; ?>
<main class="main rm">
  <div class="col">
  <a href="cliente.php?id=<?= $id ?>" class="voltar">← Voltar ao cliente</a>
  <h1 class="page-title">Relatório mensal · <?= $h($cliente['name']) ?></h1>
  <?php if (!$pronto): ?>
    <div class="panel aviso">Falta rodar as migrações do relatório mensal no banco (2026-12-12 e 2026-12-13).</div>
  <?php else: ?>
    <?php foreach ($avisos as $a): ?><div class="panel aviso" role="alert" style="margin-top:14px"><?= $h($a) ?></div><?php endforeach; ?>
    <?php if ($msg): ?><div class="panel aviso" role="status" style="margin-top:14px"><?= $h($msg) ?></div><?php endif; ?>
    <div class="acoes" style="margin-top:16px">
      <?php foreach ([[lrMesAnterior(date('Y-m')), 'fechado'], [date('Y-m'), 'parcial']] as $o): ?>
        <a class="btn <?= $mes === $o[0] ? 'btn-p' : 'btn-o' ?>" href="relatorio_local.php?id=<?= $id ?>&mes=<?= $o[0] ?>"><?= ucfirst(lrNomeMes($o[0])) ?> (<?= $o[1] ?>)</a>
      <?php endforeach; ?>
    </div>
    <div class="cab">
      <form method="GET"><input type="hidden" name="id" value="<?= $id ?>"><label for="rm-mes">Mês</label><input type="month" id="rm-mes" name="mes" value="<?= $h($mes) ?>" onchange="this.form.submit()"></form>
      <span class="status-badge <?= !$dados['tem_dados'] ? 'inactive' : ($dados['completo'] ? 'active' : 'paused') ?>"><span class="status-dot"></span><?= !$dados['tem_dados'] ? ($dados['parcial'] ? 'Parcial: sem dado ainda' : 'Sem dados neste mês') : ($dados['parcial'] ? 'Parcial: de 1 a ' . $dados['ate'] . ' (não sai no automático)' : ($dados['completo'] ? 'Mês completo' : 'Mês incompleto: não sai no automático')) ?></span>
    </div>
    <form method="POST" class="panel">
      <?= Auth::csrfField() ?>
      <div class="section-title">Textos e vendas do mês</div>
      <p class="apoio">Um item por linha. Até 3 itens, com no máximo 70 caracteres cada, para caber no PDF.</p>
      <?php foreach (['fizemos'=>'O que fizemos', 'proximo'=>'O que vem', 'precisamos'=>'Precisamos de você'] as $k => $rotulo): ?>
        <label for="rm-<?= $k ?>"><?= $rotulo ?></label><textarea id="rm-<?= $k ?>" name="<?= $k ?>" rows="3" maxlength="600"><?= $h($notas[$k] ?? '') ?></textarea>
      <?php endforeach; ?>
      <label for="rm-vendas">Quantas conversas viraram venda?</label><input type="text" id="rm-vendas" name="vendas" inputmode="numeric" value="<?= $h($notas['vendas'] ?? '') ?>">
      <p class="apoio">Em branco = o cliente não informou. Zero = nenhuma venda.</p>
      <?php if ($temDolar): $pctAtual = lrPct($db, $id, $mes); ?>
      <label for="rm-pct">Imposto do cartão sobre o gasto em dólar (%)</label><input type="text" id="rm-pct" name="pct_cartao" inputmode="decimal" placeholder="ex.: 15" value="<?= $h(isset($_POST['salvar']) && $msg !== 'Salvo.' ? ($_POST['pct_cartao'] ?? '') : ($pctAtual > 0 ? rtrim(fmtPct($pctAtual), '%') : '')) ?>">
      <p class="apoio">Aparece no relatório como imposto do cartão. Em branco ou 0 = sem imposto.</p>
      <?php endif; ?>
      <div class="section-title" style="margin:26px 0 0">Envio</div>
      <label for="rm-email">E-mail do cliente</label><input type="email" id="rm-email" name="report_email" value="<?= $h($cfg['report_email'] ?? '') ?>">
      <label class="sw"><input type="checkbox" role="switch" name="report_auto" value="1" <?= !empty($cfg['report_auto']) ? 'checked' : '' ?>><span>Enviar sozinho todo mês para este cliente</span><span class="est" aria-hidden="true"></span></label>
      <button type="submit" name="salvar" value="1" class="btn btn-p salvar">Salvar</button>
    </form>
    <div class="panel">
      <div class="section-title">Conferir antes de enviar</div>
      <div class="acoes">
        <a class="btn btn-o" target="_blank" rel="noopener" href="relatorio_local.php?id=<?= $id ?>&mes=<?= $h($mes) ?>&previa=1">Ver prévia do PDF</a>
        <form method="POST"><?= Auth::csrfField() ?><button type="submit" name="testar" value="1" class="btn btn-o">Enviar teste para o e-mail do dono</button></form>
      </div>
      <p class="apoio">Salve antes: a prévia e o teste usam o que está gravado.</p>
    </div>
    <?php if (!lrBibliotecaInstalada()): ?><div class="panel aviso">A biblioteca de e-mail ainda não está instalada: nada é enviado.</div><?php endif; ?>
    <?php if ($registro): ?>
    <div class="panel"><div class="section-title">Registro de envios</div>
      <table class="md-cards"><thead><tr><th>Quando</th><th>Mês</th><th>Tipo</th><th>Para</th><th>Resultado</th></tr></thead><tbody>
      <?php foreach ($registro as $r): ?>
        <tr>
          <td data-th="Quando"><span class="md-v"><?= $h(date('d/m/Y H:i', strtotime($r['created_at']))) ?></span></td>
          <td data-th="Mês"><span class="md-v"><?= $h($r['month']) ?></span></td>
          <td data-th="Tipo"><span class="md-v"><?= $h($r['kind']) ?></span></td>
          <td data-th="Para"><span class="md-v"><?= $h($r['recipient']) ?></span></td>
          <td data-th="Resultado"><span class="md-v"><span class="status-badge st-<?= $h($r['status']) ?>"><?= $h($r['status']) ?></span><?= $r['error'] ? '<div class="apoio">' . $h($r['error']) . '</div>' : '' ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>
  <?php endif; ?>
  </div>
</main>
</div>
</body>
</html>
