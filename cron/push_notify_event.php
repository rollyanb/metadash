<?php
// cron/push_notify_event.php — push por EVENTO.
//
// Substitui o envio por conta (cron/push_notify.php). Cada usuário recebe aviso
// dos eventos ativos a que tem acesso (admin: todos), sem configurar conta.
// Evento novo entra sozinho; quem não quiser um evento silencia só ele.
//
// Modo (system_settings 'push_mode'):
//   'conta'  (padrão) -> este script não envia nada; o cron antigo segue valendo
//   'evento'          -> este script envia
// Parâmetros CLI:
//   --seco  mostra o que seria enviado; não envia e não grava
//   --seed  grava a linha de base de hoje sem enviar (rodar antes de ligar)
if (PHP_SAPI !== 'cli' && !defined('PUSH_TESTE') && !defined('PUSH_SEED')) { http_response_code(403); exit('Acesso negado'); }

date_default_timezone_set('America/Sao_Paulo');
$base = defined('PUSH_BASE') ? PUSH_BASE : dirname(__DIR__);
require_once $base . '/config/database.php';
require_once $base . '/includes/webpush.php';
require_once $base . '/includes/notify.php';   // define as chaves VAPID

$argsCli = $argv ?? [];
$seco = defined('PUSH_TESTE') || in_array('--seco', $argsCli, true);
$seed = defined('PUSH_SEED') || in_array('--seed', $argsCli, true);

$db    = Database::getInstance();
$today = date('Y-m-d');
$cfg   = function ($k, $d) use ($db) {
    $r = $db->fetch("SELECT value FROM system_settings WHERE `key`=?", [$k]);
    return ($r && $r['value'] !== '') ? $r['value'] : $d;
};

if (!$seco && !$seed) {
    if ($cfg('push_mode', 'conta') !== 'evento') exit;
    $h = (int)date('H');
    if ($h < (int)$cfg('push_hour_start', 10) || $h >= (int)$cfg('push_hour_end', 20)) exit;
    // duas execuções juntas mandariam o mesmo aviso duas vezes; a trava cai sozinha quando a tarefa termina
    if ((int)($db->fetch("SELECT GET_LOCK('metadash_push_evento', 0) AS got")['got'] ?? 0) !== 1) exit;
}

