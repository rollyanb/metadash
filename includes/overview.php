<?php /* includes/overview.php — resumo do Início: gasto de hoje, distribuição do mês,
   verba dos eventos ativos e gasto por objetivo. Usa $db, $myEvents (já filtrados
   por permissão), $accountWhere/$accountParams e sumByAccount()/totalize(). */
$ovHoje  = totalize(sumByAccount($db, date('Y-m-d'), date('Y-m-d'), $accountWhere, $accountParams));
$ovOntem = totalize(sumByAccount($db, date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')), $accountWhere, $accountParams));
$ovEsc   = max(0.02, (date('G') * 60 + (int)date('i')) / 1440);   // ontem proporcional ao horário
$ovBase  = $ovOntem['spend'] * $ovEsc;
$ovVar   = $ovBase > 0 ? round(($ovHoje['spend'] - $ovBase) / $ovBase * 100) : null;

$ovIds = array_map('intval', array_column($myEvents, 'id'));
$ovMes = []; $ovObj = []; $ovGasto = 0; $ovVerba = 0; $ovComVerba = 0;
// [event_id => [{date, spend}]] dos últimos 14 dias (inclui hoje); dia sem registro não gera ponto.
$sparkEventos = [];
if ($ovIds) {
    $ph = implode(',', array_fill(0, count($ovIds), '?'));
    $ini = date('Y-m-01'); $fim = date('Y-m-d');
    $ovMes = $db->fetchAll("SELECT e.name, SUM(cs.spend) v FROM event_campaigns ec
        JOIN events e ON e.id = ec.event_id
        JOIN campaign_snapshots cs ON cs.campaign_id = ec.campaign_id AND cs.snapshot_date BETWEEN ? AND ?
        WHERE ec.event_id IN ($ph) GROUP BY e.id, e.name HAVING v > 0 ORDER BY v DESC",
        array_merge([$ini, $fim], $ovIds));
    $ovObj = $db->fetchAll("SELECT COALESCE(NULLIF(ec.objective,''),'OUTROS') o, SUM(cs.spend) v, COUNT(DISTINCT ec.campaign_id) n
        FROM event_campaigns ec
        JOIN campaign_snapshots cs ON cs.campaign_id = ec.campaign_id AND cs.snapshot_date BETWEEN ? AND ?
        WHERE ec.event_id IN ($ph) GROUP BY o HAVING v > 0 ORDER BY v DESC",
        array_merge([$ini, $fim], $ovIds));
    foreach ($db->fetchAll("SELECT ec.event_id, cs.snapshot_date, SUM(cs.spend) v FROM event_campaigns ec
        JOIN campaign_snapshots cs ON cs.campaign_id = ec.campaign_id AND cs.snapshot_date BETWEEN ? AND ?
        WHERE ec.event_id IN ($ph) GROUP BY ec.event_id, cs.snapshot_date ORDER BY cs.snapshot_date",
        array_merge([date('Y-m-d', strtotime('-13 days')), $fim], $ovIds)) as $r) {
        $sparkEventos[(int)$r['event_id']][] = ['date' => $r['snapshot_date'], 'spend' => (float)$r['v']];
    }
    foreach ($myEvents as $ev) {
        if ((float)$ev['budget'] <= 0) continue;
        $r = $db->fetch("SELECT SUM(cs.spend) v FROM event_campaigns ec
            JOIN campaign_snapshots cs ON cs.campaign_id = ec.campaign_id
            WHERE ec.event_id = ? AND cs.snapshot_date BETWEEN ? AND ?",
            [$ev['id'], $ev['date_campaign_start'] ?: date('Y-m-d', strtotime($ev['created_at'])), $fim]);
        $ovGasto += (float)($r['v'] ?? 0); $ovVerba += (float)$ev['budget']; $ovComVerba++;
    }
}
$ovTot = array_sum(array_column($ovMes, 'v'));
$ovFatias = array_slice($ovMes, 0, 3);
if (count($ovMes) > 3) $ovFatias[] = ['name' => 'Outros (' . (count($ovMes) - 3) . ')', 'v' => array_sum(array_column(array_slice($ovMes, 3), 'v'))];
$ovCores = ['var(--ac)', 'var(--co,#e8725a)', '#e6a93f', '#8fbfae'];
$ovNomes = ['OUTCOME_SALES'=>'Vendas','CONVERSIONS'=>'Conversões','OUTCOME_ENGAGEMENT'=>'Engajamento','POST_ENGAGEMENT'=>'Engajamento',
  'OUTCOME_AWARENESS'=>'Reconhecimento','REACH'=>'Alcance','OUTCOME_LEADS'=>'Cadastros','LEAD_GENERATION'=>'Cadastros',
  'OUTCOME_TRAFFIC'=>'Tráfego','LINK_CLICKS'=>'Tráfego','MESSAGES'=>'Mensagens','VIDEO_VIEWS'=>'Visualizações de vídeo','OUTCOME_APP_PROMOTION'=>'Aplicativo','OUTROS'=>'Sem objetivo informado'];
$ovR = function ($v, $d = 2) { return 'R$ ' . number_format((float)$v, $d, ',', '.'); };
$ovK = function ($v) { return $v >= 10000 ? 'R$ ' . number_format($v / 1000, 1, ',', '.') . ' mil' : 'R$ ' . number_format($v, 0, ',', '.'); };
$ovPct = $ovVerba > 0 ? round($ovGasto / $ovVerba * 100) : 0;
?>
<style>
.ov{display:grid;grid-template-columns:minmax(0,1fr);gap:14px;margin-bottom:24px}
.ov-c{background:var(--sf);border:1px solid var(--bd);border-radius:20px;padding:18px;box-shadow:var(--sh);min-width:0}
.ov-c h2{font-size:13px;font-weight:600;color:var(--mt2);margin:0 0 12px;display:flex;justify-content:space-between;gap:8px}
.ov-hero{background:var(--ac);color:#fff;border:0}.ov-hero h2,.ov-hero small{color:rgba(255,255,255,.97)}
.ov-big{font-size:32px;font-weight:600;letter-spacing:-.03em;line-height:1.15;font-variant-numeric:tabular-nums}
.ov small{display:block;font-size:12.5px;color:var(--mt2)}.ov .ov-hero small{color:rgba(255,255,255,.97)}
.ov-trio{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:14px;padding-top:12px;border-top:1px solid rgba(255,255,255,.2)}
.ov-trio b{display:block;font-size:16px;font-variant-numeric:tabular-nums}
.ov-dw{display:flex;align-items:center;gap:16px}
.ov-donut{position:relative;width:128px;flex:none}.ov-donut svg{display:block;width:100%}
.ov-donut div{position:absolute;inset:0;display:grid;place-content:center;text-align:center;font-weight:600;font-size:12.5px}
.ov-leg{list-style:none;margin:0;padding:0;flex:1;min-width:0}.ov-leg li{display:flex;align-items:center;gap:8px;font-size:12.5px;padding:4px 0}
.ov-leg i{width:10px;height:10px;border-radius:3px;flex:none}.ov-leg span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ov-bar{height:10px;border-radius:9px;background:var(--s2);overflow:hidden;margin:10px 0 8px}.ov-bar i{display:block;height:100%;background:var(--co,#e8725a);border-radius:9px}
.ov-between{display:flex;justify-content:space-between;gap:10px}
.ov-list{list-style:none;margin:0;padding:0}.ov-list li{display:flex;align-items:center;gap:12px;padding:11px 0;border-bottom:1px solid var(--bd)}.ov-list li:last-child{border:0;padding-bottom:0}
.ov-av{width:40px;height:40px;border-radius:13px;background:var(--s2);color:var(--ac);display:grid;place-items:center;font-weight:600;flex:none}
html.theme-dark .ov-av{color:#8aa6ff}html.theme-dark .ov-hero{background:#3f68ee}
.ov-list .g{flex:1;min-width:0}.ov-list b{font-size:14px}.ov-list .r{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
@media(max-width:520px){.ov-dw{flex-direction:column}.ov-leg{width:100%;flex:none}.ov-donut{width:150px}}
@media(min-width:900px){.ov{grid-template-columns:repeat(2,minmax(0,1fr))}.ov-w{grid-column:1/-1}}
</style>
<section class="ov" aria-label="Resumo">
  <div class="ov-c ov-hero ov-w">
    <h2>Gasto em anúncios · hoje</h2>
    <div class="ov-big sensivel"><?= $ovR($ovHoje['spend']) ?></div>
    <small><?php if ($ovVar === null) echo 'sem base de comparação ontem';
      else echo abs($ovVar) . '% ' . ($ovVar > 0 ? 'acima' : 'abaixo') . ' de ontem no mesmo horário (estimado)'; ?></small>
    <div class="ov-trio">
      <div><small>Vendas</small><b class="sensivel"><?= number_format($ovHoje['purchases'], 0, ',', '.') ?></b></div>
      <div><small>Faturado</small><b class="sensivel"><?= $ovR($ovHoje['revenue']) ?></b></div>
      <div><small>ROAS</small><b class="sensivel"><?= $ovHoje['spend'] > 0 ? number_format($ovHoje['roas'], 1, ',', '.') . 'x' : '—' ?></b></div>
    </div>
  </div>

  <?php if ($ovTot > 0): ?>
  <div class="ov-c">
    <h2>Gasto do mês por evento</h2>
    <div class="ov-dw">
      <div class="ov-donut"><svg viewBox="0 0 42 42" role="img" aria-label="Distribuição do gasto do mês">
        <?php $off = 25; foreach ($ovFatias as $i => $f): $p = $f['v'] / $ovTot * 100; $traco = max(0.1, $p - (count($ovFatias) > 1 ? 0.8 : 0)); ?>
        <circle r="15.915" cx="21" cy="21" fill="none" stroke="<?= $ovCores[$i] ?>" stroke-width="5" stroke-dasharray="<?= round($traco, 2) ?> <?= round(100 - $traco, 2) ?>" stroke-dashoffset="<?= round($off, 2) ?>"/>
        <?php $off -= $p; endforeach; ?></svg>
        <div class="sensivel"><?= $ovK($ovTot) ?></div></div>
      <ul class="ov-leg"><?php foreach ($ovFatias as $i => $f): ?>
        <li><i style="background-color:<?= $ovCores[$i] ?>"></i><?php /* background-color: a regra do azul de fundo no escuro só pega "background", e a cor aqui é a mesma da rosca */ ?><span title="<?= htmlspecialchars($f['name']) ?>"><?= htmlspecialchars($f['name']) ?></span><b><?= round($f['v'] / $ovTot * 100) ?>%</b></li>
      <?php endforeach; ?></ul>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($ovVerba > 0): ?>
  <div class="ov-c">
    <h2>Verba dos eventos ativos <span><?= $ovPct ?>%</span></h2>
    <div class="ov-big sensivel"><?= $ovR($ovGasto, 0) ?></div>
    <small class="sensivel">de <?= $ovR($ovVerba, 0) ?> · <?= $ovComVerba ?> evento(s) com verba · desde o início das campanhas</small>
    <div class="ov-bar"><i style="width:<?= min(100, $ovPct) ?>%"></i></div>
    <div class="ov-between"><small class="sensivel"><?= $ovGasto <= $ovVerba ? 'Restam ' . $ovR($ovVerba - $ovGasto, 0) : 'Excedido em ' . $ovR($ovGasto - $ovVerba, 0) ?></small></div>
  </div>
  <?php endif; ?>

  <?php if ($ovObj): $ovSoma = array_sum(array_column($ovObj, 'v')); ?>
  <div class="ov-c ov-w">
    <h2>Onde o dinheiro foi este mês</h2>
    <ul class="ov-list"><?php foreach (array_slice($ovObj, 0, 5) as $o): $n = $ovNomes[$o['o']] ?? ucfirst(strtolower(str_replace('_', ' ', $o['o']))); ?>
      <li><span class="ov-av"><?= htmlspecialchars(mb_substr($n, 0, 1)) ?></span>
        <span class="g"><b><?= htmlspecialchars($n) ?></b><small><?= (int)$o['n'] ?> campanha(s)</small></span>
        <span class="r"><b class="sensivel"><?= $ovR($o['v'], 0) ?></b><small><?= round($o['v'] / $ovSoma * 100) ?>%</small></span></li>
    <?php endforeach; ?></ul>
  </div>
  <?php endif; ?>
</section>
