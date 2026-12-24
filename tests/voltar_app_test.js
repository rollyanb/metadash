// mdAbrir(), de includes/pwa.php: no app instalado do iPhone, página e arquivo abrem numa camada com "Voltar" (e "Enviar", no PDF e na imagem); fora dele, em outra aba.
// Roda o script real com página e servidor simulados. Rodar: node tests/voltar_app_test.js
const fs = require('fs'), path = require('path'), vm = require('vm');
const raiz = process.env.PAINEL_ARVORE || path.join(__dirname, '..'), ler = f => fs.readFileSync(path.join(raiz, f), 'utf8');
const codigo = (ler('includes/pwa.php').match(/<script>\n(\/\/ App instalado no iPhone[\s\S]*?)<\/script>/) || [])[1];
let ok = 0, falhou = 0;
const vale = (n, c) => { if (c) ok++; else { falhou++; console.log('FALHOU: ' + n); } };
const espera = async () => { for (let i = 0; i < 12; i++) await new Promise(r => setImmediate(r)); };
const SITE = 'https://painel.test', PDF = 'api/generate_report.php?event_id=1&type=parcial&format=pdf', TELA = 'api/generate_report.php?event_id=1&type=parcial&format=html';

/** Elemento de página: só o que a camada usa. */
class No {
  constructor(tag) { this.tag = tag; this.filhos = []; this.pai = null; this.attrs = {}; this.style = {}; this.className = ''; this.texto = ''; this.hidden = false; this.ouvintes = {}; this.scrollLeft = this.scrollTop = 0; }
  setAttribute(k, v) { this.attrs[k] = v; }
  focus() { No.foco = this; }
  addEventListener(tipo, f) { (this.ouvintes[tipo] = this.ouvintes[tipo] || []).push(f); }
  getBoundingClientRect() { return { left: 10, top: 100, width: 400, height: 800 }; }
  appendChild(n) { return this.insertBefore(n, null); }
  insertBefore(n, antes) { n.pai = this; this.filhos.splice(antes ? this.filhos.indexOf(antes) : this.filhos.length, 0, n); return n; }
  remove() { if (this.pai) this.pai.filhos = this.pai.filhos.filter(f => f !== this); this.pai = null; }
  get firstChild() { return this.filhos[0] || null; }
  get textContent() { return this.texto + this.filhos.map(f => f.textContent).join(''); }
  set textContent(t) { this.texto = t; this.filhos = []; }
  set innerHTML(h) {
    this.texto = ''; this.filhos = []; let onde = this;
    for (const m of h.matchAll(/<\/(\w+)>|<(\w+)([^>]*)>|([^<]+)/g)) {
      if (m[1]) onde = onde.pai;
      else if (m[2]) { const n = onde.appendChild(new No(m[2])); for (const a of m[3].matchAll(/([\w-]+)="([^"]*)"/g)) a[1] === 'class' ? n.className = a[2] : n.attrs[a[1]] = a[2]; onde = n; }
      else onde.texto += m[4];
    }
  }
  todos(sel) { const serve = n => sel[0] === '.' ? n.className.split(' ').includes(sel.slice(1)) : n.tag === sel; return this.filhos.flatMap(f => (serve(f) ? [f] : []).concat(f.todos(sel))); }
  querySelector(sel) { return this.todos(sel)[0] || null; }
}

/** Uma tela do painel aberta. aparelho: o que o navegador diz de si; servidor(url): a resposta de cada pedido. */
function abrir(aparelho, servidor = () => 'erro') {
  const t = { fora: [], pedidos: [], enviados: [], soltar: [], enderecos: [], soltos: [], outros: [], destino: null, corpo: new No('body'), html: new No('html') };
  const link = (href, target, atributo) => ({ href: new URL(href, SITE + '/').href, get origin() { return new URL(this.href).origin; }, target: target || '',
    closest(s) { return s.includes(':not([href^="#"])') && (atributo || href).startsWith('#') ? null : this; } });
  const ouvir = o => (tipo, f, antes) => { if (tipo === 'click') o[antes ? 'unshift' : 'push'](f); else t.outros.push(tipo); };
  const tocar = (ouvintes, a) => { const e = { target: a, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } }; ouvintes.forEach(f => f(e)); return e.defaultPrevented; };
  const noPainel = [];
  const ctx = vm.createContext({
    document: { createElement: tag => new No(tag), body: t.corpo, documentElement: t.html, addEventListener: ouvir(noPainel) },
    navigator: { ...aparelho.navigator, share: d => { t.enviados.push(d); return t.partilha ? t.partilha() : Promise.resolve(); }, canShare: 'canShare' in aparelho ? aparelho.canShare : () => true },
    location: { origin: SITE, get href() { return aparelho.tela || SITE + '/event?id=1'; }, set href(u) { t.destino = u; } },
    matchMedia: q => ({ matches: q === '(display-mode: standalone)' && !!aparelho.modoApp }), AbortController, File, URL: { createObjectURL: f => 'blob:' + t.enderecos.push(f), revokeObjectURL: u => { t.soltos.push(u + (t.corpo.todos('embed').concat(t.corpo.todos('img')).some(n => n.src === u) ? ' ainda na tela' : '')); } }, Image: function () { return new No('img'); },
    open: (u, n) => { t.fora.push(u + ' ' + n); },
    fetch: (u, o) => {
      t.pedidos.push(u); t.sinal = o.signal;
      const r = servidor(u), resposta = r === 'erro' ? null : { status: r.status || 200, url: new URL(r.url || u, SITE).href, headers: { get: h => ({ 'Content-Type': r.tipo, 'Content-Disposition': r.modo })[h] || null }, blob: async () => new Blob(['conteúdo']) };
      return new Promise((sim, nao) => { o.signal.addEventListener('abort', () => nao(new Error('abortado'))); const vai = () => resposta ? sim(resposta) : nao(new Error('rede')); r.lenta ? t.soltar.push(vai) : vai(); });
    },
  });
  ctx.window = ctx; vm.runInContext(codigo, ctx);
  t.abre = ctx.mdAbrir; t.noApp = ctx.mdNoApp; t.link = link; t.tocarNoPainel = a => tocar(noPainel, a);
  t.camadas = () => t.corpo.todos('.md-camada'); t.topo = () => t.camadas().pop();
  t.aviso = () => { const a = t.topo().querySelector('.aviso'); return a.hidden ? '' : a.textContent; };
  t.voltar = () => t.topo().querySelector('.volta').onclick();
  /** Tudo o que a camada de cima mostra, em ordem: o documento, o aviso no meio, o recado da barra e o "Enviar". */
  t.mostra = () => { const q = s => t.topo().querySelector(s); return [q('embed') && 'PDF', q('img') && 'imagem', q('iframe') && 'página', t.aviso(), q('.recado').textContent, !q('.envia').hidden && q('.envia').textContent].filter(Boolean).join(' | '); };
  /** Um passo do gesto de dois dedos sobre o corpo da camada de cima. Devolve se o zoom do próprio iPhone foi barrado. */
  t.gesto = (passo, dado) => { const e = { ...dado, preventDefault() { this.barrou = true; } }; (t.topo().querySelector('.corpo').ouvintes['gesture' + passo] || []).forEach(f => f(e)); return !!e.barrou; };
  /** Onde há ouvinte de gesto ou rolagem própria. Vazio: a página amplia como o iPhone quiser. */
  t.comZoom = () => { const n = [t.html, t.corpo], r = [...t.outros]; for (let i = 0; i < n.length; i++) { n.push(...n[i].filhos); if (Object.keys(n[i].ouvintes).length || n[i].style.overflow === 'auto') r.push(n[i]); } return r; };
  // a página da moldura termina de abrir; tocar(a) é um clique dentro dela
  t.chegou = (url, painel) => {
    const f = t.topo().querySelector('iframe'), ouvintes = [], trocas = [];
    f.contentDocument = { URL: new URL(url, SITE).href, querySelector: s => painel && s === 'meta[name="csrf-token"]' ? {} : null, addEventListener: ouvir(ouvintes), location: { replace: u => trocas.push(u) } };
    f.onload(); return { tocar: a => tocar(ouvintes, a), trocas };
  };
  t.ctx = ctx; return t;
}
const IPHONE = { navigator: { maxTouchPoints: 5, standalone: true } };
const arquivoPdf = { tipo: 'application/pdf', modo: 'inline; filename="relatorio-festa.pdf"' };

