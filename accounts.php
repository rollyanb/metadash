<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/funil.php';
require_once __DIR__ . '/includes/funil_view.php';
require_once __DIR__ . '/includes/cartao.php';

Auth::requireLogin();

$db              = Database::getInstance();
$allowedAccounts = Auth::getAllowedAccounts();
$isAdmin         = Auth::isAdmin();
$role            = Auth::getRole();

$accountWhere  = '';
$accountParams = [];
if ($allowedAccounts !== null) {
    if (empty($allowedAccounts)) {
        $accountWhere = ' AND 1=0';
    } else {
        $ph            = implode(',', array_fill(0, count($allowedAccounts), '?'));
        $accountWhere  = " AND a.account_id IN ({$ph})";
        $accountParams = $allowedAccounts;
    }
}

$accounts = $db->fetchAll("
    SELECT a.*,
        COALESCE((SELECT SUM(spend) FROM spend_snapshots s WHERE s.account_id = a.account_id AND s.snapshot_date >= ?), 0) AS spend_30d,
        COALESCE((SELECT SUM(spend) FROM spend_snapshots s WHERE s.account_id = a.account_id AND s.snapshot_date >= ?), 0) AS spend_7d
    FROM ad_accounts a
    WHERE 1=1 {$accountWhere}
    ORDER BY spend_30d DESC
", array_merge([date('Y-m-d', strtotime('-29 days')), date('Y-m-d', strtotime('-6 days'))], $accountParams));   // 30 e 7 dias, contando hoje

// Funil de uma conta: só se ela estiver na lista acima, que já respeita a permissão.
$periodos = ['hoje' => ['Hoje', 0, 0], 'ontem' => ['Ontem', 1, 1], '7d' => ['7 dias', 6, 0], '30d' => ['30 dias', 29, 0]];
$p = isset($periodos[$_GET['p'] ?? '']) ? $_GET['p'] : 'hoje';
$contaFunil = null;
foreach ($accounts as $a) if ((string)$a['account_id'] === (string)($_GET['conta'] ?? '')) $contaFunil = $a;
?>
<!DOCTYPE html>
<html lang="pt-BR" class="<?= getThemeClass() ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Contas — MetaDash</title>
<?php echoThemeAssets(''); ?>
<style>
.page-title { font-size: 22px; font-weight: 700; margin-bottom: 4px; }
.page-sub   { font-size: 13px; color: var(--mt2); margin-bottom: 24px; }

/* GRID */
.accounts-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 14px;
}

/* CARD */
.account-card {
  background: var(--sf);
  border: 1px solid var(--bd);
  border-radius: 14px;
  padding: 20px;
  transition: border-color .15s, transform .15s;
}
.account-card:hover {
  border-color: rgba(23,128,122,.3);
  transform: translateY(-1px);
}

/* HEADER */
.acc-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 14px;
}
.acc-name {
  font-size: 14px;
  font-weight: 700;
  color: var(--tx);
  line-height: 1.3;
}
.acc-id {
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
  color: var(--mt);
  margin-top: 3px;
}

/* STATUS */
.status-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
  margin-top: 5px;
}
.status-dot.active   { background: var(--gn); box-shadow: 0 0 6px var(--gn); }
.status-dot.inactive { background: var(--rd); }
.status-dot.payment  { background: var(--yw); box-shadow: 0 0 5px var(--yw); }

/* PLAT BADGE */
.plat-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border-radius: 5px;
  font-size: 10px;
  font-weight: 700;
  margin-bottom: 10px;
}
.plat-meta   { background: rgba(24,119,242,.12); color: var(--pmeta); }
.plat-tiktok { background: rgba(0,196,204,.12);  color: var(--ptt); }

/* CARTÃO */
.card-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: rgba(232,114,90,.08);
  border: 1px solid rgba(232,114,90,.18);
  border-radius: 7px;
  padding: 5px 10px;
  font-size: 12px;
  color: var(--cot);
  margin-bottom: 14px;
  font-weight: 500;
}

/* DIVIDER */
.divider {
  border: none;
  border-top: 1px solid var(--bd);
  margin: 13px 0;
}

/* SPEND */
.spend-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 7px;
}
.spend-label { font-size: 12px; color: var(--mt2); }
.spend-val {
  font-family: 'JetBrains Mono', monospace;
  font-size: 14px;
  font-weight: 700;
}
.spend-val.green  { color: var(--gn); }
.spend-val.yellow { color: var(--yw); }

