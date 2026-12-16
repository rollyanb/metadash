// Clique em "Ver todas as N campanhas" (Projeção de Gasto do evento).
// Roda as funções reais do event.php com um DOM mínimo.
const fs = require('fs');
const vm = require('vm');
const src = fs.readFileSync(__dirname + '/../event.php', 'utf8');
let ok = 0, falhou = 0;
function t(nome, cond) { if (cond) ok++; else { falhou++; console.log('FALHOU: ' + nome); } }
function funcao(nome) {
  const m = src.match(new RegExp('^(async )?function ' + nome + '\\b[\\s\\S]*?^}', 'm'));
  if (!m) throw new Error('não achei ' + nome);
  return m[0];
}

(async () => {
  const els = {};
  const novo = () => ({ innerHTML: '', style: {} });
  els.budgetProjection = novo();
  const campaigns = Array.from({ length: 16 }, (_, i) => ({
    campaign_name: 'Camp ' + (i + 1), is_active: i < 8, budget_meta: 100, budget_type: 'diário',
    currency: i === 15 ? 'USD' : 'BRL', fx_rate: i === 15 ? 5 : 1, spent_real: 1, projected: 2,
  }));
  const ctx = vm.createContext({
    document: { getElementById: id => els[id] || null },
    fetch: async () => ({ json: async () => ({ success: true, campaigns, budget: 1000, margin: 500,
      spent_all: 1, projected_all: 2, currency: 'BRL', moedas: ['BRL', 'USD'] }) }),
    EVENT_ID: 1, IS_ADMIN: false, PROJ_MOEDA: 'BRL', PROJ_TAXA: 1,
    fmtN: v => Number(v).toFixed(2),
  });
  vm.runInContext([funcao('loadBudgetProjection'), funcao('expandProjTable'), funcao('htmlEsc')].join('\n'), ctx);
  await ctx.loadBudgetProjection();
  const html = els.budgetProjection.innerHTML;
  t('botão mostra o total', html.includes('Ver todas as 16 campanhas'));
  t('começa com 10', (html.match(/Camp \d+/g) || []).length === 10);

  els.projTbody = novo(); els.projShowMore = novo();
  let erro = null;
  try { ctx.expandProjTable(); } catch (e) { erro = e.message; }
  t('clique sem erro (' + erro + ')', erro === null);
  t('mostra as 16', (els.projTbody.innerHTML.match(/Camp \d+/g) || []).length === 16);
  t('botão some', els.projShowMore.style.display === 'none');
  t('selo de moeda mantido', els.projTbody.innerHTML.includes('Na Meta: USD'));

  console.log(ok + ' passou, ' + falhou + ' falhou');
  process.exit(falhou ? 1 : 0);
})();
