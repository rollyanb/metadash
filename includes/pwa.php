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
<?php }
