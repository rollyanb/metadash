<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_once __DIR__ . '/config/database.php';
Auth::requireLogin();
$role    = Auth::getRole();
$isAdmin = in_array($role, ['admin','chefe']);
if (!in_array($role, ['admin','chefe','marketing','financeiro','user'])) { header('Location: index.php'); exit; }

$db       = Database::getInstance();
$accounts = $isAdmin ? $db->fetchAll("SELECT account_id, account_name FROM ad_accounts ORDER BY account_name") : [];
?>
<!DOCTYPE html>
<html lang="pt-BR" class="<?= getThemeClass() ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Eventos — MetaDash</title>
<?php echoThemeAssets(''); ?>
<style>
/* Modo privado: esconde valores para gravar story/print sem expor números */
body.privado .sensivel {
  filter: blur(7px);
  user-select: none;
  transition: filter .15s;
}
body.privado .sensivel:hover { filter: blur(3px); }
.btn-privado {
  display:flex;align-items:center;justify-content:center;
  width:36px;height:36px;border:1px solid var(--bd);border-radius:9px;
  background:none;color:var(--mt2);cursor:pointer;font-size:15px;transition:all .15s;
}
.btn-privado:hover { background:var(--s2);color:var(--tx); }
body.privado .btn-privado { background:rgba(232,114,90,.12);border-color:rgba(232,114,90,.4);color:var(--cot); }

.page-title{font-size:22px;font-weight:700;margin-bottom:4px}
.page-sub{font-size:13px;color:var(--mt2);margin-bottom:22px}
.hrow{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:20px;flex-wrap:wrap}

