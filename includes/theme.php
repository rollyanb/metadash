<?php
// includes/theme.php — MetaDash v2 (novo design Inter/minimalista)

function getTheme() {
    if (class_exists('Auth')) { Auth::startSession(); }
    elseif (session_status() === PHP_SESSION_NONE) session_start();
    if (!empty($_SESSION['theme']) && in_array($_SESSION['theme'], ['dark','light'])) {
        return $_SESSION['theme'];
    }
    if (!empty($_SESSION['user_id'])) {
        if (!class_exists('Database')) {
            $base = dirname(dirname(__FILE__));
            require_once $base . '/config/database.php';
        }
        $db   = Database::getInstance();
        $user = $db->fetch("SELECT theme FROM users WHERE id = ?", array($_SESSION['user_id']));
        $theme = ($user && in_array($user['theme'], ['dark','light'])) ? $user['theme'] : 'dark';
        $_SESSION['theme'] = $theme;
        return $theme;
    }
    return 'dark';
}

function getThemeClass() {
    return 'theme-' . getTheme();
}

function echoThemeAssets($sidebarBase = '') {
    $theme = getTheme();
    require_once __DIR__ . '/pwa.php';
    pwaHead();
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<style>
/* ── TOKENS ──────────────────────────────────────────── */
html.theme-dark {
  --bg:#0d1514; --sf:#152120; --s2:#1c2c2a; --s3:#243835;
  --bd:rgba(214,240,235,.09); --bd2:rgba(214,240,235,.17);
  --tx:#eaf3f1; --mt:#7f9794; --mt2:#a9bfbc;
  --ac:#6b90ff; --gn:#63d3a0; --rd:#ff8f7d; --yw:#edbb62; --co:#f28b74; --cot:#f28b74; --or:#f0a35e; --pmeta:#7db1ff; --ptt:#00c4cc; --gr:var(--gn);
  --acf:#3f68ee; /* azul de FUNDO com texto branco em cima (contraste 4,5:1+); --ac fica para texto e linhas */
  --surface:#152120; --surface2:#1c2c2a; --border:rgba(214,240,235,.09);
  --text:#eaf3f1; --muted:#7f9794; --muted2:#a9bfbc;
  --accent:#6b90ff; --green:#63d3a0; --red:#ff8f7d;
  --sh:none;
}
html.theme-light {
  --bg:#f7f8fa; --sf:#ffffff; --s2:#f0f2f5; --s3:#e6e9ee;
  --bd:#e4e7ec; --bd2:#cdd3dc;
  --tx:#0f172a; --mt:#5b6677; --mt2:#3f4a5c;
  --ac:#2f5bea; --gn:#17754f; --rd:#b4442e; --yw:#9a600d; --co:#e8725a; --cot:#b8452c; --or:#a8500f; --pmeta:#0f5fc7; --ptt:#00757a; --gr:var(--gn);
  --acf:#2f5bea; /* --cot e --or: coral e laranja para TEXTO; --co é só para detalhe e contorno */
  --surface:#ffffff; --surface2:#f0f2f5; --border:#e4e7ec;
  --text:#0f172a; --muted:#5b6677; --muted2:#3f4a5c;
  --accent:#2f5bea; --green:#17754f; --red:#b4442e;
  --sh:0 1px 2px rgba(15,23,42,.05),0 8px 24px rgba(15,23,42,.05);
}

/* ── BASE ────────────────────────────────────────────── */
*, *::before, *::after { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body {
  font-family: 'Inter', system-ui, sans-serif;
  font-size: 14px;
  -webkit-font-smoothing: antialiased;
  background: var(--bg);
  color: var(--tx);
  min-height: 100vh;
  display: flex;  /* sidebar is position:fixed, .main needs margin-left */
}
.app-wrap { display: contents; } /* passthrough — actual layout is body flex */

/* ── SCROLLBAR ───────────────────────────────────────── */
::-webkit-scrollbar { width: 9px; height: 9px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: var(--bd2); border-radius: 9px; }
::-webkit-scrollbar-thumb:hover { background: var(--mt); }
::selection { background: color-mix(in srgb, var(--ac) 25%, transparent); }

/* ── LAYOUT ──────────────────────────────────────────── */

/* ── SIDEBAR ─────────────────────────────────────────── */
.sidebar {
  width: 220px; flex: none;
  background: var(--sf);
  border-right: 1px solid var(--bd);
  display: flex; flex-direction: column;
  padding: 16px 12px;
  position: fixed; top: 0; left: 0; bottom: 0;
  z-index: 100; overflow-y: auto;
}
.sidebar-logo {
  display: flex; align-items: center; gap: 10px;
  padding: 5px 8px 14px;
}
.sidebar-logo-icon {
  width: 26px; height: 26px; border-radius: 7px;
  background: var(--ac); display: flex; align-items: center;
  justify-content: center; color: #fff;
  font-weight: 700; font-size: 14px; letter-spacing: -.02em;
  flex: none;
}
.sidebar-logo-text {
  font-size: 14.5px; font-weight: 600; letter-spacing: -.015em;
}
.sidebar-logo-text span { color: var(--ac); }

.nav-section {
  font-size: 11.5px;
  color: var(--mt);
  padding: 16px 8px 8px; font-weight: 600;
}
.nav-item {
  display: flex; align-items: center; gap: 10px;
  padding: 7.5px 9px; border-radius: 8px;
  font-size: 13px; color: var(--mt2);
  text-decoration: none; font-weight: 500;
  transition: background .1s, color .1s;
  margin-bottom: 1px; cursor: pointer;
  border: none; background: none; width: 100%;
  text-align: left; font-family: inherit;
}
.nav-item:hover { background: var(--s2); color: var(--tx); }
.nav-item.active { background: var(--s2); color: var(--tx); }
.nav-item svg { flex: none; opacity: .7; }
.nav-item.active svg { opacity: 1; }

.sidebar-footer {
  margin-top: auto;
  padding-top: 12px;
  border-top: 1px solid var(--bd);
  display: flex; flex-direction: column; gap: 1px;
}

/* ── MAIN ────────────────────────────────────────────── */
.main {
  margin-left: 220px;
  flex: 1; min-width: 0;
  padding: 28px 30px 48px;
  min-height: 100vh;
}

/* ── PAGE HEADER ─────────────────────────────────────── */
.page-title {
  margin: 0; font-size: 22px; font-weight: 600;
  letter-spacing: -.025em;
}
.page-sub {
  margin: 5px 0 0; font-size: 13px; color: var(--mt2);
}

/* ── STAT BAR ────────────────────────────────────────── */
.stat-bar {
  display: grid; grid-template-columns: repeat(auto-fit,minmax(200px,1fr)); row-gap: 18px; overflow: hidden; background: var(--sf);
  border: 1px solid var(--bd); border-radius: 14px;
  padding: 16px 0; margin-bottom: 26px;
}
.stat-item {
  flex: 1; min-width: 0; padding: 2px 16px;
}
.stat-item { box-shadow: -1px 0 0 var(--bd); } /* divisor também quando quebra de linha */
.stat-label {
  font-size: 11px; text-transform: uppercase;
  letter-spacing: .08em; color: var(--mt); font-weight: 600;
  margin-bottom: 8px;
}
.stat-value {
  display: flex; flex-wrap: wrap; align-items: baseline; white-space: nowrap; /* o valor não quebra; o selo de variação desce */
  font-family: 'JetBrains Mono', monospace;
  font-size: 20px; font-weight: 600;
  letter-spacing: -.02em; line-height: 1.1;
}
.stat-value.blue  { color: var(--ac); }
.stat-value.green { color: var(--gn); }
.stat-value.red   { color: var(--rd); }
.stat-value.muted { color: var(--mt2); }

/* ── CARDS ───────────────────────────────────────────── */
.cards-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 14px;
}
.card {
  background: var(--sf);
  border: 1px solid var(--bd);
  border-radius: 14px; padding: 18px;
  display: flex; flex-direction: column; gap: 16px;
}
.card:hover { border-color: var(--bd2); }
.card-header {
  display: flex; align-items: center;
  justify-content: space-between; gap: 10px;
}
.card-name {
  font-size: 14px; font-weight: 600;
  letter-spacing: -.01em; line-height: 1.3;
}
.card-acct {
  font-size: 11.5px; color: var(--mt);
  font-family: 'JetBrains Mono', monospace;
  margin-top: 2px;
}
.status-badge {
  display: inline-flex; align-items: center; gap: 5px;
  padding: 3px 9px; border-radius: 20px;
  font-size: 11px; font-weight: 600; flex: none;
}
.status-badge.active  { background: color-mix(in srgb, var(--gn) 14%, transparent); color: var(--gn); }
.status-badge.paused  { background: color-mix(in srgb, var(--mt2) 14%, transparent); color: var(--mt2); }
.status-badge.inactive{ background: color-mix(in srgb, var(--mt) 12%, transparent); color: var(--mt); }
.status-dot {
  width: 5px; height: 5px; border-radius: 50%;
  background: currentColor;
}

.card-metrics {
  display: grid; grid-template-columns: 1fr 1fr; gap: 14px 20px;
}
.metric-label {
  font-size: 11px; text-transform: uppercase;
  letter-spacing: .07em; color: var(--mt); font-weight: 600;
  margin-bottom: 5px;
}
.metric-value {
  font-family: 'JetBrains Mono', monospace;
  font-size: 15px; font-weight: 600;
  letter-spacing: -.01em;
}
.metric-value.blue  { color: var(--ac); }
.metric-value.green { color: var(--gn); }
.metric-value.red   { color: var(--rd); }

.card-footer {
  display: flex; align-items: center;
  justify-content: space-between;
  font-size: 12px; color: var(--mt);
  padding-top: 10px; border-top: 1px solid var(--bd);
}
.sync-dot {
  width: 5px; height: 5px; border-radius: 50%;
  background: var(--gn); display: inline-block; margin-right: 4px;
}

/* ── BUTTONS ─────────────────────────────────────────── */
.btn {
  display: inline-flex; align-items: center; gap: 7px;
  padding: 8px 15px; border-radius: 9px; border: none;
  font-size: 12.5px; font-weight: 600; font-family: 'Inter', inherit;
  cursor: pointer; transition: opacity .15s, transform .1s;
  text-decoration: none; white-space: nowrap;
}
.btn:active { transform: scale(.98); }
.btn-primary { background: var(--ac); color: #fff; }
.btn-primary:hover { opacity: .88; }
.btn-o {
  background: none; border: 1px solid var(--bd);
  color: var(--mt2);
}
.btn-o:hover { background: var(--s2); color: var(--tx); border-color: var(--bd2); }
.btn-sm { padding: 6px 12px; font-size: 12px; border-radius: 8px; }
.btn-danger { background: color-mix(in srgb, var(--rd) 12%, transparent); color: var(--rd); border: 1px solid color-mix(in srgb, var(--rd) 28%, transparent); }

/* ── SECTIONS / PANELS ───────────────────────────────── */
.section-title {
  font-size: 11.5px; text-transform: uppercase;
  letter-spacing: .07em; color: var(--mt); font-weight: 600;
  margin-bottom: 14px;
}
.panel {
  background: var(--sf); border: 1px solid var(--bd);
  border-radius: 14px; padding: 20px 22px; margin-bottom: 18px;
}

/* ── TABS ────────────────────────────────────────────── */
.tabs-row {
  display: flex; gap: 2px;
  border-bottom: 1px solid var(--bd);
  margin-bottom: 24px; overflow-x: auto;
}
.tab-btn {
  padding: 9px 15px 10px; font-size: 13px; font-weight: 500;
  color: var(--mt2); background: none; border: none;
  border-bottom: 2px solid transparent; margin-bottom: -1px;
  cursor: pointer; font-family: inherit; white-space: nowrap;
  transition: color .15s;
}
.tab-btn:hover { color: var(--tx); }
.tab-btn.active {
  color: var(--ac);
  border-bottom-color: var(--ac);
  font-weight: 600;
}

/* ── TABLE ───────────────────────────────────────────── */
table { width: 100%; border-collapse: collapse; font-size: 13px; }
thead th {
  padding: 9px 13px; text-align: left;
  font-size: 11px; text-transform: uppercase; letter-spacing: .06em;
  color: var(--mt); font-weight: 600;
  border-bottom: 1px solid var(--bd);
}
tbody td {
  padding: 11px 13px;
  border-bottom: 1px solid var(--bd);
  vertical-align: middle;
}
tbody tr:last-child td { border-bottom: none; }
tbody tr:hover { background: var(--s2); }

/* ── FORMS ───────────────────────────────────────────── */
input[type="text"], input[type="date"], input[type="number"], input[type="month"], input[type="time"],
input[type="search"], input[type="url"], input[type="tel"],
input[type="password"], input[type="email"], select, textarea {
  background: var(--s2); color: var(--tx);
  border: 1px solid var(--bd); border-radius: 8px;
  padding: 8px 12px; font-size: 13px; font-family: inherit;
  outline: none; transition: border-color .15s;
}
input:focus, select:focus, textarea:focus {
  border-color: var(--ac); box-shadow: 0 0 0 3px color-mix(in srgb, var(--ac) 20%, transparent);
}
select option { background: var(--sf); color: var(--tx); }

/* ── MODAL ───────────────────────────────────────────── */
.modal-overlay {
  position: fixed; inset: 0;
  background: rgba(0,0,0,.55); z-index: 500;
  display: flex; align-items: center; justify-content: center;
  backdrop-filter: blur(4px);
}
.modal-box {
  background: var(--sf); border: 1px solid var(--bd);
  border-radius: 16px; padding: 24px;
  width: 100%; max-width: 440px;
  margin: 0 16px; max-height: 88vh;
  overflow-y: auto;
}
.modal-title {
  font-size: 16px; font-weight: 600;
  letter-spacing: -.02em; margin-bottom: 18px;
}

/* ── PROGRESS BAR ────────────────────────────────────── */
.progress-bar {
  height: 4px; border-radius: 4px;
  background: var(--s2); overflow: hidden;
  margin-top: 8px;
}
.progress-fill {
  height: 100%; border-radius: 4px;
  background: var(--ac); transition: width .4s ease;
}

/* ── NOTIFICATION DOT ────────────────────────────────── */
.notif-dot {
  width: 7px; height: 7px; border-radius: 50%;
  background: var(--rd); display: inline-block;
}

/* ── SUPERFÍCIES v3 ──────────────────────────────────── */
.card,.panel,.stat-bar,.summary-item,.breakdown-card,.table-card,.ev-card,.ev-header,.tx-card,.exp-card,.match-card{border-radius:20px !important;box-shadow:var(--sh)}
.btn{border-radius:12px}
.btn-p,.btn-primary,.btn-filter{background:var(--ac) !important;border-color:var(--ac) !important;color:#fff !important}
.nav-item.active,.nav-item.active:hover{background:var(--s2);color:var(--tx);box-shadow:inset 3px 0 0 var(--ac);font-weight:600}
.progress-fill{background:var(--ac)}
.md-spark{display:block;width:100%;max-width:140px;height:28px}
.md-spark-box{margin-top:6px}.md-spark-box span{display:block;font-size:10.5px;color:var(--mt)}
/* escuro: fundos com texto branco usam azul mais fechado (contraste 4,5:1+); o --ac claro fica para texto e linhas */
/* o mesmo para o azul escrito direto na tag (abas, filtros e botões montados pela página) */
html.theme-dark [style*="background:var(--ac)"],html.theme-dark [style*="background: var(--ac)"]{background:var(--acf) !important}
html.theme-dark .btn-p,html.theme-dark .btn-primary,html.theme-dark .btn-filter{background:#3f68ee !important;border-color:#3f68ee !important}
button:focus-visible,a:focus-visible,[role=button]:focus-visible,summary:focus-visible{outline:3px solid var(--co);outline-offset:2px}
input:focus-visible,select:focus-visible,textarea:focus-visible{outline:2px solid var(--co);outline-offset:1px}
@media (prefers-reduced-motion: reduce){*,*::before,*::after{animation-duration:.01ms !important;animation-iteration-count:1 !important;transition-duration:.01ms !important;scroll-behavior:auto !important}}
.mob-bottom,.mob-veil{display:none}

/* ── RESPONSIVE MOBILE ───────────────────────────────── */
@media (max-width: 768px) {
  .main { margin-left: 0 !important; padding: 72px 16px 24px; }
  .main::after { content:''; display:block; height:calc(84px + env(safe-area-inset-bottom)); }
  .stat-bar { grid-template-columns: repeat(2,minmax(0,1fr)); }
  .stat-value { font-size: 17px; }
  .cards-grid { grid-template-columns: 1fr; }
  /* 16px: abaixo disso o iPhone dá zoom sozinho ao tocar no campo. Vale também contra tamanho escrito na tag. */
  input:not([type=checkbox]):not([type=radio]):not([type=range]):not([type=color]):not([type=file]), select, textarea { font-size:16px !important; min-height:44px; }
  .mob-topbar {
    position: fixed; top: 0; left: 0; right: 0; height: 56px;
    background: var(--bg); border-bottom: 1px solid var(--bd);
    z-index: 99; display: flex; align-items: center;
    padding: 0 16px; gap: 12px;
  }
  .mob-topbar-logo { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 15px; }
  /* barra inferior */
  .mob-bottom { display:grid; grid-auto-flow:column; grid-auto-columns:1fr; position:fixed; left:0; right:0; bottom:0; z-index:120;
    background:var(--sf); border-top:1px solid var(--bd); padding:6px 6px calc(6px + env(safe-area-inset-bottom)); }
  .mob-bottom a,.mob-bottom button { display:flex; flex-direction:column; align-items:center; gap:3px; min-height:50px; justify-content:center;
    font:600 11px/1.2 'Inter',system-ui,sans-serif; color:var(--mt2); text-decoration:none; background:none; border:0; cursor:pointer; }
  .mob-bottom svg { width:22px; height:22px; }
  .mob-bottom .on { color:var(--ac); }
  html.theme-dark .mob-bottom .on { color:#8aa6ff; }
  .mob-bottom .on svg { background:var(--s2); border-radius:99px; width:48px; height:26px; padding:3px 13px; }
  /* menu completo vira folha "Mais" */
  .mob-veil.open { display:block; position:fixed; inset:0; background:rgba(8,20,19,.5); z-index:129; }
  .sidebar { top:auto; right:0; width:auto; max-height:86vh; z-index:130; border:0; border-radius:24px 24px 0 0; background:var(--bg);
    display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; align-content:start; overflow-y:auto;
    padding:18px 16px calc(24px + env(safe-area-inset-bottom)); transform:translateY(105%); visibility:hidden; transition:transform .25s, visibility .25s; }
  .sidebar.open { transform:translateY(0); visibility:visible; }
  .sidebar-logo { display:none !important; }
  .nav-section { grid-column:1/-1; padding:6px 2px 0; }
  .sidebar > .nav-item { flex-direction:column; justify-content:center; gap:8px; text-align:center; min-height:82px; margin:0;
    background:var(--sf); box-shadow:var(--sh); border-radius:16px; font-size:12px; padding:12px 6px; line-height:1.25; }
  .sidebar > .nav-item.active { background:var(--s2); color:var(--tx); box-shadow:inset 0 0 0 2px var(--ac); }
  .sidebar > .nav-item span { flex:none !important; }
  .sidebar > .nav-item svg { width:24px; height:24px; }
  .sidebar-footer { grid-column:1/-1; margin-top:6px; padding-top:12px; }
  .sidebar-footer .nav-item { min-height:48px; justify-content:center; }
}
@media (min-width: 769px) { .mob-topbar { display: none; } }

/* ── TELAS DIVERSAS (camada global) ──────────────────── */
.main .grid2,.main .form-row,.main .form-grid{min-width:0}
.main img,.main canvas,.main video{max-width:100%}
@media (max-width: 768px) {
  .main{max-width:100vw;overflow-x:hidden}
  .main .form-row,.main .form-grid,.main .grid2,.main .grid-2,.main .two-col{grid-template-columns:minmax(0,1fr) !important}
  .main input:not([type=checkbox]):not([type=radio]):not([type=color]):not([type=file]),.main select,.main textarea{max-width:100%}
  .main .btn,.main button.btn-sm{min-height:42px}
  .main pre{white-space:pre-wrap;word-break:break-word}
  .main input[type=file]{max-width:100%}
  /* tabelas viram cartões */
  .main table.md-cards{display:block;min-width:0 !important;width:100%}
  .main table.md-cards thead{display:none}
  .main table.md-cards tbody,.main table.md-cards tfoot{display:block}
  .main table.md-cards tr{display:block;background:var(--sf);border:1px solid var(--bd);border-radius:16px;box-shadow:var(--sh);padding:8px 14px;margin-bottom:10px}
  .main table.md-cards tr[style*="display:none"],.main table.md-cards tr[style*="display: none"]{display:none}
  .main table.md-cards td{display:flex;justify-content:space-between;align-items:center;gap:14px;padding:7px 0 !important;border:0 !important;border-bottom:1px solid var(--bd) !important;text-align:right !important;min-width:0 !important;max-width:none !important;white-space:normal !important;overflow-wrap:anywhere;width:auto !important}
  .main table.md-cards td:last-child{border-bottom:0 !important}
  .main table.md-cards td[data-th]::before{content:attr(data-th);flex:0 0 38%;text-align:left;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:var(--mt2)}
  .main table.md-cards td > .md-v{min-width:0;flex:1}
  .main table.md-cards td.md-full{display:block;text-align:left !important}
  .main .md-wrap{overflow:visible !important;background:none !important;border:0 !important;box-shadow:none !important;padding-left:0 !important;padding-right:0 !important}
}

/* ── LEGACY COMPAT ───────────────────────────────────── */
/* Mantém variáveis antigas para componentes não migrados */
html.theme-dark  { --accent2:#8aa6ff }
html.theme-light { --accent2:#2449c4 }
.theme-dark  { color-scheme: dark; }
.theme-light { color-scheme: light; }
</style>
<meta name="csrf-token" content="<?= class_exists('Auth') ? htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8') : '' ?>">
<script>
// ── CSRF (automático) ─────────────────────────────────────────
// Injeta o token em todo fetch() POST/PUT/DELETE same-origin e em todo <form method="post">.
(function(){
  var meta = document.querySelector('meta[name="csrf-token"]');
  var token = meta ? meta.getAttribute('content') : '';
  window.MD_CSRF = token;
  if (!token) return;

  function sameOrigin(url){
    try { var u = new URL(url, location.href); return u.origin === location.origin; } catch(e){ return true; }
  }
  var _fetch = window.fetch;
  window.fetch = function(input, init){
    init = init || {};
    var method = (init.method || (input && input.method) || 'GET').toUpperCase();
    var url = (typeof input === 'string') ? input : (input && input.url) || '';
    if (method !== 'GET' && method !== 'HEAD' && sameOrigin(url)) {
      var h = init.headers;
      if (h instanceof Headers) { if (!h.has('X-CSRF-Token')) h.set('X-CSRF-Token', token); }
      else { h = Object.assign({}, h || {}); if (!h['X-CSRF-Token']) h['X-CSRF-Token'] = token; init.headers = h; }
    }
    return _fetch.call(this, input, init);
  };
  var _open = XMLHttpRequest.prototype.open, _send = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function(m,u){ this._mdMethod=(m||'GET').toUpperCase(); this._mdUrl=u; return _open.apply(this, arguments); };
  XMLHttpRequest.prototype.send = function(){
    if (this._mdMethod !== 'GET' && this._mdMethod !== 'HEAD' && sameOrigin(this._mdUrl)) {
      try { this.setRequestHeader('X-CSRF-Token', token); } catch(e){}
    }
    return _send.apply(this, arguments);
  };
  function inject(form){
    if (!form || (form.getAttribute('method')||'get').toLowerCase() !== 'post') return;
    if (form.querySelector('input[name="_csrf"]')) return;
    var i = document.createElement('input'); i.type='hidden'; i.name='_csrf'; i.value=token; form.appendChild(i);
  }
  document.addEventListener('submit', function(e){ inject(e.target); }, true);
  document.addEventListener('DOMContentLoaded', function(){
    document.querySelectorAll('form[method="post" i]').forEach(inject);
  });
})();

(function(){
  var saved = localStorage.getItem('md_theme') || 'light';
  if(saved === 'light' || saved === 'dark'){
    var html = document.documentElement;
    html.className = html.className.replace(/theme-\w+/g,'').trim() + ' theme-' + saved;
  }
})();

var _mdApiBase = <?= json_encode($sidebarBase) ?>;

function mdToggleTheme(){
  var html    = document.documentElement;
  var current = html.classList.contains('theme-light') ? 'light' : 'dark';
  var next    = current === 'dark' ? 'light' : 'dark';
  html.classList.remove('theme-' + current);
  html.classList.add('theme-' + next);
  localStorage.setItem('md_theme', next);
  document.querySelectorAll('.theme-toggle-btn').forEach(function(btn){
    btn.querySelector('.toggle-label').textContent = next === 'dark' ? 'Modo Claro' : 'Modo Escuro';
    btn.querySelector('.toggle-icon').innerHTML    = next === 'dark' ? '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>' : '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>';
  });
  fetch(_mdApiBase + 'api/set_theme.php', {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({theme: next})
  }).catch(function(){});
}

// ── PUSH NOTIFICATIONS ───────────────────────────────────────
(function() {
    var VAPID_PUBLIC = 'BOD8saPXZbuLU_Tf1HvD-eNQekZBjmjcyuBeOhyd5Khld_THUGpP4adEgl_RD9q3YPr-oEDPezxS3buQk7Mippo';
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;

    function urlB64ToUint8(b) {
        var pad = '='.repeat((4 - b.length % 4) % 4);
        var raw = window.atob((b + pad).replace(/-/g,'+').replace(/_/g,'/'));
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
        return out;
    }
    function keyToBase64(key) {
        return btoa(String.fromCharCode.apply(null, new Uint8Array(key)));
    }

    async function saveSub(sub) {
        var k = sub.getKey('p256dh'), a = sub.getKey('auth');
        var r = await fetch(_mdApiBase + 'api/push_subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'include',
            body: JSON.stringify({
                action: 'subscribe',
                endpoint: sub.endpoint,
                keys: { p256dh: keyToBase64(k), auth: keyToBase64(a) }
            })
        });
        var d = await r.json().catch(function(){ return {}; });
        // Sessão expirou no iOS — esconde botão de push (não temos como subscrever sem sessão)
        if (d.error === 'not_logged_in') return false;
        return d.success;
    }

    async function registerPush() {
        try {
            var reg = await navigator.serviceWorker.register('/sw.js');
            await navigator.serviceWorker.ready;
            var existing = await reg.pushManager.getSubscription();

            if (existing) {
                // Verifica se ainda está válida no banco (iOS pode ter invalidado silenciosamente)
                var check = await fetch(_mdApiBase + 'api/push_subscribe.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    credentials: 'include',
                    body: JSON.stringify({ action: 'check', endpoint: existing.endpoint })
                });
                var cd = await check.json().catch(function(){ return {}; });

                if (cd.valid) {
                    // Tudo ok — esconde botão de ativar
                    var btn = document.getElementById('btnEnablePush');
                    if (btn) btn.style.display = 'none';
                    return;
                }
                // Banco não tem mais — re-envia a subscription existente
                await saveSub(existing);
                return;
            }

            // Sem subscription local — não pede permissão automaticamente
            // (o usuário clica em "Ativar notificações" na sidebar)
            // Mas se já tem permissão concedida, re-subscreve silenciosamente
            if (Notification.permission === 'granted') {
                var sub = await reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlB64ToUint8(VAPID_PUBLIC)
                });
                await saveSub(sub);
            }

        } catch(e) {}
    }

    // Roda na carga da página
    if (document.readyState === 'complete') registerPush();
    else window.addEventListener('load', registerPush);

    // Expõe globalmente para o botão "Ativar notificações" da sidebar
    window._mdRegisterPush = async function() {
        try {
            var reg  = await navigator.serviceWorker.register('/sw.js');
            await navigator.serviceWorker.ready;
            var perm = await Notification.requestPermission();
            if (perm !== 'granted') return false;
            var existing = await reg.pushManager.getSubscription();
            if (existing) await existing.unsubscribe();
            var sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlB64ToUint8(VAPID_PUBLIC)
            });
            return await saveSub(sub);
        } catch(e) { return false; }
    };
})();

// ── NOTIFICATION BADGE POLLING ────────────────────────────────
function mdUpdateNotifBadge() {
    fetch(_mdApiBase + 'api/events.php', {
        method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'get_notifications'})
    }).then(function(r){return r.json();}).then(function(d){
        var count = parseInt(d.unread || 0);
        // sino do computador e sino do topo no celular
        ['notif-badge', 'notif-badge-mobile'].forEach(function(id){
            var badge = document.getElementById(id);
            if (!badge) return;
            badge.textContent = count > 99 ? '99+' : count;
            badge.style.display = count > 0 ? 'flex' : 'none';
        });
    }).catch(function(){});
}
// Polling a cada 60s (só se elemento existir)
document.addEventListener('DOMContentLoaded', function(){
    mdUpdateNotifBadge();
    setInterval(mdUpdateNotifBadge, 60000);
});

