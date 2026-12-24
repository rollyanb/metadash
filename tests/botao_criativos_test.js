// Botão "Sincronizar criativos" do evento quando a Meta ou o servidor falham: os outros dias e as outras campanhas seguem, e a mensagem
// final diz o que não veio. Roda as funções reais do event.php com um servidor de mentira. Dados inventados.
const fs = require('fs');
const vm = require('vm');
const src = fs.readFileSync((process.env.PAINEL_ARVORE || __dirname + '/..') + '/event.php', 'utf8');
let ok = 0, falhou = 0;
function t(nome, cond) { if (cond) ok++; else { falhou++; console.log('FALHOU: ' + nome); } }
function funcao(nome) {
  const m = src.match(new RegExp('^(async )?function ' + nome + '\\b[\\s\\S]*?^}', 'm'));
  return m ? m[0] : '';
}

// responder(corpo, n) devolve a resposta do servidor ao n-ésimo pedido daquela campanha e fase; pedidos guarda tudo o que a tela pediu
async function clicar(campanhas, responder) {
  const status = { style: {}, textContent: '' }, pedidos = [], vezes = {};
  const ctx = vm.createContext({
    document: { getElementById: id => (id === 'syncEventCreativesStatus' ? status : null) },
    setTimeout: f => f(), EVENT_ID: 1, loadCreatives: () => {}, Date, Object, JSON, Promise, Error,
    fetch: async (url, o) => {
      const c = JSON.parse(o.body); pedidos.push(c);
      let r;
      if (c.action === 'get_event_scope') r = { success: true, campaigns: campanhas };
      else if (c.action === 'list_dynamic') r = { success: true, ads: campanhas.map(x => ({ ad_id: 'a' + x.campaign_id, campaign_id: x.campaign_id, account_id: x.account_id })) };
      else if (c.phase === 'assets') r = { success: true, saved: 0 };
      else { const k = c.phase + c.campaign_id; vezes[k] = (vezes[k] || 0) + 1; r = responder(c, vezes[k]); }
      return r.http ? { status: r.http, text: async () => '<html>ocupado</html>' } : { status: 200, text: async () => JSON.stringify(r) };
    },
  });
  vm.runInContext('var syncEventCreativesRunning = false;\n' + ['syncCallApi', 'anotarFaltaCriativos', 'syncEventCreatives', 'fmtDataBR'].map(funcao).join('\n'), ctx);
  await ctx.syncEventCreatives();
  return { texto: status.textContent, pedidos, de: (fase, camp) => pedidos.filter(p => p.phase === fase && (!camp || p.campaign_id === camp)) };
}
const A = { campaign_id: 'c1', campaign_name: 'Vendas', account_id: 'act_1' }, B = { campaign_id: 'c2', campaign_name: 'Leads', account_id: 'act_1' }, C = { campaign_id: 'c3', campaign_name: 'Outra', account_id: 'act_2' };
const certo = (saved, next_cursor = null) => ({ success: true, saved, has_more: !!next_cursor, next_cursor });
const falha = (message, de, ate, next_cursor = null, mais = {}) => ({ success: false, message, saved: 0, has_more: !!next_cursor, next_cursor, requested_since: de, requested_until: ate, ...mais });

