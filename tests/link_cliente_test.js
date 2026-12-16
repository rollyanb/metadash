// Link do relatório do cliente montado na tela do evento: node tests/link_cliente_test.js
const fs = require('fs');
const src = fs.readFileSync(__dirname + '/../event.php', 'utf8');
const expr = src.match(/var url = (location\.origin[^\n]*l\.token);/)[1];
const regra = fs.readFileSync(__dirname + '/../.htaccess', 'utf8').match(/^RewriteRule (\S+eventreport\S+) report\.php/m);
let ok = 0, falha = 0;
const t = (nome, c) => { c ? ok++ : (falha++, console.log('FALHOU', nome)); };
for (const [pathname, base] of [['/event', '/'], ['/event.php', '/'], ['/painel/event', '/painel/']]) {
  const url = new Function('location', 'l', 'return ' + expr)({ origin: 'https://x.test', pathname }, { token: 'abc' });
  t(pathname, url === 'https://x.test' + base + 'report?token=abc');
}
t('link antigo errado abre', regra && new RegExp(regra[1]).test('eventreport'));
t('nao pega outra pagina', regra && !new RegExp(regra[1]).test('report'));
console.log(ok + ' passou, ' + falha + ' falhou');
process.exit(falha ? 1 : 0);
