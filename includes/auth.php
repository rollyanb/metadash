<?php
// includes/auth.php
// Roles: admin | chefe | financeiro | marketing | user

class Auth {

    const REMEMBER_COOKIE  = 'md_remember';
    const REMEMBER_DAYS    = 90;

    // Segundos entre revalidações da sessão no banco (cargo, contas, senha, usuário removido)
    const REVALIDATE_SECONDS = 60;
    // Sem "manter logado", a sessão parada por este tempo pede novo login
    const IDLE_SECONDS = 43200;
    // Janela em que o cookie antigo ainda vale depois de trocado (duas chamadas juntas não deslogam)
    const REMEMBER_GRACE_SECONDS = 60;

    private static $dbOverride = null;

    /** Só para teste: troca o banco usado pela classe. */
    public static function useDb($db) { self::$dbOverride = $db; }

    private static function db() {
        if (self::$dbOverride !== null) return self::$dbOverride;
        if (!class_exists('Database')) require_once dirname(dirname(__FILE__)) . '/config/database.php';
        return Database::getInstance();
    }

    /**
     * Forma guardada no banco do cookie "manter logado". O prefixo deixa o texto guardado com formato
     * diferente do cookie; são 64 caracteres, o mesmo tamanho de antes.
     */
    public static function tokenHash($token) { return 'h:' . substr(hash('sha256', (string)$token), 0, 62); }

