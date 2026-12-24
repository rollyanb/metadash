<?php
// tests/painel_ficticio.php — apoio dos testes de tela: sobe uma CÓPIA do painel em 127.0.0.1, com config/ própria,
// banco SQLite em arquivo temporário e clientes inventados. Meta, Telegram e câmbio são um servidor local de respostas
// combinadas ($p->externo); qualquer outra saída para a internet fica fechada. Nada toca produção.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// tabela: colunas. Sufixo # = inteiro, $ = valor com casas, sem sufixo = texto; "=x" é o valor padrão. (a,b) = chave única.
// Colunas e chaves únicas são as do banco de verdade (24/12/2026): o que não existe lá não entra aqui, senão o teste passa e a página falha.
// ad_hourly_sales e ad_hourly_reads são criadas pela própria coleta (includes/vendas_hora_coleta.php); tests/vendas_hora_test.php confere as colunas.
const PF_TABELAS = "
users: username password role=user theme=dark created_at (username)
user_account_permissions: user_id# account_id created_at=agora (user_id,account_id)
remember_tokens: user_id# token expires_at created_at=agora (token)
login_attempts: ip username tries#=0 locked_until last_try (ip,username)
access_log: user_id# username event page ip user_agent created_at=agora
app_errors: level message context script user_id# created_at=agora
system_settings: key value updated_at=agora (key)
sync_log: sync_type status message accounts_synced# created_at=agora
cron_log: ran_at duration_sec$ accounts_synced# conv_records# status notes
meta_token: access_token expires_at updated_at
notifications: user_id# title message link read_at created_at=agora
notify_last_sent: account_id sent_date purchases# revenue$ leads# spend$ sent_at user_id# (account_id,sent_date,user_id)
push_subscriptions: user_id# endpoint p256dh auth created_at=agora updated_at (endpoint)
push_event_last_sent: user_id# event_id# sent_date purchases#=0 leads#=0 revenue$=0 spend$=0 sent_at=agora (user_id,event_id,sent_date)
push_event_mute: user_id# event_id# (user_id,event_id)
ad_accounts: account_id account_name currency=BRL status card_last4 card_brand card_display last_sync sem_imposto_meta#=0 created_at=agora (account_id)
companies: name icon created_by# created_at=agora
company_accounts: company_id# account_id platform created_at=agora
company_user_access: company_id# user_id# created_at=agora
events: name description date_event date_campaign_start date_campaign_end budget$ account_id status=active created_by# created_at=agora updated_at budget_currency
event_accounts: event_id# account_id created_at=agora (event_id,account_id)
event_user_access: event_id# user_id# (event_id,user_id)
event_campaigns: event_id# campaign_id campaign_name objective status effective_status stop_time created_time (event_id,campaign_id)
event_lots: event_id# name lot_date price$ type material_link material_name created_at=agora
event_materials: event_id# name link due_date status created_by# created_at=agora
event_tasks: event_id# title category status=pendente priority=normal due_date notes link created_by# assigned_to# done_at lot_price$ created_at=agora updated_at=agora
event_suggestions: event_id# content created_by# created_at=agora
event_daily_sales: event_id# sale_date total_sales# revenue$ notes created_by# created_at=agora updated_at (event_id,sale_date)
event_audience: event_id# tipo valor impressions# reach# clicks# spend$ purchases# leads# synced_at=agora (event_id,tipo,valor)
event_tags: tag event_id# (tag)
event_financial_entries: event_id# type category_id# description amount$ entry_date created_by# created_at=agora
financial_categories: name type icon is_default# created_by# created_at=agora
event_sync_runs: event_id# requested_by# status date_start date_end message details current_campaign progress_total#=0 progress_done#=0 attempts#=0 created_at=agora started_at updated_at finished_at
event_campaign_sync_stage: run_id# event_id# campaign_id account_id snapshot_date impressions# clicks# spend$ purchases# leads# revenue$ roas$ spend_original$ revenue_original$ currency fx_rate$ created_at=agora (run_id,campaign_id,snapshot_date)
campaign_snapshots: campaign_id account_id snapshot_date impressions# clicks# spend$ purchases# leads# revenue$ roas$ spend_original$ revenue_original$ currency fx_rate$ synced_at (campaign_id,snapshot_date)
campaign_conversion_snapshots: campaign_id account_id snapshot_date campaign_name views# add_to_cart# checkout# purchases# leads# revenue$ revenue_original$ spend$ spend_original$ currency fx_rate$ synced_at=agora link_clicks# landing_views# (campaign_id,snapshot_date)
conversion_snapshots: account_id snapshot_date views# add_to_cart# checkout# purchases# leads# revenue$ spend$ cpv$ cpa_cart$ cpa_checkout$ cpa$ cpl$ roas$ spend_original$ revenue_original$ currency fx_rate$ link_clicks# landing_views# synced_at=agora (account_id,snapshot_date)
spend_snapshots: account_id snapshot_date spend$ impressions# clicks# reach# currency created_at=agora (account_id,snapshot_date)
campaign_actions: event_id# campaign_id campaign_name action previous_status previous_budget$ new_budget$ budget_type reason result error_message created_by# undone_at created_at=agora
ad_creatives: account_id ad_id campaign_id ad_name creative_id title body image_url thumbnail_url is_dynamic#=0 impressions# reach# clicks# ctr$ spend$ leads# purchases# revenue$ roas$ video_views# engagement# score# date_start date_end spend_original$ checkout# messages# synced_at=agora currency (ad_id,account_id)
ad_creative_snapshots: ad_id account_id snapshot_date impressions# reach# clicks# ctr$ spend$ spend_original$ currency engagement# video_views# leads# purchases# revenue$ roas$ checkout# synced_at (ad_id,snapshot_date)
ad_hourly_sales: ad_id snapshot_date sale_hour# account_id campaign_id campaign_name ad_name purchases# revenue_original$ (ad_id,snapshot_date,sale_hour)
ad_hourly_reads: account_id snapshot_date read_at (account_id,snapshot_date)
ad_creative_assets: ad_id account_id asset_id asset_type asset_name thumbnail_url date_start date_end impressions# reach# clicks# spend$ spend_original$ currency leads# purchases# revenue$ cpl$ cpa$ roas$ synced_at (ad_id,asset_id,date_start,date_end)
creative_sync_accounts: account_id last_synced_at last_sync_status created_at=agora (account_id)
transactions: account_id platform=meta transaction_id amount$ currency=BRL transaction_date status description fund_type card_display card_last4 created_at=agora (account_id,transaction_id)
transaction_events: transaction_id# event_id# created_by# created_at=agora (transaction_id)
tiktok_accounts: account_id name created_at=agora (account_id)
paid_transactions: transaction_id account_name billing_account paid_at status payment_method reference total$ subtotal$ taxes$ imported_at=agora (transaction_id)
paid_transaction_items: transaction_id campaign_name value$ period_start period_end event_id# match_source refund_exempt#=0
refunds: event_id# amount$ refund_date method receipt_url receipt_file notes created_by# created_at=agora
refund_allocations: refund_id# item_id# amount$ created_at=agora
projection_cache: event_id# payload updated_at=agora (event_id)
fx_rates: currency rate_date rate$ source created_at=agora (currency,rate_date)
report_tokens: account_id event_id# token label active#=1 created_by# created_at=agora (token)
studio_media: user_id# title original_name stored_path mime_type file_size# category is_default# created_at=agora
meta_proxy_log: method path http_status# created_at=agora
local_clients: name segment icon monthly_budget$ monthly_fee$ whatsapp status=active created_by# created_at=agora notes
local_client_accounts: client_id# account_id created_at=agora (client_id,account_id)
local_client_social: client_id# page_id
local_client_access: client_id# user_id# (client_id,user_id)
local_snapshots: account_id snapshot_date spend$ impressions# reach# frequency$ clicks# conversations# first_replies# post_engagement# page_engagement# reactions# saves# link_clicks# video_views# page_likes# follows# profile_visits# actions_raw spend_original$ currency synced_at=agora (account_id,snapshot_date)
";

