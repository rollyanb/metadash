<?php
// includes/client_report.php — relatório ao vivo do cliente (link público por token).
// Os números vêm prontos de report.php; aqui só se apresenta. Sem recomendações
// internas (do gargalo o cliente vê só o fato) e sem cor de julgamento: verde é
// faturamento/resultado positivo; vermelho é ROI negativo e a maior queda do funil.
require_once __DIR__ . '/event_report.php';
require_once __DIR__ . '/event_report_html.php';
require_once __DIR__ . '/tax_accounts.php';
require_once __DIR__ . '/client_event_view.php';

const CLIENT_COLOR_LEGEND = [
    ['spend',   'Grafite',  'Investimento e demais números'],
    ['revenue', 'Verde',    'Faturamento e retorno positivo'],
    ['alert',   'Vermelho', 'Apenas retorno (ROI) negativo'],
    ['accent',  'Azul',     'Títulos, botões e gráfico de leads'],
    ['gold',    'Dourado',  'Acabamento; não indica resultado'],
];

/**
 * Partes do link de evento: fases, funil de vendas com gargalo, funil de captação e se a entrega está completa.
 * Gasto e leads vêm de campaign_conversion_snapshots; impressões e cliques, de campaign_snapshots (outra coleta).
 */
function crEventoExtras($db, int $eventId, array $ids, string $de, string $ate, bool $tudo = false): array {
    $o = ['fases' => [], 'funil' => [], 'diagnostico' => [], 'captacao' => [], 'link_clicks' => null, 'landing_views' => null, 'sem_entrega' => false];
    if (!$ids) return $o;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $args = array_merge($ids, [$de, $ate]);
    $onde = "campaign_id IN ($ph) AND snapshot_date BETWEEN ? AND ?";
    $camps = $db->fetchAll("SELECT campaign_id, campaign_name, objective, status FROM event_campaigns WHERE event_id=? ORDER BY objective, campaign_name", [$eventId]);

    $conv = []; $entrega = [];
    foreach ($db->fetchAll("SELECT campaign_id, SUM(spend) spend, SUM(purchases) purchases, SUM(leads) leads, SUM(revenue) revenue
                            FROM campaign_conversion_snapshots WHERE $onde GROUP BY campaign_id", $args) as $r) $conv[$r['campaign_id']] = $r;
    foreach ($db->fetchAll("SELECT campaign_id, SUM(impressions) impressions, SUM(clicks) clicks
                            FROM campaign_snapshots WHERE $onde GROUP BY campaign_id", $args) as $r) $entrega[$r['campaign_id']] = $r;
    // Dia fechado com gasto e sem entrega coletada: impressões e CPM do período sairiam errados.
    // Hoje fica de fora, porque as duas coletas rodam em horas diferentes.
    $buraco = $db->fetch("SELECT COUNT(*) n FROM campaign_conversion_snapshots c WHERE c.campaign_id IN ($ph)
                          AND c.snapshot_date BETWEEN ? AND ? AND c.snapshot_date < ? AND c.spend > 0
                          AND NOT EXISTS (SELECT 1 FROM campaign_snapshots s WHERE s.campaign_id = c.campaign_id
                          AND s.snapshot_date = c.snapshot_date AND s.impressions > 0)", array_merge($args, [date('Y-m-d')]));
    $o['sem_entrega'] = (int)($buraco['n'] ?? 0) > 0;
    // CPM usa o gasto da mesma coleta das impressões
    $g = $db->fetch("SELECT SUM(spend) g FROM campaign_snapshots WHERE $onde", $args);
    $o['gasto_entrega'] = (float)($g['g'] ?? 0);

    $porCamp = []; $comDado = [];
    foreach ($camps as $c) {
        $id = $c['campaign_id'];
        if (empty($conv[$id]) || ($conv[$id]['spend'] <= 0 && $conv[$id]['leads'] <= 0 && $conv[$id]['purchases'] <= 0)) continue;   // sem atividade no período
        $porCamp[$id] = $conv[$id] + ($o['sem_entrega'] ? [] : ($entrega[$id] ?? []));
        $comDado[] = $c;
    }
    $o['fases'] = rFases($comDado, $porCamp);

    // clique no link e página: null se a coluna não existe ou algum dia não foi coletado
    $soma = function (array $lista) use ($db, $de, $ate) {
        if (!$lista) return [null, null];
        $q = implode(',', array_fill(0, count($lista), '?'));
        try {
            $r = $db->fetch("SELECT COUNT(*) n, COUNT(link_clicks) c, COUNT(landing_views) v, SUM(link_clicks) sc, SUM(landing_views) sv
                             FROM campaign_conversion_snapshots WHERE campaign_id IN ($q) AND snapshot_date BETWEEN ? AND ?", array_merge($lista, [$de, $ate]));
        } catch (PDOException $e) { return [null, null]; }
        if (!$r || !$r['n']) return [null, null];
        return [$r['c'] == $r['n'] ? (int)$r['sc'] : null, $r['v'] == $r['n'] ? (int)$r['sv'] : null];
    };
    [$o['link_clicks'], $o['landing_views']] = $soma($ids);
    $o['tela'] = evLinkDados($db, $eventId, $ids, $de, $ate, $tudo) + ['cliques' => $o['link_clicks']];

    [$funil, $diag] = evFunilEvento($db, $eventId, $de, $ate);
    // para o cliente, do gargalo vai só o fato: sem hipóteses, tarefas nem vendas da bilheteria
    foreach ($diag['perdas'] ?? [] as $k => $perda)
        $diag['perdas'][$k]['blocos'] = array_values(array_filter($perda['blocos'], function ($b) { return $b[0] === 'Fato'; }));
    if (($funil['carrinho'] ?? 0) > 0 || ($funil['compras'] ?? 0) > 0) { $o['funil'] = $funil; $o['diagnostico'] = $diag; }

    $cap = []; $leads = 0;
    foreach ($camps as $c) {
        $r = $conv[$c['campaign_id']] ?? null;
        if (!$r || (($c['objective'] ?? '') !== 'OUTCOME_LEADS' && $r['leads'] <= 0)) continue;
        $cap[] = $c['campaign_id']; $leads += (int)$r['leads'];
    }
    [$cl, $pg] = $soma($cap);
    $ant = null;
    foreach ([['Cliques no link (captação)', $cl], ['Abriu a página', $pg], ['Cadastro', $leads]] as $e) {
        if (!$e[1]) continue;
        $pct = $ant && $e[1] <= $ant ? number_format($e[1] / $ant * 100, 1, ',', '.') . '% da etapa anterior' : '';
        $o['captacao'][] = [$e[0], (int)$e[1], $pct];
        $ant = $e[1];
    }
    if (count($o['captacao']) < 2) $o['captacao'] = [];
    return $o;
}

function crLegenda(bool $temQueda): array {
    $l = CLIENT_COLOR_LEGEND;
    if ($temQueda) $l[2][2] = 'Retorno (ROI) negativo e, no funil, a maior queda';
    return $l;
}

function crCompare($show, $v) {
    return ($show && $v !== null) ? ($v >= 0 ? '+' : '-') . number_format(abs($v), 1, ',', '.') . '% vs período anterior' : null;
}

/** $x: variáveis calculadas por report.php. */
function clientReportData(array $x) {
    $s = $x['spend']; $rev = $x['revenue']; $p = $x['purchases']; $l = $x['leads'];
    $tt = (float)($x['tiktok'] ?? 0);           // já incluído em $s; não paga o imposto da Meta
    $tax = calcMetaTaxParcial((float)$s - $tt, (float)($x['isento'] ?? 0), !empty($x['escopo_isento']));
    if ($tt > 0) $tax['total_geral'] += $tt;
    $tax = aplicarImpostoCartao($tax, (float)($x['pct_cartao'] ?? 0));
    $cartao = (float)($tax['cartao'] ?? 0);
    $sem = semQuadroImposto($tax);
    $taxCards = [
        ['Valor gasto em anúncios', rMoney($s), 'Valor que vai para a divulgação', 'ink'],
        ['Valor gasto em imposto', rMoney($tax['total']), 'ISS ' . rMoney($tax['iss']) . ' · PIS e COFINS ' . rMoney($tax['pis_cofins']), 'ink'],
        ['Total com impostos', rMoney($tax['total_geral']), 'Gasto em anúncios + impostos', 'ink'],
    ];
    if ($sem) $taxCards = [$taxCards[0]];
    $partes = partesContaMista($tax, (float)$s - $tt);
    if ($partes) $taxCards = [
        ['Anúncios em dólar', rMoney($partes['dolar']), 'Sem imposto da Meta', 'ink'],
        ['Anúncios em real', rMoney($partes['real']), 'Parte com imposto', 'ink'],
        ['Valor gasto em imposto', rMoney($partes['imposto']), 'Só sobre a parte em real', 'ink'],
        ['Total com impostos', rMoney($tax['total_geral']), $tt > 0 ? 'Dólar + real + TikTok + imposto' : 'Dólar + real + imposto', 'ink'],
    ];
    if ($cartao > 0) {
        $partes = null;
        $taxCards = array_map(function ($c) { return [$c[0], $c[1], $c[2], 'ink']; }, cartoesImpostoCartao($tax, (float)$s - $tt, $tt > 0));
        if ($tt > 0 && $tax['total'] <= 0) $taxCards[0][1] = rMoney($s);
    }
    // misto com cartão são 6 cartões: TikTok depois dos anúncios e legenda curta para não cortar
    if ($tt > 0) array_splice($taxCards, count($taxCards) === 5 ? 2 : 1, 0, [['TikTok Ads', rMoney($tt), count($taxCards) === 5 ? 'Sem imposto' : 'Já incluído no gasto, sem imposto', 'ink']]);
    $sub = function ($cmp, $else) { return $cmp ?: $else; };
    $cFat  = ['Faturamento', rMoney($rev), $sub(crCompare($x['show'], $x['cmp']['revenue']), 'Valor das compras (pixel)'), $rev > 0 ? 'revenue' : 'ink'];
    $cVen  = ['Vendas', rInt($p), $x['cpa'] > 0 ? rMoney($x['cpa']) . ' por venda' : 'Compras registradas', 'ink'];
    if ($cartao > 0) $legInv = $tax['total'] > 0
        ? 'Imposto: cartão ' . rMoney($cartao) . ' (dólar) e Meta ' . rMoney($tax['total']) . ' (real)'
        : 'Imposto do cartão ' . rMoney($cartao);
    else $legInv = 'Imposto ' . rMoney($tax['total']) . (partesContaMista($tax, (float)$s - $tt) ? ' (só sobre o real)' : '');
    $cInv  = ['Investimento', rMoney($s), $s > 0 && !$sem ? $legInv : 'Gasto em anúncios', 'ink'];
    $cRoas = ['ROAS', $x['roas'] > 0 ? rX($x['roas']) : '—', $sem ? 'Faturamento ÷ gasto em anúncios' : 'Faturamento ÷ gasto, sem imposto', 'ink'];
    $cLead = ['Leads', rInt($l), $x['cpl'] > 0 ? rMoney($x['cpl']) . ' por lead' : 'Cadastros captados', 'ink'];
    $cCli  = ['Cliques', rInt($x['clicks']), 'Cliques nos anúncios', 'ink'];
    $cImp  = ['Impressões', rInt($x['impressions']), $sub(crCompare($x['show'], $x['cmp']['impressions']), 'Exibições dos anúncios'), 'ink'];

    if ($rev > 0 || $p > 0) { $main = [$cFat, $cVen, $cInv, $cRoas]; $extra = []; if ($l > 0) $extra[] = $cLead; }
    else                    { $main = [$cInv, $cLead, $cImp, $cCli]; $extra = []; }

    $delivery = [];
    if ($rev > 0 || $p > 0) { $delivery[] = $cImp; $delivery[] = $cCli; }
    $delivery[] = ['CTR', $x['ctr'] > 0 ? rPct($x['ctr']) : '—', 'Cliques a cada 100 exibições', 'ink'];
    $delivery[] = ['CPM', $x['cpm'] > 0 ? rMoney($x['cpm']) : '—', 'Custo por mil exibições', 'ink'];
    if ($x['freq'] > 0) $delivery[] = ['Frequência', number_format($x['freq'], 1, ',', '.') . 'x', rInt($x['reachCount']) . ' pessoas alcançadas', 'ink'];

    // funil: [etapa, quantidade, detalhe]. Percentual acima de 100% (diferença de pixel) é omitido.
    $funnel = [];
    $top = $x['clicks'] > 0 ? ['Cliques', $x['clicks']] : ['Visitas', $x['views']];
    $steps = [$top, ['Adição ao carrinho', $x['addToCart']], ['Início de checkout', $x['checkout']], ['Compras', $p]];
    if ($x['addToCart'] > 0 || $x['checkout'] > 0 || $p > 0) {
        $prev = 0;
        foreach ($steps as $st) {
            if ($st[1] <= 0) continue;
            $pct = $prev > 0 ? $st[1] / $prev * 100 : 0;
            $funnel[] = [$st[0], $st[1], ($pct > 0 && $pct <= 100) ? number_format($pct, 1, ',', '.') . '% da etapa anterior' : ''];
            $prev = $st[1];
        }
    }

    $daily = [];
    foreach ($x['daily'] as $d) $daily[] = ['date' => $d['snapshot_date'], 'm' => rDerived([
        'spend' => $d['spend'], 'revenue' => $d['revenue'], 'purchases' => $d['purchases'], 'leads' => $d['leads'],
        'impressions' => $d['impressions'], 'clicks' => $d['clicks']]) + ['add_to_cart' => (int)$d['add_to_cart']]
        + (!empty($d['tiktok']) ? ['tiktok' => (float)$d['tiktok']] : [])
        + (!empty($d['isento']) ? ['isento' => (float)$d['isento']] : [])
        + ($cartao > 0 ? ['pct' => (float)$tax['pct']] : [])];

    // link de evento: sem impressões coletadas, nada de zero na tela
    $ev = $x['evento'] ?? null;
    $funilEvento = [];
    if ($ev) {
        if ($x['impressions'] <= 0) {
            $delivery = [];
            if ($ev['link_clicks']) $delivery[] = ['Cliques no link (evento todo)', rInt($ev['link_clicks']), 'Todas as campanhas do evento', 'ink'];
            if ($ev['landing_views']) $delivery[] = ['Aberturas da página', rInt($ev['landing_views']), 'Todas as campanhas do evento', 'ink'];
            if (!($rev > 0 || $p > 0)) {
                $main = [$cInv, $cLead];
                if ($x['cpl'] > 0) { $main[1] = ['Leads', rInt($l), 'Cadastros captados', 'ink']; $main[] = ['Custo por lead', rMoney($x['cpl']), 'Gasto em anúncios ÷ leads', 'ink']; }
                $extra = [];
            } else $main = [$cFat, $cVen, $cInv, $cRoas];
        }
        $funnel = [];               // link de evento não usa o funil antigo (misturava campanhas)
        if ($ev['funil']) {
            $funilEvento = ['funil' => $ev['funil'], 'diagnostico' => $ev['diagnostico']];
            $funnel = []; $ant = null;
            foreach (evFunilCinco($ev['funil']) as $i => $v) {
                if ($v === null) continue;
                $funnel[] = [['Clique no link', 'Abriu a página', 'Carrinho', 'Início do checkout', 'Compra'][$i], $v,
                    $ant && $v <= $ant ? number_format($v / $ant * 100, 1, ',', '.') . '% da etapa anterior' : ''];
                $ant = $v;
            }
        }
    }

    $period = ($x['all'] ? 'Campanha completa: ' : '') . rDate($x['dateStart']) . ' a ' . rDate($x['dateEnd']);
    $updated = $x['syncedAt'] ? date('d/m/Y \à\s H:i', strtotime($x['syncedAt'])) : 'sem dados no período';
    $info = [['Período', $period]];
    if ($x['eventDate']) $info[] = ['Data do evento', rDate($x['eventDate'])];
    $info[] = ['Dados atualizados em', $updated];

    $glossary = [
        ['Investimento', $sem ? 'Valor gasto nos anúncios no período.' : 'Valor gasto nos anúncios no período, antes dos impostos.'],
        ['Impostos da Meta', 'ISS 2,90%, PIS 1,65% e COFINS 7,60% sobre o total cobrado (12,15%), calculados a partir do gasto, como a Meta faz na fatura.'],
        ['Faturamento', 'Valor das compras registradas pelo pixel e atribuídas aos anúncios.'],
        ['ROAS', 'Quantos reais de faturamento voltaram para cada real gasto.' . ($sem ? '' : ' Aparece sem imposto e com imposto.')],
        ['ROI', 'Quanto sobrou sobre o gasto: (faturamento - gasto) ÷ gasto. Desconta só mídia' . ($sem ? '' : ' e imposto') . ', não outros custos do evento.'],
        ['CTR e CPM', 'CTR: cliques a cada 100 exibições. CPM: custo de mil exibições.'],
        ['Funil', 'Etapas registradas pelo pixel no site de vendas. As contagens podem não ser exatamente sequenciais.'],
    ];

    if ($sem) array_splice($glossary, 1, 1);
    if ($partes) $glossary[1][1] .= ' Incide só sobre a parte paga em real.';
    if ($cartao > 0) {
        $g = ['Imposto do cartão', fmtPct($tax['pct']) . ' sobre o valor gasto em dólar, informado pela agência. É o imposto do cartão de crédito, não uma cobrança da Meta.'];
        if ($tax['total'] > 0) { $glossary[1][1] .= ' Incide só sobre a parte paga em real.'; array_splice($glossary, 2, 0, [$g]); }
        else $glossary[1] = $g;
    }
    if ($ev && $x['impressions'] <= 0) $glossary = array_values(array_filter($glossary, function ($g) { return $g[0] !== 'CTR e CPM'; }));
    if ($ev && !$ev['funil']) $glossary = array_values(array_filter($glossary, function ($g) { return $g[0] !== 'Funil'; }));
    if ($ev && $ev['captacao']) $glossary[] = ['Captação', 'Cliques, aberturas da página e cadastros das campanhas de captação. Cadastro feito dentro da Meta não passa pela página.'];
    if ($tt > 0) $glossary[] = ['TikTok Ads', 'Cobranças do TikTok ligadas ao evento, somadas ao investimento, sem imposto. Impressões, cliques, CTR e CPM são só da Meta.'];

    return [
        'typeLabel' => 'Relatório ao vivo', 'name' => $x['name'], 'period' => $period, 'generated' => date('d/m/Y H:i'),
        'eventDate' => $x['eventDate'] ? rDate($x['eventDate']) : '—', 'accounts' => [], 'info' => $info, 'updated' => $updated,
        'main' => $main, 'extra' => $extra, 'tax' => $tax, 'textoDolar' => textoContaDolar($tax, $tt > 0), 'dolarFrase' => (string)($x['dolar_frase'] ?? ''), 'taxCards' => $taxCards, 'retorno' => (float)$s > 0 ? quadroRetorno((float)$rev, (float)$s, $tax) : null, 'delivery' => $delivery, 'funnel' => $funnel, 'daily' => $daily,
        'creatives' => $x['creatives'], 'assets' => $x['assets'],
        'tela' => $ev['tela'] ?? null,
        'notaFases' => $tt > 0 ? 'TikTok Ads (' . rMoney($tt) . ') entra no investimento, mas não nas fases: elas mostram só campanhas da Meta.' : '',
        'fases' => $ev['fases'] ?? [], 'captacao' => $ev['captacao'] ?? [], 'funilEvento' => $funilEvento,
        'has' => ['revenue' => $rev > 0, 'purchases' => $p > 0, 'leads' => $l > 0, 'cart' => $x['addToCart'] > 0, 'impressions' => $x['impressions'] > 0, 'spend' => $s > 0],
        'headline' => $main, 'glossary' => $glossary, 'colorLegend' => crLegenda(!empty($funilEvento['diagnostico']['perdas'])),
        'totals' => ['spend' => $s, 'revenue' => $rev, 'purchases' => $p, 'leads' => $l, 'roas' => $x['roas']],
    ];
}

/** Gasto do dia com o imposto da Meta; a parte TikTok entra sem imposto. */
function crComImposto(array $m) {
    $tt = $m['tiktok'] ?? 0;
    return aplicarImpostoCartao(calcMetaTaxParcial($m['spend'] - $tt, $m['isento'] ?? 0), (float)($m['pct'] ?? 0))['total_geral'] + $tt;
}

/** Métricas disponíveis no gráfico diário: chave => [rótulo, cor, é dinheiro]. */
function crSeries(array $d) {
    $h = $d['has']; $o = [];
    if ($h['revenue'])     $o['revenue']     = ['Faturamento', 'revenue', true];
    $o['spend'] = ['Investimento', 'spend', true];
    if ($h['purchases'])   $o['purchases']   = ['Vendas', 'spend', false];
    if ($h['leads'])       $o['leads']       = ['Leads', 'accent', false];
    if ($h['impressions']) $o['impressions'] = ['Impressões', 'spend', false];
    if ($h['impressions']) $o['clicks']      = ['Cliques', 'spend', false];
    if ($h['cart'])        $o['add_to_cart'] = ['Carrinho', 'spend', false];
    return $o;
}

/** Linhas da tabela diária, do dia mais recente para o mais antigo. */
function crDailyTable(array $d) {
    $h = $d['has']; $cols = ['Data', 'Investimento', 'Com impostos'];
    if ($h['purchases'] || $h['revenue']) array_push($cols, 'Vendas', 'Faturamento', 'ROAS');
    if ($h['leads']) $cols[] = 'Leads';
    if ($h['impressions']) array_push($cols, 'Impressões', 'CTR');
    if ($h['cart']) $cols[] = 'Carrinho';
    $rows = [];
    foreach (array_reverse($d['daily']) as $r) {
        $m = $r['m']; $c = [rDate($r['date']), rMoney($m['spend']), rMoney(crComImposto($m))]; $colors = [];
        if ($h['purchases'] || $h['revenue']) {
            array_push($c, rInt($m['purchases']), rMoney($m['revenue']), $m['spend'] > 0 && $m['revenue'] > 0 ? rX($m['roas']) : '—');
            $colors[4] = $m['revenue'] > 0 ? 'revenue' : 'muted';
        }
        if ($h['leads']) $c[] = rInt($m['leads']);
        if ($h['impressions']) array_push($c, $m['impressions'] > 0 ? rInt($m['impressions']) : '—', $m['impressions'] > 0 ? rPct($m['ctr']) : '—');
        if ($h['cart']) $c[] = rInt($m['add_to_cart']);
        $rows[] = ['cells' => $c, 'colors' => $colors];
    }
    if (semQuadroImposto($d['tax'])) {          // sem imposto: a coluna "Com impostos" sai
        array_splice($cols, 2, 1);
        foreach ($rows as &$row) {
            array_splice($row['cells'], 2, 1);
            if (isset($row['colors'][4])) $row['colors'] = [3 => $row['colors'][4]];
        }
        unset($row);
    }
    return [$cols, $rows];
}

function crCreativeMetrics(array $c) {
    $m = [];
    if ($c['purchases'] > 0) $m[] = ['Vendas', rInt($c['purchases'])];
    if ($c['revenue'] > 0)   $m[] = ['Faturamento', rMoney($c['revenue']), 'revenue'];
    if ($c['leads'] > 0)     $m[] = ['Leads', rInt($c['leads'])];
    if ($c['roas'] > 0)      $m[] = ['ROAS', rX($c['roas'])];
    $m[] = ['Investimento', rMoney($c['spend'])];
    if ($c['cpa'] > 0)       $m[] = ['Custo por venda', rMoney($c['cpa'])];
    if ($c['ctr'] > 0)       $m[] = ['CTR', rPct($c['ctr'])];
    if ($c['impressions'] > 0) $m[] = ['Impressões', rInt($c['impressions'])];
    return $m;
}

/** Detalhe do anúncio ao tocar, gráficos e atualização automática. */
function crScript(): string {
    $js = <<<'JS'
<div id="modal"><div class="box"></div></div>
<script>
(function(){
  var modal=document.getElementById('modal'), box=modal.querySelector('.box');
  function el(tag,cls,text){var e=document.createElement(tag); if(cls)e.className=cls; if(text!=null)e.textContent=text; return e;}
  function img(src,cls){var i=el('img',cls); i.referrerPolicy='no-referrer'; i.src=src; i.alt=''; i.onerror=function(){i.remove();}; return i;}
  function close(){modal.classList.remove('on'); document.body.style.overflow='';}
  function open(c){
    box.textContent='';
    var x=el('button','x','Fechar'); x.type='button'; x.onclick=close; box.appendChild(x);
    box.appendChild(el('h2',null,c.name)); if(c.camp) box.appendChild(el('div','sub',c.camp));
    var big=null; if(c.img){big=img(c.img,'big'); box.appendChild(big);}
    var g=el('div','mets panel'); c.metrics.forEach(function(m){var d=el('div'); d.appendChild(el('span',null,m[0])); d.appendChild(el('b',m[2]?'c-'+m[2]:'',m[1])); g.appendChild(d);}); box.appendChild(g);
    if(c.assets.length){box.appendChild(el('h4',null,'Variações deste anúncio'));
      c.assets.forEach(function(a){var r=el('div','as'); if(a.thumb){var t=img(a.thumb); t.onclick=function(){ if(!big){big=img(a.thumb,'big'); box.insertBefore(big,g);} big.src=a.thumb; modal.scrollTop=0;}; r.appendChild(t);} var d=el('div'); d.appendChild(el('b',null,a.name)); d.appendChild(el('small',null,a.line)); r.appendChild(d); box.appendChild(r);});}
    modal.classList.add('on'); modal.scrollTop=0; document.body.style.overflow='hidden';
  }
  document.querySelectorAll('.cr').forEach(function(b){b.addEventListener('click',function(){open(JSON.parse(b.dataset.cr));});});
  document.querySelectorAll('.cr .img img').forEach(function(i){i.addEventListener('error',function(){i.remove();});});
  modal.addEventListener('click',function(e){if(e.target===modal)close();});
  document.addEventListener('keydown',function(e){if(e.key==='Escape')close();});
  var nav=document.querySelector('.chips'), on=nav&&nav.querySelector('.on'); if(on)nav.scrollLeft=on.offsetLeft-nav.offsetLeft-(nav.clientWidth-on.offsetWidth)/2;
  // gráficos abrem mostrando os dias mais recentes
  function toEnd(p){p.querySelectorAll('.bscroll').forEach(function(s){s.scrollLeft=s.scrollWidth;});}
  var tabs=document.querySelectorAll('[data-tab]');
  function show(k){tabs.forEach(function(t){t.classList.toggle('on',t.dataset.tab===k);}); document.querySelectorAll('[data-pane]').forEach(function(p){var on=p.dataset.pane===k; p.classList.toggle('on',on); if(on)toEnd(p);});}
  tabs.forEach(function(t){t.addEventListener('click',function(){show(t.dataset.tab); try{sessionStorage.setItem('cr_tab',t.dataset.tab);}catch(e){}});});
  var saved=null; try{saved=sessionStorage.getItem('cr_tab');}catch(e){}
  if(saved&&document.querySelector('[data-tab="'+saved+'"]'))show(saved); else toEnd(document);
  // atualização automática: a cada 5 minutos, só com a página visível e sem detalhe aberto
  var loaded=Date.now();
  function refresh(){if(!document.hidden&&!modal.classList.contains('on')&&Date.now()-loaded>=300000)location.reload();}
  setInterval(refresh,30000); document.addEventListener('visibilitychange',refresh);
})();
</script>
JS;
    return $js;
}

function renderClientReportHtml(array $d, array $periods, $current, $pdfUrl) {
    if (!empty($d['tela'])) return renderClientEventHtml($d, $periods, $current, $pdfUrl);
    $css = '<style>
.top{background:var(--brand);color:#fff;border-radius:20px;padding:20px;border:1px solid var(--brand);position:relative;box-shadow:0 14px 32px rgba(22,40,92,.2)}
.top .brand{display:flex;justify-content:space-between;gap:10px;font-weight:900;letter-spacing:4px;font-size:11px}
.top .brand span{color:var(--gold);letter-spacing:1.5px;text-transform:uppercase}
.top h1{margin:14px 0 8px;font-size:clamp(24px,6vw,38px)}
.top .when{font-size:12px;color:#dbe3fb}.top .when b{color:#fff}
.chips{display:flex;gap:8px;overflow-x:auto;padding:14px 0 2px;scrollbar-width:none}.tabs{scrollbar-width:none}.chips::-webkit-scrollbar,.tabs::-webkit-scrollbar{display:none}
.chips a,.tabs button{flex:none;padding:9px 16px;border-radius:999px;border:1px solid var(--line);background:var(--card);color:var(--ink);font:700 12.5px Lato,sans-serif;text-decoration:none;cursor:pointer}
.chips a.on,.tabs button.on{background:var(--accent);border-color:var(--accent);color:#fff}
.tabs{display:flex;gap:8px;overflow-x:auto;padding-bottom:10px}
.pane{display:none}.pane.on{display:block}
.fun{display:grid;gap:12px}.fun .r{display:flex;justify-content:space-between;gap:10px;align-items:baseline}
.fun b{font-weight:900;font-size:18px}.fun small{color:var(--muted);font-size:11px}
.fun .bar{height:8px;background:var(--soft);border-radius:9px;overflow:hidden;margin-top:5px}.fun .bar i{display:block;height:100%;background:var(--accent);border-radius:9px}
.crs{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px}
.cr{background:var(--card);border:1px solid var(--line);border-radius:16px;overflow:hidden;text-align:left;font:inherit;color:inherit;cursor:pointer;padding:0;box-shadow:0 6px 18px rgba(40,35,20,.05);display:flex;flex-direction:column}
.cr .img{aspect-ratio:1/1;background:var(--soft);position:relative;display:grid;place-items:center;color:var(--muted);font-size:12px}
.cr .img img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;background:var(--soft)}
.cr .img em{position:absolute;left:10px;top:10px;z-index:1;background:var(--brand);color:var(--gold);font-style:normal;font-weight:900;font-size:12px;border-radius:9px;padding:4px 9px}
.cr .tx{padding:13px 14px}.cr .nm{font-weight:900;font-size:14px;overflow-wrap:anywhere}.cr .cp{color:var(--muted);font-size:11px;margin-bottom:9px;overflow-wrap:anywhere}
.mets{display:grid;grid-template-columns:1fr 1fr;gap:8px}.mets span{display:block;color:var(--muted);font-size:10.5px}.mets b{font-size:14px;overflow-wrap:anywhere}
#modal{position:fixed;inset:0;background:rgba(10,30,29,.72);display:none;z-index:20;overflow:auto;padding:5vh 12px}
#modal.on{display:block}
#modal .box{background:var(--paper);border-radius:18px;max-width:620px;margin:0 auto;padding:18px}
#modal .x{float:right;border:1px solid var(--line);background:var(--card);border-radius:999px;padding:7px 14px;font:700 12px Lato,sans-serif;cursor:pointer}
#modal .big{display:block;max-width:100%;max-height:60vh;margin:12px auto;border-radius:12px}
#modal .as{display:flex;gap:10px;align-items:center;padding:9px 0;border-bottom:1px solid var(--line);font-size:12px}
#modal .as img{width:54px;height:54px;object-fit:cover;border-radius:8px;cursor:zoom-in}
#modal .as small{display:block;color:var(--muted)}
#modal h4{font:400 17px "DM Serif Display",serif;margin-top:14px}
/* direção A (Papel): hierarquia, tabela leve, leitura */
.top{padding:26px 24px 22px}
.top:before{content:"";position:absolute;inset:8px;border:1px solid var(--gold);border-radius:13px;opacity:.55;pointer-events:none}
.top>*{position:relative}
section header{align-items:center;border-bottom:1px solid var(--line);padding-bottom:12px;margin-bottom:16px}
h2{font-size:24px}
.card b{font-variant-numeric:tabular-nums;letter-spacing:-.01em}
.card small{font-size:11.5px}
.mets span,.fun small{font-size:11.5px}
.col em{font-size:10.5px}
th{background:var(--soft);color:var(--muted);text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid var(--line)}
.chips a,.tabs button{min-height:40px;display:inline-flex;align-items:center}
.cr{transition:box-shadow .15s,transform .15s}.cr:hover{transform:translateY(-2px);box-shadow:0 12px 26px rgba(40,35,20,.1)}
a:focus-visible,button:focus-visible{outline:3px solid var(--gold);outline-offset:2px}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}
@media print{.chips,.tabs,.actions,#modal{display:none!important}.pane{display:block}.card,.chart,.panel,.cr,tr{break-inside:avoid}.top,th,.bar i,.bars span{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
@media(min-width:900px){.cr-funil .fn:has(>.fn-diag){display:grid;grid-template-columns:minmax(0,1fr) 300px;column-gap:20px;align-content:start;grid-template-rows:auto auto auto 1fr}.cr-funil .fn:has(>.fn-diag)>*{grid-column:1}.cr-funil .fn:has(>.fn-diag)>.fn-diag{grid-column:2;grid-row:1/span 4;margin:0;align-self:start}}
@media(max-width:700px){.wrap{padding:12px 12px 40px}.cards{grid-template-columns:1fr 1fr;gap:9px}.card{padding:12px}.card b{font-size:18px}section{margin-top:28px}.crs{grid-template-columns:1fr}}
</style>';

    $chips = '';
    foreach ($periods as $p) $chips .= '<a href="' . h($p[1]) . '"' . ($p[2] ? ' class="on"' : '') . '>' . h($p[0]) . '</a>';
    $top = '<div class="top"><div class="brand">METADASH<span>' . h($d['typeLabel']) . '</span></div><h1>' . h($d['name']) . '</h1><div class="when">';
    foreach ($d['info'] as $i) $top .= '<div>' . h($i[0]) . ': <b>' . h($i[1]) . '</b></div>';
    $top .= '</div></div><nav class="chips">' . $chips . '</nav>';

    $n = 0;
    $sum = rhCards($d['main']) . ($d['extra'] ? rhCards($d['extra']) : '');
    $empty = !$d['daily'] && !$d['has']['spend'] && !$d['has']['revenue'] && !$d['has']['leads'];
    if ($empty) $sum = '<div class="note">Ainda não há dados neste período. Escolha outro período acima ou volte mais tarde.</div>';
    $b = rhSection(++$n, 'Resumo', 'Os principais números do período.', $sum);

    if (!$empty) {
        if ($d['has']['spend']) $b .= rhSection(++$n, semQuadroImposto($d['tax']) ? 'Investimento' : 'Investimento e impostos', semQuadroImposto($d['tax']) ? 'Quanto foi para os anúncios.' : 'Quanto foi para os anúncios, quanto é imposto e o total.', rhCards($d['taxCards']) . ($d['textoDolar'] ? '<div class="note">' . h($d['textoDolar']) . '</div>' : '') . (!empty($d['dolarFrase']) ? '<div class="note">' . h($d['dolarFrase']) . '</div>' : ''));
        if ($d['retorno']) $b .= rhSection(++$n, 'ROAS e ROI', 'O que voltou para cada real gasto.', ($d['retorno']['cartoes'] ? rhCards(array_map(function ($c) { return [$c[0], $c[1], $c[2], 'ink']; }, $d['retorno']['cartoes'])) : '') . '<div class="note">' . h($d['retorno']['nota']) . '</div>');
        if ($d['daily']) {
            $tabs = ''; $panes = ''; $i = 0;
            foreach (crSeries($d) as $k => $s) {
                $tabs .= '<button type="button" data-tab="' . h($k) . '"' . ($i ? '' : ' class="on"') . '>' . h($s[0]) . '</button>';
                $panes .= '<div class="pane' . ($i ? '' : ' on') . '" data-pane="' . h($k) . '">' . rhBars($d['daily'], $k, $s[0] . ' por dia', $s[1], $s[2]) . '</div>';
                $i++;
            }
            $b .= rhSection(++$n, 'Evolução dia a dia', 'Escolha o número. Cada coluna mostra o valor do dia.', '<div class="tabs">' . $tabs . '</div>' . $panes);
        }
        $barras = function (array $etapas) {
            $max = max(array_column($etapas, 1)) ?: 1; $f = '<div class="panel fun">';
            foreach ($etapas as $s) $f .= '<div><div class="r"><span>' . h($s[0]) . ' <small>' . h($s[2]) . '</small></span><b>' . rInt($s[1]) . '</b></div><div class="bar"><i style="width:' . max(1.5, round($s[1] / $max * 100, 1)) . '%"></i></div></div>';
            return $f . '</div>';
        };
        if ($d['funilEvento']) $b .= rhSection(++$n, 'Funil', 'Do clique no anúncio até a compra.', '<div class="cr-funil">' . rhFunil($d['funilEvento'] + ['period' => $d['period']]) . '</div>');
        elseif ($d['funnel']) $b .= rhSection(++$n, 'Caminho até a compra', 'Do clique no anúncio à compra concluída.', $barras($d['funnel']));
        if ($d['captacao']) $b .= rhSection(++$n, 'Caminho até o cadastro', 'Campanhas de captação: do clique ao cadastro.', $barras($d['captacao']));
        if ($d['delivery']) $b .= rhSection(++$n, 'Entrega dos anúncios', 'Alcance e custo da divulgação.', rhCards($d['delivery']));
        if ($d['fases']) $b .= rhSection(++$n, 'Fases e campanhas', 'Agrupadas pelo objetivo na Meta, da maior para a menor em investimento.', rhFases($d['fases']) . ($d['notaFases'] ? '<div class="note">' . h($d['notaFases']) . '</div>' : ''));

        if ($d['creatives']) {
            $g = '<div class="crs">';
            foreach ($d['creatives'] as $i => $c) {
                $img = $c['image_url'] ?: $c['thumbnail_url'];
                $assets = $d['assets'][$c['ad_id']] ?? [];
                $payload = ['name' => $c['ad_name'], 'camp' => $c['campaign_name'] ?? '', 'img' => (string)$img, 'metrics' => crCreativeMetrics($c),
                    'assets' => array_map(function ($a) { return ['name' => $a['name'], 'thumb' => (string)$a['thumb'], 'line' => rMoney($a['spend']) . ' investidos' . ($a['purch'] > 0 ? ' · ' . rInt($a['purch']) . ' vendas' : ($a['leads'] > 0 ? ' · ' . rInt($a['leads']) . ' leads' : ' · ' . rInt($a['impr']) . ' impressões'))]; }, $assets)];
                $g .= '<button type="button" class="cr" data-cr="' . h(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '">'
                    . '<div class="img"><em>' . ($i + 1) . 'º</em>Sem imagem' . ($img ? '<img src="' . h($img) . '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '') . '</div>'
                    . '<div class="tx"><div class="nm">' . h($c['ad_name']) . '</div><div class="cp">' . h($c['campaign_name'] ?? '') . '</div><div class="mets">';
                foreach (array_slice(crCreativeMetrics($c), 0, 4) as $m) $g .= '<div><span>' . h($m[0]) . '</span><b class="c-' . h($m[2] ?? 'ink') . '">' . h($m[1]) . '</b></div>';
                $g .= '</div></div></button>';
            }
            $b .= rhSection(++$n, 'Criativos em destaque', 'Os anúncios com mais resultado no período. Toque para ver detalhes.', $g . '</div>');
        }
        if ($d['daily']) { list($cols, $rows) = crDailyTable($d); $b .= rhSection(++$n, 'Dia a dia', 'Do mais recente para o mais antigo.', rhTable($cols, $rows, 'compact')); }
    }

    $js = crScript();

    return rhPage($d, $css . $top . '<div class="actions" style="margin-top:12px">' . ($pdfUrl ? '<a class="main" href="' . h($pdfUrl) . '">Baixar PDF</a>' : '') . '</div>' . $b . $js, null, null, false);
}

/** Tira de uma tabela do PDF as colunas pelo título; a primeira coluna herda a largura. */
function crSemColunas(array $cols, array $rows, array $fora): array {
    for ($i = count($cols) - 1; $i > 0; $i--) {
        if (!in_array($cols[$i][0], $fora, true)) continue;
        $cols[0][1] += $cols[$i][1];
        array_splice($cols, $i, 1);
        foreach ($rows as &$row) {
            array_splice($row['cells'], $i, 1);
            $cores = [];
            foreach ($row['colors'] ?? [] as $k => $c) if ($k !== $i) $cores[$k > $i ? $k - 1 : $k] = $c;
            $row['colors'] = $cores;
        }
        unset($row);
    }
    return [$cols, $rows];
}

function renderClientReportPdf(array $d) {
    require_once __DIR__ . '/event_report_pdf.php';
    $pdf = new ReportPdf($d);
    $pdf->cover();
    $pdf->newPage();
    $pdf->section('Resumo', 'Os principais números do período.', 60);
    $pdf->cards($d['main'], 4, 28);
    $semVendas = !empty($d['captacao']) || !empty($d['fases']) ? !$d['has']['purchases'] && !$d['has']['revenue'] : false;
    if ($d['extra']) $pdf->cards($d['extra'], max(2, count($d['extra'])), 27);
    if ($d['has']['spend']) {
        $pdf->section(semQuadroImposto($d['tax']) ? 'Investimento' : 'Investimento e impostos', semQuadroImposto($d['tax']) ? 'Quanto foi para os anúncios.' : 'Quanto foi para os anúncios, quanto é imposto e o total.', 30);
        $pdf->cards($d['taxCards'], count($d['taxCards']), 27);
        if ($d['textoDolar']) $pdf->note($d['textoDolar']);
        if (!empty($d['dolarFrase'])) $pdf->note($d['dolarFrase']);
    }
    if ($d['retorno']) {
        $pdf->section('ROAS e ROI', 'O que voltou para cada real gasto.', 40);
        if ($d['retorno']['cartoes']) $pdf->cards(array_map(function ($c) { return [$c[0], $c[1], $c[2], 'ink']; }, $d['retorno']['cartoes']), 4, 30);
        $pdf->note($d['retorno']['nota']);
    }
    if ($d['delivery']) {
        $pdf->section('Entrega dos anúncios', 'Alcance e custo da divulgação.', 30);
        $pdf->cards($d['delivery'], min(5, max(2, count($d['delivery']))), 27);
    }
    if ($d['funnel']) {
        $pdf->section('Caminho até a compra', 'Do clique no anúncio à compra concluída.', 40);
        $rows = [];
        foreach ($d['funnel'] as $s) $rows[] = ['cells' => [$s[0], rInt($s[1]), $s[2] ?: '—']];
        $pdf->table([['Etapa', 90, 'L'], ['Quantidade', 34, 'R'], ['Aproveitamento', 58, 'R']], $rows);
        if (!empty($d['funilEvento']['diagnostico']['perdas'])) $pdf->note(str_replace('→', 'para', evTitulo($d['funilEvento']['diagnostico'])));   // a fonte do PDF não tem a seta
    }
    if ($d['captacao']) {
        $pdf->section('Caminho até o cadastro', 'Campanhas de captação: do clique ao cadastro.', 40);
        $rows = [];
        foreach ($d['captacao'] as $s) $rows[] = ['cells' => [$s[0], rInt($s[1]), $s[2] ?: '—']];
        $pdf->table([['Etapa', 90, 'L'], ['Quantidade', 34, 'R'], ['Aproveitamento', 58, 'R']], $rows);
    }
    if ($d['fases']) {
        $pdf->section('Fases e campanhas', 'Agrupadas pelo objetivo na Meta, da maior para a menor em investimento.', 40);
        $rows = [];
        foreach ($d['fases'] as $p) foreach ($p['campaigns'] as $c) { $m = $c['m'];
            $rows[] = ['cells' => [$c['name'], rMoney($m['spend']), rInt($m['leads']), $m['leads'] ? rMoney($m['cpl']) : '—', rInt($m['purchases']), $m['revenue'] > 0 ? rX($m['roas']) : '—'], 'subs' => [$p['label']]];
        }
        [$cols, $rows] = crSemColunas([['Campanha', 82, 'L'], ['Gasto', 30, 'R'], ['Leads', 16, 'R'], ['Custo/lead', 24, 'R'], ['Compras', 16, 'R'], ['ROAS', 14, 'R']], $rows,
            array_merge($semVendas ? ['Compras', 'ROAS'] : [], $d['has']['leads'] ? [] : ['Leads', 'Custo/lead']));
        $pdf->table($cols, $rows);
        if ($d['notaFases']) $pdf->note($d['notaFases']);
    }
    if ($d['daily']) {
        $pdf->section('Evolução dia a dia', 'Cada coluna mostra o valor do dia.', 72);
        foreach (crSeries($d) as $k => $s) {
            if (!in_array($k, ['revenue', 'spend', 'leads'])) continue;
            $pts = array_map(function ($r) use ($k) { return [date('d/m', strtotime($r['date'])), $r['m'][$k]]; }, $d['daily']);
            $pdf->bars($pts, $s[0] . ' por dia', $s[1], $s[2]);
        }
    }
    if ($d['creatives']) {
        $pdf->section('Criativos em destaque', 'Os anúncios com mais resultado no período.', 40);
        $rows = [];
        foreach (array_slice($d['creatives'], 0, 10) as $i => $c) $rows[] = [
            'cells' => [($i + 1) . 'º ' . $c['ad_name'], rInt($c['purchases']), rMoney($c['revenue']), rInt($c['leads']), $c['roas'] > 0 ? rX($c['roas']) : '—', rMoney($c['spend'])],
            'subs' => !empty($c['campaign_name']) ? [$c['campaign_name']] : [], 'colors' => [2 => $c['revenue'] > 0 ? 'revenue' : 'muted']];
        [$cols, $rows] = crSemColunas([['Anúncio', 72, 'L'], ['Vendas', 16, 'R'], ['Faturamento', 32, 'R'], ['Leads', 14, 'R'], ['ROAS', 18, 'R'], ['Investimento', 30, 'R']], $rows,
            $semVendas ? ['Vendas', 'Faturamento', 'ROAS'] : []);
        $pdf->table($cols, $rows);
    }
    if ($d['daily']) {
        $pdf->section('Dia a dia', 'Do mais recente para o mais antigo.', 40);
        $rows = [];
        foreach (array_reverse($d['daily']) as $r) { $m = $r['m'];
            $rows[] = ['cells' => [rDate($r['date']), rMoney($m['spend']), rMoney(crComImposto($m)), rInt($m['purchases']), rMoney($m['revenue']), $m['spend'] > 0 && $m['revenue'] > 0 ? rX($m['roas']) : '—', rInt($m['leads']), rInt($m['impressions'])], 'colors' => [4 => $m['revenue'] > 0 ? 'revenue' : 'muted']];
        }
        $t = $d['totals'];
        $rows[] = ['total' => true, 'cells' => ['Total', rMoney($t['spend']), rMoney($d['tax']['total_geral']), rInt($t['purchases']), rMoney($t['revenue']), $t['roas'] > 0 ? rX($t['roas']) : '—', rInt($t['leads']), rInt(array_sum(array_map(function ($r) { return $r['m']['impressions']; }, $d['daily'])))]];
        $cols = [['Data', 25, 'L'], ['Investimento', 28, 'R'], ['Com impostos', 29, 'R'], ['Vendas', 16, 'R'], ['Faturamento', 31, 'R'], ['ROAS', 16, 'R'], ['Leads', 14, 'R'], ['Impressões', 23, 'R']];
        if (!$d['has']['impressions']) {          // não coletadas: a coluna sai, em vez de zeros
            array_pop($cols); $cols[0][1] += 23;
            foreach ($rows as &$row) array_pop($row['cells']);
            unset($row);
        }
        if (semQuadroImposto($d['tax'])) {
            array_splice($cols, 2, 1); $cols[0][1] += 15; $cols[3][1] += 14;
            foreach ($rows as &$row) {
                array_splice($row['cells'], 2, 1);
                if (isset($row['colors'][4])) $row['colors'] = [3 => $row['colors'][4]];
            }
            unset($row);
        }
        if ($semVendas) [$cols, $rows] = crSemColunas($cols, $rows, ['Vendas', 'Faturamento', 'ROAS']);
        $pdf->table($cols, $rows);
    }
    if (!$d['daily'] && !$d['creatives']) $pdf->note('Ainda não há dados neste período.', 'gold');
    $pdf->legend($d['glossary']);
    return $pdf->Output('S');
}
