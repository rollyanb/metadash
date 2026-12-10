// Fluxo de "Sair" do includes/pwa.php, com navegador simulado. Rodar: node tests/pwa_logout_test.js
const fs = require('fs'), path = require('path'), vm = require('vm');
const src = fs.readFileSync(path.join(__dirname, '..', 'includes', 'pwa.php'), 'utf8');
const ini = src.indexOf('// Sair:'), codigo = src.slice(ini, src.indexOf('</script>', ini));

let ok = 0, falhou = 0;
const vale = (nome, c) => { if (c) ok++; else { falhou++; console.log('FALHOU: ' + nome); } };
const espera = () => new Promise(r => setImmediate(r));

// resposta: objeto {ok, corpo}, 'erro' (rede caiu) ou 'lenta' (só responde quando o teste mandar)
async function clicar(resposta, { comInscricao = true, link = true } = {}) {
  const log = { fetch: [], cancelou: 0, destino: null, prevenido: false, timers: [] };
  let clique, soltar;
  const sub = { endpoint: 'https://push.exemplo/ficticio', unsubscribe: async () => { log.cancelou++; } };
  const location = {}; Object.defineProperty(location, 'href', { set: v => { log.destino = v; } });
  vm.runInNewContext(codigo, {
    document: { addEventListener: (_, f) => { clique = f; } },
    navigator: { serviceWorker: { getRegistration: async () => ({ pushManager: { getSubscription: async () => comInscricao ? sub : null } }) } },
    sessionStorage: { removeItem: () => {} }, location,
    setTimeout: (f, ms) => log.timers.push({ f, ms }),
    fetch: (url, init) => {
      log.fetch.push({ url, init });
      const r = o => ({ ok: o.ok, json: async () => o.corpo });
      if (resposta === 'erro') return Promise.reject(new Error('rede'));
      if (resposta === 'lenta') return new Promise(res => { soltar = o => res(r(o)); });
      return Promise.resolve(r(resposta));
    },
  });
  const a = { href: '/logout' };
  clique({ target: { closest: () => link ? a : null }, preventDefault: () => { log.prevenido = true; } });
  for (let i = 0; i < 10; i++) await espera();
  log.soltar = async o => { soltar(o); for (let i = 0; i < 10; i++) await espera(); };
  return log;
}

(async () => {
  let l = await clicar({ ok: true, corpo: { success: true } });
  const f = l.fetch[0];
  vale('pede unsubscribe com keepalive', f && f.init.keepalive === true && JSON.parse(f.init.body).action === 'unsubscribe');
  vale('servidor confirmou: cancela no aparelho', l.cancelou === 1);
  vale('depois sai', l.destino === '/logout' && l.prevenido);

  l = await clicar({ ok: true, corpo: { error: 'not_logged_in' } });
  vale('sessão expirada: cancela no aparelho e sai', l.cancelou === 1 && l.destino === '/logout');

  l = await clicar({ ok: false, corpo: { error: 'x' } });
  vale('servidor recusou: cancela e sai', l.cancelou === 1 && l.destino === '/logout');

  l = await clicar('erro');
  vale('rede caiu: cancela e sai', l.cancelou === 1 && l.destino === '/logout');

  l = await clicar('lenta');
  vale('rede lenta: cancela sem esperar o servidor', l.fetch.length === 1 && l.cancelou === 1 && l.destino === null);
  vale('há limite de 3s', l.timers[0] && l.timers[0].ms === 3000);
  l.timers[0].f();
  vale('passou o limite: sai', l.destino === '/logout');

  l = await clicar(null, { comInscricao: false });
  vale('sem inscrição: sai sem chamar o servidor', l.fetch.length === 0 && l.destino === '/logout');

  l = await clicar({ ok: true, corpo: { success: true } }, { link: false });
  vale('outro clique: não interfere', !l.prevenido && l.fetch.length === 0 && l.destino === null);

  console.log(`${ok} passou, ${falhou} falhou`);
  process.exit(falhou ? 1 : 0);
})();
