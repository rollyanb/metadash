<?php
// includes/pwa.php — painel instalável (PWA). Entra pelo echoThemeAssets(), ou seja, só no
// login e nas páginas do painel. O link público do cliente NÃO usa este arquivo.
// O sw.js não guarda nada em cache; aqui não se grava dado no aparelho.

function pwaHead(): void { ?>
<link rel="manifest" href="/manifest.json">
<meta name="theme-color" content="#f7f8fa">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="MetaDash">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/icon-180.png">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32.png">
<style>
/* Área segura no modo app (entalhe e paisagem) */
@media (max-width: 768px) and (display-mode: standalone) {
  html .mob-topbar { padding-top: env(safe-area-inset-top); height: calc(56px + env(safe-area-inset-top)); }
  html body .main { padding-top: calc(70px + env(safe-area-inset-top)); padding-left: max(16px, env(safe-area-inset-left)); padding-right: max(16px, env(safe-area-inset-right)); }
}
.md-instalar { position: fixed; left: 12px; right: 12px; bottom: calc(84px + env(safe-area-inset-bottom)); z-index: 95; max-width: 440px; margin: 0 auto;
  background: var(--sf); color: var(--tx); border: 1px solid var(--bd2); border-radius: 14px; padding: 14px 16px; box-shadow: 0 10px 30px rgba(15,23,42,.18); font-size: 13px; }
.md-instalar b { display: block; font-size: 14px; margin-bottom: 6px; }
.md-instalar p { margin: 0 0 4px; }
.md-instalar div { display: flex; gap: 8px; justify-content: flex-end; margin-top: 8px; }
.md-instalar button { min-height: 44px; padding: 0 16px; border-radius: 10px; border: 1px solid var(--bd2); background: transparent; color: var(--tx); font: inherit; cursor: pointer; }
.md-instalar button.ok { background: var(--acf, var(--ac)); border-color: var(--acf, var(--ac)); color: #fff; font-weight: 600; }
/* App instalado no iPhone: camada por cima do painel, com "Voltar" e "Enviar" no alto. Ver mdAbrir() */
.md-camada { position: fixed; inset: 0; z-index: 10000; display: flex; flex-direction: column; background: var(--sf); color: var(--tx);
  padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left); outline: none; text-wrap: balance; }
.md-camada .barra { display: flex; align-items: center; }
.md-camada .recado { flex: 1; min-width: 0; font-size: 14px; line-height: 1.25; text-align: center; }
.md-camada .volta, .md-camada .envia { min-height: 48px; padding: 0 20px 0 16px; border: 0; background: none; color: var(--accent2); font: inherit; font-size: 17px; font-weight: 600; cursor: pointer; }
.md-camada .envia { padding: 0 16px 0 20px; }
.md-camada .corpo { position: relative; flex: 1; min-height: 0; border-top: 1px solid var(--bd); }
.md-camada iframe, .md-camada embed { display: block; width: 100%; height: 100%; border: 0; background: #fff; }
.md-camada embed { transition: none; }   /* com "Reduzir movimento", o tema põe transição em tudo, e o zoom rolaria com o tamanho antigo */
.md-camada .aviso { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 16px; padding: 24px; background: var(--sf); font-size: 17px; text-align: center; }
.md-camada [hidden] { display: none; }
.md-camada .aviso img { max-width: 100%; min-height: 0; object-fit: contain; }
.md-camada .aviso .btn { min-height: 48px; padding: 0 24px; font-size: 16px; }
</style>
<script>
// Cor da barra do aparelho segue o tema escolhido no app
(function () {
  var pintar = function () {
    var m = document.querySelector('meta[name="theme-color"]');
    if (m) m.content = document.documentElement.classList.contains('theme-dark') ? '#0d1514' : '#f7f8fa';
  };
  new MutationObserver(pintar).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
  pintar();
})();

// "Como instalar": só no celular/tablet, fora do modo app e nas páginas do painel (com menu)
(function () {
  var convite = null;
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); convite = e; var b = document.getElementById('mdInstalarBtn'); if (b) b.hidden = false; });
  document.addEventListener('DOMContentLoaded', function () {
    var ua = navigator.userAgent;
    var ios = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
    var android = /Android/.test(ua);
    var app = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone;
    var fechado = false;
    try { fechado = localStorage.getItem('md_instalar') === 'nao'; } catch (e) {}
    if (app || fechado || !(ios || android) || !document.querySelector('.sidebar')) return;
    var c = document.createElement('div');
    c.className = 'md-instalar';
    c.innerHTML = '<b>Instale o MetaDash no seu celular</b>' + (ios
      ? '<p>1. Toque em <strong>Compartilhar</strong> (quadrado com seta para cima).</p><p>2. Escolha <strong>Adicionar à Tela de Início</strong>.</p><p>3. Toque em <strong>Adicionar</strong>.</p><p>No iPhone, as notificações só funcionam com o app instalado.</p>'
      : '<p>Se o botão não aparecer: menu <strong>⋮</strong> → <strong>Instalar app</strong>.</p>')
      + '<div><button type="button">Agora não</button>' + (ios ? '' : '<button type="button" class="ok" id="mdInstalarBtn" hidden>Instalar app</button>') + '</div>';
    document.body.appendChild(c);
    c.querySelector('button').onclick = function () { try { localStorage.setItem('md_instalar', 'nao'); } catch (e) {} c.remove(); };
    var b = c.querySelector('#mdInstalarBtn');
    if (b) { b.hidden = !convite; b.onclick = function () { if (!convite) return; convite.prompt(); convite = null; c.remove(); }; }
  });
})();

