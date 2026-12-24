<?php /* includes/tx_ui.php — camada visual da tela de Transações (celular e computador).
   Só apresentação: filtros, tabela e exportação continuam os da página. */ ?>
<style>
.filter-card,.match-card,.summary-item,.breakdown-card,.exp-card,.table-card{border-radius:20px !important;box-shadow:var(--sh)}
.filter-tag{border-radius:99px;background:var(--s2);border-color:var(--bd);color:var(--tx)}
.st-badge{border-radius:99px}.st-funded{background:rgba(23,117,79,.12);color:var(--gn)}
.btn-filter,.btn-clear{border-radius:12px;min-height:40px;display:inline-flex;align-items:center;justify-content:center}
.exp-btn{border-radius:10px;min-height:36px;background:var(--sf)}
.summary-row .summary-item:first-child{background:var(--acf);border-color:var(--acf)}
html.theme-dark .summary-row .summary-item:first-child{background:#3f68ee;border-color:#3f68ee}
.summary-row .summary-item:first-child .s-label{color:rgba(255,255,255,.97)}
.summary-row .summary-item:first-child .s-value{color:#fff !important;font-size:24px}
.s-value{font-family:'Inter',sans-serif;font-variant-numeric:tabular-nums}
.match-card-title{cursor:pointer;display:flex;justify-content:space-between;gap:10px}
.match-card-title::after{content:'▾';color:var(--mt2)}
.match-card.fechado > :not(.match-card-title){display:none !important}
.match-card.fechado .match-card-title{margin:0}.match-card.fechado .match-card-title::after{content:'▸'}
.amount{white-space:nowrap;font-family:'Inter',sans-serif;font-variant-numeric:tabular-nums}
.txu-btn{display:none}
@media(max-width:768px){
  .txu-btn{display:flex;width:100%;align-items:center;justify-content:space-between;min-height:52px;padding:12px 16px;margin-bottom:14px;
    background:var(--sf);border:1px solid var(--bd);border-radius:16px;box-shadow:var(--sh);font:700 15px 'Inter',system-ui,sans-serif;color:var(--tx);cursor:pointer}
  .txu-btn small{font-weight:500;font-size:12px;color:var(--mt2)}
  .page-sub{margin-bottom:14px}
  form.txu-form{display:none}form.txu-form.aberto{display:block}
  .filter-card,.match-card,.breakdown-card,.exp-card{padding:16px !important}
  .filters-row{display:grid !important;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;align-items:end}
  .filters-row .fg{grid-column:1/-1;min-width:0 !important}
  .filters-row .fg:has(input[type=date]){grid-column:auto}
  .fg input,.fg select{width:100%;min-width:0 !important}
  .summary-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
  .summary-item{min-width:0 !important;padding:13px 15px}
  .summary-row .summary-item:first-child{grid-column:1/-1}
  .s-value{font-size:16px}
  .bd-item{flex-wrap:wrap;padding:10px 12px}.bd-name{flex-basis:100%}.bd-val{flex:1}
  .exp-head .exp-title{flex-basis:100%}.exp-head > span:not(.exp-title){display:none}
  .exp-head .exp-btn{flex:1 1 30%;min-height:44px}
  /* tabela principal vira lista de cartões */
  .table-card.txu-lista{background:none;border:0;box-shadow:none;overflow:visible}
  .txu-lista .table-wrap{overflow:visible}
  .txu-lista table{display:block;min-width:0}.txu-lista thead{display:none}.txu-lista tbody{display:block}
  .txu-lista tbody tr{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"conta conta" "data valor" "pag status" "id id";
    gap:6px 10px;background:var(--sf);border:1px solid var(--bd);border-radius:18px;box-shadow:var(--sh);padding:15px;margin-bottom:10px;align-items:center}
  .txu-lista tbody td{display:block !important;padding:0;border:0;min-width:0}
  .txu-lista td:nth-child(1){grid-area:data;font-size:12px}
  .txu-lista td:nth-child(2){grid-area:conta;overflow-wrap:anywhere}
  .txu-lista td:nth-child(2) span[title]{white-space:normal;border-radius:12px !important}
  .txu-lista td:nth-child(3){grid-area:pag;font-size:12px}
  .txu-lista td:nth-child(4){grid-area:valor;text-align:right}
  .txu-lista td:nth-child(4) .amount{font-family:'Inter',sans-serif;font-size:17px;font-weight:700;white-space:nowrap}
  .txu-lista td:nth-child(5){grid-area:status;text-align:right}
  .txu-lista td:nth-child(6){grid-area:id;font-size:10px !important;max-width:none !important;white-space:normal !important;word-break:break-all;border-top:1px solid var(--bd);padding-top:7px}
}
</style>
<script>
(function(){
  var main=document.querySelector('.main'); if(!main) return;
  var form=main.querySelector(':scope > form');
  if(form && form.querySelector('.filter-card')){
    form.classList.add('txu-form');
    var q=new URLSearchParams(location.search), n=0;
    ['card','account','status','event','platform','search_id','search_amount'].forEach(function(k){ var v=q.get(k); if(v && v!=='0') n++; });
    var b=document.createElement('button'); b.type='button'; b.className='txu-btn'; b.setAttribute('aria-expanded','false');
    var d=function(k){var i=form.querySelector('[name='+k+']');return i&&i.value?i.value.split('-').reverse().slice(0,2).join('/'):'';};
    b.innerHTML='<span>Filtros'+(n?' ('+n+')':'')+'<br><small></small></span><span>▾</span>';
    b.querySelector('small').textContent=d('date_start')+' a '+d('date_end');
    b.addEventListener('click',function(){ var o=form.classList.toggle('aberto'); b.setAttribute('aria-expanded',o); });
    main.insertBefore(b,form);
  }
  var m=main.querySelector('.match-card');
  if(m){ m.classList.add('fechado'); var t=m.querySelector('.match-card-title'); t.setAttribute('role','button'); t.tabIndex=0;
    var f=function(){m.classList.toggle('fechado');};
    t.addEventListener('click',f); t.addEventListener('keydown',function(e){if(e.key==='Enter'||e.key===' '){e.preventDefault();f();}}); }
  Array.prototype.forEach.call(main.querySelectorAll(':scope > .table-card'),function(c){ if(c.querySelector('table')) c.classList.add('txu-lista'); });
})();
</script>
