<?php
// Vendas do dia, a tela com as horas: gráfico de 0h a 23h, venda por venda e comparação até a mesma hora. Dados fictícios, sem banco.
date_default_timezone_set('America/Sao_Paulo');
require __DIR__ . '/../includes/vendas_do_dia.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }

const HOJE = '2026-12-24';
function linha(array $troca = []): array { return $troca + ['hora' => 15, 'evento' => 'Festival Exemplo', 'campanha' => 'Campanha A', 'anuncio' => 'Vídeo 1', 'vendas' => 1, 'valor' => 180.0, 'nova' => false]; }
/** 24 horas a partir de [hora => vendas]. */
function horas(array $com): array { $h = array_fill(0, 24, 0); foreach ($com as $k => $n) $h[$k] = $n; return $h; }
function hora(array $troca = []): array {
    return $troca + ['coletado' => true, 'lido' => HOJE . ' 15:42:00', 'horas' => horas([0 => 1, 9 => 2, 14 => 5, 15 => 2]), 'melhor' => ['hora' => 14, 'vendas' => 5],
        'linhas' => [linha(['nova' => true]), linha(['hora' => 14, 'vendas' => 2, 'valor' => 360.0]), linha(['hora' => 9])], 'sem_hora' => 0, 'ate' => ['hora' => 15, 'hoje' => 10, 'ontem' => 6]];
}
/** Dado inteiro da tela. $hora === false deixa a chave de fora. */
function dado($hora, int $vendas = 10, string $dia = HOJE): array {
    $v = ['dia' => $dia, 'ontem' => date('Y-m-d', strtotime("$dia -1 day")), 'total' => ['vendas' => $vendas, 'valor' => $vendas * 180.0, 'coletado' => true], 'anterior' => ['vendas' => 30, 'valor' => 5400.0, 'coletado' => true],
        'eventos' => $vendas ? [['nome' => 'Festival Exemplo', 'vendas' => $vendas, 'valor' => $vendas * 180.0], ['nome' => 'Baile Exemplo', 'vendas' => 0, 'valor' => 0.0]] : [],
        'atualizado' => "$dia 15:42:00", 'faltando' => [], 'opcoes' => ['eventos' => [], 'contas' => []], 'evento' => null, 'conta' => null];
    if ($hora !== false) $v['hora'] = $hora;
    return $v;
}
/** Só o corpo da página: o CSS também fala "class" e "cols". */
function corpo(array $v): string { return explode('</style>', renderVendasDoDia($v, HOJE), 2)[1]; }
function tela($hora, int $vendas = 10, string $dia = HOJE): string { return corpo(dado($hora, $vendas, $dia)); }
function texto(string $h): string { return html_entity_decode(trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/<(?=[a-z\/])/i', ' <', $h)))), ENT_QUOTES, 'UTF-8'); }
function tem(string $h, string $s): bool { return strpos(texto($h), $s) !== false; }
function colunas(string $h): array { preg_match('/<div class="cols"[^>]*>(.*?)<\/div>/s', $h, $m); preg_match_all('/<i\b[^>]*><\/i>/', $m[1] ?? '', $c); return $c[0]; }
/** Da "Venda por venda" para baixo; o "Por evento", acima, também tem botão. */
function lista(string $h): string { return explode('<h2>Venda por venda</h2>', $h, 2)[1] ?? ''; }
/** O quadro "Por evento" em duas partes: [à vista, atrás do botão]. */
function porEvento(string $h): array { $q = preg_split('/<h2>(Venda por venda|Ainda não coletado)/', substr($h, strrpos($h, 'Por evento')), 2)[0]; return explode('<details', $q, 2) + [1 => '']; }
function venda(string $h, int $i): string { preg_match_all('/<li class="v.*?<\/li>/s', $h, $m); return $m[0][$i] ?? ''; }

// ---- sem as horas: a tela de sempre
$antes = tela(false);
vale('sem a chave: avisos de sempre, sem gráfico e sem lista', tem($antes, 'A hora de cada compra não é guardada.') && tem($antes, 'o painel não guarda a hora da venda.') && !colunas($antes) && venda($antes, 0) === '');
vale('chave nula vale o mesmo que chave ausente', tela(null) === $antes);

// ---- dia sem coleta por hora: aviso, nunca zero
$h = tela(['coletado' => false, 'lido' => null, 'horas' => array_fill(0, 24, 0), 'melhor' => null, 'linhas' => [], 'sem_hora' => 10, 'ate' => null]);
vale('sem coleta: aviso no lugar do gráfico e da lista', tem($h, 'Ainda não coletado') && tem($h, 'Melhor hora ainda não coletado') && !colunas($h) && venda($h, 0) === '' && !tem($h, 'Nenhuma venda'));
vale('sem coleta: não diz mais que o painel não guarda', !tem($h, 'não é guardada') && !tem($h, 'não guarda') && tem($h, 'ontem inteiro'));

// ---- dia normal
$h = tela(hora()); $t = texto($h);
vale('topo: diferença até a mesma hora', tem($h, '▲ 4 a mais que ontem até as 15h') && tem($h, 'Ontem até as 15h: 6 vendas') && !tem($h, 'ontem inteiro') && !tem($h, 'Hoje até as 15h'));
vale('melhor hora preenchida', tem($h, 'Melhor hora 14h 5 vendas') && !tem($h, 'não coletado'));
vale('blocos na ordem do desenho', ($a = strpos($t, 'Vendas por hora')) !== false && $a < ($b = strpos($t, 'Compras por hora')) && $b < ($c = strpos($t, 'Por evento')) && $c < strpos($t, 'Venda por venda') && substr_count($t, 'Por evento') === 1);
$c = colunas($h);
vale('24 colunas, de 0h a 23h', count($c) === 24 && strpos($c[0], 'title="0h: 1 venda"') !== false && strpos($c[15], 'title="15h: 2 vendas"') !== false);
vale('a maior hora enche a altura e leva o número', strpos($c[14], 'height:100.0%') !== false && strpos($c[14], 'data-v="5"') !== false && strpos($c[9], 'height:40.0%') !== false && strpos($c[9], 'data-v') === false);
vale('hora lida sem venda tem base; a que não chegou fica vazia', $c[10] === '<i></i>' && $c[16] === '<i class="f"></i>' && $c[23] === '<i class="f"></i>' && tem($h, 'Horas que ainda não chegaram ficam vazias.'));
vale('eixo de 00h a 23h, na coluna certa', tem($h, '00h 06h 12h 18h 23h') && strpos($h, 'grid-column:1">00h') !== false && strpos($h, 'grid-column:24">23h') !== false);
vale('gráfico descrito para leitor de tela', strpos($h, 'aria-label="Compras por hora. 0h: 1 venda, 9h: 2 vendas, 14h: 5 vendas, 15h: 2 vendas"') !== false);
vale('linha da venda: hora, evento, origem e valor', texto(venda($h, 0)) === '15h hoje Festival Exemplo Nova Campanha A · Anúncio: Vídeo 1 R$ 180,00');
vale('selo Nova só na venda nova', substr_count($h, '>Nova<') === 1 && strpos(venda($h, 0), 'class="v novo"') !== false && strpos(venda($h, 1), 'novo') === false);
vale('duas vendas juntas: quantas são e o valor somado', tem(venda($h, 1), 'R$ 360,00 2 vendas') && !tem(venda($h, 2), '1 venda'));
vale('rodapé: a hora, não o minuto, e só venda ligada a anúncio', tem($h, 'A Meta informa a hora da venda, não o minuto, e só entram vendas que ela ligou a um anúncio.') && !tem($h, 'não guarda') && !tem($h, 'dia anterior fechado'));
preg_match('/<header.*?<\/h1>/s', $h, $x); preg_match('/<header.*?<\/h1>/s', $antes, $y);
vale('começo da faixa azul igual ao de antes', $x[0] === $y[0] && $x[0] !== '');

// ---- comparação até a mesma hora
$ate = function ($hj, $on, $hr = 15) { return hora(['ate' => ['hora' => $hr, 'hoje' => $hj, 'ontem' => $on]]); };
vale('menos que ontem', tem(tela($ate(10, 12)), '▼ 2 a menos que ontem até as 15h') && strpos(tela($ate(10, 12)), 'class="cmp menos"') !== false);
vale('igual a ontem', tem(tela($ate(10, 10)), '= o mesmo número de ontem até as 15h'));
vale('uma venda ontem, à 1h', tem(tela($ate(10, 1, 1)), 'Ontem até a 1h: 1 venda'));
vale('total maior que a conta até a hora: mostra os dois lados', tem(tela($ate(8, 6)), '▲ 2 a mais que ontem até as 15h') && tem(tela($ate(8, 6)), 'Ontem até as 15h: 6 vendas · Hoje até as 15h: 8'));
$h = tela(hora(['ate' => null]));
vale('sem a comparação por hora: a de sempre', tem($h, '▼ 20 a menos que ontem inteiro') && tem($h, 'Ontem fechou com 30 vendas') && tem($h, 'Comparação com o dia anterior fechado. A Meta informa'));
vale('mesmo número no dia inteiro: hoje e dia passado', tem(tela(false, 30), '= o mesmo número de ontem inteiro') && tem(tela(false, 30, '2026-12-23'), '= o mesmo número do dia anterior')
    && tem(tela(hora(['ate' => null]), 30, '2026-12-23'), '= o mesmo número do dia anterior'));

// ---- venda sem valor, origem que faltou, nomes com aspas e sinais
$h = tela(hora(['linhas' => [linha(['valor' => null]), linha(['valor' => 0.0, 'vendas' => 2]), linha(['campanha' => '', 'anuncio' => '']), linha(['anuncio' => '']), linha(['campanha' => '']), linha(['evento' => ''])]]));
vale('venda sem valor: diz que falta, nunca R$ 0,00', tem(venda($h, 0), 'valor ainda não coletado') && tem(venda($h, 1), 'valor ainda não coletado 2 vendas') && strpos(venda($h, 0) . venda($h, 1), 'R$') === false);
vale('origem que faltou é dita', tem(venda($h, 2), 'Sem origem informada') && tem(venda($h, 3), 'Campanha A · Anúncio não informado') && tem(venda($h, 4), 'Exemplo Anúncio: Vídeo 1') && tem(venda($h, 5), 'Evento não informado'));
$ruim = ['evento' => 'Baile "do" Zé & Cia <b>', 'campanha' => "Copa d'Água >> 50%", 'anuncio' => '<script>alert("x")</script> [18+] #1'];
$h = tela(hora(['linhas' => [linha($ruim + ['comprador' => 'Fulano Inventado'])]])); $l = venda($h, 0);
vale('aspas e sinais saem escapados e legíveis', strpos($h, '<script>alert') === false && strpos($l, 'Baile &quot;do&quot; Zé &amp; Cia &lt;b&gt;') !== false && strpos($l, 'Copa d&#039;Água &gt;&gt; 50%') !== false && tem($l, $ruim['campanha'] . ' · Anúncio: ' . $ruim['anuncio']));
vale('nunca mostra nome de comprador', !tem($h, 'Fulano'));

// ---- lista comprida
$muitas = function (int $n, int $cada = 1) { return hora(['linhas' => array_map(function ($i) use ($cada) { return linha(['anuncio' => "Anúncio $i", 'vendas' => $cada]); }, range(1, $n))]); };
$h = lista(tela($muitas(12, 2))); preg_match('/<details.*?<\/details>/s', $h, $d);
vale('7 linhas à vista e o resto num toque', substr_count($h, '<li class="v') === 12 && substr_count($d[0] ?? '', '<li class="v') === 5 && strpos($d[0], 'Anúncio 8') !== false && strpos($d[0], 'Anúncio 7') === false);
vale('o botão conta vendas, não linhas', tem($d[0], 'Ver as outras 10 vendas'));
vale('faltando uma só', tem(tela($muitas(8)), 'Ver a outra venda'));
vale('com 7 linhas não há botão', strpos(lista(tela($muitas(7))), '<details') === false);

// ---- por evento: quem não vendeu fica atrás do botão
$comEventos = function (array $eventos, array $troca = [], $hora = null) { $v = $troca + dado($hora ?? hora()); $v['eventos'] = array_map(function ($e) { return ['nome' => $e[0], 'vendas' => $e[1], 'valor' => $e[2]]; }, $eventos); return corpo($v); };
$cinco = [['Festival', 9, 1620.0], ['Baile sem valor', 1, 0.0], ['Zerado "A"', 0, 0.0], ['Zerado B', 0, 0.0], ['Zerado C', 0, 0.0]];
[$vista, $atras] = porEvento($comEventos($cinco));
vale('à vista só quem vendeu, mesmo sem o valor', tem($vista, 'Festival 9 vendas R$ 1.620,00') && tem($vista, 'Baile sem valor 1 venda valor ainda não coletado') && !tem($vista, 'Zerado') && !tem($vista, 'Nenhum evento'));
vale('os outros no botão, com a conta certa', tem('<details' . $atras, 'Ver os outros 3 eventos, sem venda') && tem($atras, 'Zerado "A" 0 vendas') && tem($atras, 'Zerado C 0 vendas') && !tem($atras, 'Baile'));
vale('um evento só sem venda', tem(tela(hora()), 'Ver o outro evento, sem venda'));
vale('todos venderam: sem botão', porEvento($comEventos(array_slice($cinco, 0, 2)))[1] === '');
[$vista, $atras] = porEvento($comEventos(array_slice($cinco, 2)));
vale('ninguém vendeu: uma frase e o botão com todos', tem($vista, 'Nenhum evento com venda até agora.') && !tem($vista, 'Zerado') && tem($atras, 'Ver os 3 eventos sem venda') && substr_count($atras, 'class="gr"') === 3);
vale('ninguém vendeu num dia passado', tem($comEventos(array_slice($cinco, 2), ['dia' => '2026-12-23']), 'Nenhum evento com venda neste dia.') && tem($comEventos([$cinco[2]]), 'Ver o evento sem venda'));
[$vista, $atras] = porEvento($comEventos([$cinco[2]], ['evento' => 7]));
vale('evento escolhido no filtro aparece mesmo zerado', tem($vista, 'Zerado "A" 0 vendas R$ 0,00') && !tem($vista, 'Nenhum evento') && $atras === '');
vale('dia sem a hora: os sem venda também ficam no botão', porEvento($comEventos($cinco, [], ['coletado' => false]))[1] !== '');
vale('sem a chave: todos à vista, como antes', strpos($antes, '<details') === false && tem($antes, 'Baile Exemplo 0 vendas'));

// ---- ticket médio
$ticket = function (array $total, $hora) { $v = dado($hora); $v['total'] = $total + ['coletado' => true]; return corpo($v); };
vale('dia lido e sem venda: traço', tem($ticket(['vendas' => 0, 'valor' => 0.0], hora()), 'Ticket médio — Total') && tem($ticket(['vendas' => 0, 'valor' => 0.0], ['coletado' => false]), 'Ticket médio — Total'));
vale('venda sem valor ou dia sem total: ainda não coletado', tem($ticket(['vendas' => 3, 'valor' => 0.0], hora()), 'Ticket médio ainda não coletado') && tem($ticket(['vendas' => 0, 'valor' => 0.0, 'coletado' => false], hora()), 'Ticket médio ainda não coletado'));
vale('com venda e valor: a conta', tem(tela(hora()), 'Ticket médio R$ 180,00'));
vale('sem a chave, o ticket fica como antes', tem($ticket(['vendas' => 0, 'valor' => 0.0], false), 'Ticket médio ainda não coletado'));

// ---- vendas que ainda não vieram com hora
$h = tela(hora(['sem_hora' => 3]));
vale('sem hora: diz quantas', tem($h, '3 vendas deste dia ainda estão sem hora.') && tem(tela(hora(['sem_hora' => 1])), '1 venda deste dia ainda está sem hora.') && !tem(tela(hora()), 'sem hora'));
$h = tela(hora(['horas' => horas([]), 'melhor' => null, 'linhas' => [], 'sem_hora' => 10, 'ate' => null]));
vale('todas sem hora: não diz que não houve venda', tem($h, '10 vendas deste dia ainda estão sem hora.') && tem($h, 'Melhor hora — 10 vendas ainda sem hora') && !tem($h, 'Nenhuma venda hoje') && !tem($h, 'Nenhuma venda até'));
vale('todas sem hora: o gráfico, sem coluna, diz só isso', tem($h, '23h Nenhuma venda com hora até agora. Por evento'));
$h = tela(hora(['melhor' => null, 'sem_hora' => 5, 'ate' => null]), 15); $c = colunas($h);
vale('quadro sem melhor hora: diz quantas faltam', tem($h, 'Melhor hora — 5 vendas ainda sem hora Vendas por hora'));
vale('o gráfico diz ao lado dele quantas ficaram de fora', tem($h, '23h 5 vendas ainda sem hora não aparecem aqui. Horas que ainda não chegaram ficam vazias. Por evento'));
vale('sem melhor hora no quadro, as colunas e o número da maior continuam: é a escala do gráfico', $c === colunas(tela(hora())) && strpos($c[14], 'data-v="5"') !== false);
$h = tela(hora(['sem_hora' => 1, 'ate' => null]), 11);
vale('com melhor hora e uma sem hora: o gráfico avisa do mesmo jeito', tem($h, 'Melhor hora 14h 5 vendas') && tem($h, '23h 1 venda ainda sem hora não aparece aqui. Horas que ainda não chegaram ficam vazias.'));
$h = tela(hora(['sem_hora' => 2, 'lido' => '2026-12-11 03:10:00', 'ate' => null]), 12, '2026-12-10');
vale('dia passado: o gráfico diz quantas ficaram de fora, sem prometer que a hora vem', tem($h, '23h 2 vendas sem hora não aparecem aqui. Por evento'));

// ---- dia vazio
$vazio = ['horas' => horas([]), 'melhor' => null, 'linhas' => [], 'ate' => ['hora' => 15, 'hoje' => 0, 'ontem' => 0]];
$h = tela(hora($vazio), 0); $c = colunas($h);
vale('dia vazio: 24 colunas sem nenhuma venda', count($c) === 24 && !preg_grep('/class="m|height/', $c) && $c[15] === '<i></i>' && $c[16] === '<i class="f"></i>');
vale('dia vazio: diz que ainda não houve venda', tem($h, 'Melhor hora — Nenhuma venda até agora') && tem($h, 'Nenhuma venda hoje até agora') && tem($h, '= o mesmo número de ontem até as 15h') && strpos($h, '<ul') === false);

// ---- a hora chegou antes do total: o topo diz que o dia não foi coletado, então o resto não pode dizer que não houve venda
$semTotal = function (array $h) { $v = dado($h, 0); $v['total'] = ['vendas' => 0, 'valor' => 0.0, 'coletado' => false]; $v['eventos'] = []; return corpo($v); };
$h = $semTotal(hora($vazio)); $h2 = $semTotal(hora());
vale('sem o total do dia: aviso, nunca "nenhuma venda"', tem($h, 'Melhor hora ainda não coletado') && tem($h, 'O painel ainda não tem a hora das vendas deste dia.') && !tem($h, 'Nenhuma venda') && !colunas($h));
vale('sem o total do dia: nada de lista nem de comparação', !colunas($h2) && venda($h2, 0) === '' && !tem($h2, 'até as 15h'));

// ---- dia passado
$h = tela(hora(['lido' => HOJE . ' 03:10:00', 'ate' => null]), 10, '2026-12-23'); $c = colunas($h);
vale('ontem: sem "hoje" e sem hora por chegar', tem(venda($h, 0), '15h ontem') && !preg_match('/\bhoje\b/', texto(explode('Vendas por hora', $h, 2)[1])) && $c[23] === '<i></i>' && !tem($h, 'não chegaram'));
vale('dia mais antigo leva a data', tem(venda(tela(hora(['ate' => null]), 10, '2026-12-20'), 0), '15h 20/12'));
$h = tela(hora(['lido' => '2026-12-23 22:10:00', 'ate' => null]), 10, '2026-12-23'); $c = colunas($h);
vale('dia passado lido pela metade: as últimas horas ficam vazias', $c[22] === '<i></i>' && $c[23] === '<i class="f"></i>' && tem($h, 'Horas que não chegaram ficam vazias.'));
$h = tela(hora(['ate' => ['hora' => 15, 'hoje' => 9, 'ontem' => 6]]), 10, '2026-12-23');
vale('comparação por hora num dia passado', tem($h, '▲ 3 a mais que o dia anterior até as 15h') && tem($h, 'Dia anterior até as 15h: 6 vendas · Neste dia até as 15h: 9'));
$h = tela(['coletado' => false, 'lido' => null, 'horas' => array_fill(0, 24, 0), 'melhor' => null, 'linhas' => [], 'sem_hora' => 10, 'ate' => null], 10, '2026-12-10');
vale('dia passado sem as horas: diz que não foi coletado, sem prometer que vem', tem($h, 'Melhor hora não coletado') && tem($h, 'Não coletado O painel não tem a hora das vendas deste dia.')
    && tem($h, 'A hora de cada compra deste dia não foi coletada.') && tem($h, 'Cada compra, com o anúncio de onde veio, não foi coletada.') && !preg_match('/\bainda\b/iu', texto($h)));
foreach ([[1, '1 venda deste dia está sem hora. Já conta'], [2, '2 vendas deste dia estão sem hora. Já contam']] as [$n, $frase]) {
    $h = tela(hora(['sem_hora' => $n, 'lido' => '2026-12-11 03:10:00', 'ate' => null]), 10, '2026-12-10');
    vale("dia passado com $n sem hora: conta no total, sem prometer que a hora vem", tem($h, $frase) && !preg_match('/\bainda\b/iu', texto($h)));
}
$h = tela(hora(['linhas' => [], 'melhor' => null, 'horas' => horas([]), 'sem_hora' => 10, 'lido' => '2026-12-11 03:10:00', 'ate' => null]), 10, '2026-12-10');
vale('dia passado com todas sem hora: idem na melhor hora', tem($h, 'Melhor hora — 10 vendas sem hora') && !preg_match('/\bainda\b/iu', texto($h)));
$passadoSemTotal = function (array $hora): string { $v = dado($hora, 0, '2026-12-10'); $v['total'] = ['vendas' => 0, 'valor' => 0.0, 'coletado' => false]; $v['eventos'] = []; return corpo($v); };
$alto = 'Ainda não coletado O painel ainda não recebeu as compras deste dia.'; $h = $passadoSemTotal(hora(['coletado' => false, 'lido' => null, 'horas' => horas([]), 'melhor' => null, 'linhas' => [], 'ate' => null]));
vale('dia passado sem o total nem as horas: a página toda diz "ainda", como no alto', tem($h, $alto) && tem($h, 'Melhor hora ainda não coletado') && tem($h, 'O painel ainda não tem a hora das vendas deste dia.') && tem($h, 'ainda não foi coletada.'));
$h = $passadoSemTotal(hora(['lido' => '2026-12-11 03:10:00', 'horas' => horas([]), 'melhor' => null, 'linhas' => [], 'ate' => null]));
vale('dia passado já lido e sem o total: as horas não prometem que vêm', tem($h, $alto) && tem($h, 'Melhor hora não coletado') && tem($h, 'Não coletado O painel não tem a hora das vendas deste dia.')
    && tem($h, 'A hora de cada compra deste dia não foi coletada.') && tem($h, 'Cada compra, com o anúncio de onde veio, não foi coletada.') && !preg_match('/\bainda\b/iu', explode('A hora de cada compra', texto($h), 2)[1]));
$v = dado(hora(), 10, '2026-12-10'); unset($v['hora']); $h = corpo($v);
vale('sem a chave, dia passado fica como antes', tem($h, 'Melhor hora ainda não coletado') && tem($h, 'A hora de cada compra não é guardada.'));
vale('sem saber até quando leu, nenhuma hora vira zero', !in_array('<i></i>', colunas(tela(hora(['lido' => null]))), true));

// ---- picos de dois dígitos vizinhos não encavalam
$c = colunas(tela(hora(['horas' => horas([14 => 12, 15 => 12, 18 => 12]), 'lido' => HOJE . ' 20:00:00'])));
vale('picos vizinhos: um número só', strpos($c[14], 'data-v="12"') !== false && strpos($c[15], 'data-v') === false && strpos($c[18], 'data-v="12"') !== false);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