if (!$seco) {
    $db->execute("CREATE TABLE IF NOT EXISTS push_event_last_sent (
        user_id INT UNSIGNED NOT NULL, event_id INT UNSIGNED NOT NULL, sent_date DATE NOT NULL,
        purchases INT DEFAULT 0, leads INT DEFAULT 0, revenue DECIMAL(12,2) DEFAULT 0, spend DECIMAL(12,2) DEFAULT 0,
        sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, event_id, sent_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->execute("CREATE TABLE IF NOT EXISTS push_event_mute (
        user_id INT UNSIGNED NOT NULL, event_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (user_id, event_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
$temTabela = function ($t) use ($db) { return (bool)$db->fetch("SHOW TABLES LIKE '$t'"); };
$temMute = $temTabela('push_event_mute');
$temBase = $temTabela('push_event_last_sent');

// Totais de hoje por evento ativo (valores já em BRL)
$eventos = $db->fetchAll("
    SELECT e.id, e.name,
           SUM(c.purchases) purchases, SUM(c.leads) leads,
           SUM(c.revenue) revenue, SUM(c.spend) spend
    FROM events e
    JOIN event_campaigns ec ON ec.event_id = e.id
    JOIN campaign_conversion_snapshots c ON c.campaign_id = ec.campaign_id AND c.snapshot_date = ?
    WHERE e.status = 'active'
    GROUP BY e.id, e.name", [$today]);

// Destinatários: só quem tem aparelho inscrito
$usuarios = $db->fetchAll("SELECT DISTINCT u.id, u.username, u.role FROM users u
                           JOIN push_subscriptions s ON s.user_id = u.id");

$money = function ($v) { return 'R$' . number_format((float)$v, 2, ',', '.'); };
$fila = []; $gravar = [];

foreach ($usuarios as $u) {
    $acesso = null;   // null = todos (admin)
    if ($u['role'] !== 'admin') {
        $acesso = array_flip(array_column($db->fetchAll(
            "SELECT event_id FROM event_user_access WHERE user_id=?", [$u['id']]), 'event_id'));
    }
    $mudos = $temMute ? array_flip(array_column($db->fetchAll(
        "SELECT event_id FROM push_event_mute WHERE user_id=?", [$u['id']]), 'event_id')) : [];

    $avisos = [];
    foreach ($eventos as $e) {
        if ($acesso !== null && !isset($acesso[$e['id']])) continue;
        if (isset($mudos[$e['id']])) continue;

        $ant = $temBase ? $db->fetch("SELECT purchases, leads, revenue FROM push_event_last_sent
                    WHERE user_id=? AND event_id=? AND sent_date=?", [$u['id'], $e['id'], $today]) : null;
        $nP = max(0, (int)$e['purchases'] - (int)($ant['purchases'] ?? 0));
        $nL = max(0, (int)$e['leads']     - (int)($ant['leads'] ?? 0));
        $nR = max(0, (float)$e['revenue'] - (float)($ant['revenue'] ?? 0));
        if (!$seed && $nP === 0 && $nL === 0) continue;

        $linha = [$u['id'], $e['id'], $today, $e['purchases'], $e['leads'], $e['revenue'], $e['spend']];
        if ($seed) { $gravar[] = $linha; continue; }

        $l = [];
        if ($nP > 0) {
            $l[] = "{$nP} " . ($nP == 1 ? 'nova compra' : 'novas compras') . ' · ' . $money($nR);
            $l[] = 'Hoje: ' . (int)$e['purchases'] . ' compras · ' . $money($e['revenue']);
            if ($e['spend'] > 0) {
                $l[] = 'Gasto: ' . $money($e['spend']) . ' · ROAS ' . number_format($e['revenue'] / $e['spend'], 2, ',', '.') . 'x';
                $l[] = 'Custo por compra: ' . $money($e['spend'] / max(1, (int)$e['purchases']));
            }
        }
        if ($nL > 0) $l[] = "{$nL} " . ($nL == 1 ? 'novo lead' : 'novos leads') . ' (hoje: ' . (int)$e['leads'] . ')';

        $avisos[] = [
            'peso'    => $nP * 1000 + $nL,
            'linha'   => $linha,
            'payload' => json_encode([
                'title' => $e['name'] . ' — ' . date('d/m H:i'),
                'body'  => implode("\n", $l),
                'url'   => '/event.php?id=' . $e['id'],
                // tag própria: sem ela o sw.js usa a mesma para tudo e um evento apaga o outro
                'tag'   => 'evento-' . $e['id'],
            ], JSON_UNESCAPED_UNICODE),
        ];
    }
    if (!$avisos) continue;
    usort($avisos, function ($a, $b) { return $a['peso'] <=> $b['peso']; }); // mais forte chega por último, fica no topo

    $subs = $db->fetchAll("SELECT endpoint,p256dh,auth FROM push_subscriptions WHERE user_id=?", [$u['id']]);
    if ($seco) {
        echo "\n>>> {$u['username']} — " . count($avisos) . " aviso(s) x " . count($subs) . " aparelho(s)\n";
        foreach ($avisos as $a) { $p = json_decode($a['payload'], true); echo "  [{$p['title']}]\n    " . str_replace("\n", "\n    ", $p['body']) . "\n"; }
    }
    foreach ($avisos as $a) $fila[] = [$subs, $a['payload'], $a['linha']];
}

if ($seco) { echo "\nSECO: " . array_sum(array_map(function ($f) { return count($f[0]); }, $fila)) . " envio(s) seriam feitos. Nada enviado nem gravado.\n"; return; }

$salvar = function (array $linha) use ($db) {
    // GREATEST: se a Meta revisar um número para baixo, não reavisa o mesmo
    $db->execute("INSERT INTO push_event_last_sent (user_id,event_id,sent_date,purchases,leads,revenue,spend)
        VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE purchases=GREATEST(purchases,VALUES(purchases)), leads=GREATEST(leads,VALUES(leads)),
          revenue=GREATEST(revenue,VALUES(revenue)), spend=VALUES(spend)", $linha);
};
if ($seed) { array_map($salvar, $gravar); echo 'Linha de base gravada: ' . count($gravar) . " registro(s). Nada enviado.\n"; return; }

$motivo = null;
if (!SimpleWebPush::disponivel($motivo)) {
    $db->execute("INSERT INTO sync_log (sync_type,status,message) VALUES ('push','error',?)", ['Push indisponível: ' . $motivo]);
    exit(1);
}
$wp = new SimpleWebPush(VAPID_PUBLIC, VAPID_PRIVATE, VAPID_EMAIL);
$ok = $falha = 0;
foreach ($fila as list($subs, $payload, $linha)) {
    $chegou = false;
    foreach ($subs as $s) {
        $r = $wp->send($s['endpoint'], $s['p256dh'], $s['auth'], $payload);
        if ($r['ok']) { $ok++; $chegou = true; }
        else { $falha++; if ($r['expirado']) $db->execute("DELETE FROM push_subscriptions WHERE endpoint=?", [$s['endpoint']]); }
        usleep(120000);
    }
    // só conta como avisado se chegou em algum aparelho; senão as vendas entram no próximo aviso
    if ($chegou) $salvar($linha);
}
if ($ok || $falha) {
    $db->execute("INSERT INTO sync_log (sync_type,status,message) VALUES ('push',?,?)",
        [$falha ? 'partial' : 'ok', "por evento: {$ok} enviado(s), {$falha} falha(s)"]);
}
echo "Push por evento: {$ok} enviados, {$falha} falhas\n";
