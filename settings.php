<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/meta_api.php';

Auth::requireLogin();
if (Auth::getRole() !== 'admin') { header('Location: index.php'); exit; }

$db  = Database::getInstance();
$api = new MetaAPI();
$message = '';
$msgType = '';

// OAuth callback
if (isset($_GET['code'])) {
    // só vale o retorno do login que esta sessão pediu
    $pedido = (string)($_SESSION['_meta_state'] ?? '');
    unset($_SESSION['_meta_state']);
    $confere = $pedido !== '' && hash_equals($pedido, is_string($_GET['state'] ?? null) ? $_GET['state'] : '');
    $redirectUri = (isset($_SERVER['HTTPS'])?'https':'http').'://'.$_SERVER['HTTP_HOST'].$_SERVER['PHP_SELF'];
    $result = $confere ? $api->exchangeCodeForToken($_GET['code'], $redirectUri)
        : ['error' => ['message' => 'a conexão não começou nesta tela. Clique em conectar de novo.']];
    if (!empty($result['access_token'])) {
        $api->saveToken($result['access_token']);
        $message = '✅ Token salvo com sucesso! Token de longa duração (~60 dias) ativado.';
        $msgType = 'success';
    } else {
        $message = '❌ Erro ao obter token: ' . htmlspecialchars((string)($result['error']['message'] ?? 'desconhecido'), ENT_QUOTES, 'UTF-8');
        $msgType = 'error';
    }
    // o retorno do login só vale uma vez: sair deste endereço deixa atualizar a página sem repetir
    $_SESSION['_aviso_config'] = [$message, $msgType];
    header('Location: settings.php', true, 303);
    exit;
}
if (isset($_SESSION['_aviso_config'])) {
    list($message, $msgType) = $_SESSION['_aviso_config'];
    unset($_SESSION['_aviso_config']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['save_sem_imposto'])) {
        require_once __DIR__ . '/includes/tax_accounts.php';
        try {
            salvarContasSemImposto($db, (array)($_POST['sem_imposto'] ?? []));
            $message = '✅ Contas sem imposto da Meta atualizadas.';
            $msgType = 'success';
        } catch (Throwable $e) {
            $message = '❌ Não foi possível salvar. Rode a migração 2026-12-12_conta_sem_imposto.sql.';
            $msgType = 'error';
        }
    }

    if (isset($_POST['save_smtp'])) {
        require_once __DIR__ . '/includes/local_report_mail.php';
        $erro = lrSalvarSmtp($db, $_POST);
        $message = $erro ? '❌ ' . htmlspecialchars($erro) : '✅ E-mail do relatório mensal salvo.';
        $msgType = $erro ? 'error' : 'success';
    }

    if (isset($_POST['rodar_fx'])) {
        // roda o mesmo trabalho do cron, em bloco curto para não estourar o tempo
        ob_start();
        try { include __DIR__ . '/cron/sync_fx.php'; } catch (Exception $e) { echo 'erro: ' . $e->getMessage(); }
        $saidaFx = ob_get_clean();
        $message = '💱 ' . nl2br(htmlspecialchars(trim($saidaFx)));
        $msgType = strpos($saidaFx, 'rode de novo') !== false ? 'warning' : 'success';
    }

    if (isset($_POST['fx_mode'])) {
        $modo = $_POST['fx_mode'] === 'manual' ? 'manual' : 'auto';
        $db->execute("INSERT INTO system_settings (`key`,`value`) VALUES ('fx_mode',?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)", [$modo]);
        foreach (['usd','eur'] as $mo) {
            $val = trim(str_replace(',', '.', $_POST['fx_fixed_' . $mo] ?? ''));
            $db->execute("INSERT INTO system_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)",
                ['fx_fixed_' . $mo, $val]);
        }
        $db->execute("DELETE FROM projection_cache");
        $message = '💱 Modo de cotação salvo (' . $modo . ').'; $msgType = 'success';
    }

    if (isset($_POST['save_api_version'])) {
        $v = trim($_POST['meta_api_version'] ?? '');
        if (preg_match('/^v\d+\.\d+$/', $v)) {
            $db->execute("INSERT INTO system_settings (`key`,`value`) VALUES ('meta_api_version',?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)", [$v]);
            $message = '✅ Versão da Graph API atualizada para '.$v.' (vale para o próximo sync)'; $msgType = 'success';
        } else { $message = '❌ Formato inválido. Use ex.: v23.0'; $msgType = 'error'; }
    }
    if (isset($_POST['manual_token'])) {
        $token = trim($_POST['manual_token']);
        if ($token) {
            // converte para longa duração e checa a validade real na Meta
            $res = $api->saveTokenVerificado($token);
            $message = ($res['ok'] ? '✅ ' : '❌ ') . htmlspecialchars((string)$res['msg'], ENT_QUOTES, 'UTF-8');
            $msgType = $res['ok'] ? (strpos($res['msg'], '⚠️') !== false ? 'warning' : 'success') : 'error';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_token'])) {
    $db->execute("DELETE FROM meta_token");
    $message = '🗑️ Token removido.'; $msgType = 'info';
}

$hasToken = $api->hasToken();
$tokenRow = $db->fetch("SELECT * FROM meta_token ORDER BY id DESC LIMIT 1");
$tokenStatus = null;
if ($hasToken) {
    try { $tokenStatus = $api->validadeReal(); } catch (Exception $e) {}
}
// de cada rotina, a última rodada e a última falha da semana: a lista corrida só mostrava as campanhas, que rodam a cada 15 minutos
$syncLogs = $db->fetchAll("SELECT s.* FROM sync_log s JOIN (
        SELECT sync_type, MAX(created_at) AS quando FROM sync_log GROUP BY sync_type
        UNION SELECT sync_type, MAX(created_at) FROM sync_log WHERE status NOT IN ('success','ok') AND created_at >= ? GROUP BY sync_type
    ) u ON u.sync_type = s.sync_type AND u.quando = s.created_at ORDER BY s.created_at DESC LIMIT 40", [date('Y-m-d H:i:s', strtotime('-7 days'))]);
$appErrors = [];
try {   // 'info' é registro de rotina e enchia a lista; os avisos vão à parte para não esconder os erros
    foreach (['error' => 12, 'warning' => 5] as $nivel => $quantos)
        $appErrors = array_merge($appErrors, $db->fetchAll("SELECT * FROM app_errors WHERE level = ? ORDER BY created_at DESC LIMIT {$quantos}", [$nivel]));
    usort($appErrors, function ($a, $b) { return strcmp($b['created_at'], $a['created_at']); });
} catch (Exception $e) {}
$apiVersionNow = metaApiVersion();
$tokenEncrypted = $tokenRow ? Crypto::isEncrypted($tokenRow['access_token']) : false;
$_SESSION['_meta_state'] = $_SESSION['_meta_state'] ?? bin2hex(random_bytes(16));
$loginUrl = $api->getLoginUrl((isset($_SERVER['HTTPS'])?'https':'http').'://'.$_SERVER['HTTP_HOST'].$_SERVER['PHP_SELF'])
          . '&state=' . $_SESSION['_meta_state'];
?>
<!DOCTYPE html>
<html lang="pt-BR" class="<?= getThemeClass() ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Configurações — MetaDash</title>
<?php echoThemeAssets(''); ?>
<style>
.page-title{font-size:22px;font-weight:700;margin-bottom:4px}
.page-sub{font-size:13px;color:var(--mt2);margin-bottom:22px}

/* ALERT */
.alert{border-radius:10px;padding:12px 16px;margin-bottom:18px;font-size:13px;display:flex;align-items:center;gap:9px}
.alert-success{background:rgba(62,207,142,.08);border:1px solid rgba(62,207,142,.2);color:var(--gn)}
.alert-error{background:rgba(240,100,90,.08);border:1px solid rgba(240,100,90,.2);color:var(--rd)}
.alert-info{background:rgba(23,128,122,.08);border:1px solid rgba(23,128,122,.2);color:var(--ac)}

/* CARDS */
.card{background:var(--sf);border:1px solid var(--bd);border-radius:14px;padding:22px;margin-bottom:18px}
.card-title{font-size:14px;font-weight:700;color:var(--tx);margin-bottom:18px}

/* TOKEN STATUS */
.token-status{display:flex;align-items:center;gap:12px;padding:14px 16px;background:var(--s2);border-radius:10px;margin-bottom:16px;flex-wrap:wrap}
.token-dot{width:10px;height:10px;border-radius:50%;flex-shrink:0}
.token-dot.active{background:var(--gn);box-shadow:0 0 7px var(--gn)}
.token-dot.inactive{background:var(--rd)}
.token-info{flex:1;min-width:0}
.token-label{font-size:13px;font-weight:600;color:var(--tx)}
.token-sub{font-size:11px;color:var(--mt2);margin-top:2px;overflow-wrap:anywhere}

/* STEPS */
.step{display:flex;gap:14px;align-items:flex-start;padding:14px 0;border-bottom:1px solid var(--bd)}
.step:last-child{border-bottom:none}
.step-num{width:27px;height:27px;border-radius:50%;background:var(--acf);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;flex-shrink:0;margin-top:1px}
.step-num.alpha{background:rgba(23,128,122,.15);color:var(--ac);border:1px solid rgba(23,128,122,.3)}
.step-title{font-size:14px;font-weight:600;color:var(--tx);margin-bottom:4px}
.step-desc{font-size:13px;color:var(--mt2);line-height:1.65}
code{background:var(--s2);border:1px solid var(--bd);padding:2px 7px;border-radius:5px;font-family:'JetBrains Mono',monospace;font-size:12px}
.code-block{display:block;padding:12px 14px;background:var(--s2);border:1px solid var(--bd);border-radius:9px;font-family:'JetBrains Mono',monospace;font-size:12px;line-height:1.7;margin-top:10px;word-break:break-all;color:var(--mt2)}

/* BOTÕES */
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:8px;font-family:'Inter',sans-serif;font-weight:600;font-size:13px;cursor:pointer;border:none;transition:all .15s;text-decoration:none}
.ops{border:0;padding:0;margin:4px 0 0;display:flex;gap:4px 22px;flex-wrap:wrap}.ops legend{font-size:12px;color:var(--mt);padding:0;margin-bottom:2px}
.op{display:flex;align-items:center;gap:10px;min-height:36px;font-size:13px;color:var(--tx);cursor:pointer}.op input{width:18px;height:18px;min-height:0;flex:none;margin:0;accent-color:var(--ac)}
.op-geral{margin:8px 0 14px;padding-top:12px;border-top:1px solid var(--bd)}
.btn-p{background:var(--ac);color:#fff}.btn-p:hover{opacity:.85}
.btn-d{background:rgba(240,100,90,.05);border:1px solid rgba(240,100,90,.2);color:var(--rd)}.btn-d:hover{background:rgba(240,100,90,.2)}
.btn-o{background:var(--s2);border:1px solid var(--bd);color:var(--mt2)}.btn-o:hover{border-color:var(--ac);color:var(--ac)}

/* FORM */
.fg{margin-bottom:13px}
.fg label{display:block;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.6px;color:var(--mt);margin-bottom:5px}
.fg input[type=text],.fg input[type=password]{width:100%;padding:9px 13px;background:var(--s2);border:1px solid var(--bd);border-radius:8px;color:var(--tx);font-family:'Inter',sans-serif;font-size:13px;outline:none;transition:border-color .2s}
.fg input:focus{border-color:var(--ac)}

/* CHECKBOXES */
.check-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:7px;margin-bottom:14px}
.check-item{display:flex;align-items:center;gap:10px;padding:9px 13px;background:var(--s2);border:1px solid var(--bd);border-radius:9px;cursor:pointer;transition:border-color .15s}
.check-item:hover{border-color:rgba(23,128,122,.3)}
.check-item.checked{border-color:rgba(23,128,122,.4);background:rgba(23,128,122,.05)}
.check-item input{width:15px;height:15px;accent-color:var(--ac);cursor:pointer;flex-shrink:0}
.check-item span{font-size:13px;font-weight:500;color:var(--tx)}
.count-note{font-size:12px;color:var(--mt2)}