/* SYNC */
.sync-info {
  font-size: 11px;
  color: var(--mt);
  margin-top: 12px;
  display: flex;
  align-items: center;
  gap: 5px;
}

/* EMPTY */
.empty-state {
  text-align: center;
  padding: 64px 20px;
  color: var(--mt2);
}
.empty-state .ico { font-size: 44px; margin-bottom: 14px; }
.empty-state a { color: var(--ac); text-decoration: none; }
.empty-state a:hover { text-decoration: underline; }

@media (max-width: 600px) {
  .accounts-grid { grid-template-columns: 1fr; }
}
</style>
</head>
<body>
<?php $currentPage = 'accounts'; $sidebarBase = ''; require __DIR__ . '/includes/sidebar.php'; ?>

<main class="main">
  <h1 class="page-title">Contas de Anúncio</h1>
  <p class="page-sub"><?= count($accounts) ?> conta(s) cadastradas — gastos nos últimos 30 e 7 dias</p>

  <?php if ($contaFunil): ?>
  <div id="funil" style="margin-bottom:24px">
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
      <?php foreach ($periodos as $k => $v): ?>
      <a class="btn btn-sm <?= $k === $p ? 'btn-p' : 'btn-o' ?>" href="?conta=<?= urlencode($contaFunil['account_id']) ?>&amp;p=<?= $k ?>"><?= $v[0] ?></a>
      <?php endforeach; ?>
      <a class="btn btn-sm btn-o" href="accounts.php">Fechar</a>
    </div>
    <?php funil_view(array_values(funilTotais($db, date('Y-m-d', strtotime('-' . $periodos[$p][1] . ' days')),
        date('Y-m-d', strtotime('-' . $periodos[$p][2] . ' days')), ['contas' => [$contaFunil['account_id']]])),
        ['titulo' => 'Funil de vendas · ' . $contaFunil['account_name'], 'periodo' => $periodos[$p][0]]); ?>
  </div>
  <?php endif; ?>

  <?php if (empty($accounts)): ?>
  <div class="empty-state">
    <div class="ico">📭</div>
    <div style="font-weight:700;margin-bottom:6px">Nenhuma conta sincronizada</div>
    <div style="font-size:13px">Vá em <a href="sync_manual.php">Sincronizar</a> para importar as contas.</div>
  </div>
  <?php else: ?>
  <div class="accounts-grid">
    <?php foreach ($accounts as $acc):
      $plat      = $acc['platform'] ?? 'meta';
      $platClass = $plat === 'tiktok' ? 'plat-tiktok' : 'plat-meta';
      $platLabel = $plat === 'tiktok' ? '🎵 TikTok Ads' : '📘 Meta Ads';
    ?>
    <div class="account-card">
      <div class="acc-header">
        <div>
          <span class="plat-badge <?= $platClass ?>"><?= $platLabel ?></span>
          <div class="acc-name"><?= htmlspecialchars($acc['account_name']) ?></div>
          <div class="acc-id"><?= htmlspecialchars($acc['account_id']) ?></div>
        </div>
        <div class="status-dot <?= $acc['status']==='ACTIVE'?'active':($acc['status']==='PAYMENT_REQUIRED'?'payment':'inactive') ?>"
             title="<?= htmlspecialchars($acc['status']) ?>"></div>
      </div>

      <?php if (temCartao($acc['card_display'])): ?>
      <div class="card-badge"><?= htmlspecialchars(formaPagamento($acc['card_display'])) ?></div>
      <?php else: ?>
      <div style="font-size:12px;color:var(--mt);margin-bottom:14px">Cartão não identificado</div>
      <?php endif; ?>

      <hr class="divider">

      <div class="spend-row">
        <span class="spend-label">Últimos 30 dias</span>
        <span class="spend-val green">R$ <?= number_format($acc['spend_30d'], 2, ',', '.') ?></span>
      </div>
      <div class="spend-row">
        <span class="spend-label">Últimos 7 dias</span>
        <span class="spend-val yellow">R$ <?= number_format($acc['spend_7d'], 2, ',', '.') ?></span>
      </div>

      <div class="sync-info">
        🕐 Sync: <?= $acc['last_sync'] ? date('d/m/Y H:i', strtotime($acc['last_sync'])) : 'Nunca' ?>
        · <?= htmlspecialchars($acc['currency'] ?? 'BRL') ?>
      </div>
      <?php if ($plat === 'meta'): ?>
      <a class="btn btn-sm btn-o" style="margin-top:12px" href="?conta=<?= urlencode($acc['account_id']) ?>">Ver funil</a>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</main>
</body>
</html>