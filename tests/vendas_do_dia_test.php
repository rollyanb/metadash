<?php
// Vendas do dia: só números já guardados; o que falta aparece como "ainda não coletado", nunca zero falso. Dados fictícios.
require __DIR__ . '/../includes/vendas_do_dia.php';
$ok = 0; $falhou = 0;
function vale($n, $c) { global $ok, $falhou; if ($c) $ok++; else { $falhou++; echo "FALHOU: $n\n"; } }

class BancoVendas {
    private $p;
    public function __construct() {
        $this->p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        foreach (['CREATE TABLE events (id INT, name TEXT)', 'CREATE TABLE event_campaigns (event_id INT, campaign_id TEXT)',
            'CREATE TABLE event_user_access (event_id INT, user_id INT)', 'CREATE TABLE ad_accounts (account_id TEXT, account_name TEXT)',
            'CREATE TABLE campaign_conversion_snapshots (campaign_id TEXT, account_id TEXT, snapshot_date TEXT, purchases INT, revenue REAL, synced_at TEXT)',
            "INSERT INTO events VALUES (1,'Festival Exemplo'),(2,'Baile Exemplo'),(3,'Evento Alheio')",
            "INSERT INTO event_campaigns VALUES (1,'c1'),(1,'c2'),(2,'c3'),(3,'c4')",
            "INSERT INTO event_user_access VALUES (1,7),(2,7)",
            "INSERT INTO ad_accounts VALUES ('act_11111','Conta Real'),('act_22222','Conta Dólar')",
            // hoje 2026-12-19, ontem 2026-12-18
            "INSERT INTO campaign_conversion_snapshots VALUES ('c1','act_11111','2026-12-19',10,1000,'2026-12-19 15:40:00'),('c2','act_11111','2026-12-19',2,200,'2026-12-19 15:42:00'),
                ('c3','act_22222','2026-12-19',12,1200,'2026-12-19 15:30:00'),('c4','act_22222','2026-12-19',5,500,'2026-12-19 15:30:00'),
                ('c1','act_11111','2026-12-18',8,800,'2026-12-18 23:50:00'),('c3','act_22222','2026-12-18',7,700,'2026-12-18 23:50:00'),
                ('c1','act_11111','2026-12-17',4,0,'2026-12-17 23:50:00')"] as $s) $this->p->exec($s);
    }
    public function exec($s) { $this->p->exec($s); }
    public function fetchAll($s, $a = []) {
        if (strncmp($s, 'SHOW TABLES', 11) === 0) return [];   // antes da primeira coleta por hora
        $q = $this->p->prepare($s); $q->execute($a); return $q->fetchAll();
    }
}
$db = new BancoVendas; $hoje = '2026-12-19';
$adm = ['admin' => true, 'uid' => 1, 'contas' => null];

$v = vddDados($db, $hoje, $adm);
vale('total do dia soma os eventos', $v['total']['vendas'] === 29 && abs($v['total']['valor'] - 2900) < 0.01 && $v['anterior']['vendas'] === 15);
vale('por evento, do maior valor para o menor', count($v['eventos']) === 3 && $v['eventos'][0]['nome'] === 'Festival Exemplo' && $v['eventos'][0]['vendas'] === 12);
vale('hora da última coleta', $v['atualizado'] === '2026-12-19 15:42:00');

$h = renderVendasDoDia($v, $hoje); $t = strip_tags($h);
vale('tela: total, vendas, ticket e comparação', strpos($t, 'R$ 2.900,00') !== false && strpos($t, '29 vendas hoje') !== false && strpos($t, 'R$ 100,00') !== false && strpos($t, '14 a mais que ontem inteiro') !== false);
vale('tela: hora e venda por venda aparecem como não coletado', strpos($t, 'Vendas por hora') !== false && substr_count($t, 'ainda não coletado') >= 1 && strpos($t, 'Melhor hora') !== false && strpos($t, 'A hora de cada compra deste dia ainda não foi coletada.') !== false);
vale('título Por evento aparece uma vez só', substr_count($t, 'Por evento') === 1);
vale('tela: sem lista de venda nem gráfico por hora', strpos($h, 'class="cols"') === false && strpos($h, 'class="v ') === false);
vale('tela: sem rolagem lateral (viewport e sem largura fixa)', strpos($h, 'width=device-width') !== false && strpos($h, 'overflow:hidden') !== false);

$f = vddDados($db, $hoje, $adm, 2);
vale('filtro por evento', $f['total']['vendas'] === 12 && $f['anterior']['vendas'] === 7 && count($f['eventos']) === 1);
$c = vddDados($db, $hoje, $adm, null, 'act_11111');
vale('filtro por conta', $c['total']['vendas'] === 12 && abs($c['total']['valor'] - 1200) < 0.01);

$u = vddDados($db, $hoje, ['admin' => false, 'uid' => 7, 'contas' => null]);
vale('usuário vê só os eventos liberados', $u['total']['vendas'] === 24 && !in_array('Evento Alheio', array_column($u['eventos'], 'nome'), true) && !in_array('Evento Alheio', $u['opcoes']['eventos'], true));
$r = vddDados($db, $hoje, ['admin' => false, 'uid' => 7, 'contas' => ['act_11111']]);
vale('usuário com contas limitadas', $r['total']['vendas'] === 12);
$n = vddDados($db, $hoje, ['admin' => false, 'uid' => 7, 'contas' => []]);
vale('sem conta liberada não vê nada', !$n['total']['coletado'] && !$n['eventos']);

// dia sem dado: nunca zero
$s = vddDados($db, '2026-12-25', $adm); $hs = strip_tags(renderVendasDoDia($s, '2026-12-25'));
vale('dia sem coleta diz ainda não coletado, sem R$ 0', !$s['total']['coletado'] && strpos($hs, 'Ainda não coletado') !== false && strpos($hs, 'R$ 0,00') === false && strpos($hs, '0 vendas') === false);
// compra sem valor: não vira R$ 0
$z = vddDados($db, '2026-12-17', $adm); $hz = strip_tags(renderVendasDoDia($z, $hoje));
vale('compra sem valor registrado não vira R$ 0', $z['total']['vendas'] === 4 && strpos($hz, '4 vendas') !== false && strpos($hz, 'Valor ainda não coletado') !== false && strpos($hz, 'R$ 0,00') === false);
// dia anterior sem coleta
$ha = $hz;
vale('dia anterior sem coleta é declarado', strpos($ha, 'Dia anterior ainda não coletado') !== false && strpos($ha, 'a mais') === false && strpos($ha, 'a menos') === false);

vale('data inválida ou futura vira hoje', vddDia('2026-13-45', $hoje) === $hoje && vddDia('2027-01-01', $hoje) === $hoje && vddDia('x', $hoje) === $hoje && vddDia('2026-12-10', $hoje) === '2026-12-10');
vale('texto do comprador não existe na tela', stripos($h, 'e-mail') === false && stripos($h, 'telefone') === false);
vale('escapa o nome do evento', strpos(renderVendasDoDia(['evento' => null, 'conta' => null, 'atualizado' => null, 'dia' => $hoje, 'ontem' => '2026-12-18', 'total' => ['vendas' => 1, 'valor' => 5.0, 'coletado' => true], 'anterior' => ['vendas' => 0, 'valor' => 0.0, 'coletado' => false], 'eventos' => [['nome' => '<script>x</script>', 'vendas' => 1, 'valor' => 5.0]], 'opcoes' => ['eventos' => [], 'contas' => []]], $hoje), '<script>x') === false);

// (1) campanha em dois eventos e ligação repetida: o total geral conta uma vez; cada evento mostra a sua parte
$d2 = new BancoVendas;
$d2->exec("INSERT INTO event_campaigns VALUES (1,'c1'),(1,'c5'),(2,'c5')");
$d2->exec("INSERT INTO campaign_conversion_snapshots VALUES ('c5','act_11111','2026-12-19',3,300,'2026-12-19 15:00:00')");
$m = vddDados($d2, $hoje, $adm);
vale('campanha em 2 eventos não infla o total', $m['total']['vendas'] === 32 && abs($m['total']['valor'] - 3200) < 0.01);
$porNome = array_column($m['eventos'], 'vendas', 'nome');
vale('ligação repetida não dobra o evento e cada evento mostra a sua parte', $porNome['Festival Exemplo'] === 15 && $porNome['Baile Exemplo'] === 15);
vale('ticket médio usa o total sem repetição', strpos(strip_tags(renderVendasDoDia($m, $hoje)), 'R$ 100,00') !== false);
$mf = vddDados($d2, $hoje, $adm, 1);
vale('filtro por evento soma a campanha uma vez', $mf['total']['vendas'] === 15);

// (2) coleta parcial: conta com dado ontem e sem dado hoje é avisada
$d3 = new BancoVendas;
$d3->exec("DELETE FROM campaign_conversion_snapshots WHERE account_id='act_22222' AND snapshot_date='2026-12-19'");
$pa = vddDados($d3, $hoje, $adm); $hp = strip_tags(renderVendasDoDia($pa, $hoje));
vale('coleta parcial é avisada com o nome da conta', $pa['faltando'] === ['Conta Dólar'] && strpos($hp, 'Coleta incompleta') !== false && strpos($hp, 'Conta Dólar') !== false);
$d3->exec('CREATE TABLE system_settings (`key` TEXT PRIMARY KEY, `value` TEXT)');
$falta = function ($quando) use ($d3, $hoje, $adm) { $d3->exec("REPLACE INTO system_settings VALUES ('conv_ok_act_22222','$quando')"); return vddDados($d3, $hoje, $adm)['faltando']; };
vale('conta lida por inteiro na mesma rodada: não teve veiculação, sem aviso', $falta('2026-12-19 15:41:00') === [] && $falta('2026-12-19 15:55:00') === []);
vale('conta que falhou nas últimas rodadas continua avisada', $falta('2026-12-19 10:00:00') === ['Conta Dólar'] && $falta('2026-12-18 23:59:00') === ['Conta Dólar']);
vale('coleta completa não avisa', $v['faltando'] === [] && strpos($t, 'Coleta incompleta') === false);
vale('dia sem nenhuma coleta não vira aviso de parcial', $s['faltando'] === []);

// (3) filtros continuam disponíveis em dia sem dados; conta com ou sem act_
vale('opções dos filtros não somem em dia sem dados', $s['opcoes']['eventos'] === $v['opcoes']['eventos'] && count($s['opcoes']['contas']) === 2);
$sem = vddDados($db, $hoje, $adm, null, '11111');
vale('conta sem act_ filtra igual', $sem['total']['vendas'] === 12 && $sem['conta'] === 'act_11111');
$hsel = renderVendasDoDia($sem, $hoje);
vale('select da conta marca a escolhida', preg_match('/<option value="act_11111" selected>/', $hsel) === 1);
vale('opções do usuário limitado não vazam', !in_array('Evento Alheio', $u['opcoes']['eventos'], true));

// (4) item do menu fica marcado na própria página
vale('menu: a página marca vendas_do_dia e a barra tem esse item', strpos(file_get_contents(__DIR__ . '/../vendas-do-dia.php'), "\$currentPage = 'vendas_do_dia'") !== false
    && strpos(file_get_contents(__DIR__ . '/../includes/sidebar.php'), "\$currentPage==='vendas_do_dia'") !== false);

echo "$ok passou, $falhou falhou\n";
if (!defined('VDD_SO_DADOS')) exit($falhou ? 1 : 0);
