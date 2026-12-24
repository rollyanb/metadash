<?php
// config/database.php — COPIE este arquivo, remova o .example e preencha com suas credenciais reais
// NÃO comite o database.php real — ele está no .gitignore
require_once __DIR__ . '/config.php';   // define também o fuso do PHP

define('DB_HOST',     '127.0.0.1');
define('DB_PORT',     3306);
define('DB_NAME',     'nome_do_banco');
define('DB_USER',     'usuario_do_banco');
define('DB_PASSWORD', 'senha_do_banco');
define('DB_CHARSET',  'utf8mb4');

class Database {
    private static $instance = null;
    private $pdo;

    private function __construct() { $this->conectar(); }

    private function conectar(): void {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $this->pdo = new PDO($dsn, DB_USER, DB_PASSWORD, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $this->pdo->exec("SET time_zone = '-03:00'");   // NOW() e CURDATE() no mesmo fuso do PHP
    }

    public static function getInstance(): self {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    /** Devolve a conexão como estiver, mesmo que o banco já a tenha derrubado. Antes de abrir transação, use conexaoViva() (includes/conexao.php). */
    public function getConnection(): PDO { return $this->pdo; }

    /**
     * O banco derruba a conexão parada por mais de alguns segundos: reconecta e tenta mais uma vez. Dentro de uma transação não tenta, porque ela já se
     * perdeu e quem a abriu precisa saber: devolve o erro, e a chamada seguinte encontra a conexão nova.
     */
    public function query(string $sql, array $params = []): PDOStatement {
        // caiu num commit() ou rollBack(), fora daqui: quem chamou já recebeu o erro. inTransaction() continua dizendo que sim, para sempre
        if (self::caiu($this->pdo->errorInfo()[2])) $this->conectar();
        $emTransacao = $this->pdo->inTransaction();
        try { return $this->rodar($sql, $params); }
        catch (PDOException $e) {
            if (!self::caiu($e->getMessage())) throw $e;
            $this->conectar();
            if ($emTransacao) throw $e;
            return $this->rodar($sql, $params);
        }
    }

    private static function caiu(?string $erro): bool { return (bool)preg_match('/gone away|Lost connection/i', (string)$erro); }

    private function rodar(string $sql, array $params): PDOStatement {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public function fetch(string $sql, array $params = []): ?array { return $this->query($sql, $params)->fetch() ?: null; }

    public function fetchAll(string $sql, array $params = []): array { return $this->query($sql, $params)->fetchAll(); }

    public function execute(string $sql, array $params = []): void { $this->query($sql, $params); }

    public function insert(string $sql, array $params = []): int {
        $this->query($sql, $params);
        return (int)$this->pdo->lastInsertId();
    }
}