// Sair: cancela as notificações deste aparelho antes de encerrar a sessão,
// para ele não continuar recebendo dados depois do logout.
document.addEventListener('click', function (e) {
  var a = e.target.closest && e.target.closest('a[href$="logout"], a[href$="logout.php"]');
  if (!a || !('serviceWorker' in navigator)) return;
  e.preventDefault();
  var foi = false, sair = function () { if (!foi) { foi = true; location.href = a.href; } };
  setTimeout(sair, 3000);   // nunca prende o usuário
  (async function () {
    try {
      sessionStorage.removeItem('pushActivated');
      var reg = await navigator.serviceWorker.getRegistration('/');
      var sub = reg && reg.pushManager && await reg.pushManager.getSubscription();
      if (sub) {
        // keepalive: o pedido chega ao servidor mesmo se a página já tiver saído (rede lenta).
        // O aparelho cancela a inscrição sempre, sem depender da resposta: se o servidor não apagar
        // a linha dele, ela cai no 404/410 do próximo envio; no login a inscrição é regravada.
        var pedido = fetch('/api/push_subscribe.php', { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'unsubscribe', endpoint: sub.endpoint }) }).catch(function () {});
        await sub.unsubscribe();
        await pedido;
      }
    } catch (err) {}
    sair();
  })();
});
</script>
<script>
// App instalado no iPhone: sem a barra do navegador, o que abre em outra aba cobre o painel e não deixa volta.
// mdAbrir(url) mostra a página ou o arquivo numa camada por cima do painel, com "Voltar" no alto e, para PDF e imagem, "Enviar" ao lado.
// Fora dele (computador, Android, Safari comum) abre em outra aba, como sempre. Link com target="_blank" nas telas do painel já passa por aqui.
(function () {
  window.mdNoApp = function () {
    return navigator.maxTouchPoints > 0 && 'standalone' in navigator && (navigator.standalone || window.matchMedia('(display-mode: standalone)').matches);
  };

  // endereço que costuma responder um arquivo; quem confirma é o tipo da resposta
  function ehArquivo(url) { return /[?&](format=pdf|formato=(pdf|html)|download=1|previa=1)(&|#|$)|(^|\/)refund_receipt(\.php)?\?/.test(url); }

  window.mdAbrir = function (url) {
    if (!mdNoApp()) { window.open(url, '_blank'); return; }
    var c = document.createElement('div'), pedido = new AbortController(), raiz = document.documentElement, rolagem = raiz.style.overflow;
    c.className = 'md-camada'; c.tabIndex = -1;   // recebe o foco: fecha o teclado e o leitor de tela anuncia a camada
    c.setAttribute('role', 'dialog'); c.setAttribute('aria-modal', 'true'); c.setAttribute('aria-label', 'Documento');
    c.innerHTML = '<div class="barra"><button type="button" class="volta" aria-label="Voltar">‹ Voltar</button><span class="recado" role="status"></span><button type="button" class="envia">Enviar</button></div>'
      + '<div class="corpo"><div class="aviso" role="status"></div></div>';
    var camada = {
      aviso: c.querySelector('.aviso'), corpo: c.querySelector('.corpo'), recado: c.querySelector('.recado'), envia: c.querySelector('.envia'), sinal: pedido.signal, endereco: null,
      fechar: function () { pedido.abort(); c.remove(); raiz.style.overflow = rolagem; if (camada.endereco) URL.revokeObjectURL(camada.endereco); }
    };
    camada.envia.hidden = true;   // só aparece com o arquivo na tela, e se o aparelho enviar
    c.querySelector('.volta').onclick = camada.fechar;
    document.body.appendChild(c); raiz.style.overflow = 'hidden'; c.focus({ preventScroll: true });
    if (ehArquivo(url)) arquivo(camada, url); else pagina(camada, url);
  };

  function pagina(camada, url) {
    var f = document.createElement('iframe'), tela = function (u) { return u.replace('.php', '').split('#')[0]; };
    camada.aviso.textContent = 'Abrindo…';
    f.title = 'Documento';
    f.onload = function () {
      var d = f.contentDocument;
      if (d && d.querySelector('meta[name="csrf-token"]')) {   // login ou tela do painel: não cabe dentro do painel
        camada.fechar();
        if (tela(d.URL) !== tela(location.href)) location.href = d.URL;
        return;
      }
      if (d) {
        d.addEventListener('click', noClique, true);
        d.addEventListener('click', function (e) {             // outro período: troca a página sem criar volta no histórico
          var a = !e.defaultPrevented && e.target.closest('a[href]:not([href^="#"])');
          if (!a || a.origin !== location.origin) return;
          e.preventDefault(); camada.aviso.hidden = false; d.location.replace(a.href);
        });
      }
      camada.aviso.hidden = true;
    };
    f.src = url;
    camada.corpo.appendChild(f);
  }

  function arquivo(camada, url) {
    camada.aviso.textContent = /=pdf|previa=1/.test(url) ? 'Gerando o PDF…' : 'Abrindo…';
    fetch(url, { signal: camada.sinal }).then(function (r) {
      var tipo = (r.headers.get('Content-Type') || '').split(';')[0], modo = r.headers.get('Content-Disposition') || '';
      if (r.status >= 500) throw new Error(r.status);
      if (tipo === 'text/html' && !/^attachment/.test(modo)) return pagina(camada, r.url);   // aviso ou login no lugar do arquivo
      return r.blob().then(function (b) { pronto(camada, new File([b], (/filename="([^"]+)"/.exec(modo) || [0, 'arquivo'])[1], { type: tipo })); });
    }).catch(function () { camada.aviso.textContent = 'Não foi possível abrir agora. Volte e tente de novo.'; });
  }

  // PDF e imagem aparecem na camada, com "Enviar" ao lado do "Voltar". O que não dá para mostrar (o .html salvo) fica com o botão no meio.
  // Se o aparelho não envia arquivo, nada de abrir outra aba: no app instalado ela cobre o painel e não tem volta.
  function pronto(camada, f) {
    var a = camada.aviso, envia = !!navigator.canShare && navigator.canShare({ files: [f] }), pdf = f.type === 'application/pdf', v;
    if (!pdf && !/^image\//.test(f.type)) {
      if (!envia) { a.textContent = 'Este aparelho não envia o arquivo por aqui.'; return; }
      a.innerHTML = '<span>Arquivo pronto</span><button type="button" class="btn btn-primary">Abrir ou enviar</button>';
      ligarEnvio(a.querySelector('button'), a.querySelector('span'), f);
      return;
    }
    camada.endereco = URL.createObjectURL(f);   // vale até fechar a camada
    if (pdf) {
      v = document.createElement('embed'); v.type = f.type; v.title = 'Documento'; v.src = camada.endereco;   // no iPhone, <iframe> mostra só a primeira página do PDF
      camada.corpo.appendChild(v); a.hidden = true; ligarZoom(camada.corpo, v);
    } else {
      v = new Image(); v.alt = 'Comprovante'; v.src = camada.endereco;
      a.textContent = ''; a.appendChild(v);
    }
    if (envia) { ligarEnvio(camada.envia, camada.recado, f); camada.envia.hidden = false; }
  }

  // Sem isto, dois dedos sobre o PDF não fazem nada no iPhone. Durante o gesto ele só estica, com o ponto entre os dedos parado; ao soltar,
  // ganha o tamanho novo (a letra fica nítida) e o corpo da camada rola até o que ficou de fora. De 1 a 4 vezes.
  function ligarZoom(corpo, pdf) {
    var zoom = 1, ponto = null;   // ponto entre os dedos, contado do canto do PDF
    function tamanho(e) { return Math.min(4, Math.max(1, zoom * e.scale)); }
    corpo.style.overflow = 'auto';
    corpo.addEventListener('gesturestart', function (e) {
      var q = corpo.getBoundingClientRect(), x = e.clientX - q.left, y = e.clientY - q.top;
      e.preventDefault();
      if (!(x >= 0 && y >= 0)) { x = q.width / 2; y = q.height / 2; }   // gesto sem a posição dos dedos: amplia pelo meio
      ponto = { x: corpo.scrollLeft + x, y: corpo.scrollTop + y };
      pdf.style.transformOrigin = ponto.x + 'px ' + ponto.y + 'px';
    });
    corpo.addEventListener('gesturechange', function (e) {
      e.preventDefault();
      if (ponto) pdf.style.transform = 'scale(' + tamanho(e) / zoom + ')';
    });
    corpo.addEventListener('gestureend', function (e) {
      e.preventDefault();
      if (!ponto) return;   // o PDF chegou com os dedos já na tela
      // parte de onde a rolagem está agora, e não de onde estava no começo: os dedos também arrastam
      var z = tamanho(e), f = z / zoom - 1, x = corpo.scrollLeft + ponto.x * f, y = corpo.scrollTop + ponto.y * f;
      pdf.style.transform = ''; pdf.style.width = pdf.style.height = z * 100 + '%';
      corpo.scrollLeft = x; corpo.scrollTop = y; zoom = z; ponto = null;
    });
  }

  // O iPhone só deixa enviar arquivo num toque, e o toque que pediu o arquivo vence enquanto ele é gerado: por isso o envio espera outro toque.
  function ligarEnvio(botao, recado, f) {
    var normal = recado.textContent;
    botao.onclick = function () {
      recado.textContent = normal;
      navigator.share({ files: [f] }).catch(function (e) {   // AbortError: a pessoa desistiu; InvalidStateError: tocou de novo com a tela de envio já aberta
        if (!/^(Abort|InvalidState)Error$/.test(e.name)) recado.textContent = 'Não abriu. Toque de novo.';
      });
    };
  }

  function noClique(e) {
    var a = mdNoApp() && e.target.closest && e.target.closest('a[href]');
    if (!a || a.origin !== location.origin || (a.target !== '_blank' && !ehArquivo(a.href))) return;
    e.preventDefault(); mdAbrir(a.href);
  }
  document.addEventListener('click', noClique, true);
})();
</script>
<?php }
