<?php
// Endereços digitados pelo time: só entra link da web, e o que já estava guardado não trava a edição.
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }
require __DIR__ . '/painel_ficticio.php';
require __DIR__ . '/../includes/link.php';
foreach (['' => '', '  ' => '', 'https://drive.google.com/x?a=1' => 'https://drive.google.com/x?a=1', ' http://site.com ' => 'http://site.com', 'drive.google.com/pasta' => 'https://drive.google.com/pasta', 'site.com.br' => 'https://site.com.br'] as $t => $v) vale("\"$t\" vira \"$v\"", linkWeb($t) === $v);
foreach (['javascript:alert(1)', ' JavaScript:alert(1)', 'data:text/html,x', 'file:///x', 'texto solto', 'https://', 'https://a b', "https://x\"onclick=", 'java' . "\n" . 'script:x'] as $t) vale('"' . trim($t) . '" não é link', linkWeb($t) === null);

$p = new PainelFicticio(getenv('PAINEL_ARVORE') ?: null); $db = $p->db;
$db->execute("INSERT INTO events (id, name, status) VALUES (1,'Festa Exemplo','active')");
$db->execute("INSERT INTO event_tasks (id, event_id, title, link, created_by) VALUES (1,1,'Antiga','pasta do cliente',1)");
$db->execute("INSERT INTO event_materials (id, event_id, name, link, status, created_by) VALUES (1,1,'Antigo','pasta do cliente','pendente',1)");
$p->pessoa('dona', 'admin'); $p->entrar('dona');
$api = function ($a, $d) use ($p) { return $p->api('dona', "api/events.php?action=$a", ['action' => $a] + $d)['json']; };
$link = function ($tab, $id) use ($db) { return $db->fetch("SELECT link FROM $tab WHERE id=?", [$id])['link'] ?? null; };
$n = function ($tab) use ($db) { return (int)$db->fetch("SELECT COUNT(*) n FROM $tab")['n']; };
$r = $api('create_task', ['event_id' => 1, 'title' => 'Nova', 'link' => 'javascript:alert(1)']);
vale('tarefa com link inválido é recusada com aviso', !empty($r['error']) && $n('event_tasks') === 1);
$r = $api('create_task', ['event_id' => 1, 'title' => 'Nova', 'link' => 'drive.google.com/x']);
vale('só o domínio ganha https', empty($r['error']) && $db->fetch("SELECT link FROM event_tasks WHERE title='Nova'")['link'] === 'https://drive.google.com/x');
$r = $api('update_task', ['id' => 1, 'title' => 'Antiga 2', 'link' => 'pasta do cliente']);
vale('editar outro campo não trava por causa do link antigo', empty($r['error']) && $db->fetch('SELECT title FROM event_tasks WHERE id=1')['title'] === 'Antiga 2' && $link('event_tasks', 1) === 'pasta do cliente');
$r = $api('update_task', ['id' => 1, 'link' => 'javascript:alert(1)']);
vale('trocar por link inválido é recusado', !empty($r['error']) && $link('event_tasks', 1) === 'pasta do cliente');
$r = $api('create_material', ['event_id' => 1, 'name' => 'Arte', 'link' => 'javascript:alert(1)']); vale('material com link inválido é recusado', !empty($r['error']) && $n('event_materials') === 1);
$r = $api('update_material', ['id' => 1, 'name' => 'Antigo 2']); vale('material: sem mandar o link, ele fica', empty($r['error']) && $link('event_materials', 1) === 'pasta do cliente');
$r = $api('update_material', ['id' => 1, 'link' => '']); vale('material: link pode ser apagado', empty($r['error']) && (string)$link('event_materials', 1) === '');
vale('nenhum erro do PHP: ' . implode(' | ', array_slice($e = $p->erros(), 0, 3)), !$e);
echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
