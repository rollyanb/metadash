// Textos com aspas, apóstrofo, barra e sinais dentro de HTML e de onclick: o que o navegador lê é o texto original.
const fs = require('fs'), path = require('path');
let ok = 0, falhou = 0;
const vale = (n, c) => { if (c) ok++; else { falhou++; console.log('FALHOU: ' + n); } };
const raiz = process.env.PAINEL_ARVORE || path.join(__dirname, '..');
const pega = (arq, nome) => { const m = fs.readFileSync(path.join(raiz, arq), 'utf8').match(new RegExp('^\\s*function ' + nome + '\\(s\\)\\s*\\{.*\\}\\s*$', 'm')); return m ? m[0] : null; };
const html = s => s.replace(/&(quot|#39|lt|gt|amp);/g, (_, e) => ({ quot: '"', '#39': "'", lt: '<', gt: '>', amp: '&' })[e]);
const textos = ['simples', `aspas " e apóstrofo '`, `');alert(1);//`, '"><img src=x onerror=alert(1)>', '\\', `\\');alert(1);//`, 'A & B &lt; C', '</script><b>', 'linha 1', 'ação 🎉'];
for (const arq of ['event.php', 'events.php', 'includes/sidebar.php', 'sync_manual.php', 'import_invoice.php']) {
    const f = pega(arq, 'esc'); vale(arq + ': função esc encontrada', f); if (!f) continue;
    const esc = new Function(f + '; return esc;')();
    const ruins = textos.filter(t => /["'<>]/.test(esc(t)) || html(esc(t)) !== t);
    vale(arq + ': esc em texto e atributo — ' + JSON.stringify(ruins), !ruins.length);
}
for (const [arq, nome] of [['event.php', 'jsAttr'], ['includes/sidebar.php', 'escAttr']]) {
    const f = pega(arq, nome); vale(`${arq}: função ${nome} encontrada`, f); if (!f) continue;
    const fn = new Function(pega(arq, 'esc') + ';' + f + `; return ${nome};`)();
    const ruins = textos.filter(t => { const attr = `f('${fn(t)}')`; if (attr.includes('"')) return true; try { let v; new Function('f', html(attr))(x => { v = x; }); return v !== t; } catch (e) { return true; } });
    vale(`${arq}: ${nome} dentro de onclick — ` + JSON.stringify(ruins), !ruins.length);
}
console.log(`${ok} passou, ${falhou} falhou`);
process.exit(falhou ? 1 : 0);