/* FILTROS */
.ev-tools{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:18px}
.filter-tabs{display:flex;gap:8px;flex-wrap:wrap}
.ftab{padding:9px 16px;min-height:40px;border-radius:99px;border:1px solid var(--bd);background:var(--sf);color:var(--tx);font-family:'Inter',sans-serif;font-size:13px;font-weight:600;cursor:pointer}
.ftab.active{background:var(--acf);border-color:var(--acf);color:#fff}
.ev-search{flex:1;min-width:180px;max-width:340px;margin-left:auto}
.ev-search input{width:100%;min-height:42px;border-radius:99px !important;background:var(--sf) !important;padding:8px 16px !important}

/* CARTÕES */
.events-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,340px),1fr));gap:14px;margin-bottom:24px}
.ev-card{background:var(--sf);border:1px solid var(--bd);border-radius:20px;color:inherit;text-decoration:none;display:flex;flex-direction:column;gap:14px;padding:18px;min-width:0}
.ev-card:hover{border-color:var(--ac)}
.ev-top{display:flex;gap:12px;align-items:flex-start}
.ev-id{flex:1;min-width:0}
.ev-name{font-size:15.5px;font-weight:700;line-height:1.3;overflow-wrap:anywhere}
.ev-date{font-size:12.5px;color:var(--mt2);margin-top:3px}
.ev-days{flex:none;text-align:center;border-radius:14px;background:var(--s2);padding:7px 10px;min-width:58px;line-height:1.1}
.ev-days b{display:block;font-size:18px}.ev-days span{font-size:10.5px;color:var(--mt2)}
.ev-days.perto{background:rgba(232,114,90,.16)}.ev-days.perto b{color:var(--rd)}
.ev-meta{display:flex;gap:6px;flex-wrap:wrap}
.ev-meta:empty{display:none}
.ev-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;background:var(--s2);color:var(--mt2)}
.badge-active{color:var(--gn)}
.badge-pending{background:rgba(230,169,63,.16);color:var(--yw)}
.badge-up{background:rgba(23,117,79,.12);color:var(--gn)}
.badge-down{background:rgba(232,114,90,.16);color:var(--rd)}
.ev-spent{font-size:25px;font-weight:700;letter-spacing:-.025em;font-variant-numeric:tabular-nums;line-height:1.15}
.ev-lbl{font-size:12px;color:var(--mt2)}
.ev-budget-bar{height:9px;background:var(--s2);border-radius:9px;overflow:hidden;margin:9px 0 7px}
.ev-budget-fill{height:100%;border-radius:9px}
.ev-between{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
.ev-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;border-top:1px solid var(--bd);padding-top:12px}
.ev-stats b{display:block;font-size:14.5px;font-variant-numeric:tabular-nums;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ev-lot{background:var(--s2);border-radius:14px;padding:10px 13px}
.ev-lot-label{font-size:11px;color:var(--mt2)}
.ev-lot-name{font-size:13px;font-weight:600}
.ev-foot{display:flex;align-items:center;gap:8px;margin-top:auto}
.ev-open{flex:1;font-size:13px;font-weight:700;color:var(--ac)}
html.theme-dark .ev-open{color:#8aa6ff}
.ev-act{min-width:42px;height:42px;border-radius:12px;border:1px solid var(--bd);background:var(--sf);color:var(--tx);cursor:pointer;font-size:15px}
.ev-act:hover{background:var(--s2)}

/* EMPTY */
.empty{text-align:center;padding:60px;color:var(--mt)}
.empty-icon{font-size:36px;margin-bottom:12px}

/* BOTÕES */
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:8px;font-family:'Inter',sans-serif;font-weight:600;font-size:13px;cursor:pointer;border:none;transition:all .15s;text-decoration:none}
.btn-p{background:var(--ac);color:#fff}.btn-p:hover{opacity:.85}
.btn-o{background:var(--s2);border:1px solid var(--bd);color:var(--mt2)}.btn-o:hover{border-color:var(--ac);color:var(--ac)}
.btn-d{background:rgba(240,100,90,.1);border:1px solid rgba(240,100,90,.2);color:var(--rd)}.btn-d:hover{background:rgba(240,100,90,.2)}
.btn-sm{padding:5px 10px;font-size:11px}

/* MODAL */
.modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,.75);z-index:1000;align-items:center;justify-content:center;padding:20px}
.modal-bg.open{display:flex}
.modal{background:var(--sf);border:1px solid var(--bd);border-radius:16px;padding:26px;width:100%;max-width:480px;max-height:88vh;overflow-y:auto}
.modal h2{font-size:17px;font-weight:700;margin-bottom:18px}
.form-group{margin-bottom:14px}
.form-group label{display:block;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.6px;color:var(--mt);margin-bottom:5px}
.form-group input,.form-group select,.form-group textarea{width:100%;padding:9px 12px;background:var(--s2);border:1px solid var(--bd);border-radius:8px;color:var(--tx);font-family:'Inter',sans-serif;font-size:13px;outline:none;transition:border-color .2s}
.form-group input:focus,.form-group select:focus,.form-group textarea:focus{border-color:var(--ac)}
.form-group textarea{min-height:72px;resize:vertical}
.form-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.form-group input{min-width:0}
@media(max-width:600px){.form-row{grid-template-columns:minmax(0,1fr);gap:0}}
.modal-actions{display:flex;gap:8px;margin-top:18px;justify-content:flex-end}
.user-checkboxes{display:flex;flex-direction:column;gap:5px;max-height:140px;overflow-y:auto;padding:4px 0}
.user-cb{display:flex;align-items:center;gap:8px;padding:6px 10px;background:var(--s2);border-radius:7px;cursor:pointer;font-size:13px}
.user-cb input{width:14px;height:14px;accent-color:var(--ac);cursor:pointer}
</style>
</head>
<body>
<?php $currentPage='events'; $sidebarBase=''; require __DIR__.'/includes/sidebar.php'; ?>

<main class="main">
  <div class="hrow">
    <div>
      <h1 class="page-title">Eventos</h1>
      <p class="page-sub">Planejamento e gestão de eventos <span id="activeEventsSummary" style="margin-left:6px;color:var(--ac);font-weight:600"></span></p>
    </div>
    <div style="display:flex;align-items:center;gap:9px">
      <button type="button" class="btn-privado" id="btnPrivado" onclick="togglePrivado()"
              title="Ocultar valores (para gravar story ou compartilhar tela)">👁️</button>
      <?php if ($isAdmin): ?>
      <button type="button" class="btn btn-p" onclick="openCreateModal()">+ Novo Evento</button>
      <?php endif; ?>
    </div>
  </div>

  <div class="ev-tools">
  <div class="filter-tabs">
    <button type="button" class="ftab" onclick="filterEvents('all',this)">Todos</button>
    <button type="button" class="ftab active" onclick="filterEvents('active',this)">Ativos</button>
    <button type="button" class="ftab" onclick="filterEvents('finished',this)">Encerrados</button>
  </div>
    <div class="ev-search"><input type="text" id="evBusca" placeholder="Buscar evento..." aria-label="Buscar evento" oninput="renderEvents()"></div>
  </div>

  <div id="eventsGrid" class="events-grid">
    <div class="empty"><div class="empty-icon">⏳</div><div>Carregando...</div></div>
  </div>
