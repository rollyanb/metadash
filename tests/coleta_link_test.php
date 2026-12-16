<?php
// Coleta que alimenta o link do cliente: regra de lead, contas de evento e público por fase.
require __DIR__ . '/../includes/meta_leads.php';
require __DIR__ . '/../includes/sync_alvos.php';
require __DIR__ . '/../includes/publico_fases.php';
require __DIR__ . '/link_cliente_ficticio.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }

$a = function (array $m) { $o = []; foreach ($m as $k => $v) $o[] = ['action_type' => $k, 'value' => (string)$v]; return $o; };
vale('lead total não soma os detalhados', metaLeads($a(['lead' => 10, 'onsite_web_lead' => 4, 'offsite_conversion.fb_pixel_lead' => 6])) === 10);
vale('sem total, o maior', metaLeads($a(['onsite_web_lead' => 4, 'offsite_conversion.fb_pixel_lead' => 6])) === 6);
vale('sem lead é zero', metaLeads($a(['link_click' => 3])) === 0);

$b = new BancoLink;
foreach (['CREATE TABLE events (id INT, account_id TEXT, status TEXT, date_event TEXT, date_campaign_end TEXT)',
    'CREATE TABLE event_accounts (event_id INT, account_id TEXT)', 'CREATE TABLE ad_accounts (account_id TEXT, status TEXT)',
    'CREATE TABLE creative_sync_accounts (account_id TEXT)',
    "INSERT INTO events VALUES (1,'a1','active','2026-12-20',NULL)",
    "INSERT INTO events VALUES (2,'a2','finished','2026-12-14',NULL)",
    "INSERT INTO events VALUES (3,'a3','finished','2026-11-01',NULL)",
    "INSERT INTO event_accounts VALUES (1,'a4')", "INSERT INTO ad_accounts VALUES ('a1','ACTIVE')", "INSERT INTO ad_accounts VALUES ('a2','PAYMENT_REQUIRED')",
    "INSERT INTO ad_accounts VALUES ('a3','ACTIVE')", "INSERT INTO ad_accounts VALUES ('a4','DISABLED')"] as $s) $b->execute($s);
$ids = contasDeEventosEmAndamento($b, '2026-12-16'); sort($ids);
vale('conta principal sem vínculo, evento recém-encerrado; o antigo fica de fora', $ids === ['a1', 'a2', 'a4']);
registrarContasDeCriativos($b, $ids); registrarContasDeCriativos($b, $ids);
vale('entra sozinha, sem repetir e sem conta desativada', array_column($b->fetchAll('SELECT account_id FROM creative_sync_accounts ORDER BY account_id'), 'account_id') === ['a1', 'a2']);

$c = function ($id, $o) { return ['campaign_id' => $id, 'objective' => $o]; };
vale('uma fase: só o evento todo', array_keys(publicoGrupos([$c('1', 'OUTCOME_LEADS'), $c('2', 'OUTCOME_AWARENESS')])) === ['']);
$g = publicoGrupos([$c('1', 'OUTCOME_LEADS'), $c('2', 'OUTCOME_SALES'), $c('3', 'OUTCOME_AWARENESS')]);
vale('duas fases', $g === ['' => ['1', '2', '3'], 'c:' => ['1'], 'v:' => ['2']]);
foreach (array_keys($g) as $p) vale('código cabe em 20 letras', strlen($p . 'platform') <= 20);

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