(async () => {
  vale('a função existe', codigo); if (!codigo) return;

  // ── fora do app instalado do iPhone nada muda ──
  for (const [nome, a] of Object.entries({
    computador: { navigator: { maxTouchPoints: 0 } }, 'Safari no Mac': { navigator: { maxTouchPoints: 0, standalone: false } }, 'app instalado no Mac': { navigator: { maxTouchPoints: 0, standalone: true }, modoApp: true },
    'Safari no iPhone': { navigator: { maxTouchPoints: 5, standalone: false } }, 'app instalado no Android': { navigator: { maxTouchPoints: 5 }, modoApp: true },
  })) {
    const t = abrir(a); t.abre(PDF); t.abre(TELA);
    vale(nome + ': abre em outra aba, como sempre', t.fora.join() === [PDF + ' _blank', TELA + ' _blank'].join() && !t.camadas().length && !t.pedidos.length && t.html.style.overflow === undefined);
    vale(nome + ': o clique no link fica com o navegador', !t.tocarNoPainel(t.link('report?token=a', '_blank')) && !t.tocarNoPainel(t.link(PDF)) && t.fora.length === 2 && !t.camadas().length);
  }

  // ── página ──
  let t = abrir({ navigator: { maxTouchPoints: 5, standalone: false }, modoApp: true });
  vale('iPhone que só informa o modo de exibição também é app', t.noApp());
  t = abrir(IPHONE); t.html.style.overflow = 'clip'; t.abre(TELA);
  vale('página: camada com Voltar, na hora, e nada abre fora', t.camadas().length === 1 && t.topo().querySelector('.volta').textContent === '‹ Voltar' && t.aviso() === 'Abrindo…' && !t.fora.length);
  vale('página: vai direto para a moldura, sem pedir duas vezes', t.topo().querySelector('iframe').src === TELA && !t.pedidos.length);
  vale('o painel não rola por trás, e o foco vai para a camada (fecha o teclado, sem contorno no botão)', t.html.style.overflow === 'hidden' && No.foco === t.topo() && t.topo().tabIndex === -1);
  let m = t.chegou(TELA); vale('página aberta: o aviso some, e não há o que enviar', t.mostra() === 'página');

  t = abrir(IPHONE); vale('link do painel em outra aba: abre na camada', t.tocarNoPainel(t.link('report?token=a', '_blank')) && t.topo().querySelector('iframe').src === SITE + '/report?token=a' && !t.fora.length);
  vale('link comum e link para outro site: o app segue como hoje', !t.tocarNoPainel(t.link('clientes')) && !t.tocarNoPainel(t.link('https://outro.test/x', '_blank')) && t.camadas().length === 1);

  // ── dentro da moldura ──
  const servidor = u => /html/.test(u) ? { tipo: 'text/html; charset=utf-8', modo: 'attachment; filename="relatorio.html"' } : arquivoPdf;
  for (const [nome, a, tela] of [['Baixar PDF em outra aba', [PDF, '_blank'], 'PDF | Enviar'], ['Baixar PDF na mesma aba', ['report?token=a&format=pdf'], 'PDF | Enviar'], ['Salvar HTML do evento', [TELA + '&download=1'], 'Arquivo prontoAbrir ou enviar'], ['Salvar HTML das cobranças', ['transactions?view=relatorio&formato=html'], 'Arquivo prontoAbrir ou enviar']]) {
    t = abrir(IPHONE, servidor); t.abre(TELA); m = t.chegou(TELA);
    const parou = m.tocar(t.link(...a)); await espera();
    vale(nome + ': segunda camada, com ' + tela, parou && t.camadas().length === 2 && t.mostra() === tela && !m.trocas.length && !t.fora.length);
    t.voltar(); vale(nome + ': Voltar devolve o relatório, e outro Voltar o painel', t.camadas().length === 1 && t.html.style.overflow === 'hidden' && (t.voltar(), !t.camadas().length && t.html.style.overflow === undefined));
  }
  t = abrir(IPHONE); t.abre('report?token=a'); m = t.chegou('report?token=a');
  vale('outro período: troca dentro da moldura, sem criar volta no histórico', m.tocar(t.link('report?token=a&period=7')) && m.trocas.join() === SITE + '/report?token=a&period=7' && t.aviso() === 'Abrindo…' && t.camadas().length === 1);
  t.chegou('report?token=a&period=7'); vale('... e o aviso some quando ele chega', t.aviso() === '');
  vale('link para outro site e link da própria página ficam como estão', !m.tocar(t.link('https://outro.test/x', '_blank')) && !m.tocar(t.link('https://outro.test/x')) && !m.tocar(t.link('report?token=a#fim', '', '#fim')) && m.trocas.length === 1);

  // ── login ou tela do painel no lugar do relatório ──
  t = abrir(IPHONE); t.abre(TELA); t.chegou('login', true);
  vale('sessão vencida: fecha a camada e a janela inteira vai para o login', !t.camadas().length && t.destino === SITE + '/login');
  for (const tela of ['event?id=1', 'event.php?id=1']) { t = abrir({ ...IPHONE, tela: SITE + '/event?id=1#vendas' }); t.abre(TELA); t.chegou(tela, true); vale('"Voltar ao evento" (' + tela + ') só fecha a camada', !t.camadas().length && t.destino === null); }

  // ── PDF: aparece na camada, inteiro ──
  const recusa = nome => () => Promise.reject(Object.assign(new Error(), { name: nome })), toque = async (botao, partilha) => { t.partilha = partilha; t.topo().querySelector(botao).onclick(); await espera(); return t.mostra(); };
  const enviou = (nome, tipo) => { const d = t.enviados[t.enviados.length - 1]; return !!d && Object.keys(d).join() === 'files' && d.files.length === 1 && d.files[0].name === nome && d.files[0].type === tipo && !t.fora.length; };
  t = abrir(IPHONE, () => ({ ...arquivoPdf, lenta: true })); t.abre(PDF);
  vale('PDF: avisa que está gerando, e ainda não há o que enviar', t.mostra() === 'Gerando o PDF…' && t.pedidos.join() === PDF);
  t.soltar.pop()(); await espera(); const pdf = t.topo().querySelector('embed') || {};
  vale('PDF: aparece na camada, sem outro toque, e o aviso sai da frente', t.mostra() === 'PDF | Enviar' && !t.topo().querySelector('.btn') && !t.enviados.length && !t.fora.length);
  vale('PDF: em <embed>, que no iPhone mostra todas as páginas, ocupando o corpo da camada', pdf.type === 'application/pdf' && pdf.src === 'blob:1' && pdf.pai === t.topo().querySelector('.corpo') && t.enderecos[0].name === 'relatorio-festa.pdf' && t.enderecos[0].type === 'application/pdf');
  vale('Voltar e Enviar na mesma linha, um em cada ponta, com o recado no meio', t.topo().querySelector('.barra').filhos.map(n => n.className).join() === 'volta,recado,envia' && t.topo().filhos.map(n => n.className).join() === 'barra,corpo');
  vale('Enviar manda só o arquivo, com nome e tipo', await toque('.envia') === 'PDF | Enviar' && enviou('relatorio-festa.pdf', 'application/pdf'));
  vale('PDF: desistir de enviar não é erro', await toque('.envia', recusa('AbortError')) === 'PDF | Enviar');
  vale('PDF: segundo toque com a tela de envio já aberta não é erro', await toque('.envia', recusa('InvalidStateError')) === 'PDF | Enviar');
  vale('PDF: o que não abriu é dito na barra, com o PDF ainda na tela', await toque('.envia', recusa('NotAllowedError')) === 'PDF | Não abriu. Toque de novo. | Enviar');
  vale('PDF: quando abre depois de falhar, o recado some', await toque('.envia', () => Promise.resolve()) === 'PDF | Enviar' && t.enviados.length === 5);
  vale('PDF: o endereço do arquivo vale enquanto a camada está aberta', !t.soltos.length); t.voltar();
  vale('... e é solto ao fechar, depois de sair da tela', t.soltos.join() === 'blob:1' && t.enderecos.length === 1);

  // ── comprovante em imagem ──
  const imagem = () => ({ tipo: 'image/png', modo: 'inline; filename="comprovante.png"' });
  t = abrir(IPHONE, imagem); vale('comprovante: o link do painel abre na camada', t.tocarNoPainel(t.link('refund_receipt.php?id=3', '_blank')) && t.mostra() === 'Abrindo…'); await espera();
  const img = t.topo().querySelector('img') || {}; if (img.onload) img.onload();
  vale('comprovante em imagem aparece, com o Enviar na barra', t.mostra() === 'imagem | Enviar' && img.src === 'blob:1' && !t.topo().querySelector('.btn'));
  vale('comprovante: Enviar manda a imagem', await toque('.envia') === 'imagem | Enviar' && enviou('comprovante.png', 'image/png'));
  vale('comprovante: o que não abriu é dito na barra', await toque('.envia', recusa('NotAllowedError')) === 'imagem | Não abriu. Toque de novo. | Enviar');
  vale('comprovante: o endereço só é solto ao fechar', !t.soltos.length && (t.voltar(), t.soltos.join() === 'blob:1'));

  // ── arquivo que não dá para mostrar: o .html salvo ──
  const HTML = TELA + '&download=1';
  t = abrir(IPHONE, servidor); t.abre(HTML); vale('.html salvo: avisa que está abrindo', t.mostra() === 'Abrindo…'); await espera();
  vale('.html salvo: o botão continua no meio, sem outro na barra', t.mostra() === 'Arquivo prontoAbrir ou enviar' && !t.enderecos.length);
  vale('.html salvo: o toque envia o arquivo', await toque('.btn') === 'Arquivo prontoAbrir ou enviar' && enviou('relatorio.html', 'text/html'));
  for (const nome of ['AbortError', 'InvalidStateError']) vale('.html salvo: ' + nome + ' não é erro', await toque('.btn', recusa(nome)) === 'Arquivo prontoAbrir ou enviar');
  vale('.html salvo: o que não abriu é dito, e o botão continua', await toque('.btn', recusa('NotAllowedError')) === 'Não abriu. Toque de novo.Abrir ou enviar');
  vale('.html salvo: quando abre depois de falhar, o aviso volta ao normal', await toque('.btn', () => Promise.resolve()) === 'Arquivo prontoAbrir ou enviar' && (t.voltar(), !t.soltos.length));

  // ── aparelho que não envia arquivo: nada abre fora, porque ali não há volta ──
  for (const [nome, canShare] of [['recusa o arquivo', () => false], ['não tem a função', undefined]]) for (const [o, url, resposta, tela] of [['PDF', PDF, servidor, 'PDF'], ['comprovante', 'refund_receipt?id=3', imagem, 'imagem'], ['.html salvo', HTML, servidor, 'Este aparelho não envia o arquivo por aqui.']]) {
    t = abrir({ ...IPHONE, canShare }, resposta); t.abre(url); await espera();
    vale('aparelho que ' + nome + ', ' + o + ': "' + tela + '" e só o Voltar', t.mostra() === tela && !t.topo().querySelector('.btn') && !t.fora.length && !t.enviados.length && (t.voltar(), !t.camadas().length));
  }
  const perguntas = []; t = abrir({ ...IPHONE, canShare: d => { perguntas.push(d.files[0].type); return true; } }, servidor); t.abre(PDF); await espera();
  vale('a pergunta ao aparelho é sobre este arquivo', perguntas.join() === 'application/pdf');

  // ── dois dedos sobre o PDF ampliam; o corpo da camada, aqui, começa em (10, 100) e mede 400 x 800 ──
  t = abrir(IPHONE, servidor); t.abre(TELA); t.chegou(TELA).tocar(t.link(PDF, '_blank')); await espera();
  const corpo = t.topo().querySelector('.corpo'), folha = t.topo().querySelector('embed').style, dedos = (scale, x, y) => ({ scale, clientX: 10 + x, clientY: 100 + y });
  const esta = () => [folha.width, folha.height, folha.transform, Math.round(corpo.scrollLeft), Math.round(corpo.scrollTop)].join(' ');
  vale('zoom: só o corpo da camada do PDF ouve o gesto e rola; a barra e o relatório de baixo, não', t.comZoom().length === 1 && t.comZoom()[0] === corpo && corpo.style.overflow === 'auto');
  vale('zoom: gesto que começou antes de o PDF chegar não faz nada', t.gesto('change', dedos(3, 100, 200)) && t.gesto('end', dedos(3, 100, 200)) && esta() === '   0 0');
  const barrou = [t.gesto('start', dedos(1, 100, 200)), t.gesto('change', dedos(2.5, 100, 200))];
  vale('zoom: durante o gesto o PDF estica em volta do ponto entre os dedos', folha.transform === 'scale(2.5)' && folha.transformOrigin === '100px 200px' && !folha.width && corpo.scrollLeft === 0);
  barrou.push(t.gesto('end', dedos(2.5, 100, 200)));
  vale('zoom: ao soltar, o PDF fica com o tamanho novo, sem esticar, e o ponto entre os dedos não sai do lugar', esta() === '250% 250%  150 300');
  vale('zoom: o do próprio iPhone, que leva a barra junto, fica barrado o gesto inteiro', barrou.join() === 'true,true,true');
  t.gesto('end', dedos(2.5, 100, 200)); vale('zoom: o fim do gesto vale uma vez só', esta() === '250% 250%  150 300');
  t.gesto('start', dedos(1, 100, 200)); t.gesto('change', dedos(1.2, 100, 200)); vale('zoom: outro gesto parte do tamanho em que o PDF está', folha.transform === 'scale(1.2)' && folha.transformOrigin === '250px 500px');
  t.gesto('end', dedos(1.2, 100, 200)); vale('... e soma ao primeiro', esta() === '300% 300%  200 400');
  t.gesto('start', dedos(1, 100, 200)); corpo.scrollLeft += 30; corpo.scrollTop -= 50; t.gesto('change', dedos(9, 100, 200));
  vale('zoom: no máximo 4 vezes, já durante o gesto', Math.abs(folha.transform.slice(6, -1) - 4 / 3) < 1e-9); t.gesto('end', dedos(9, 100, 200));
  vale('... e ao soltar; o que os dedos arrastaram continua valendo', esta() === '400% 400%  330 550');
  t.gesto('start', dedos(1, 100, 200)); t.gesto('change', dedos(0.1, 100, 200)); vale('zoom: no mínimo o tamanho da tela, já durante o gesto', folha.transform === 'scale(0.25)');
  t.gesto('end', dedos(0.1, 100, 200)); vale('... e ao soltar', folha.width === '100%' && folha.height === '100%' && folha.transform === '');
  corpo.scrollLeft = corpo.scrollTop = 0; t.gesto('start', { scale: 1 }); t.gesto('end', { scale: 2 }); vale('zoom: gesto sem a posição dos dedos amplia pelo meio da camada', esta() === '200% 200%  200 400');
  corpo.scrollLeft = corpo.scrollTop = 0; t.gesto('start', { scale: 1, clientX: 0, clientY: 0 }); t.gesto('end', { scale: 2, clientX: 0, clientY: 0 }); vale('... e com a posição zerada também', esta() === '400% 400%  200 400');
  vale('zoom: Enviar manda o arquivo de sempre', await toque('.envia') === 'PDF | Enviar' && enviou('relatorio-festa.pdf', 'application/pdf'));
  t.voltar(); t.abre(PDF); await espera(); const outra = t.topo().querySelector('embed').style; t.gesto('start', dedos(1, 100, 200)); t.gesto('end', dedos(2, 100, 200));
  vale('zoom: cada PDF abre no tamanho da tela', outra.width === '200%' && t.topo().querySelector('.corpo').scrollLeft === 100);
  t = abrir(IPHONE); t.abre(TELA); t.chegou(TELA); vale('relatório em tela: sem ouvinte de gesto, o zoom é o do iPhone', !t.comZoom().length);
  for (const [o, url, resposta] of [['comprovante em imagem', 'refund_receipt?id=3', imagem], ['.html salvo', HTML, servidor], ['login no lugar do PDF', PDF, () => ({ tipo: 'text/html; charset=utf-8', url: '/login' })]]) { t = abrir(IPHONE, resposta); t.abre(url); await espera(); vale(o + ': sem ouvinte de gesto, o zoom é o do iPhone', t.camadas().length === 1 && !t.comZoom().length); }

  t = abrir(IPHONE, () => ({ tipo: 'text/html; charset=utf-8', url: '/login' })); t.abre(PDF); await espera();
  vale('página no lugar do PDF: vai para a moldura, no endereço final', t.topo().querySelector('iframe').src === SITE + '/login' && t.aviso() === 'Abrindo…');
  for (const [nome, r] of [['erro do servidor', { status: 500, tipo: 'text/html' }], ['sem internet', 'erro']]) { t = abrir(IPHONE, () => r); t.abre(PDF); await espera(); vale(nome + ': diz que não abriu, com o Voltar no lugar e nada para enviar', t.mostra() === 'Não foi possível abrir agora. Volte e tente de novo.' && !!t.topo().querySelector('.volta')); }
  t = abrir(IPHONE, () => ({ ...arquivoPdf, lenta: true })); t.abre(PDF); t.voltar(); t.soltar.pop()(); await espera();
  vale('Voltar no meio da geração: o pedido é cancelado e nada reabre', t.sinal.aborted && !t.camadas().length && t.html.style.overflow === undefined && !t.enviados.length && !t.enderecos.length);

  // ── o percentual do cartão é gravado antes de pedir o relatório (event.php) ──
  const evento = (ler('event.php').match(/^async function abrirComPct\b[\s\S]*?^}/m) || [''])[0];
  for (const gravou of [true, false]) {
    t = abrir(IPHONE, () => arquivoPdf); const ordem = []; t.ctx.salvarPctDolar = async () => { ordem.push('grava ' + t.camadas().length + t.pedidos.length); return gravou; };
    vm.runInContext(evento, t.ctx); await t.ctx.abrirComPct(PDF);
    vale('app: percentual ' + (gravou ? 'gravado antes de abrir' : 'recusado não abre nada'), ordem.join() === 'grava 00' && t.camadas().length === (gravou ? 1 : 0) && !t.fora.length);
    t = abrir({ navigator: { maxTouchPoints: 5, standalone: false } }); const fora = []; t.ctx.salvarPctDolar = async () => { fora.push('grava'); return gravou; };
    t.ctx.open = (u, n) => { fora.push('abre ' + u + n); return { set location(u) { fora.push('vai para ' + u); }, close() { fora.push('fecha'); } }; };
    vm.runInContext(evento, t.ctx); await t.ctx.abrirComPct(PDF);
    vale('fora do app: a aba abre no clique e ' + (gravou ? 'só recebe o endereço depois de gravar' : 'fecha se o percentual foi recusado'), fora.join(' > ') === 'abre _blank > grava > ' + (gravou ? 'vai para ' + PDF : 'fecha'));
  }
})().catch(e => vale('roteiro até o fim: ' + e.message, false)).finally(() => { console.log(ok + ' passou, ' + falhou + ' falhou'); process.exit(falhou ? 1 : 0); });
