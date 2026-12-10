<?php
// api/meta_proxy.php
// Repasse interno para a Graph API usando o token da Meta salvo (cifrado) em meta_token.
// Uso: header X-Proxy-Key + path + params (JSON). Só contas da lista permitida.
// O token nunca sai na resposta, no log nem em mensagem de erro.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
ini_set('display_errors', '0');

require_once __DIR__ . '/../includes/meta_api.php';

const PROXY_ALLOWED_ACCOUNTS = ['1735480781048311', '638703921506633'];
// POST só em criação/edição de objetos de anúncio (ou em um ID numérico, para editar).
const PROXY_POST_LAST_SEGMENTS = ['campaigns', 'adsets', 'ads', 'adcreatives', 'adimages', 'advideos', 'customaudiences'];
const PROXY_BLOCKED_SEGMENTS = [
    'me', 'users', 'assigned_users', 'system_users', 'permissions', 'roles',
    'business', 'businesses', 'owned_businesses', 'client_businesses',
    'owned_ad_accounts', 'client_ad_accounts', 'pending_users', 'agencies',
    'business_users', 'access_tokens', 'debug_token', 'oauth',
];

function proxyOut($data, $status, $logPath = '', $method = '') {
    proxyLog($method, $logPath, $status);
    http_response_code($status);
    echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function proxyErr($msg, $status, $logPath = '', $method = '') {
    proxyOut(['error' => ['message' => $msg, 'type' => 'MetaDashProxy']], $status, $logPath, $method);
}

function proxyLog($method, $path, $status) {
    try {
        $db = Database::getInstance();
        $db->execute("CREATE TABLE IF NOT EXISTS meta_proxy_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            created_at DATETIME NOT NULL,
            method VARCHAR(8) NOT NULL,
            path VARCHAR(255) NOT NULL,
            http_status SMALLINT NOT NULL,
            INDEX (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->execute("INSERT INTO meta_proxy_log (created_at, method, path, http_status) VALUES (NOW(), ?, ?, ?)",
            [substr((string)$method, 0, 8), substr((string)$path, 0, 255), (int)$status]);
    } catch (Throwable $e) {
        // log é auxiliar; falha aqui não derruba a resposta
    }
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// 1. Autenticação
$key = defined('META_PROXY_KEY') ? (string)META_PROXY_KEY : '';
$sent = (string)($_SERVER['HTTP_X_PROXY_KEY'] ?? '');
if ($key === '' || strlen($key) < 32 || $sent === '' || !hash_equals($key, $sent)) {
    proxyErr('Acesso negado', 403, '-', $method);
}

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    proxyErr('Método não permitido', 405, '-', $method);
}

// 2. Entrada: query string, form ou corpo JSON
$input = $_GET;
if ($method === 'POST') {
    $json = json_decode(file_get_contents('php://input') ?: '', true);
    $input = array_merge($input, is_array($json) ? $json : $_POST);
}
$path = trim((string)($input['path'] ?? ''), "/ \t\n");
$params = $input['params'] ?? [];
if (is_string($params)) {
    $params = $params === '' ? [] : json_decode($params, true);
    if (!is_array($params)) proxyErr('params precisa ser JSON (objeto)', 400, $path, $method);
}
if (!is_array($params)) proxyErr('params precisa ser JSON (objeto)', 400, $path, $method);

// 3. Validação do path
if ($path === '' || !preg_match('#^[A-Za-z0-9_]+(/[A-Za-z0-9_]+)*$#', $path) || strlen($path) > 200) {
    proxyErr('path inválido', 400, substr($path, 0, 200), $method);
}
$segments = explode('/', strtolower($path));
if ($method === 'POST') {
    $last = end($segments);
    if (!preg_match('/^\d+$/', $last) && !in_array($last, PROXY_POST_LAST_SEGMENTS, true)) {
        proxyErr('POST não permitido neste path', 403, $path, $method);
    }
}
foreach ($segments as $s) {
    if (in_array($s, PROXY_BLOCKED_SEGMENTS, true)) proxyErr('path bloqueado', 403, $path, $method);
}
foreach (array_keys($params) as $k) {
    $lk = strtolower((string)$k);
    if (in_array($lk, ['access_token', 'method', 'appsecret_proof', 'batch'], true)) {
        proxyErr('parâmetro não permitido: ' . $k, 403, $path, $method);
    }
}

// Toda conta citada (path ou params) tem de estar na lista
$haystack = $path . ' ' . json_encode($params);
if (preg_match_all('/act_(\d+)/i', $haystack, $m)) {
    foreach ($m[1] as $acc) {
        if (!in_array($acc, PROXY_ALLOWED_ACCOUNTS, true)) proxyErr('conta não permitida', 403, $path, $method);
    }
}

$api = new MetaAPI();
$token = $api->getTokenValue();
if (!$token) proxyErr('Token da Meta indisponível no MetaDash', 503, $path, $method);
$base = 'https://graph.facebook.com/' . metaApiVersion() . '/';

function proxyCall($url, $method, $token, $params) {
    $ch = curl_init();
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: Bearer ' . $token],
    ];
    $flat = [];
    foreach ($params as $k => $v) $flat[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (is_bool($v) ? ($v ? 'true' : 'false') : $v);
    if ($method === 'POST') {
        $opts[CURLOPT_URL] = $url;
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($flat);
    } else {
        $opts[CURLOPT_URL] = $url . ($flat ? '?' . http_build_query($flat) : '');
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$body, $code];
}

// Path que começa por ID numérico (anúncio, conjunto, campanha, criativo):
// confere de qual conta é antes de repassar
if (preg_match('/^\d+$/', $segments[0])) {
    [$b, $c] = proxyCall($base . $segments[0], 'GET', $token, ['fields' => 'account_id']);
    $d = json_decode((string)$b, true);
    $acc = is_array($d) ? (string)($d['account_id'] ?? '') : '';
    if ($acc === '' || !in_array($acc, PROXY_ALLOWED_ACCOUNTS, true)) {
        proxyErr('objeto fora das contas permitidas (ou sem account_id)', 403, $path, $method);
    }
}

[$body, $code] = proxyCall($base . $path, $method, $token, $params);
if ($body === false || $body === '') proxyErr('Falha ao falar com a Graph API', 502, $path, $method);

// Garantia extra: o token nunca volta na resposta
$body = str_replace($token, '***', $body);
proxyOut($body, $code ?: 502, $path, $method);