/* DIVIDER */
.divider{border:none;border-top:1px solid var(--bd);margin:16px 0}

/* LOG TABLE */
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:500px}
thead th{padding:9px 14px;text-align:left;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:var(--mt);background:var(--s2);border-bottom:1px solid var(--bd)}
tbody td{padding:10px 14px;font-size:12px;border-bottom:1px solid var(--bd)}
tbody tr:last-child td{border-bottom:none}
tbody tr:hover td{background:rgba(255,255,255,.02)}
.badge{display:inline-flex;padding:2px 8px;border-radius:5px;font-size:11px;font-weight:600}
.badge-success{background:rgba(62,207,142,.1);color:var(--gn)}
.badge-error{background:rgba(240,100,90,.1);color:var(--rd)}

@media(max-width:768px){
  .check-grid{grid-template-columns:1fr}
  .token-status{gap:8px}
  .step{flex-direction:column;gap:10px}
  .code-block{font-size:11px}
}
</style>
</head>
<body>
<?php $currentPage='settings'; $sidebarBase=''; require __DIR__.'/includes/sidebar.php'; ?>

<main class="main">
  <h1 class="page-title">Configurações</h1>
  <p class="page-sub">Gerencie o token da API e sincronizações</p>

  <?php if ($message): ?>
  <div class="alert alert-<?= $msgType ?>"><?= $message ?></div>
  <?php endif; ?>

  <!-- TOKEN -->
  <div class="card">
    <div class="card-title">🔑 Token de Acesso Meta</div>
    <div class="token-status">
      <div class="token-dot <?= $hasToken ? 'active' : 'inactive' ?>"></div>
      <div class="token-info">
        <div class="token-label"><?= $hasToken ? 'Token ativo' : 'Token não configurado' ?></div>
        <div class="token-sub">
          <?php if ($tokenRow): ?>
            Atualizado: <?= date('d/m/Y H:i', strtotime($tokenRow['updated_at'])) ?>
            <?php
              // validade real consultada na Meta (a data guardada podia estar otimista)
              if ($tokenStatus) {
                  if (empty($tokenStatus['valido'])) {
                      echo ' · <span style="color:var(--rd);font-weight:700">❌ EXPIRADO'
                         . ($tokenStatus['erro'] ? ': ' . htmlspecialchars(mb_substr($tokenStatus['erro'], 0, 90)) : '')
                         . '</span>';
                  } elseif ((int)$tokenStatus['expires_at'] === 0) {
                      echo ' · <span style="color:var(--gn)">sem expiração (usuário do sistema)</span>';
                  } else {
                      $h = ((int)$tokenStatus['expires_at'] - time()) / 3600;
                      $cor = $h < 48 ? 'var(--rd)' : ($h < 24 * 10 ? 'var(--yw)' : 'var(--gn)');
                      echo ' · <span style="color:' . $cor . ';font-weight:600">expira em '
                         . ($h >= 48 ? round($h / 24) . ' dia(s)' : round($h) . ' hora(s)')
                         . '</span> (' . date('d/m/Y H:i', (int)$tokenStatus['expires_at']) . ')';
                      if ($h < 48) echo '<br><span style="color:var(--yw);font-size:11px">⚠️ Token de curta duração — gere um de longa duração ou use um usuário do sistema para não parar sozinho.</span>';
                  }
              } elseif ($tokenRow['expires_at']) {
                  echo ' · Expira: ' . date('d/m/Y', strtotime($tokenRow['expires_at']));
              }
            ?>
          <?php else: ?>
            Configure abaixo para ativar a integração
          <?php endif; ?>
        </div>
      </div>
      <?php if ($hasToken): ?>
      <form method="post" style="display:inline" onsubmit="return confirm('Remover token?')"><?= Auth::csrfField() ?><input type="hidden" name="clear_token" value="1"><button type="submit" class="btn btn-d">🗑️ Remover</button></form>
      <?php endif; ?>
    </div>

    <hr class="divider">

    <div class="step">
      <div class="step-num alpha">A</div>
      <div class="step-content" style="flex:1">
        <div class="step-title">Login com Facebook (recomendado)</div>
        <div class="step-desc">Autorize o sistema. Token de longa duração (~60 dias) gerado automaticamente.</div>
        <a href="<?= htmlspecialchars($loginUrl) ?>" class="btn btn-p" style="margin-top:12px">🔵 Conectar com Facebook</a>
      </div>
    </div>

    <div class="step">
      <div class="step-num alpha">B</div>
      <div class="step-content" style="flex:1">
        <div class="step-title">Inserir token manualmente</div>
        <div class="step-desc">Obtenha em <a href="https://developers.facebook.com/tools/explorer/" target="_blank" style="color:var(--ac)">Meta Graph Explorer</a> com permissões <code>ads_read</code>, <code>ads_management</code>.</div>
        <form method="POST" action="" style="margin-top:12px"><?= Auth::csrfField() ?>
          <div class="fg">
            <input type="password" name="manual_token" placeholder="EAAxxxxxxx...">
          </div>
          <button type="submit" class="btn btn-o">💾 Salvar token</button>
        </form>
      </div>
    </div>
  </div>

  <!-- API / SEGURANÇA -->
  <!-- IMPOSTO DA META -->
  <div class="card">
    <div class="card-title">🧾 Pagamento em dólar (sem imposto da Meta)</div>
    <?php
      require_once __DIR__ . '/includes/tax_accounts.php';
      $contasImposto = null;
      try {
        $contasImposto = $db->fetchAll("SELECT account_id, account_name, currency, sem_imposto_meta FROM ad_accounts ORDER BY account_name");
      } catch (Exception $e) {}
    ?>
    <?php if ($contasImposto === null): ?>
    <div style="font-size:13px;color:var(--mt)">Falta rodar a migração 2026-12-12_conta_sem_imposto.sql no banco.</div>
    <?php else: ?>
    <div style="font-size:12.5px;color:var(--mt);line-height:1.6;margin-bottom:12px">
      Contas com moeda dólar na Meta já entram sozinhas. Marque só conta em real que seja paga em dólar. Vale para todo o histórico da conta, nos relatórios, no link do cliente e no financeiro.
    </div>
    <form method="POST">
      <?= Auth::csrfField() ?>
      <?php foreach ($contasImposto as $ci): ?>
      <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:6px;cursor:pointer">
        <input type="checkbox" name="sem_imposto[]" value="<?= htmlspecialchars($ci['account_id']) ?>" <?= $ci['sem_imposto_meta'] ? 'checked' : '' ?><?= strtoupper((string)($ci['currency'] ?? '')) === 'USD' ? ' checked disabled' : '' ?> style="width:auto">
        <?= htmlspecialchars($ci['account_name']) ?>
        <?php if (strtoupper((string)($ci['currency'] ?? '')) === 'USD'): ?><span style="color:var(--yw);font-size:11.5px">moeda USD na Meta · automático</span><?php endif; ?>
      </label>
      <?php endforeach; ?>
      <?= marcacaoPreservada($contasImposto) ?>
      <button type="submit" name="save_sem_imposto" value="1" class="btn btn-p" style="margin-top:8px">Salvar</button>
    </form>
    <?php endif; ?>
  </div>

  <!-- E-MAIL DO RELATÓRIO MENSAL -->
  <div class="card">
    <div class="card-title">✉️ E-mail do relatório mensal (SMTP)</div>
    <?php require_once __DIR__ . '/includes/local_report_mail.php'; ?>
    <form method="POST" autocomplete="off">
      <?= Auth::csrfField() ?>
      <?php foreach (['smtp_host'=>'Servidor SMTP', 'smtp_port'=>'Porta', 'smtp_user'=>'Usuário', 'smtp_from'=>'E-mail remetente', 'email_dono'=>'E-mail do dono (recebe os testes)', 'dia_envio'=>'Dia do envio automático (8 a 28)'] as $k => $rotulo): ?>
      <div class="fg"><label><?= $rotulo ?></label><input type="text" name="<?= $k ?>" value="<?= htmlspecialchars(lrConfig($db, $k, ['smtp_port'=>'587','dia_envio'=>'8'][$k] ?? '')) ?>"></div>
      <?php endforeach; ?>
      <div class="fg"><label>Senha <?= lrConfig($db, 'smtp_pass') !== '' ? '(gravada; deixe em branco para manter)' : '' ?></label><input type="password" name="smtp_pass" value="" autocomplete="new-password" <?= Crypto::enabled() ? '' : 'disabled' ?>><?= Crypto::enabled() ? '' : '<small>Não dá para guardar a senha com segurança neste servidor.</small>' ?></div>
      <fieldset class="ops"><legend>Segurança da conexão</legend>
      <label class="op"><input type="radio" name="smtp_secure" value="tls" <?= lrConfig($db, 'smtp_secure', 'tls') !== 'ssl' ? 'checked' : '' ?>> STARTTLS</label>
      <label class="op"><input type="radio" name="smtp_secure" value="ssl" <?= lrConfig($db, 'smtp_secure', 'tls') === 'ssl' ? 'checked' : '' ?>> SSL</label>
      </fieldset>
      <label class="op op-geral"><input type="checkbox" name="auto_geral" value="1" <?= lrConfig($db, 'auto_geral', '0') === '1' ? 'checked' : '' ?>> Ligar o envio automático (vale só para os clientes marcados)</label>
      <button type="submit" name="save_smtp" value="1" class="btn btn-p">Salvar</button>
    </form>
  </div>

  <!-- MOEDAS -->
  <div class="card">
    <div class="card-title">💱 Moedas e cotação</div>
    <?php
      $contasMoeda = [];
      try {
        $contasMoeda = $db->fetchAll("SELECT account_name, account_id, currency FROM ad_accounts
                                      WHERE currency IS NOT NULL AND currency <> 'BRL' ORDER BY account_name");
      } catch (Exception $e) {}
      $fxModo = 'auto'; $fxUsd = ''; $fxEur = '';
      try {
        foreach ($db->fetchAll("SELECT `key`,`value` FROM system_settings WHERE `key` LIKE 'fx_%'") as $r) {
          if ($r['key'] === 'fx_mode') $fxModo = $r['value'];
          if ($r['key'] === 'fx_fixed_usd') $fxUsd = $r['value'];
          if ($r['key'] === 'fx_fixed_eur') $fxEur = $r['value'];
        }
      } catch (Exception $e) {}
      $ultimasFx = [];
      try {
        $ultimasFx = $db->fetchAll("SELECT currency, rate, rate_date FROM fx_rates
                                    WHERE (currency, rate_date) IN
                                    (SELECT currency, MAX(rate_date) FROM fx_rates GROUP BY currency)");
      } catch (Exception $e) {}
      $pendentes = 0;
      try {
        $p1 = $db->fetch("SELECT COUNT(*) c FROM campaign_snapshots s
                          JOIN ad_accounts a ON a.account_id = s.account_id AND a.currency <> 'BRL'
                          WHERE s.spend_original IS NULL AND s.spend > 0");
        $pendentes = (int)($p1['c'] ?? 0);
      } catch (Exception $e) {}
    ?>

    <div style="font-size:12.5px;color:var(--mt);line-height:1.6;margin-bottom:14px">
      Contas em moeda estrangeira têm gasto, receita e orçamento convertidos para reais
      no momento da gravação, usando a cotação do dia do gasto. O valor original fica guardado.
    </div>

    <?php if ($contasMoeda): ?>
    <div style="margin-bottom:14px">
      <div style="font-size:11px;color:var(--mt);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">Contas em outra moeda</div>
      <?php foreach ($contasMoeda as $cm): ?>
      <div style="display:flex;justify-content:space-between;font-size:13px;padding:5px 0;border-bottom:1px solid var(--bd)">
        <span><?= htmlspecialchars($cm['account_name']) ?></span>
        <span style="font-weight:700;color:var(--yw)"><?= htmlspecialchars($cm['currency']) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div style="font-size:13px;color:var(--mt);padding:10px 0">
      Nenhuma conta em moeda estrangeira detectada ainda.
      Clique em <b>Atualizar moedas e converter</b> para o sistema ler isso da Meta.
    </div>
    <?php endif; ?>

    <?php if ($ultimasFx): ?>
    <div style="font-size:12px;color:var(--mt);margin-bottom:12px">
      Últimas cotações:
      <?= implode(' · ', array_map(function($f){
            return $f['currency'] . ' ' . number_format((float)$f['rate'], 4, ',', '.')
                 . ' (' . date('d/m', strtotime($f['rate_date'])) . ')';
          }, $ultimasFx)) ?>
    </div>
    <?php endif; ?>

    <?php if ($pendentes > 0): ?>
    <div style="padding:10px 13px;border-radius:9px;background:rgba(251,191,36,.1);border:1px solid rgba(251,191,36,.3);
                color:var(--yw);font-size:12.5px;margin-bottom:12px">
      ⚠️ <?= number_format($pendentes, 0, ',', '.') ?> registro(s) ainda em moeda original.
      Rode a conversão até a mensagem dizer "histórico completo".
    </div>
    <?php endif; ?>

    <form method="POST" style="margin-bottom:16px">
      <?= Auth::csrfField() ?>
      <button type="submit" name="rodar_fx" value="1" class="btn btn-p">💱 Atualizar moedas e converter</button>
      <span style="font-size:11.5px;color:var(--mt);margin-left:8px">trabalha em blocos — pode precisar de alguns cliques</span>
    </form>

    <form method="POST" style="border-top:1px solid var(--bd);padding-top:14px">
      <?= Auth::csrfField() ?>
      <div style="font-size:11px;color:var(--mt);text-transform:uppercase;letter-spacing:.05em;margin-bottom:7px">Como obter a cotação</div>
      <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:6px;cursor:pointer">
        <input type="radio" name="fx_mode" value="auto" <?= $fxModo !== 'manual' ? 'checked' : '' ?> style="width:auto">
        Automática — cotação do dia do gasto (recomendado)
      </label>
      <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:10px;cursor:pointer">
        <input type="radio" name="fx_mode" value="manual" <?= $fxModo === 'manual' ? 'checked' : '' ?> style="width:auto">
        Fixa — eu informo o valor
      </label>
      <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px">
        <div><label style="font-size:11px;color:var(--mt);display:block">USD fixo</label>
          <input type="text" name="fx_fixed_usd" value="<?= htmlspecialchars($fxUsd) ?>" placeholder="5,40" style="width:110px"></div>
        <div><label style="font-size:11px;color:var(--mt);display:block">EUR fixo</label>
          <input type="text" name="fx_fixed_eur" value="<?= htmlspecialchars($fxEur) ?>" placeholder="5,90" style="width:110px"></div>
      </div>
      <button type="submit" class="btn btn-o btn-sm">Salvar modo de cotação</button>
    </form>
  </div>

  <div class="card">
    <div class="card-title">🔧 Graph API &amp; Segurança</div>
    <form method="POST" action="" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap"><?= Auth::csrfField() ?>
      <div>
        <label style="font-size:11px;color:var(--mt2);display:block;margin-bottom:4px">Versão da Graph API (atual: <b><?= htmlspecialchars($apiVersionNow) ?></b>)</label>
        <input type="text" name="meta_api_version" value="<?= htmlspecialchars($apiVersionNow) ?>" placeholder="v23.0" style="width:120px">
      </div>
      <button type="submit" name="save_api_version" value="1" class="btn btn-p">Salvar</button>
      <span style="font-size:12px;color:var(--mt2)">A Meta descontinua cada versão ~2 anos após o lançamento. Confira em developers.facebook.com/docs/graph-api/changelog</span>
    </form>
    <div style="margin-top:14px;font-size:12px;color:var(--mt2);display:flex;gap:18px;flex-wrap:wrap">
      <span>Token em repouso: <?= $tokenRow ? ($tokenEncrypted ? '<span class="badge badge-success">cifrado</span>' : '<span class="badge badge-error">texto puro</span> — no servidor, rode <code>php tools/migrate_encrypt_token.php</code>') : '—' ?></span>
      <span>Chave de cifragem: <?= Crypto::enabled() ? '<span class="badge badge-success">ok</span>' : '<span class="badge badge-error">ausente (config/.enc_key)</span>' ?></span>
      <span>CSRF: <span class="badge badge-success">ativo</span></span>
    </div>
  </div>

  <!-- ERROS -->
  <?php if (!empty($appErrors)): ?>
  <div class="card">
    <div class="card-title">🚨 Erros recentes da aplicação (app_errors)</div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Data</th><th>Nível</th><th>Script</th><th>Mensagem</th></tr></thead>
        <tbody>
          <?php foreach ($appErrors as $er): ?>
          <tr>
            <td style="color:var(--mt2);white-space:nowrap"><?= date('d/m H:i', strtotime($er['created_at'])) ?></td>
            <td><?= $er['level'] === 'error' ? '<span class="badge badge-error">erro</span>' : '<span class="badge" style="color:var(--yw)">aviso</span>' ?></td>
            <td style="color:var(--mt2);font-size:11px"><?= htmlspecialchars(basename((string)$er['script'])) ?></td>
            <td style="color:var(--mt2);font-size:12px"><?= htmlspecialchars(mb_substr($er['message'],0,180)) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

  <!-- LOG -->
  <?php if (!empty($syncLogs)): ?>
  <div class="card">
    <div class="card-title">📋 Log de Sincronizações</div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Data</th><th>Tipo</th><th>Status</th><th>Contas</th><th>Mensagem</th></tr>
        </thead>
        <tbody>
          <?php foreach ($syncLogs as $log): ?>
          <tr>
            <td style="color:var(--mt2);white-space:nowrap"><?= date('d/m H:i', strtotime($log['created_at'])) ?></td>
            <td><?= htmlspecialchars($log['sync_type']) ?></td>
            <td><span class="badge badge-<?= in_array($log['status'], ['success', 'ok'], true) ? 'success' : 'error' ?>"><?= htmlspecialchars(['success' => 'ok', 'partial' => 'parcial', 'error' => 'erro'][$log['status']] ?? $log['status']) ?></span></td>
            <td style="font-family:'JetBrains Mono',monospace"><?= $log['accounts_synced'] ?></td>
            <td style="color:var(--mt2)"><?= htmlspecialchars($log['message'] ?? '') ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

  <!-- AUTOMAÇÕES -->
  <div class="card">
    <div class="card-title">🤖 Automático</div>
    <p style="font-size:13px;color:var(--mt2)">Os avisos do Telegram acompanham sozinhos as contas dos eventos ativos. Os criativos são sincronizados dentro de cada evento.</p>
  </div>

</main>


</body>
</html>