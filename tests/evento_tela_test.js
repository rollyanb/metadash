// Barra de verba, números com vírgula e nome do estado na página do evento. Roda as funções reais do event.php.
const fs = require('fs');
const vm = require('vm');
const raiz = process.env.PAINEL_ARVORE || __dirname + '/..';
const src = fs.readFileSync(raiz + '/event.php', 'utf8');
const tema = fs.readFileSync(raiz + '/includes/theme.php', 'utf8');
let ok = 0, falhou = 0;
function t(nome, cond) { if (cond) ok++; else { falhou++; console.log('FALHOU: ' + nome); } }
function funcao(nome) {
  const m = src.match(new RegExp('^function ' + nome + '\\b(?:.*}$|[\\s\\S]*?^})', 'm'));
  if (!m) throw new Error('não achei ' + nome);
  return m[0];
}
const ctx = vm.createContext({});
vm.runInContext(['verbaEvento', 'dec', 'nomeEstado'].map(funcao).join('\n'), ctx);
const v = ctx.verbaEvento;

t('abaixo de 70%: normal', v(690, 1000).classe === 'ok' && v(690, 1000).barra === 69);
t('de 70% a 90%: atenção, com barra', v(816, 1000).classe === 'warn' && v(816, 1000).barra === 81.6);
t('passou da verba: mostra o percentual real e a barra para em 100', v(1500, 1000).pct === 150 && v(1500, 1000).barra === 100 && v(1500, 1000).classe === 'over');
t('passou da verba: o resto fica negativo (vira "Excedeu")', v(1500, 1000).resta === -500);
t('sem verba não divide por zero', v(100, 0).pct === 0 && v(100, 0).barra === 0);
t('vírgula nas casas decimais', ctx.dec(1.236, 2) === '1,24' && ctx.dec(null, 1) === '0,0');
t('estado em português', ctx.nomeEstado('São Paulo (state)') === 'São Paulo' && ctx.nomeEstado('Federal District') === 'Distrito Federal' && ctx.nomeEstado('Bahia') === 'Bahia');

// os atalhos da página abrem a área certa, qualquer que seja o texto do botão
const botoes = [...src.matchAll(/<button class="tab[^"]*" onclick="([^"]*)">([^<]*)</g)].map(m => ({ onclick: m[1], textContent: m[2], cliques: 0, getAttribute() { return this.onclick; }, click() { this.cliques++; } }));
ctx.document = { querySelectorAll: () => botoes };
vm.runInContext(funcao('switchTabByName'), ctx);
const atalhos = [...new Set([...src.matchAll(/onclick="switchTabByName\(\\?'(\w+)/g)].map(m => m[1]))];
const abertos = atalhos.map(a => { botoes.forEach(b => { b.cliques = 0; }); ctx.switchTabByName(a); return botoes.filter(b => b.cliques).map(b => b.onclick.match(/switchTab\('(\w+)'/)[1]).join() + botoes.reduce((s, b) => s + b.cliques, 0); });
t('atalho "' + atalhos + '" abre a área dele, uma vez: ' + abertos, atalhos.length > 0 && atalhos.every((a, i) => abertos[i] === a + '1'));

// cor usada e nunca criada deixa a barra vazia: foi o que aconteceu com --or
const criadas = new Set([...(src + tema).matchAll(/(--[\w-]+)\s*:/g)].map(m => m[1]));
const usadas = [...new Set([...src.matchAll(/var\((--[\w-]+)\)/g)].map(m => m[1]))];
t('toda cor sem reserva usada na página existe: ' + usadas.filter(c => !criadas.has(c)).join(', '), usadas.every(c => criadas.has(c)));

console.log(ok + ' passou, ' + falhou + ' falhou');
process.exit(falhou ? 1 : 0);