(async () => {
  let r = await clicar([A], c => certo(c.phase === 'ads' ? 3 : 9));
  t('sem falha: concluído', r.texto.startsWith('✅') && r.texto.includes('9 snapshots') && !r.texto.includes('Falhas'));

  // um período falha no meio: a tela segue de onde a resposta manda, sem repetir
  r = await clicar([A, B], (c, n) => c.phase === 'ads' || c.campaign_id === 'c2' ? certo(5)
    : [certo(10, 'J1'), falha('erro da Meta', '2026-12-10', '2026-12-12', 'J2'), falha('anúncios apagados: erro da Meta', '2026-12-10', '2026-12-12', 'J3'), certo(7)][n - 1]);
  t('um período falha: os outros são pedidos', r.de('snapshots', 'c1').map(p => p.cursor || '').join() === ',J1,J2,J3' && r.de('snapshots', 'c2').length === 1);
  t('... o que veio é contado', r.texto.startsWith('⚠️') && r.texto.includes('22 snapshots'));
  t('... e a mensagem diz a campanha, o motivo e os dias', r.texto.includes('1 com erro') && r.texto.includes('Vendas — snapshots: erro da Meta (10/12 a 12/12); anúncios apagados: erro da Meta (10/12 a 12/12)'));

  // períodos vizinhos com o mesmo motivo viram um só, também na virada do mês; os separados continuam separados
  r = await clicar([A], (c, n) => c.phase === 'ads' ? certo(1) : [falha('x', '2026-12-02', '2026-12-04', 'J1'), falha('x', '2026-11-29', '2026-12-01', 'J2'), certo(3, 'J3'), falha('x', '2026-11-23', '2026-11-25')][n - 1]);
  t('períodos vizinhos viram um só', r.texto.includes('snapshots: x (29/11 a 04/12, 23/11 a 25/11)'));

  r = await clicar([A], (c, n) => c.phase === 'ads' ? certo(1) : [certo(4, 'J1'), falha('x', '2026-12-02', '2026-12-04', null, { parou: 'três falhas seguidas: nada antes de 02/12 foi pedido', parar: false })][n - 1]);
  t('parou antes do fim: diz o que nem foi pedido', r.texto.includes('três falhas seguidas: nada antes de 02/12 foi pedido'));

  // limite de uso ou acesso vencido: as outras campanhas da mesma conta não são pedidas; as de outra conta são
  r = await clicar([A, B, C], c => c.phase === 'ads' || c.campaign_id === 'c3' ? certo(2) : falha('limite de uso', '2026-12-10', '2026-12-12', null, { parar: true }));
  t('limite de uso: a conta para na hora, e a outra conta segue', r.de('snapshots', 'c1').length === 1 && r.de('ads', 'c2').length === 0 && r.de('snapshots', 'c2').length === 0 && r.de('snapshots', 'c3').length === 1);
  t('... nem as peças dela são pedidas', r.de('assets').length === 2 && r.de('assets').every(p => p.account_id === 'act_2'));
  t('... e a mensagem diz que a outra campanha não foi pedida', r.texto.includes('2 com erro') && r.texto.includes('Vendas — snapshots: limite de uso (10/12 a 12/12)') && r.texto.includes('Leads — não pedida'));

  // o servidor não responde: tenta de novo, também quando é o primeiro pedido da campanha
  r = await clicar([A], (c, n) => n <= 2 ? { http: 503 } : certo(6));
  t('servidor ocupado nos primeiros pedidos: tenta de novo e completa', r.de('ads').length === 3 && r.de('snapshots').length === 3 && r.texto.startsWith('✅') && r.texto.includes('6 snapshots'));
  r = await clicar([A, B], (c, n) => c.phase === 'snapshots' && c.campaign_id === 'c1' ? (n === 1 ? certo(4, 'J1') : { http: 503 }) : certo(6));
  t('servidor ocupado sempre: desiste depois de três novas tentativas e segue para a outra campanha', r.de('snapshots', 'c1').map(p => p.cursor || '').join() === ',J1,J1,J1,J1' && r.de('snapshots', 'c2').length === 1);
  t('... e a mensagem diz o que faltou', r.texto.includes('10 snapshots') && r.texto.includes('1 com erro · Falhas: Vendas — snapshots: Servidor temporariamente ocupado (HTTP 503); o resto dos dias não foi pedido.'));

  // a lista de anúncios falha: os números não dependem dela
  r = await clicar([A], c => c.phase === 'ads' ? { success: false, message: 'lista fora do ar' } : certo(8));
  t('a lista de anúncios falha: os números entram, e a falha aparece', r.de('ads').length === 4 && r.texto.includes('8 snapshots') && r.texto.includes('Vendas — anúncios: lista fora do ar'));

  console.log(ok + ' passou, ' + falhou + ' falhou');
  process.exit(falhou ? 1 : 0);
})();