    /** Cookie "manter logado" no formato que o painel gera (64 hexadecimais); qualquer outro valor vale como vazio. */
    private static function rememberCookie() {
        $v = isset($_COOKIE[self::REMEMBER_COOKIE]) ? $_COOKIE[self::REMEMBER_COOKIE] : '';
        return is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) ? $v : '';
    }

    private static function isHttps() {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    }

    // ── ACESSO ────────────────────────────────────────────────────

    /** $uso = false: consulta que a página faz sozinha, que não conta como uso da sessão. */
    public static function requireLogin($uso = true) {
        if (!self::checkSession($uso)) {
            header('Location: ' . self::baseUrl() . '/login');
            exit;
        }
        self::logPageView();
    }

    public static function requireAdmin() {
        self::requireLogin();
        if (!self::isAdmin()) {
            header('Location: ' . self::baseUrl() . '/');
            exit;
        }
    }

    public static function isLoggedIn() { return self::checkSession(); }

    // ── SESSÃO × BANCO ────────────────────────────────────────────

    /** A pessoa segue dentro? Confere a sessão e, se ela venceu ou não existe, tenta o "manter logado". */
    private static function checkSession($uso = true) {
        self::startSession();
        if (!empty($_SESSION['user_id']) && !self::sessionExpired()) {
            if (!self::revalidateSession()) { self::forgetSession(); return false; }   // usuário removido ou senha trocada
            if ($uso) $_SESSION['_visto'] = time();
            return true;
        }
        if (self::tryRememberToken()) return true;
        self::clearSession();
        return false;
    }

    /** Sessão que só continua com o "manter logado": parada além do prazo, ou sem a impressão da senha para conferir. */
    private static function sessionExpired() {
        if (PHP_SAPI === 'cli' && self::$dbOverride === null) return false;
        if (!isset($_SESSION['_pw_fp'])) return true;
        return empty($_SESSION['_keep']) && time() - (int)($_SESSION['_visto'] ?? 0) > self::IDLE_SECONDS;
    }

    /** Impressão da senha: muda quando a senha muda; não guarda a senha nem o hash dela. */
    private static function passwordFingerprint($hash) { return substr(hash('sha256', 'md-fp|' . $hash), 0, 32); }

    /**
     * Confere a sessão com o banco no máximo uma vez por minuto: usuário apagado, senha trocada,
     * cargo e contas alterados passam a valer sem esperar novo login.
     * Retorna false se a sessão não vale mais.
     */
    public static function revalidateSession($force = false) {
        if (PHP_SAPI === 'cli' && self::$dbOverride === null) return true;
        if (empty($_SESSION['user_id'])) return true;
        $agora = time();
        if (!$force && isset($_SESSION['_rev_at']) && ($agora - (int)$_SESSION['_rev_at']) < self::REVALIDATE_SECONDS) return true;
        try {
            $db  = self::db();
            $row = $db->fetch("SELECT id, username, password, role FROM users WHERE id = ?", array((int)$_SESSION['user_id']));
        } catch (Exception $e) {
            return true;   // banco fora do ar não derruba quem já está dentro
        }
        if (!$row) return false;
        $fp = self::passwordFingerprint($row['password']);
        if (!isset($_SESSION['_pw_fp']) || !hash_equals($_SESSION['_pw_fp'], $fp)) return false;
        $_SESSION['_rev_at'] = $agora;
        $_SESSION['username'] = $row['username'];
        $_SESSION['role'] = $row['role'] ?: 'user';
        try {
            $rows = $db->fetchAll("SELECT account_id FROM user_account_permissions WHERE user_id = ?", array((int)$row['id']));
            $_SESSION['allowed_accounts'] = array_column($rows, 'account_id');
        } catch (Exception $e) {}
        return true;
    }

    /** Tira o login da sessão. O resto fica: com o "manter logado", ela é retomada e o formulário aberto ainda vale. */
    private static function clearSession() {
        foreach (array('user_id', 'username', 'role', 'theme', 'allowed_accounts', '_pw_fp', '_rev_at', '_keep', '_visto') as $k) unset($_SESSION[$k]);
    }

    /** Esquece o login desta sessão e o cookie "manter logado" (sem apagar a sessão do PHP, para o fluxo seguir). */
    private static function forgetSession() {
        if (!empty($_COOKIE[self::REMEMBER_COOKIE])) {
            self::deleteRememberToken();
            if (PHP_SAPI !== 'cli') self::sendRememberCookie('', time() - 86400);
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        }
        self::clearSession();
    }

    // ── EVENTOS ───────────────────────────────────────────────────

    /**
     * O usuário pode mexer neste evento? $semRestricao são os cargos que enxergam todos os eventos na tela
     * de origem: telas que hoje tratam o chefe como administrador passam array('admin', 'chefe').
     * Os demais cargos precisam de liberação em event_user_access.
     */
    public static function canAccessEvent($eventId, $db = null, $semRestricao = array('admin')) {
        $eventId = (int)$eventId;
        if ($eventId < 1) return false;
        if (in_array(self::getRole(), $semRestricao, true)) return true;
        $uid = self::getUserId();
        if ($uid < 1) return false;
        $db = $db ?: self::db();
        return (bool)$db->fetch("SELECT 1 FROM event_user_access WHERE event_id = ? AND user_id = ?", array($eventId, $uid));
    }

    /** null = todos (admin); senão, a lista de ids liberados. */
    public static function visibleEventIds($db = null) {
        if (self::getRole() === 'admin') return null;
        $db = $db ?: self::db();
        $rows = $db->fetchAll("SELECT event_id FROM event_user_access WHERE user_id = ?", array(self::getUserId()));
        return array_map('intval', array_column($rows, 'event_id'));
    }

    /** Encerra com 403 (JSON ou texto) se o usuário não pode acessar o evento. */
    public static function assertEventAccess($eventId, $json = true, $db = null, $semRestricao = array('admin')) {
        if (self::canAccessEvent($eventId, $db, $semRestricao)) return true;
        http_response_code(403);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('success' => false, 'error' => 'Sem permissão para este evento'));
        } else {
            echo 'Sem permissão para este evento.';
        }
        exit;
    }

    /**
     * Quem troca a própria senha continua logado nesta sessão e, se usa o "manter logado", ganha um novo neste
     * navegador. Chamar depois de revokeRememberTokens(), que derruba o de todos os aparelhos.
     */
    public static function refreshOwnFingerprint($newHash) {
        $_SESSION['_pw_fp'] = self::passwordFingerprint($newHash);
        if (!empty($_SESSION['_keep'])) self::createRememberToken(self::getUserId(), self::db());
    }

    /** Apaga todos os "manter logado" do usuário (troca de senha e remoção do usuário). */
    public static function revokeRememberTokens($db, $userId) {
        $db->execute("DELETE FROM remember_tokens WHERE user_id = ?", array((int)$userId));
    }

    // ── ROLES ─────────────────────────────────────────────────────

    public static function isAdmin() {
        return self::getRole() === 'admin';
    }

    public static function isChefe() {
        return self::getRole() === 'chefe';
    }

    public static function isFinanceiro() {
        return self::getRole() === 'financeiro';
    }

    public static function isMarketing() {
        return self::getRole() === 'marketing';
    }

    public static function getRole() {
        self::startSession();
        return $_SESSION['role'] ?? 'user';
    }

    public static function canAccess($resource) {
        $role = self::getRole();
        $map  = array(
            'dashboard'    => array('admin','chefe','financeiro','marketing','user'),
            'accounts'     => array('admin','chefe','financeiro','marketing','user'),
            'transactions' => array('admin','chefe','financeiro'),
            'marketing'    => array('admin','chefe','marketing'),
            'settings'     => array('admin'),
            'import'       => array('admin'),
            'users'        => array('admin'),
        );
        return in_array($role, isset($map[$resource]) ? $map[$resource] : array());
    }

    public static function getUserId() {
        self::startSession();
        return intval($_SESSION['user_id'] ?? 0);
    }

    public static function getAllowedAccounts() {
        $role = self::getRole();
        if ($role === 'admin') return null;

        self::startSession();

        if (!array_key_exists('allowed_accounts', $_SESSION) || $_SESSION['allowed_accounts'] === null) {
            if (!empty($_SESSION['user_id'])) {
                if (!class_exists('Database')) {
                    require_once dirname(dirname(__FILE__)) . '/config/database.php';
                }
                $db   = Database::getInstance();
                $rows = $db->fetchAll(
                    "SELECT account_id FROM user_account_permissions WHERE user_id = ?",
                    array($_SESSION['user_id'])
                );
                $_SESSION['allowed_accounts'] = array_column($rows, 'account_id');
            } else {
                $_SESSION['allowed_accounts'] = array();
            }
        }

        return $_SESSION['allowed_accounts'];
    }

    /**
     * Garante que o usuário logado pode acessar a conta informada.
     * Admin acessa tudo. Demais roles: precisa estar em user_account_permissions.
     * Em falha, responde 403 (JSON se $json) e encerra.
     */
    public static function assertAccountAccess($accountId, $json = true) {
        $allowed = self::getAllowedAccounts();
        if ($allowed === null) return true; // admin
        if ($accountId !== '' && $accountId !== null && in_array($accountId, $allowed)) return true;
        http_response_code(403);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('success' => false, 'error' => 'Sem permissão para esta conta'));
        } else {
            echo 'Sem permissão para esta conta.';
        }
        exit;
    }

    // ── CSRF ──────────────────────────────────────────────────────

    // Endpoints que não podem carregar o token (Service Worker, callbacks externos)
    private static $csrfExempt = array('api/push_subscribe.php');
    private static $csrfChecked = false;

    public static function csrfToken() {
        self::startSession();
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function csrfField() {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * Validação explícita do CSRF, para endpoints que querem deixar a checagem à vista.
     * enforceCsrf() já roda sozinha em startSession(), e tem guarda de execução única,
     * então chamar isto depois não revalida nada — é só documentação executável.
     * Existe porque api/process_invoice.php e api/tiktok_import.php chamam este nome.
     */
    public static function verifyCsrf() {
        self::startSession();
        self::enforceCsrf();
    }

    /**
     * Valida o token em toda requisição que altera estado (POST/PUT/DELETE/PATCH).
     * Aceita via campo _csrf (forms) ou header X-CSRF-Token (fetch).
     * Chamado automaticamente na primeira interação com a sessão.
     */
    private static function enforceCsrf() {
        if (self::$csrfChecked) return;
        self::$csrfChecked = true;
        if (PHP_SAPI === 'cli') return;
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        if (!in_array($method, array('POST', 'PUT', 'DELETE', 'PATCH'))) return;

        $script = str_replace('\\', '/', isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '');
        foreach (self::$csrfExempt as $ex) {
            if (substr($script, -strlen($ex)) === $ex) return;
        }

        $sent = '';
        if (!empty($_POST['_csrf'])) {
            $sent = $_POST['_csrf'];
        } elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $sent = $_SERVER['HTTP_X_CSRF_TOKEN'];
        }
        $expected = isset($_SESSION['_csrf']) ? $_SESSION['_csrf'] : '';

        if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
            $wantsJson = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
                      || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false)
                      || strpos($script, '/api/') !== false;
            // A sessão terminou, mas o "manter logado" ainda vale: devolve o formulário preenchido para reenviar
            if ($expected === '' && !$wantsJson && self::canOfferRetry() && self::tryRememberToken()) {
                header('Content-Type: text/html; charset=utf-8');
                echo self::retryPage($_POST);
                exit;
            }
            http_response_code(403);
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(array('success' => false, 'error' => 'Sessão expirada ou token inválido. Recarregue a página e tente novamente.', 'csrf' => true));
            } else {
                echo 'Sessão expirada ou token inválido. Volte e recarregue a página antes de enviar novamente.';
            }
            exit;
        }
    }

    /** O envio partiu de uma página do próprio painel? Vale o primeiro cabeçalho presente; sem nenhum, não. */
    private static function fromOwnPage() {
        $host = strtolower((string)(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : ''));
        foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $k) {
            if (empty($_SERVER[$k])) continue;
            $u = parse_url($_SERVER[$k]);
            $h = is_array($u) && isset($u['host']) ? strtolower($u['host'] . (isset($u['port']) ? ':' . $u['port'] : '')) : '';
            return $host !== '' && $h === $host;
        }
        return false;
    }

    /**
     * O formulário só é reapresentado se veio do próprio painel e pode voltar inteiro: com arquivo anexado
     * o navegador não devolve o anexo, e senha ou token não são reescritos na tela.
     */
    private static function canOfferRetry() {
        if (!self::fromOwnPage()) return false;
        $temArquivo = false;
        foreach ($_FILES as $f) {
            $erros = isset($f['error']) ? (array)$f['error'] : array();
            array_walk_recursive($erros, function ($e) use (&$temArquivo) { if ((int)$e !== UPLOAD_ERR_NO_FILE) $temArquivo = true; });
        }
        if ($temArquivo) return false;
        foreach (array_keys($_POST) as $nome) {
            if ($nome !== '_csrf' && preg_match('/pass|senha|token|secret|key/i', (string)$nome)) return false;
        }
        return true;
    }

    /** Reapresenta o que foi digitado com o token novo; o envio só acontece se a pessoa clicar. */
    public static function retryPage(array $post) {
        $campos = '';
        $achatar = function ($dados, $prefixo) use (&$achatar, &$campos) {
            foreach ($dados as $k => $v) {
                $nome = $prefixo === '' ? (string)$k : $prefixo . '[' . $k . ']';
                if ($nome === '_csrf') continue;
                if (is_array($v)) $achatar($v, $nome);
                else $campos .= '<input type="hidden" name="' . htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8') . '">';
            }
        };
        $achatar($post, '');
        return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Confirmar envio</title></head>'
            . '<body style="font-family:system-ui,sans-serif;max-width:480px;margin:12vh auto;padding:0 20px"><h1 style="font-size:20px">Sua sessão foi renovada</h1>'
            . '<p>Nada foi gravado agora. Se você acabou de preencher, toque no botão para enviar. Se só atualizou a página, volte e confira antes: o envio anterior pode já ter sido gravado.</p>'
            . '<form method="post" action="">' . self::csrfField() . $campos . '<button style="min-height:46px;padding:0 22px;font-size:16px">Enviar de novo</button></form></body></html>';
    }

    // ── RATE LIMIT DE LOGIN ───────────────────────────────────────

    const LOGIN_MAX_TRIES = 5;
    const LOGIN_LOCK_MIN  = 15;

    private static function clientIp() {
        return isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : '0.0.0.0';
    }

    private static function ensureLoginAttemptsTable($db) {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $db->execute("CREATE TABLE IF NOT EXISTS login_attempts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ip VARCHAR(45) NOT NULL,
                username VARCHAR(50) NOT NULL,
                tries INT NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                last_try TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ip_user (ip, username),
                KEY idx_locked (locked_until)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Exception $e) {}
    }

    /** Retorna minutos restantes de bloqueio (0 = liberado) */
    public static function loginLockedMinutes($username, $db = null) {
        if ($db === null) {
            if (!class_exists('Database')) require_once dirname(dirname(__FILE__)) . '/config/database.php';
            $db = Database::getInstance();
        }
        self::ensureLoginAttemptsTable($db);
        // Calculado no MySQL para não depender do timezone do PHP vs. do banco
        $row = $db->fetch("SELECT TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS secs FROM login_attempts
                           WHERE ip = ? AND username = ? AND locked_until > NOW()",
            array(self::clientIp(), $username));
        if (!$row) return 0;
        return max(1, (int)ceil($row['secs'] / 60));
    }

    private static function registerFailedLogin($username, $db) {
        self::ensureLoginAttemptsTable($db);
        $db->execute("INSERT INTO login_attempts (ip, username, tries) VALUES (?, ?, 1)
                      ON DUPLICATE KEY UPDATE
                        tries = IF(last_try < NOW() - INTERVAL ? MINUTE, 1, tries + 1),
                        locked_until = IF(tries >= ?, NOW() + INTERVAL ? MINUTE, locked_until)",
            array(self::clientIp(), $username, self::LOGIN_LOCK_MIN, self::LOGIN_MAX_TRIES, self::LOGIN_LOCK_MIN));
        // Limpa registros antigos ocasionalmente
        if (mt_rand(1, 20) === 1) {
            try { $db->execute("DELETE FROM login_attempts WHERE last_try < NOW() - INTERVAL 1 DAY"); } catch (Exception $e) {}
        }
    }

    private static function clearFailedLogins($username, $db) {
        try { $db->execute("DELETE FROM login_attempts WHERE ip = ? AND username = ?", array(self::clientIp(), $username)); } catch (Exception $e) {}
    }

    // ── LOGIN ─────────────────────────────────────────────────────

    public static function login($username, $password, $remember = false, $db = null) {
        if ($db === null) {
            if (!class_exists('Database')) {
                require_once dirname(dirname(__FILE__)) . '/config/database.php';
            }
            $db = Database::getInstance();
        }

        if (self::loginLockedMinutes($username, $db) > 0) {
            self::logAccess('bloqueado', $username, null, $db);
            return false;
        }

        $user = $db->fetch("SELECT * FROM users WHERE username = ?", array($username));
        if (!$user || !password_verify($password, $user['password'])) {
            self::registerFailedLogin($username, $db);
            self::logAccess('login_falha', $username, null, $db);
            // Custo constante para não vazar existência do usuário
            usleep(250000);
            return false;
        }
        self::clearFailedLogins($username, $db);
        self::logAccess('login', $user['username'], $user['id'], $db);

        self::startSession();
        session_regenerate_id(true);
        unset($_SESSION['_csrf']); // token novo por login
        self::populateSession($user, $db);
        $_SESSION['_pw_fp'] = self::passwordFingerprint($user['password']);
        $_SESSION['_rev_at'] = $_SESSION['_visto'] = time();
        $_SESSION['_keep'] = (bool)$remember;

        // Gera token de "manter logado" se solicitado
        if ($remember) {
            self::createRememberToken($user['id'], $db);
        }

        return true;
    }

    // ── LOGOUT ────────────────────────────────────────────────────

    public static function logout() {
        self::startSession();
        if (!empty($_SESSION['user_id'])) {
            self::logAccess('logout', $_SESSION['username'] ?? '', $_SESSION['user_id']);
        }

        // Remove o token do banco se existir
        if (!empty($_COOKIE[self::REMEMBER_COOKIE])) {
            self::deleteRememberToken();
            // Apaga o cookie
            self::sendRememberCookie('', time() - 86400);
        }

        $_SESSION = array();
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    // ── REMEMBER TOKEN ────────────────────────────────────────────

    /**
     * Tenta restaurar sessão a partir do cookie de remember_token.
     * Retorna true se conseguiu restaurar, false caso contrário.
     */
    private static function tryRememberToken() {
        if (empty($_COOKIE[self::REMEMBER_COOKIE])) return false;

        $token = self::rememberCookie();
        $row   = null;
        if ($token !== '') {
            try {
                $db  = self::db();
                // o segundo valor cobre os "manter logado" gravados antes desta versão; são trocados no primeiro uso
                $row = $db->fetch(
                    "SELECT rt.id, rt.user_id, rt.expires_at, u.username, u.role, u.theme, u.password
                     FROM remember_tokens rt
                     JOIN users u ON u.id = rt.user_id
                     WHERE rt.token IN (?, ?) AND rt.expires_at > ?",
                    array(self::tokenHash($token), $token, date('Y-m-d H:i:s'))
                );
            } catch (Exception $e) {
                return false;
            }
        }

        if (!$row) {
            // Token inválido ou expirado — limpa o cookie
            if (PHP_SAPI !== 'cli') self::sendRememberCookie('', time() - 86400);
            return false;
        }

        // Restaura sessão
        self::startSession();
        // a sessão que já era desta pessoa continua a mesma: os pedidos que saíram juntos e o formulário aberto valem.
        // A de outra pessoa, a que não tinha login e a aberta com outra senha ganham número novo.
        $outraSenha = isset($_SESSION['_pw_fp']) && !hash_equals($_SESSION['_pw_fp'], self::passwordFingerprint($row['password']));
        if ($outraSenha || (int)($_SESSION['user_id'] ?? 0) !== (int)$row['user_id']) session_regenerate_id(true);
        self::logAccess('login_auto', $row['username'], $row['user_id'], $db);
        self::populateSession(array(
            'id'       => $row['user_id'],
            'username' => $row['username'],
            'role'     => $row['role'],
            'theme'    => $row['theme'],
        ), $db);
        $_SESSION['_pw_fp'] = self::passwordFingerprint($row['password']);
        $_SESSION['_rev_at'] = $_SESSION['_visto'] = time();
        $_SESSION['_keep'] = true;

        // O cookie é trocado a cada uso. O anterior ainda vale por um minuto, para duas páginas abertas juntas
        // não deslogarem; nesse minuto ele só restaura a sessão: não gera outro cookie nem ganha prazo.
        if (strtotime($row['expires_at']) > time() + self::REMEMBER_GRACE_SECONDS) {
            try {
                self::createRememberToken($row['user_id'], $db);
                self::retireRememberToken($db, $row['id']);
            } catch (Exception $e) {
                error_log('manter logado: troca do cookie falhou: ' . $e->getMessage());   // o cookie atual continua valendo
            }
        }

        return true;
    }

    /** Encurta o prazo do token usado; nunca estende. */
    private static function retireRememberToken($db, $rowId) {
        $ate = date('Y-m-d H:i:s', time() + self::REMEMBER_GRACE_SECONDS);
        $db->execute("UPDATE remember_tokens SET expires_at = ? WHERE id = ? AND expires_at > ?", array($ate, (int)$rowId, $ate));
    }

    private static function sendRememberCookie($valor, $expira) {
        setcookie(self::REMEMBER_COOKIE, $valor, array(
            'expires'  => $expira,
            'path'     => '/',
            'domain'   => '',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    }

    private static function createRememberToken($userId, $db) {
        $token     = bin2hex(random_bytes(32)); // 64 chars hex; o banco guarda a forma de tokenHash()
        $expiresAt = date('Y-m-d H:i:s', time() + self::REMEMBER_DAYS * 86400);

        // Limpa tokens expirados do usuário antes de inserir
        $db->execute(
            "DELETE FROM remember_tokens WHERE user_id = ? AND expires_at <= ?",
            array($userId, date('Y-m-d H:i:s'))
        );

        $db->execute(
            "INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (?, ?, ?)",
            array($userId, self::tokenHash($token), $expiresAt)
        );

        if (PHP_SAPI !== 'cli') self::sendRememberCookie($token, time() + self::REMEMBER_DAYS * 86400);
    }

    /** Apaga do banco o "manter logado" deste navegador. */
    private static function deleteRememberToken() {
        $token = self::rememberCookie();
        if ($token === '') return;
        try {
            self::db()->execute("DELETE FROM remember_tokens WHERE token IN (?, ?)", array(self::tokenHash($token), $token));
        } catch (Exception $e) {
            error_log('manter logado: remoção falhou: ' . $e->getMessage());
        }
    }

    // ── LOG DE ACESSOS ────────────────────────────────────────────

    private static function ensureAccessLogTable($db) {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $db->execute("CREATE TABLE IF NOT EXISTS access_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                username VARCHAR(50) NOT NULL DEFAULT '',
                event VARCHAR(20) NOT NULL,
                page VARCHAR(120) NULL,
                ip VARCHAR(45) NULL,
                user_agent VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_created (created_at),
                KEY idx_user (user_id),
                KEY idx_event (event),
                KEY idx_page (page)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Exception $e) {}
    }

    /**
     * Registra a página visitada pelo usuário logado.
     * Deduplica: mesma página do mesmo usuário só grava de novo após 5 min.
     */
    public static function logPageView() {
        if (PHP_SAPI === 'cli' || empty($_SESSION['user_id'])) return;
        $script = basename(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '');
        if ($script === '' || strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false) return;
        if (in_array($script, array('logout.php', 'sw.js', 'manifest.json'))) return;
        $uid = (int)$_SESSION['user_id'];
        $key = 'pv_' . $script;
        if (isset($_SESSION[$key]) && (time() - $_SESSION[$key]) < 300) return; // já registrado há pouco
        $_SESSION[$key] = time();
        try {
            if (!class_exists('Database')) require_once dirname(dirname(__FILE__)) . '/config/database.php';
            $db = Database::getInstance();
            self::ensureAccessLogTable($db);
            $page = $script;
            // contexto útil: id do evento / conta quando houver
            if (!empty($_GET['id']))         $page .= '?id=' . substr(preg_replace('/[^0-9a-zA-Z_-]/', '', $_GET['id']), 0, 20);
            elseif (!empty($_GET['account'])) $page .= '?conta=' . substr(preg_replace('/[^0-9a-zA-Z_]/', '', $_GET['account']), 0, 24);
            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
            $db->execute("INSERT INTO access_log (user_id, username, event, page, ip, user_agent) VALUES (?,?,?,?,?,?)",
                array($uid, substr((string)($_SESSION['username'] ?? ''), 0, 50), 'pagina', substr($page, 0, 120), self::clientIp(), $ua));
        } catch (Exception $e) {}
    }

    /**
     * Registra um acesso. $event: login | login_falha | login_auto | logout | bloqueado
     * Nunca derruba a aplicação se o log falhar.
     */
    public static function logAccess($event, $username = '', $userId = null, $db = null) {
        try {
            if ($db === null) {
                if (!class_exists('Database')) require_once dirname(dirname(__FILE__)) . '/config/database.php';
                $db = Database::getInstance();
            }
            self::ensureAccessLogTable($db);
            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
            $db->execute("INSERT INTO access_log (user_id, username, event, ip, user_agent) VALUES (?,?,?,?,?)",
                array($userId, substr((string)$username, 0, 50), $event, self::clientIp(), $ua));
            if (mt_rand(1, 50) === 1) {
                $db->execute("DELETE FROM access_log WHERE created_at < NOW() - INTERVAL 180 DAY");
            }
        } catch (Exception $e) {}
    }

    // ── HELPERS ───────────────────────────────────────────────────

    private static function populateSession($user, $db) {
        $_SESSION['user_id']  = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role']     = isset($user['role']) ? $user['role'] : 'user';
        $_SESSION['theme']    = isset($user['theme']) && in_array($user['theme'], array('dark','light'))
                                ? $user['theme'] : 'dark';

        $rows = $db->fetchAll(
            "SELECT account_id FROM user_account_permissions WHERE user_id = ?",
            array($user['id'])
        );
        $_SESSION['allowed_accounts'] = array_column($rows, 'account_id');
    }

    private static function baseUrl() {
        $script = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
        $dir    = dirname($script);
        if (basename($dir) === 'admin' || basename($dir) === 'api') {
            $dir = dirname($dir);
        }
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host     = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
        return $protocol . '://' . $host . rtrim($dir, '/');
    }

    public static function startSession() {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(array(
                'lifetime' => 30 * 24 * 3600,
                'path'     => '/',
                'domain'   => '',
                'secure'   => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ));
            ini_set('session.use_strict_mode', 1);
            // mesmo prazo do cookie acima; o padrão do PHP é 1440 s. Sem "manter logado" vale IDLE_SECONDS
            ini_set('session.gc_maxlifetime', (string)(30 * 24 * 3600));
            session_start();
        }
        self::enforceCsrf();
    }
}
