<?php /* includes/event_nav.php — navegação da página de evento.
   Lê os botões .tab que já existem (permissões e handlers ficam como estão) e
   monta menu agrupado: coluna no computador, grade/folha no celular. */ ?>
<style>
.tabs{display:none !important}
.evn-lay{min-width:0}
.evn-grp h3{font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:var(--mt2);margin:16px 2px 8px;font-weight:700}
.evn-grp:first-child h3{margin-top:0}
.evn-btn{font:600 13px/1.25 'Inter',system-ui,sans-serif;color:var(--tx);background:none;border:0;cursor:pointer;display:flex;align-items:center;gap:10px}
.evn-btn svg{width:20px;height:20px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;flex:none}
.evn-tiles{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.evn-tiles .evn-btn{flex-direction:column;justify-content:center;text-align:center;min-height:88px;padding:12px 6px;background:var(--sf);box-shadow:var(--sh);border:1px solid var(--bd);border-radius:16px;font-size:12.5px}
.evn-tiles .evn-btn svg{width:26px;height:26px;color:var(--ac)}
html.theme-dark .evn-tiles .evn-btn svg{color:#8aa6ff}
.evn-tiles .evn-btn.on{border:2px solid var(--ac)}
.evn-side,.evn-hub{display:none}
.evn-pick{width:100%;display:flex;align-items:center;gap:12px;background:var(--sf);border:1px solid var(--bd);box-shadow:var(--sh);border-radius:16px;padding:12px 16px;margin-bottom:14px;min-height:56px;font:700 15px 'Inter',system-ui,sans-serif;color:var(--tx);cursor:pointer;text-align:left}
.evn-pick span{flex:1;min-width:0}.evn-pick small{display:block;font-weight:500;font-size:12px;color:var(--mt2)}
.evn-veil{display:none;position:fixed;inset:0;background:rgba(8,20,19,.5);z-index:600;align-items:flex-end;justify-content:center}
.evn-veil.open{display:flex}
.evn-sheet{background:var(--bg);color:var(--tx);width:100%;max-width:560px;max-height:86vh;overflow:auto;border-radius:24px 24px 0 0;padding:18px 16px calc(28px + env(safe-area-inset-bottom))}
.evn-sheet header{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;font-weight:700}
.evn-x{width:44px;height:44px;border-radius:14px;border:1px solid var(--bd);background:var(--sf);color:var(--tx);cursor:pointer;font-size:16px}
@media(max-width:768px){
  .evn-lay.hub .tab-content,.evn-lay.hub .evn-pick{display:none !important}
  .evn-lay.hub .evn-hub{display:block}
}
@media(min-width:769px){.evn-veil{align-items:center}.evn-sheet{border-radius:24px}.evn-tiles{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media(min-width:1100px){
  .evn-lay{display:grid;grid-template-columns:200px minmax(0,1fr);gap:24px;align-items:start}
  .evn-side{display:block;position:sticky;top:20px}
  .evn-side .evn-btn{width:100%;padding:10px;border-radius:12px;text-align:left}
  .evn-side .evn-btn:hover{background:var(--s2)}
  .evn-side .evn-btn.on,.evn-side .evn-btn.on:hover{background:var(--acf);color:#fff}
  .evn-pick{display:none}
}
</style>
<script>
(function(){
  var bar=document.querySelector('.main .tabs'); if(!bar) return;
  var P={performance:'M4 20V10M10 20V4M16 20v-7M21 20H3',conversions:'M3 5h18l-7 8v6l-4-2v-4z',perfil:'M9 11.5a3.5 3.5 0 100-7 3.5 3.5 0 000 7zM3 20c0-3.5 2.7-6 6-6s6 2.5 6 6M16 5a3.5 3.5 0 010 6.8M18 14.5c1.8.8 3 2.6 3 5.5',
    vendas:'M3 4h2l2.4 11h10.2L20 7H6M9 20h.01M17 20h.01',simulacao:'M12 21a9 9 0 100-18 9 9 0 000 18zM12 16.5a4.5 4.5 0 100-9 4.5 4.5 0 000 9zM12 12h.01',resumo:'M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5',
    creatives:'M3 4h18v16H3zM5 18l5-5 4 4 3-3 3 3M9 9h.01',campaigns:'M3 10v4l11 5V5zM14 8h3a4 4 0 010 8h-3',tasks:'M4 4h16v16H4zM8 12.5l3 3 5-6',financial:'M3 6h18v14H3zM16 13h5M6 6l9-3 1.5 3',settings:'M4 7h10M18 7h2M4 17h4M12 17h8M16 5v4M10 15v4'};
  var G=[['Resultados',['performance','conversions','perfil']],['Vendas',['vendas','simulacao','resumo']],['Anúncios',['creatives','campaigns']],['Gestão',['tasks','financial','settings']]];
  var NOME={perfil:'Perfil e projeção',vendas:'Comparativo',simulacao:'Simular meta'};
  var orig={}, label={};
  Array.prototype.forEach.call(bar.querySelectorAll('.tab'),function(b){
    var m=/switchTab\('(\w+)'/.exec(b.getAttribute('onclick')||''); if(!m) return;
    orig[m[1]]=b; label[m[1]]=NOME[m[1]]||b.textContent.replace(/^[^A-Za-zÀ-ú]+/,'').trim();
  });
  function el(tag,cls,html){var e=document.createElement(tag);if(cls)e.className=cls;if(html)e.innerHTML=html;return e;}
  function menu(tiles){
    var w=el('div'), used={};
    var grupos=G.slice(); 
    var resto=Object.keys(orig).filter(function(k){return !G.some(function(g){return g[1].indexOf(k)>=0;});});
    if(resto.length) grupos.push(['Outros',resto]);
    grupos.forEach(function(g){
      var ks=g[1].filter(function(k){return orig[k];}); if(!ks.length) return;
      var s=el('div','evn-grp','<h3>'+g[0]+'</h3>'), c=el('div',tiles?'evn-tiles':'');
      ks.forEach(function(k){
        var b=el('button','evn-btn','<svg viewBox="0 0 24 24" aria-hidden="true"><path d="'+(P[k]||P.resumo)+'"/></svg><span></span>');
        b.type='button'; b.dataset.k=k; b.querySelector('span').textContent=label[k];
        b.addEventListener('click',function(){ veil.classList.remove('open'); var h=lay.classList.contains('hub'); orig[k].click(); if(h&&mob()) history.pushState({evn:1},''); window.scrollTo(0,0); });
        c.appendChild(b);
      });
      s.appendChild(c); w.appendChild(s);
    });
    return w;
  }
  function mob(){return window.matchMedia('(max-width:768px)').matches;}
  var lay=el('div','evn-lay'), side=el('aside','evn-side'), col=el('div'); col.style.minWidth='0';
  var veil=el('div','evn-veil'), sheet=el('div','evn-sheet','<header><span>Áreas do evento</span><button type="button" class="evn-x" aria-label="Fechar">✕</button></header>');
  var pick=el('button','evn-pick','<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/></svg><span><b></b><small>Toque para trocar de área</small></span><span style="flex:none">▾</span>');
  pick.type='button';
  var hub=el('div','evn-hub');
  bar.parentNode.insertBefore(lay,bar);
  side.appendChild(menu(false)); hub.appendChild(menu(true)); sheet.appendChild(menu(true));
  col.appendChild(pick); col.appendChild(hub);
  Array.prototype.slice.call(document.querySelectorAll('.main > .tab-content')).forEach(function(c){col.appendChild(c);});
  lay.appendChild(side); lay.appendChild(col);
  veil.appendChild(sheet); document.body.appendChild(veil);
  pick.addEventListener('click',function(){veil.classList.add('open');});
  veil.addEventListener('click',function(e){ if(e.target===veil||e.target.closest('.evn-x')) veil.classList.remove('open'); });
  function mark(k){
    pick.querySelector('b').textContent=label[k]||'';
    Array.prototype.forEach.call(document.querySelectorAll('.evn-btn'),function(b){b.classList.toggle('on',b.dataset.k===k);});
  }
  Object.keys(orig).forEach(function(k){ orig[k].addEventListener('click',function(){ lay.classList.remove('hub'); mark(k); }); });
  var ini=Object.keys(orig).filter(function(k){return orig[k].classList.contains('active');})[0]; mark(ini);
  if(!location.hash) lay.classList.add('hub');   // só tem efeito no celular
  window.addEventListener('popstate',function(){ if(mob()) lay.classList.add('hub'); });
})();
</script>
