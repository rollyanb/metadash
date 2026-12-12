<?php
// includes/funil_view.php — funil de conversão (só aparência; recebe os números prontos).
// Uso em PHP: funil_view([100, 80, null, 12, 5, 2]);  ou em JS: mdFunil(elemento, [..]);
// Recebe os seis valores (clique, página, conteúdo, carrinho, checkout, compra). null = sem dado (não é zero).
// "Viu o conteúdo" não é desenhado: na prática é a mesma etapa de "Abriu a página" (dispara na carga da página).

function funil_view(?array $valores, array $opc = []): void {
    static $n = 0; $id = 'funil' . (++$n);
    funil_view_assets();
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    echo '<div id="' . $id . '"></div><script>mdFunil(document.getElementById("' . $id . '"),'
        . json_encode(array_values($valores ?? []), $flags) . ',' . json_encode((object)$opc, $flags) . ');</script>';
}

// Chame uma vez se a página só usa mdFunil() pelo JavaScript.
function funil_view_assets(): void {
    static $feito = false; if ($feito) return; $feito = true;
?>
<style>
.fn{container-type:inline-size;background:var(--sf);border:1px solid var(--bd);border-radius:16px;box-shadow:var(--sh);padding:20px;color:var(--tx)}
.fn h3{margin:0 0 2px;font-size:15px;font-weight:700}.fn-sub{margin:0 0 16px;font-size:12px;color:var(--mt)}
.fn-corpo{position:relative;display:grid;grid-template-columns:repeat(5,1fr);grid-template-rows:auto 168px auto}
.fn-et{display:grid;grid-row:1/4;grid-template-rows:subgrid;text-align:center;border-left:1px solid var(--bd);min-width:0}.fn-et:first-of-type{border-left:0}
.fn-nome{font-size:12px;font-weight:600;padding:0 4px 10px;align-self:end}
.fn-meio{display:flex;align-items:center;justify-content:center;position:relative;z-index:2}
.fn-pill{background:var(--sf);border:1px solid var(--bd2);border-radius:99px;padding:3px 10px;font-size:12px;font-weight:700;white-space:nowrap;font-variant-numeric:tabular-nums}
.fn-pill.sem{border-style:dashed;color:var(--mt);font-weight:600}
.fn-num{padding:10px 4px 0}.fn-num b{display:block;font-size:22px;font-weight:700;font-variant-numeric:tabular-nums}.fn-num.sem b{font-size:15px;color:var(--mt);line-height:33px}
.fn-num span{display:block;font-size:11.5px;color:var(--mt);line-height:1.35}
.fn-svg{position:absolute;left:0;width:100%;pointer-events:none;z-index:1}.fn-svg path{fill:var(--ac)}.fn-svg line{stroke:var(--bd2);stroke-width:1.5;stroke-dasharray:4 4;vector-effect:non-scaling-stroke}
.fn-v{display:none}
.fn-svg path.garg{fill:var(--rd)}.fn-pill.garg{background:var(--rd);border-color:var(--rd);color:var(--sf)}
.fn-diag{margin:16px 0 0;border-left:4px solid var(--rd);border-radius:10px;background:var(--s2);padding:14px 16px;font-size:13px;line-height:1.5}.fn-diag h4{margin:0 0 6px;font-size:14px;color:var(--rd)}.fn-diag strong{display:block;margin-top:8px}.fn-diag ul{margin:2px 0 0;padding-left:18px}
.fn-pe{margin:16px 0 0;font-size:12px;color:var(--mt);line-height:1.5}.fn-pe b{color:var(--tx)}
@container (max-width:680px){
  .fn-corpo{grid-template-columns:104px 1fr;grid-template-rows:repeat(5,84px);column-gap:14px}
  .fn-et{grid-column:1/3;grid-row:auto;grid-template-columns:104px 1fr;grid-template-rows:84px;column-gap:14px;text-align:left;border-left:0;border-top:1px solid var(--bd)}
  .fn-et:first-of-type{border-top:0}
  .fn-meio{grid-column:1;grid-row:1}.fn-info{grid-column:2;grid-row:1;align-self:center}
  .fn-nome{padding:0}.fn-num{padding:0;display:flex;align-items:baseline;gap:8px;flex-wrap:wrap}.fn-num b{font-size:20px}.fn-num.sem b{line-height:1.6}
  .fn-svg.fn-h{display:none}.fn-svg.fn-v{display:block;width:104px;height:420px;top:0}
}
@container (min-width:681px){.fn-info{display:contents}.fn-nome{grid-row:1}.fn-meio{grid-row:2}.fn-num{grid-row:3}}
</style>
<script>
// Espessura 0..92 de cada etapa. Parte da primeira conhecida e nunca cresce; o número escrito continua o real.
window.mdFunilAlturas = function (v) {
  var base = null, teto = 92;
  return v.map(function (x) {
    if (x === null) return null;
    if (base === null) base = x;
    teto = Math.min(teto, (x > 0 && base > 0) ? Math.max(2.5, x / base * 92) : 0);
    return teto;
  });
};
window.mdFunil = function (el, valores, opc) {
  opc = opc || {};
  var E = [['Clique no link','cliques no anúncio'],['Abriu a página','carregamentos da página'],['Carrinho','adições ao carrinho'],['Início do checkout','inícios de pagamento'],['Compra','compras registradas']];
  var v = [0,1,3,4,5].map(function (i) { var x = valores && valores[i]; return (x === null || x === undefined || x === '') ? null : Number(x); });
  var int = function (x) { return x.toLocaleString('pt-BR'); };
  var pct = function (a, b) { return (a / b * 100).toLocaleString('pt-BR', {maximumFractionDigits: 1}) + '%'; };
  var conhecidos = v.filter(function (x) { return x !== null; });
  var max = Math.max.apply(null, conhecidos.concat([0]));
  var h = window.mdFunilAlturas(v);
  // gargalo: {etapa: índice 1..4 das cinco, etapas?: [quando são duas], titulo?, blocos: [[título, [frases]]]}; quem escolhe a etapa é o PHP.
  var G = opc.gargalo || null, g = G && v[G.etapa] !== null && v[G.etapa - 1] > 0 ? G.etapa : -1;
  var gs = g > 0 ? (G.etapas || [g]) : [];
  function faixa(vert) {
    var P = function (a, c) { return vert ? (50 + c) + ' ' + a : a + ' ' + (50 + c); }, s = '';
    for (var i = 0; i < 5; i++) {
      if (h[i] === null) { s += '<line ' + (vert ? 'x1="50" x2="50" y1="' + (i*100+8) + '" y2="' + (i*100+92) + '"' : 'y1="50" y2="50" x1="' + (i*100+8) + '" x2="' + (i*100+92) + '"') + '/>'; continue; }
      if (!max) continue;
      var a = i*100, m = a+50, b = a+100, t = h[i]/2;
      var ant = i > 0 && h[i-1] !== null ? (h[i-1] + h[i]) / 4 : t, prox = i < 4 && h[i+1] !== null ? (h[i+1] + h[i]) / 4 : t;
      s += '<path' + (gs.indexOf(i) >= 0 ? ' class="garg"' : '') + ' d="M' + P(a,-ant) + 'C' + P(a+22,-ant) + ' ' + P(m-25,-t) + ' ' + P(m,-t) + 'C' + P(m+25,-t) + ' ' + P(b-22,-prox) + ' ' + P(b,-prox)
         + 'L' + P(b,prox) + 'C' + P(b-22,prox) + ' ' + P(m+25,t) + ' ' + P(m,t) + 'C' + P(m-25,t) + ' ' + P(a+22,ant) + ' ' + P(a,ant) + 'Z"/>';
    }
    if (conhecidos.length === 5 && !max) s = '<line ' + (vert ? 'x1="50" x2="50" y1="8" y2="492"' : 'y1="50" y2="50" x1="8" x2="492"') + '/>';
    return '<svg class="fn-svg ' + (vert ? 'fn-v' : 'fn-h') + '" viewBox="' + (vert ? '0 0 100 500' : '0 0 500 100') + '" preserveAspectRatio="none" aria-hidden="true">' + s + '</svg>';
  }
  var cols = E.map(function (e, i) {
    var x = v[i], ant = i ? v[i-1] : null, pill = '', frase = e[1];
    if (x === null) { pill = '<span class="fn-pill sem">sem dado</span>'; frase = 'ainda não coletado'; }
    else if (i && ant !== null && ant > 0) { pill = '<span class="fn-pill' + (gs.indexOf(i) >= 0 ? ' garg' : '') + '">' + pct(x, ant) + '</span>'; }
    else if (!i && x > 0) { pill = '<span class="fn-pill">início</span>'; }
    else { pill = '<span class="fn-pill sem">—</span>'; }
    return '<div class="fn-et" role="listitem"><div class="fn-meio">' + pill + '</div><div class="fn-info"><div class="fn-nome">' + e[0] + '</div><div class="fn-num' + (x === null ? ' sem' : '') + '"><b>' + (x === null ? 'sem dado' : int(x)) + '</b><span>' + frase + '</span></div></div></div>';
  }).join('');
  var pe;
  if (!conhecidos.length) pe = 'Ainda não há coleta para este período.';
  else if (conhecidos.length === 5 && !max) pe = 'Nenhum evento neste período.';
  else {
    pe = (v[0] > 0 && v[4] !== null) ? 'Do clique à compra: <b>' + pct(v[4], v[0]) + '</b>. ' : '';
    pe += 'A porcentagem compara com a etapa anterior. São contagens de eventos, não de pessoas, por isso pode passar de 100%.';
  }
  el.className = 'fn';
  el.innerHTML = '<h3></h3><p class="fn-sub"></p><div class="fn-corpo" role="list">' + faixa(false) + faixa(true) + cols + '</div><p class="fn-pe">' + pe + '</p>';
  el.querySelector('h3').textContent = opc.titulo || 'Funil de vendas';
  el.querySelector('.fn-sub').textContent = opc.periodo || '';
  if (g > 0) {
    var no = function (tag, txt, pai) { var n = document.createElement(tag); if (txt) n.textContent = txt; pai.appendChild(n); return n; };
    var d = document.createElement('div'); d.className = 'fn-diag';
    no('h4', G.titulo || ('Onde a contagem mais cai: ' + E[g - 1][0] + ' → ' + E[g][0]), d);
    (G.blocos || []).forEach(function (b) { no('strong', b[0], d); var ul = no('ul', '', d); b[1].forEach(function (f) { no('li', f, ul); }); });
    el.insertBefore(d, el.querySelector('.fn-pe'));
  }
  // alinha a faixa horizontal com a linha do meio
  var m = el.querySelector('.fn-meio'), svg = el.querySelector('.fn-h'); svg.style.top = m.offsetTop + 'px'; svg.style.height = m.offsetHeight + 'px';
};
</script>
<?php }