</main>

<!-- MODAL CRIAR EVENTO -->
<div class="modal-bg" id="modalCreate">
  <div class="modal">
    <h2>➕ Novo Evento</h2>
    <div class="form-group">
      <label>Nome do evento *</label>
      <input type="text" id="evName" placeholder="Ex: Baile Lotadão BH — Julho 2026">
    </div>
    <div class="form-group">
      <label>Descrição</label>
      <textarea id="evDesc" placeholder="Detalhes do evento..."></textarea>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label>Data do evento *</label>
        <input type="date" id="evDate">
      </div>
      <div class="form-group">
        <label>Início das campanhas</label>
        <input type="date" id="evCampStart">
      </div>
    </div>
    <div class="form-group">
      <label>Fim das campanhas</label>
      <input type="date" id="evCampEnd">
    </div>
    <div class="form-row">
      <div class="form-group">
        <label>Conta de anúncios</label>
        <select id="evAccount">
          <option value="">Sem conta vinculada</option>
          <?php foreach ($accounts as $a): ?>
          <option value="<?= htmlspecialchars($a['account_id']) ?>"><?= htmlspecialchars($a['account_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Budget total R$</label>
        <input type="number" id="evBudget" placeholder="Ex: 50000" min="0" step="100">
      </div>
    </div>
    <div class="form-group">
      <label>Usuários com acesso</label>
      <div class="user-checkboxes" id="userCheckboxes">
        <div style="color:var(--mt2);font-size:13px">Carregando...</div>
      </div>
    </div>
    <div class="modal-actions">
      <button type="button" class="btn btn-o" onclick="closeModal('modalCreate')">Cancelar</button>
      <button type="button" class="btn btn-p" id="btnCreateEvent">✅ Criar Evento</button>
    </div>
  </div>
</div>

<script>
var ALL_EVENTS = [], ALL_USERS = [];
var IS_ADMIN   = <?= $isAdmin ? 'true' : 'false' ?>;
var currentFilter = 'active';

async function api(action, body) {
  var r = await fetch('api/events.php?action='+action, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({action:action},body||{}))});
  return r.json();
}

async function loadEvents() {
  var d = await api('list_events');
  ALL_EVENTS = d.events || [];
  updateActiveEventsSummary();
  await loadAllPerformance();
  renderEvents();
  loadAllProjections();
}

function updateActiveEventsSummary() {
  var summary = document.getElementById('activeEventsSummary');
  if (!summary) return;
  var active = ALL_EVENTS.filter(function (e) { return e.status === 'active'; }).length;
  summary.textContent = '• Você tem ' + active + ' evento' + (active === 1 ? '' : 's') + ' ativo' + (active === 1 ? '' : 's') + '.';
}

async function loadAllProjections() {
  // Uma única requisição para todos os eventos (o cálculo é feito pelo cron
  // warm_projections.php). Antes era uma requisição por card, o que estourava
  // o limite de conexões simultâneas do banco e derrubava tudo com erro 500.
  var events = ALL_EVENTS.filter(function(e){ return parseFloat(e.budget) > 0 && e.status === 'active'; });
  if (!events.length) return;

  try {
    var r = await fetch('api/events.php?action=list_projections', {
      method: 'POST',
      headers: {'Content-Type':'application/json'},
      body: JSON.stringify({action:'list_projections'})
    });
    if (!r.ok) {
      var t = await r.text();
      throw new Error('HTTP ' + r.status + ' — ' + t.slice(0, 120));
    }
    var d = await r.json();
    if (!d.success) throw new Error(d.error || 'falhou');

    var mapa = (d && d.projections) ? d.projections : {};
    events.forEach(function(e) {
      try {
        var p = mapa[e.id];
        if (p) { e.projection = p; updateCardOverflowBadge(e); }
        else { e.projFalhou = 'ainda não calculada (o cron roda a cada 20 min)'; marcarProjFalha(e); }
      } catch (err) {
        e.projFalhou = 'erro ao exibir: ' + ((err && err.message) ? err.message : String(err));
        reportProjError(e.projFalhou, err && err.stack);
        marcarProjFalha(e);
      }
    });
  } catch (err) {
    var m = (err && err.message) ? err.message : String(err);
    reportProjError(m, err && err.stack);
    events.forEach(function(e) { e.projFalhou = m; marcarProjFalha(e); });
  }
}

