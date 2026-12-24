// Vincular e desvincular campanhas na tela do evento: nada sai sem a pessoa ter desmarcado.
// Roda as funções reais do event.php com servidor e página simulados.
const fs = require('fs'), path = require('path'), vm = require('vm');
let ok = 0, falhou = 0;
const vale = (n, c) => { if (c) ok++; else { falhou++; console.log('FALHOU: ' + n); } };
const src = fs.readFileSync(path.join(process.env.PAINEL_ARVORE || path.join(__dirname, '..'), 'event.php'), 'utf8');
// função de uma linha só, ou até a chave que fecha no começo da linha
const funcao = nome => (src.match(new RegExp('^(async )?function ' + nome + '\\b(.*}$|[\\s\\S]*?^})', 'm')) || [''])[0];
const NOMES = ['esc', 'loadCampaigns', 'lerVinculadas', 'openLinkCampaigns', 'saveLinkedCampaigns', 'salvarCampanhas', 'removeCampaign'];

const camp = (id, extra) => ({ campaign_id: id, campaign_name: 'Campanha ' + id, objective: 'OUTCOME_SALES', status: 'ACTIVE', ...extra });
const daMeta = id => ({ id, name: 'Campanha ' + id, objective: 'OUTCOME_SALES', status: 'ACTIVE' });
const texto = s => s.replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

/** Uma tela aberta. s.vinculadas = o que está no banco; s.falha = ações que o servidor não responde direito. */
function abrir(s) {
  s = { vinculadas: [], meta: [], falha: {}, enviados: [], avisos: [], ...s };
  const els = { campInfo: {}, campList: { innerHTML: '' } };
  let caixas = [];
  const doc = {
    getElementById: id => els[id] || null,
    createElement: () => ({ style: {}, remove() { delete els[this.id]; caixas = []; } }),
    body: { appendChild(m) {
      els[m.id] = m;
      caixas = [...m.innerHTML.matchAll(/<input type="checkbox" value="([^"]*)" (checked)?[^>]*?data-name="([^"]*)" data-obj="([^"]*)" data-status="([^"]*)"/g)]
        .map(x => ({ value: texto(x[1]), checked: !!x[2], dataset: { name: texto(x[3]), obj: x[4], status: x[5] } }));
    } },
    querySelectorAll: q => q.includes('modalCampList') ? caixas.filter(c => !q.includes(':checked') || c.checked) : [],
  };
  const respostas = {
    get_performance: () => ({ camp_stats: [], campaign_count: s.vinculadas.length }),
    get_event: () => ({ event: { account_ids: ['act_1'] } }),
    list_account_campaigns: () => ({ success: true, campaigns: s.meta, accounts: 1, erros: [] }),
    list_event_campaigns_saved: () => ({ success: true, campaigns: s.vinculadas.map(c => ({ ...c })) }),
    save_event_campaigns: b => { s.enviados.push(b.campaigns.map(c => c.id).sort().join()); s.vinculadas = b.campaigns.map(c => camp(c.id)); return { success: true }; },
  };
  const ctx = vm.createContext({
    document: doc, EVENT_ID: 1, IS_ADMIN: true, EVENT_DATA: { users: [] }, campLoaded: false, perfLoaded: true, ALL_CAMP_DATA: [], console,
    alert: m => s.avisos.push(m), confirm: () => true, renderCampaigns: l => { els.campList.innerHTML = l.length + ' na lista'; }, loadPerformance() {},
    fetch: async (u, o) => { const b = JSON.parse(o.body), r = s.falha[b.action] ? { error: s.falha[b.action] } : respostas[b.action](b); return { json: async () => r }; },
  });
  vm.runInContext(NOMES.map(funcao).join('\n'), ctx);
  return { s, ctx, els, marcar: (id, v) => { caixas.find(c => c.value === id).checked = v; }, marcadas: () => caixas.filter(c => c.checked).map(c => c.value).join(), botao: {} };
}