/** Troca o que é próprio do MySQL pelo equivalente do SQLite. */
function pfTraduzir(string $sql): string {
    if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS|ALTER TABLE)/i', $sql)) return 'SELECT 1';   // o esquema acima já tem as tabelas
    if (preg_match("/^\s*SHOW TABLES LIKE '([^']+)'/i", $sql, $m)) return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '$m[1]'";
    if (preg_match('/^\s*UPDATE\s+(\w+)\s+(\w+)\s+JOIN\s+(\w+)\s+(\w+)\s+ON\s+(.+?)\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $sql, $m))
        $sql = "UPDATE $m[1] AS $m[2] SET " . str_replace("$m[2].", '', preg_replace('/=\s*(.*?)$/m', '= $1', $m[6])) . " FROM $m[3] $m[4] WHERE ($m[5]) AND ($m[7])";
    $trocas = [
        '/\bSTART TRANSACTION\b/i' => 'BEGIN',
        '/\bINSERT IGNORE\b/i' => 'INSERT OR IGNORE',
        '/\bFOR UPDATE\b(\s+SKIP LOCKED)?/i' => '',
        '/\bON DUPLICATE KEY UPDATE\b/i' => 'ON CONFLICT DO UPDATE SET',
        '/\bVALUES\s*\(\s*(`?\w+`?)\s*\)(?!\s*,?\s*\()(?=[^?]*$|\s*[,)+*\/-]|\s*$)/i' => 'excluded.$1',
        '/\bTIMESTAMPDIFF\s*\(\s*(\w+)\s*,/i' => "TIMESTAMPDIFF('$1',",
        "/(DATE\('[\d-]+'\)|CURDATE\(\))\s*-\s*INTERVAL\s*\(([^)]+)\)\s*DAY/i" => "pf_data('SUB', $1, $2, 'DAY')",
        '/\bDATE_(SUB|ADD)\s*\(\s*(.+?)\s*,\s*INTERVAL\s+(\?|\d+)\s+(\w+)\s*\)/i' => "pf_data('$1', $2, $3, '$4')",
        '/(\w+\(\)|\?|[\w.]+)\s*-\s*INTERVAL\s+(\?|\d+)\s+(\w+)/i' => "pf_data('SUB', $1, $2, '$3')",
        '/(\w+\(\)|\?|[\w.]+)\s*\+\s*INTERVAL\s+(\?|\d+)\s+(\w+)/i' => "pf_data('ADD', $1, $2, '$3')",
        '/GROUP_CONCAT\s*\((.+?)\s+SEPARATOR\s+(\'[^\']*\')\s*\)/is' => 'GROUP_CONCAT($1, $2)',
    ];
    foreach ($trocas as $de => $para) $sql = preg_replace($de, $para, $sql);
    return $sql;
}

/** Os parâmetros vão com o tipo do PHP, como no MySQL sem emulação. */
class PfConsulta extends PDOStatement {
    #[\ReturnTypeWillChange]
    public function execute($params = null) {
        foreach ((array)$params as $k => $v) $this->bindValue(is_int($k) ? $k + 1 : $k, is_bool($v) ? (int)$v : $v,
            $v === null ? PDO::PARAM_NULL : (is_int($v) || is_bool($v) ? PDO::PARAM_INT : PDO::PARAM_STR));
        return parent::execute();
    }
}

class PfBanco extends PDO {
    private $ultimoUso, $caiu = false, $tinhaTransacao = false, $travas = [];
    public $espera;   // segundos que esta conexão aguenta parada; null = o limite de bancoDerrubaApos(); INF = a do próprio teste, que não cai
    /** Conexão parada além do limite cai e não volta, como no servidor. As travas (GET_LOCK) dela caem junto, e o banco desfaz o que ela tinha aberto. */
    private function usar(string $sql = ''): void {
        $limite = $this->espera ?? (is_file(PF_PASTA . '/banco_derruba') ? (float)file_get_contents(PF_PASTA . '/banco_derruba') : INF);
        $cai = $this->espera !== INF && is_file($m = PF_PASTA . '/banco_cai_em') && preg_match(file_get_contents($m), $sql) && unlink($m);
        if (!$this->caiu && ($cai || ($this->ultimoUso !== null && microtime(true) - $this->ultimoUso > $limite))) {
            $this->caiu = true; $this->travas = [];
            if ($this->tinhaTransacao = parent::inTransaction()) parent::rollBack();
        }
        if ($this->caiu) throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $this->ultimoUso = microtime(true);
    }
    public function __construct(string $arquivo) {
        parent::__construct('sqlite:' . $arquivo, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STATEMENT_CLASS => [PfConsulta::class], PDO::ATTR_TIMEOUT => 10]);
        $relogio = function ($f) { return is_file(PF_PASTA . '/banco_em_utc') ? gmdate($f) : date($f); };   // bancoEmUtc()
        $agora = function () use ($relogio) { return $relogio('Y-m-d H:i:s'); };
        $f = [
            'NOW' => $agora, 'CURDATE' => function () use ($relogio) { return $relogio('Y-m-d'); },
            'IF' => function ($c, $a, $b) { return $c ? $a : $b; },
            'GREATEST' => function (...$v) { return in_array(null, $v, true) ? null : max($v); },
            'LEAST' => function (...$v) { return in_array(null, $v, true) ? null : min($v); },
            'CONCAT' => function (...$v) { return in_array(null, $v, true) ? null : implode('', $v); },
            'YEAR' => function ($d) { return $d === null ? null : (int)date('Y', strtotime($d)); },
            'MONTH' => function ($d) { return $d === null ? null : (int)date('n', strtotime($d)); },
            'DATEDIFF' => function ($a, $b) { return $a === null || $b === null ? null : (int)round((strtotime(substr($a, 0, 10)) - strtotime(substr($b, 0, 10))) / 86400); },
            'DATE_FORMAT' => function ($d, $fmt) { return $d === null ? null : date(strtr($fmt, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i', '%s' => 's']), strtotime($d)); },
            'TIMESTAMPDIFF' => function ($u, $a, $b) {
                if ($a === null || $b === null) return null;
                return (int)((strtotime($b) - strtotime($a)) / ['SECOND' => 1, 'MINUTE' => 60, 'HOUR' => 3600, 'DAY' => 86400][strtoupper($u)]);
            },
            'SUBSTRING_INDEX' => function ($t, $sep, $n) { $p = explode($sep, (string)$t); return implode($sep, $n > 0 ? array_slice($p, 0, $n) : array_slice($p, $n)); },
            'pf_data' => function ($op, $d, $n, $u) { return $d === null ? null : date(strlen($d) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d', strtotime($d . ($op === 'SUB' ? ' -' : ' +') . (int)$n . ' ' . strtolower($u))); },
            'GET_LOCK' => function ($nome) {
                if (isset($this->travas[$nome])) return 1;
                $h = fopen(PF_PASTA . '/trava_' . preg_replace('/\W/', '_', $nome), 'c');
                if (!flock($h, LOCK_EX | LOCK_NB)) return 0;
                $this->travas[$nome] = $h;
                return 1;
            },
            'RELEASE_LOCK' => function ($nome) { unset($this->travas[$nome]); return 1; },
        ];
        foreach ($f as $nome => $fn) $this->sqliteCreateFunction($nome, $fn);
    }
    #[\ReturnTypeWillChange]
    public function prepare($sql, $o = []) {
        $this->usar($sql);
        return parent::prepare(pfTraduzir($sql), $o);
    }
    public function beginTransaction(): bool { $this->usar('BEGIN'); return parent::beginTransaction(); }
    public function commit(): bool { $this->usar('COMMIT'); return parent::commit(); }
    public function rollBack(): bool { $this->usar('ROLLBACK'); return parent::rollBack(); }
    /** Depois da queda responde o último estado que conhecia, como o PDO do MySQL. */
    public function inTransaction(): bool { return $this->caiu ? $this->tinhaTransacao : parent::inTransaction(); }
    public function errorInfo(): array { return $this->caiu ? ['HY000', 2006, 'MySQL server has gone away'] : parent::errorInfo(); }
    #[\ReturnTypeWillChange]
    public function exec($sql) { return parent::exec(pfTraduzir($sql)); }
    #[\ReturnTypeWillChange]
    public function query($sql, $modo = null, ...$r) { $q = $this->prepare($sql); $q->execute(); return $q; }
}

/** O banco visto pelo próprio teste, numa conexão que não cai. O painel usa a classe de config/database.example.php, menos no que bancoDevolveErro() explica. */
class PfDatabase {
    private $pdo;
    public function __construct(string $pasta) { $this->pdo = new PfBanco($pasta . '/banco.sqlite'); }
    public function getConnection() { return $this->pdo; }
    public function query($s, $p = []) { $q = $this->pdo->prepare($s); $q->execute($p); return $q; }
    public function fetch($s, $p = []) { return $this->query($s, $p)->fetch() ?: null; }
    public function fetchAll($s, $p = []) { return $this->query($s, $p)->fetchAll(); }
    public function execute($s, $p = []) { $this->query($s, $p); }
    public function insert($s, $p = []) { $this->query($s, $p); return (int)$this->pdo->lastInsertId(); }
}

function pfCriarTabelas(PDO $pdo): void {
    foreach (array_filter(array_map('trim', explode("\n", PF_TABELAS))) as $linha) {
        list($tabela, $resto) = explode(':', $linha, 2);
        $cols = ['id INTEGER PRIMARY KEY AUTOINCREMENT'];
        if (preg_match('/\(([^)]+)\)\s*$/', $resto, $u)) $resto = substr($resto, 0, -strlen($u[0]));
        foreach (preg_split('/\s+/', trim($resto)) as $c) {
            list($nome, $padrao) = array_pad(explode('=', $c, 2), 2, null);
            $tipo = ['#' => 'INTEGER', '$' => 'REAL'][substr($nome, -1)] ?? 'TEXT';
            $cols[] = '`' . rtrim($nome, '#$') . "` $tipo" . ($padrao === null ? '' : ' DEFAULT ' . ($padrao === 'agora' ? "(datetime('now','localtime'))" : "'$padrao'"));
        }
        if (!empty($u[1])) $cols[] = 'UNIQUE(' . $u[1] . ')';
        $pdo->exec("CREATE TABLE `$tabela` (" . implode(', ', $cols) . ')');
    }
}

class PainelFicticio {
    public $pasta, $url, $db, $urlExterna;
    private $processos = [], $cookies = [], $tokens = [];

    /** $arvore: de onde copiar o painel (padrão: esta versão). */
    public function __construct(?string $arvore = null) {
        $arvore = $arvore ?: dirname(__DIR__);
        $this->pasta = sys_get_temp_dir() . '/painel_ficticio_' . bin2hex(random_bytes(6));
        $web = $this->pasta . '/public_html';
        mkdir($web . '/config', 0700, true); mkdir($this->pasta . '/sessoes');
        $porta = self::portaLivre(); $portaExterna = self::portaLivre();
        $this->url = "http://127.0.0.1:$porta"; $this->urlExterna = "http://127.0.0.1:$portaExterna";
        foreach (array_merge(glob($arvore . '/*.php'), glob($arvore . '/{api,admin,includes,cron,tools}/*.php', GLOB_BRACE), glob($arvore . '/*.{js,json,html}', GLOB_BRACE)) as $f) {
            $para = $web . substr($f, strlen($arvore));
            if (!is_dir(dirname($para))) mkdir(dirname($para), 0700, true);
            file_put_contents($para, preg_replace('#https://(graph\.facebook\.com|api\.telegram\.org|api\.frankfurter\.app|open\.er-api\.com|economia\.awesomeapi\.com\.br)#', $this->urlExterna . '/$1', file_get_contents($f)));
        }
        foreach (glob($arvore . '/includes/*.css') as $f) copy($f, $web . '/includes/' . basename($f));
        foreach (['lib', 'assets'] as $d) if (is_dir("$arvore/$d")) symlink(realpath("$arvore/$d"), "$web/$d");

        if (!defined('PF_PASTA')) define('PF_PASTA', $this->pasta);
        $chaves = ''; $vapid = self::chaveEc();
        foreach (['APP_NAME' => 'Painel fictício', 'APP_URL' => 'http://127.0.0.1', 'APP_ENV' => 'teste', 'DEBUG' => false, 'APP_TIMEZONE' => 'America/Sao_Paulo', 'SESSION_KEY' => 'chave-ficticia',
            'VAPID_PUBLIC' => $vapid[1], 'VAPID_PRIVATE' => $vapid[0], 'VAPID_EMAIL' => 'mailto:ninguem@example.com', 'TG_BOT_TOKEN' => 'ficticio', 'META_APP_ID' => '1', 'META_APP_SECRET' => 'segredo-ficticio-do-app',
            'META_PROXY_KEY' => 'chave-de-repasse-ficticia'] as $k => $v) $chaves .= "define('$k', " . var_export($v, true) . ");\n";
        file_put_contents($web . '/config/config.php', "<?php\ndate_default_timezone_set('America/Sao_Paulo');\n" . $chaves . "function metaApiVersion() { return 'v0.0'; }\nrequire_once dirname(__DIR__) . '/includes/crypto.php';\n");
        // a classe do painel é a do exemplo, com a conexão fictícia e repetindo o comando que caiu dentro de uma transação, a não ser depois de bancoDevolveErro()
        $classe = preg_replace('/(function conectar\(\): void \{).*?\n    \}/s', "$1 \$this->pdo = new PfBanco(PF_PASTA . '/banco.sqlite'); }", file_get_contents("$arvore/config/database.example.php"), -1, $trocas);
        if ($trocas !== 1) throw new RuntimeException('config/database.example.php sem a função conectar()');
        $classe = str_replace('if ($emTransacao) throw', "if (\$emTransacao && is_file(PF_PASTA . '/banco_devolve_erro')) throw", $classe);
        file_put_contents($web . '/config/database.php', $classe . "\nif (!defined('PF_PASTA')) define('PF_PASTA', " . var_export($this->pasta, true) . ");\nrequire_once " . var_export($this->pasta . '/apoio.php', true) . ";\n");
        // o servidor de teste não é "cli": libera só a cópia
        file_put_contents($this->pasta . '/apoio.php', preg_replace('/^if \(PHP_SAPI !== \'cli\'\).*$/m', '', file_get_contents(__FILE__), 1));

        $b = new PDO('sqlite:' . $this->pasta . '/banco.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $b->exec('PRAGMA journal_mode = WAL'); pfCriarTabelas($b); $b = null;
        date_default_timezone_set('America/Sao_Paulo');
        $this->db = new PfDatabase($this->pasta);

        // servidor das respostas combinadas: a primeira regra que casar com "MÉTODO caminho corpo" responde
        file_put_contents($this->pasta . '/externo.php', <<<'EXT'
<?php
date_default_timezone_set('America/Sao_Paulo');   // o mesmo dia do painel, também à noite
$pasta = __DIR__; $corpo = file_get_contents('php://input');
$pedido = $_SERVER['REQUEST_METHOD'] . ' ' . urldecode($_SERVER['REQUEST_URI'] . ' ' . $corpo);
file_put_contents($pasta . '/externo.log', json_encode($pedido, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if (is_file($pasta . '/externo_codigo.php')) {
    $r = (require $pasta . '/externo_codigo.php')($_SERVER['REQUEST_METHOD'], strtok($_SERVER['REQUEST_URI'], '?'), $_GET, $corpo);
    if ($r !== null) { http_response_code($r[0]); echo json_encode($r[1]); return true; }
}
foreach (json_decode(file_get_contents($pasta . '/externo.json'), true) as list($regra, $status, $resposta)) {
    if (preg_match('#' . $regra . '#', $pedido)) { http_response_code($status); echo is_string($resposta) ? $resposta : json_encode($resposta); return true; }
}
http_response_code(400); echo json_encode(['error' => ['message' => 'não simulado', 'code' => 100]]);
return true;
EXT);
        $this->externo([]);
        $this->subir($porta, ['-t', $web], $web, '4');
        $this->subir($portaExterna, [$this->pasta . '/externo.php'], $this->pasta, '2');
        register_shutdown_function([$this, 'fechar']);
    }

    private static function portaLivre(): int {
        $s = stream_socket_server('tcp://127.0.0.1:0'); $porta = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s);
        return $porta;
    }
    private function subir(int $porta, array $args, string $pasta, string $filhos): void {
        $log = ['file', $this->pasta . '/servidor.log', 'a'];
        $this->processos[] = proc_open(array_merge($this->php(), ['-S', "127.0.0.1:$porta"], $args), [['file', '/dev/null', 'r'], $log, $log], $canos, $pasta, $this->ambiente() + ['PHP_CLI_SERVER_WORKERS' => $filhos]);
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $porta); $i++) usleep(50000);
    }

    /** Par de chaves P-256 no formato do push: [privada, pública]. */
    public static function chaveEc(): array {
        $d = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']))['ec'];
        $b64 = function ($x) { return rtrim(strtr(base64_encode($x), '+/', '-_'), '='); };
        $p = function ($x) { return str_pad($x, 32, "\0", STR_PAD_LEFT); };
        return [$b64($p($d['d'])), $b64("\4" . $p($d['x']) . $p($d['y']))];
    }

    /** Respostas dos serviços de fora: [[regra (regex sobre "MÉTODO /servidor/caminho corpo"), status, resposta], …]. Zera o registro de pedidos. */
    public function externo(array $regras): void {
        file_put_contents($this->pasta . '/externo.json', json_encode($regras), LOCK_EX);
        file_put_contents($this->pasta . '/externo.log', '');
    }
    /** Resposta calculada: código PHP que devolve function($metodo, $caminho, $consulta, $corpo) => [status, resposta] ou null (valem as regras). */
    public function externoCodigo(string $php): void {
        file_put_contents($this->pasta . '/externo_codigo.php', "<?php\n" . $php, LOCK_EX);
        file_put_contents($this->pasta . '/externo.log', '');
    }
    /** O que o painel pediu para fora desde a última chamada de externo(). */
    public function pedidosExternos(string $filtro = ''): array {
        $l = array_map('json_decode', file($this->pasta . '/externo.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        return array_values(array_filter($l, function ($p) use ($filtro) { return $filtro === '' || preg_match('#' . $filtro . '#', $p); }));
    }

    private function php(): array {
        return [PHP_BINARY, '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'error_reporting=32767', '-d', 'error_log=' . $this->pasta . '/erros.log',
            '-d', 'session.save_path=' . $this->pasta . '/sessoes', '-d', 'sendmail_path=/usr/bin/false', '-d', 'upload_tmp_dir=' . $this->pasta];
    }
    // proxy sem ninguém escutando: qualquer chamada para fora falha na hora
    private function ambiente(): array { return ['PATH' => getenv('PATH'), 'https_proxy' => 'http://127.0.0.1:9', 'http_proxy' => 'http://127.0.0.1:9', 'no_proxy' => '127.0.0.1']; }

    /** O relógio do banco passa a andar em UTC, como pode acontecer na hospedagem; o do PHP continua no fuso do painel. */
    public function bancoEmUtc(): void { touch($this->pasta . '/banco_em_utc'); }
    /** O banco passa a derrubar a conexão que ficar parada mais que isso (segundos). Não vale para a conexão do próprio teste. */
    public function bancoDerrubaApos(float $segundos): void { file_put_contents($this->pasta . '/banco_derruba', (string)$segundos); $this->db->getConnection()->espera = INF; }

    /** A conexão cai uma vez, no primeiro comando que casar com a regra (BEGIN, COMMIT e ROLLBACK também contam). Não vale para a conexão do próprio teste. */
    public function bancoCaiEm(string $regra): void { file_put_contents($this->pasta . '/banco_cai_em', $regra); $this->db->getConnection()->espera = INF; }
    /** Quando a conexão cai dentro de uma transação, o painel reconecta e repete o comando. Depois desta chamada, ele devolve o erro, como em config/database.example.php. */
    public function bancoDevolveErro(): void { touch($this->pasta . '/banco_devolve_erro'); }

    /** Tira, só da cópia, as pausas entre um pedido e outro: elas existem por causa do limite de uso da Meta de verdade. */
    public function semPausas(): void {
        foreach (glob($this->pasta . '/public_html/{api,includes,cron,tools}/*.php', GLOB_BRACE) as $f) file_put_contents($f, preg_replace('/\bu?sleep\(\d+\)/', 'usleep(0)', file_get_contents($f)));
    }

    /** Roda uma tarefa de cron na cópia. Devolve a saída. */
    public function tarefa(string $arquivo, array $args = []): string {
        $p = proc_open(array_merge($this->php(), [$this->pasta . '/public_html/' . $arquivo], $args), [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $this->pasta . '/erros.log', 'a']], $c, $this->pasta . '/public_html', $this->ambiente());
        $saida = stream_get_contents($c[1]); fclose($c[1]); proc_close($p);
        return $saida;
    }

    private function curl(string $quem, string $caminho, array $o) {
        $c = curl_init($this->url . '/' . ltrim($caminho, '/'));
        curl_setopt_array($c, $o + [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
            CURLOPT_COOKIE => implode('; ', array_map(function ($k, $v) { return "$k=$v"; }, array_keys($this->cookies[$quem] ?? []), $this->cookies[$quem] ?? []))]);
        return $c;
    }
    private function resposta(string $quem, string $bruto, int $tamanho, int $status): array {
        $cab = substr($bruto, 0, $tamanho);
        preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)/mi', $cab, $m, PREG_SET_ORDER);
        foreach ($m as $k) { if ($k[2] === '' || $k[2] === 'deleted') unset($this->cookies[$quem][$k[1]]); else $this->cookies[$quem][$k[1]] = $k[2]; }
        $corpo = substr($bruto, $tamanho);
        return ['status' => $status, 'corpo' => $corpo, 'cab' => $cab, 'json' => json_decode($corpo, true)];
    }
    private function pedir(string $quem, string $caminho, array $o = []): array {
        $c = $this->curl($quem, $caminho, $o); $r = curl_exec($c);
        $res = $this->resposta($quem, (string)$r, curl_getinfo($c, CURLINFO_HEADER_SIZE), curl_getinfo($c, CURLINFO_RESPONSE_CODE));
        curl_close($c);
        return $res;
    }

    public function ver(string $quem, string $caminho, array $cab = []): array {
        $r = $this->pedir($quem, $caminho, $cab ? [CURLOPT_HTTPHEADER => $cab] : []);
        if (preg_match('/(?:csrf-token" content|name="_csrf" value)="([^"]+)"/', $r['corpo'], $m)) $this->tokens[$quem] = $m[1];
        return $r;
    }
    /** Formulário comum. $dados pode ter CURLFile. $cab acrescenta cabeçalhos. */
    public function enviar(string $quem, string $caminho, array $dados, array $cab = []): array {
        if (!isset($dados['_csrf'])) $dados['_csrf'] = $this->token($quem);
        $temArquivo = (bool)array_filter($dados, 'is_object');
        return $this->pedir($quem, $caminho, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $temArquivo ? $dados : http_build_query($dados), CURLOPT_HTTPHEADER => $cab]);
    }
    private function opcoesJson(string $quem, array $dados): array {
        return [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($dados), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $this->token($quem)]];
    }
    /** Chamada de API como a tela faz (JSON por POST). */
    public function api(string $quem, string $caminho, array $dados): array { return $this->pedir($quem, $caminho, $this->opcoesJson($quem, $dados)); }
    /** O mesmo pedido N vezes ao mesmo tempo (clique duplo). */
    public function juntos(string $quem, string $caminho, array $dados, int $n = 2): array {
        $multi = curl_multi_init(); $cs = [];
        for ($i = 0; $i < $n; $i++) { $cs[$i] = $this->curl($quem, $caminho, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($dados + ['_csrf' => $this->token($quem)])]); curl_multi_add_handle($multi, $cs[$i]); }
        do { curl_multi_exec($multi, $ativos); curl_multi_select($multi, 0.2); } while ($ativos);
        return array_map(function ($c) use ($quem) { return $this->resposta($quem, (string)curl_multi_getcontent($c), curl_getinfo($c, CURLINFO_HEADER_SIZE), curl_getinfo($c, CURLINFO_RESPONSE_CODE)); }, $cs);
    }

    public function token(string $quem): string { if (empty($this->tokens[$quem])) $this->ver($quem, 'nova-demanda.php'); return $this->tokens[$quem] ?? ''; }
    public function esquecerToken(string $quem): void { unset($this->tokens[$quem]); }
    public function cookies(string $quem): array { return $this->cookies[$quem] ?? []; }
    public function comCookies(string $quem, array $c): void { $this->cookies[$quem] = $c; unset($this->tokens[$quem]); }

    /** Cria a pessoa e entra pela tela de login. */
    public function pessoa(string $nome, string $papel, array $eventos = [], array $contas = []): int {
        $id = $this->db->insert('INSERT INTO users (username, password, role) VALUES (?,?,?)', [$nome, password_hash('senha-ficticia', PASSWORD_BCRYPT, ['cost' => 4]), $papel]);
        foreach ($eventos as $e) $this->db->execute('INSERT INTO event_user_access (event_id, user_id) VALUES (?,?)', [$e, $id]);
        foreach ($contas as $c) $this->db->execute('INSERT INTO user_account_permissions (user_id, account_id) VALUES (?,?)', [$id, $c]);
        return $id;
    }
    public function entrar(string $nome, bool $manter = false, string $senha = 'senha-ficticia'): array {
        $this->comCookies($nome, []);
        $this->ver($nome, 'login.php');
        $r = $this->enviar($nome, 'login.php', ['username' => $nome, 'password' => $senha] + ($manter ? ['remember' => '1'] : []));
        $this->esquecerToken($nome);   // o login troca a chave dos formulários
        return $r;
    }

    /** Erros do PHP e do painel desde a última leitura (sem os avisos de "serviço externo não respondeu"). */
    public function erros(): array {
        $arq = $this->pasta . '/erros.log';
        $linhas = is_file($arq) ? array_values(array_filter(file($arq, FILE_IGNORE_NEW_LINES), function ($l) { return preg_match('/PHP (Fatal|Warning|Parse|Notice)|Uncaught|no such (column|table)|syntax error/i', $l); })) : [];
        file_put_contents($arq, '');
        return $linhas;
    }

    public function fechar(): void {
        foreach ($this->processos as $proc) {
            $st = proc_get_status($proc);
            if ($st['running']) { foreach ($this->filhos($st['pid']) as $f) posix_kill($f, SIGTERM); proc_terminate($proc); }
            proc_close($proc);
        }
        $this->processos = [];
        if ($this->pasta && strpos(basename($this->pasta), 'painel_ficticio_') === 0 && is_dir($this->pasta)) self::apagar($this->pasta);
    }
    private function filhos(int $pid): array { return array_filter(array_map('intval', explode("\n", (string)shell_exec('pgrep -P ' . $pid)))); }
    private static function apagar(string $p): void {
        foreach (array_diff(scandir($p), ['.', '..']) as $f) { $f = "$p/$f"; if (is_dir($f) && !is_link($f)) self::apagar($f); else unlink($f); }
        rmdir($p);
    }
}