function reportProjError(msg, stack) {
  try {
    fetch('api/events.php?action=client_error', {
      method: 'POST', headers: {'Content-Type':'application/json'},
      body: JSON.stringify({action:'client_error', where:'loadAllProjections',
        message: String(msg), stack: String(stack || ''), ua: navigator.userAgent})
    });
  } catch (x) {}
}

function marcarProjFalha(e) {
  var msg = (e.projFalhou || 'erro').toString();
  console.warn('[projeção] evento '+e.id+' ('+e.name+'):', msg);
  var card = document.querySelector('[data-event-id="'+e.id+'"]');
  var slot = card ? card.querySelector('.ev-overflow-slot') : null;
  if (!slot) return;
  slot.innerHTML = '<span style="font-size:10px;color:var(--rd);cursor:help" title="'+msg.replace(/"/g,'')+'">⚠ projeção indisponível</span>';
}

function buildOverflowBadgeHtml(p) {
  if (!p) return '';
  if (p.will_overflow) return '<span style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:6px;font-size:10px;font-weight:700;background:rgba(240,100,90,.15);color:var(--rd);white-space:nowrap">🔴 Projeção estoura <span class="sensivel">R$'+fmtN(p.overflow_by)+'</span></span>';
  return '<span style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:6px;font-size:10px;font-weight:700;background:rgba(62,207,142,.1);color:var(--gn);white-space:nowrap">🟢 Dentro da margem</span>';
}

function updateCardOverflowBadge(e) {
  var slot = document.querySelector('[data-event-id="'+e.id+'"] .ev-overflow-slot');
  if (slot) slot.innerHTML = buildOverflowBadgeHtml(e.projection);
}

function togglePrivado() {
  var on = document.body.classList.toggle('privado');
  try { localStorage.setItem('md_privado', on ? '1' : '0'); } catch (e) {}
  var b = document.getElementById('btnPrivado');
  if (b) {
    b.textContent = on ? '🙈' : '👁️';
    b.title = on ? 'Mostrar valores' : 'Ocultar valores (para gravar story ou compartilhar tela)';
  }
}

(function aplicaPrivadoSalvo() {
  try {
    if (localStorage.getItem('md_privado') === '1') {
      document.addEventListener('DOMContentLoaded', function () {
        document.body.classList.add('privado');
        var b = document.getElementById('btnPrivado');
        if (b) { b.textContent = '🙈'; b.title = 'Mostrar valores'; }
      });
    }
  } catch (e) {}
})();

async function loadAllPerformance() {
  // Uma requisição só para todos os eventos. Antes era uma por card, o que
  // esgotava as conexões do MySQL no servidor (PDOException 2002).
  try {
    var r = await fetch('api/events.php?action=list_performance', {
      method: 'POST',
      headers: {'Content-Type':'application/json'},
      body: JSON.stringify({action:'list_performance'})
    });
    if (!r.ok) {
      var t = await r.text();
      console.warn('[performance] HTTP ' + r.status + ' — ' + t.slice(0, 200));
      return;
    }
    var d = await r.json();
    if (!d.success) { console.warn('[performance]', d.error || 'falhou'); return; }

    ALL_EVENTS.forEach(function(e) {
      var p = d.performance[e.id];
      if (!p) return;
      e.perf        = p.perf;
      e.budget      = p.budget;
      e.budget_pct  = p.budget_pct;
      e.budget_left = p.budget_left;
    });
  } catch (err) {
    console.warn('[performance] erro:', err.message);
  }
}

async function loadUsers() {
  var d = await api('get_users');
  ALL_USERS = d.users || [];
  var box = document.getElementById('userCheckboxes');
  if (!ALL_USERS.length) { box.innerHTML='<div style="color:var(--mt2);font-size:13px">Nenhum usuário disponível</div>'; return; }
  var rb = {chefe:'👑',financeiro:'💰',marketing:'🎨',user:'👤'};
  box.innerHTML = ALL_USERS.map(function(u){
    return '<label class="user-cb"><input type="checkbox" value="'+u.id+'"><span>'+(rb[u.role]||'👤')+' '+esc(u.username)+'</span></label>';
  }).join('');
}

function renderEvents() {
  var grid = document.getElementById('eventsGrid');
  var campo = document.getElementById('evBusca');
  var q = campo ? campo.value.trim().toLowerCase() : '';
  var filtered = ALL_EVENTS.filter(function(e){
    if (q && String(e.name||'').toLowerCase().indexOf(q) < 0) return false;
    if (currentFilter==='active')   return e.status==='active';
    if (currentFilter==='finished') return e.status==='finished';
    return true;
  });
  if (!filtered.length) { grid.innerHTML='<div class="empty"><div class="empty-icon">📭</div><div>Nenhum evento encontrado</div></div>'; return; }

  grid.innerHTML = filtered.map(function(e){
    var fim = e.status==='finished';
    var evDate=e.date_event?new Date(e.date_event+'T00:00:00').toLocaleDateString('pt-BR'):'—';
    var dias='';
    if (e.date_event){
      var diff=Math.ceil((new Date(e.date_event+'T00:00:00')-Date.now())/86400000);
      if (fim || diff<0) dias='<div class="ev-days"><b>✓</b><span>encerrado</span></div>';
      else if (diff===0) dias='<div class="ev-days perto"><b>Hoje</b><span>é o dia</span></div>';
      else dias='<div class="ev-days'+(diff<=7?' perto':'')+'"><b>'+diff+'</b><span>'+(diff===1?'dia':'dias')+'</span></div>';
    }
    var chips = '';
    if (e.pending_tasks>0) chips+='<span class="ev-badge badge-pending">'+e.pending_tasks+' pendente'+(e.pending_tasks>1?'s':'')+'</span>';
    var moedas=(e.moedas||[]).filter(function(m){ return m && m!=='BRL'; });
    if (moedas.length) chips+='<span class="ev-badge badge-pending" title="Valores convertidos para reais">💱 '+esc(moedas.join('/'))+'</span>';
    var op=e.oportunidades||{escalar:0,pausar:0};
    if (op.escalar>0) chips+='<span class="ev-badge badge-up" title="Campanhas acima da média, dá para escalar">🚀 '+op.escalar+' para escalar</span>';
    if (op.pausar>0)  chips+='<span class="ev-badge badge-down" title="Campanhas gastando mal, vale pausar">🛑 '+op.pausar+' para pausar</span>';

    var corpo='';
    if (e.perf){
      var sp=parseFloat(e.perf.spend)||0, pu=parseInt(e.perf.purchases)||0, le=parseInt(e.perf.leads)||0, rv=parseFloat(e.perf.revenue)||0;
      var budget=parseFloat(e.budget)||0, bPct=e.budget_pct, bLeft=parseFloat(e.budget_left)||0;
      var temVerba = budget>0 && bPct!==null && bPct!==undefined;
      corpo+='<div><div class="ev-lbl">Investido</div><div class="ev-spent sensivel">R$ '+fmtN(sp)+'</div>';
      if (temVerba){
        var cor=bPct>=90?'var(--rd)':bPct>=70?'var(--yw)':'var(--ac)';
        var proj=fim?'':(e.projection?buildOverflowBadgeHtml(e.projection):'<span class="ev-lbl">⏳ projeção…</span>');
        corpo+='<div class="ev-budget-bar"><div class="ev-budget-fill" style="width:'+Math.min(100,bPct)+'%;background:'+cor+'"></div></div>'
          +'<div class="ev-between"><span class="ev-lbl sensivel">'+bPct+'% da verba · '+(bLeft<0?'excedeu R$ '+fmtN(-bLeft):'restam R$ '+fmtN(bLeft))+'</span><span class="ev-overflow-slot">'+proj+'</span></div>';
      }
      corpo+='</div>';
      var st=[];
      if (pu>0) st.push(['Vendas', pu.toLocaleString('pt-BR')]);
      if (rv>0) st.push(['Faturado','R$ '+Math.round(rv).toLocaleString('pt-BR')]);
      if (rv>0 && sp>0) st.push(['ROAS',(rv/sp).toFixed(1).replace('.',',')+'x']);
      if (le>0 && st.length<3) st.push(['Leads', le.toLocaleString('pt-BR')]);
      if (st.length) corpo+='<div class="ev-stats">'+st.map(function(x){return '<div><span class="ev-lbl">'+x[0]+'</span><b class="sensivel">'+x[1]+'</b></div>';}).join('')+'</div>';
    }
    if (e.next_lot){
      var lDate=new Date(e.next_lot.lot_date+'T00:00:00').toLocaleDateString('pt-BR');
      var lPrice=e.next_lot.price?' — <span class="sensivel">R$ '+fmtN(e.next_lot.price)+'</span>':'';
      corpo+='<div class="ev-lot"><div class="ev-lot-label">Próxima virada · '+lDate+'</div><div class="ev-lot-name">'+esc(e.next_lot.name)+lPrice+'</div></div>';
    }
    var acoes = IS_ADMIN ? '<button type="button" class="ev-act" title="Duplicar" aria-label="Duplicar evento" onclick="event.preventDefault();duplicateEvent('+Number(e.id)+',nomeEvento('+Number(e.id)+'))">📋</button>'
      +'<button type="button" class="ev-act" title="Excluir" aria-label="Excluir evento" onclick="event.preventDefault();deleteEvent('+Number(e.id)+',nomeEvento('+Number(e.id)+'))">🗑️</button>' : '';
    return '<a class="ev-card" data-event-id="'+e.id+'" href="event?id='+e.id+'">'
      +'<div class="ev-top"><div class="ev-id"><div class="ev-name">'+esc(e.name)+'</div><div class="ev-date">'+evDate+'</div></div>'+dias+'</div>'
      +(chips?'<div class="ev-meta">'+chips+'</div>':'')
      +corpo
      +'<div class="ev-foot"><span class="ev-open">Abrir evento →</span>'+acoes+'</div>'
    +'</a>';
  }).join('');
}
function nomeEvento(id){ var e=ALL_EVENTS.filter(function(x){return x.id==id;})[0]; return e?e.name:''; }

function filterEvents(f,btn){ currentFilter=f; document.querySelectorAll('.ftab').forEach(function(b){b.classList.remove('active');}); btn.classList.add('active'); renderEvents(); }

async function openCreateModal(){
  document.getElementById('evName').value='';document.getElementById('evDesc').value='';
  document.getElementById('evDate').value='';document.getElementById('evCampStart').value='';
  document.getElementById('evCampEnd').value='';
  var ea=document.getElementById('evAccount');var eb=document.getElementById('evBudget');
  if(ea)ea.value='';if(eb)eb.value='';
  await loadUsers();
  document.getElementById('modalCreate').classList.add('open');
}

async function createEvent(){
  var name=document.getElementById('evName').value.trim();
  var date=document.getElementById('evDate').value;
  if(!name||!date){alert('Nome e data do evento são obrigatórios');return;}
  var userIds=[],checked=document.querySelectorAll('#userCheckboxes input[type="checkbox"]:checked');
  for(var ci=0;ci<checked.length;ci++){var v=parseInt(checked[ci].value);if(!isNaN(v))userIds.push(v);}
  var eaEl=document.getElementById('evAccount'),ebEl=document.getElementById('evBudget');
  var acctVal=eaEl?eaEl.value:'',budgetVal=ebEl?parseFloat(ebEl.value)||0:0;
  var payload={name:name,description:document.getElementById('evDesc').value||'',date_event:date,
    date_campaign_start:document.getElementById('evCampStart').value||null,
    date_campaign_end:document.getElementById('evCampEnd').value||null,
    account_ids:acctVal?[acctVal]:[],budget:budgetVal,user_ids:userIds};
  try {
    var r=await fetch('api/events.php?action=create_event',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({action:'create_event'},payload))});
    var text=await r.text();var d=JSON.parse(text);
    if(!d||d.error){alert('Erro: '+(d?d.error:'sem resposta'));return;}
    closeModal('modalCreate');window.location.href='event.php?id='+d.id;
  } catch(e){alert('Erro de conexão: '+e.message);}
}

async function deleteEvent(id,name){
  if(!confirm('Excluir o evento "'+name+'"? Remove todas as tarefas, materiais e lotes.'))return;
  var d=await api('delete_event',{id:id});
  if(d.error){alert(d.error);return;}
  ALL_EVENTS=ALL_EVENTS.filter(function(e){return e.id!=id;});renderEvents();
}

async function duplicateEvent(id,name){
  if(!confirm('Duplicar o evento "'+name+'"?\n\nA cópia leva as mesmas datas, orçamento, contas de anúncio e acessos. Tarefas, materiais e lotes NÃO são copiados.'))return;
  var d=await api('duplicate_event',{id:id});
  if(d&&d.error){alert(d.error);return;}
  await loadEvents();
  if(d&&d.id){window.location.href='event.php?id='+d.id;}
}
function closeModal(id){document.getElementById(id).classList.remove('open');}
function fmtN(n){return parseFloat(n||0).toLocaleString('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2});}
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');}

document.addEventListener('DOMContentLoaded',function(){
  var btn=document.getElementById('btnCreateEvent');
  if(btn)btn.addEventListener('click',function(){createEvent();});
});
loadEvents();
</script>
</body>
</html>