(async () => {
  // a lista da aba não carregou (ou ainda está carregando) quando a pessoa clica em vincular
  let t = abrir({ vinculadas: [camp('c1'), camp('c2')], meta: ['c1', 'c2', 'c3'].map(daMeta) });
  await t.ctx.openLinkCampaigns();
  vale('abre com as já vinculadas marcadas, mesmo sem a lista da aba (deu "' + t.marcadas() + '")', t.marcadas() === 'c1,c2');
  t.marcar('c3', true); await t.ctx.saveLinkedCampaigns(t.botao);
  vale('incluir uma não desvincula as outras (enviou ' + t.s.enviados + ')', t.s.enviados.join('|') === 'c1,c2,c3');
  vale('a janela fecha depois de salvar', !t.els.campLinkModal);

  t = abrir({ vinculadas: [camp('c1'), camp('c2')], meta: ['c1', 'c2'].map(daMeta) });
  await t.ctx.openLinkCampaigns(); t.marcar('c2', false); await t.ctx.saveLinkedCampaigns(t.botao);
  vale('desmarcar desvincula só a desmarcada', t.s.enviados.join('|') === 'c1');

  t = abrir({ vinculadas: [camp('c1'), camp('c8')], meta: [daMeta('c1')] });
  await t.ctx.openLinkCampaigns(); await t.ctx.saveLinkedCampaigns(t.botao);
  vale('vinculada que a Meta não listou continua (enviou ' + t.s.enviados + ')', t.s.enviados.join('|') === 'c1,c8');

  // o servidor não conseguiu dizer o que está vinculado
  t = abrir({ vinculadas: [camp('c1')], meta: ['c1', 'c3'].map(daMeta), falha: { list_event_campaigns_saved: 'fora do ar' } });
  await t.ctx.openLinkCampaigns();
  vale('sem saber o que está vinculado a janela não abre e avisa', !t.els.campLinkModal && t.s.avisos.length === 1);
  await t.ctx.loadCampaigns();
  vale('a aba mostra o erro em vez de "nenhuma campanha" (deu "' + t.els.campList.innerHTML + '")', t.els.campList.innerHTML.includes('fora do ar'));
  t.s.falha = {}; await t.ctx.loadCampaigns();
  vale('abrir a aba de novo tenta outra vez', t.els.campList.innerHTML === '1 na lista');

  // vincular duas e clicar no X logo em seguida, com a tela ainda aberta
  t = abrir({ meta: ['c1', 'c2'].map(daMeta) });
  await t.ctx.loadCampaigns(); await t.ctx.openLinkCampaigns(); t.marcar('c1', true); t.marcar('c2', true);
  await t.ctx.saveLinkedCampaigns(t.botao); await t.ctx.removeCampaign('c1');
  vale('vincular duas e tirar uma em seguida deixa a outra (enviou ' + t.s.enviados.join(' | ') + ')', t.s.enviados.join('|') === 'c1,c2|c2');

  // outra pessoa vinculou a c5 depois que esta aba carregou
  t = abrir({ vinculadas: [camp('c1'), camp('c2')] });
  await t.ctx.loadCampaigns(); t.s.vinculadas.push(camp('c5')); await t.ctx.removeCampaign('c2');
  vale('desvincular uma mantém a que entrou depois (enviou ' + t.s.enviados + ')', t.s.enviados.join('|') === 'c1,c5');
  t.s.falha = { list_event_campaigns_saved: 'fora do ar' }; await t.ctx.removeCampaign('c1');
  vale('sem ler a lista, desvincular não envia nada e avisa', t.s.enviados.length === 1 && t.s.avisos.length === 1);

  t = abrir({ vinculadas: [camp('c1')], meta: ['c1', 'c3'].map(daMeta), falha: { save_event_campaigns: 'não gravou' } });
  await t.ctx.openLinkCampaigns(); t.marcar('c3', true); await t.ctx.saveLinkedCampaigns(t.botao);
  vale('se não gravar, a janela fica aberta, o botão volta e a pessoa é avisada', !!t.els.campLinkModal && t.botao.disabled === false && t.s.avisos.join() === 'não gravou');

  console.log(`${ok} passou, ${falhou} falhou`);
  process.exit(falhou ? 1 : 0);
})().catch(e => { console.log('FALHOU: ' + e.stack); console.log(`${ok} passou, ${falhou + 1} falhou`); process.exit(1); });