</script>
<script>
// ── TABELAS EM CARTÕES (celular) ─────────────────────────────
// Copia o cabeçalho para cada célula; o CSS empilha abaixo de 768px.
// Para excluir uma tabela: class="no-cards".
(function(){
  function prep(tb){
    if (tb.classList.contains('no-cards') || tb.closest('.txu-lista,.table-card.txu-lista,.no-cards')) return;
    if (!tb.tHead || tb.tHead.rows.length !== 1) return;
    var hs = Array.prototype.map.call(tb.tHead.rows[0].cells, function(c){ return c.textContent.trim(); });
    if (hs.length < 3) return;
    tb.classList.add('md-cards');
    var w = tb.parentElement;
    if (w && /table-wrap|table-card|tbl-wrap|table-responsive/.test(w.className)) { w.classList.add('md-wrap');
      if (w.parentElement && /table-card/.test(w.parentElement.className)) w.parentElement.classList.add('md-wrap'); }
    Array.prototype.forEach.call(tb.tBodies, function(b){
      Array.prototype.forEach.call(b.rows, function(r){
        Array.prototype.forEach.call(r.cells, function(c, i){
          if (c.dataset.md) return; c.dataset.md = 1;
          if (c.colSpan > 1) { c.classList.add('md-full'); return; }
          // agrupa o conteúdo num único bloco para o rótulo ficar à esquerda
          var v = document.createElement('div'); v.className = 'md-v';
          while (c.firstChild) v.appendChild(c.firstChild);
          c.appendChild(v);
          if (hs[i]) c.setAttribute('data-th', hs[i]); else c.classList.add('md-full');
        });
      });
    });
  }
  function run(){
    if (!window.matchMedia('(max-width:768px)').matches) return;
    document.querySelectorAll('.main table').forEach(prep);
  }
  document.addEventListener('keydown', function(e){
    if (e.key !== 'Escape') return;
    var j = document.querySelectorAll('.modal-bg.open,.modal-overlay.open'), b = j.length && j[j.length - 1].querySelector('[onclick^="closeModal("]');
    if (b) b.click();
  });
  document.addEventListener('DOMContentLoaded', function(){
    run();
    var m = document.querySelector('.main'); if (!m) return;
    var t; new MutationObserver(function(){ clearTimeout(t); t = setTimeout(run, 60); }).observe(m, {childList:true, subtree:true});
    window.addEventListener('resize', function(){ clearTimeout(t); t = setTimeout(run, 150); });
  });
})();
</script>
<?php
}