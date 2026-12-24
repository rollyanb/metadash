<?php
// includes/vendas_hora_coleta.php — compras por anúncio e por hora, para o "Vendas do dia". Usado por cron/sync_conversions.php; quem lê é
// includes/vendas_hora.php. A Meta informa a hora da compra, não o minuto. Precisa de metaGet() (includes/meta_api.php).
require_once __DIR__ . '/conv_insights.php';
require_once __DIR__ . '/conexao.php';

// ad_hourly_sales guarda o valor na moeda da conta. Ele vira real na leitura, pela cotação do total daquela campanha e dia: a coleta regrava o total
// quando o câmbio do dia é corrigido, e a hora não pode ficar com outro.
// ad_hourly_reads diz quando cada dia da conta foi lido: sem ela, "não houve venda" e "não coletado" ficariam iguais.
const VENDAS_HORA_TABELAS = [
    'ad_hourly_sales' => "CREATE TABLE IF NOT EXISTS ad_hourly_sales (
        ad_id VARCHAR(50) NOT NULL,
        snapshot_date DATE NOT NULL,
        sale_hour TINYINT UNSIGNED NOT NULL,
        account_id VARCHAR(50) NOT NULL,
        campaign_id VARCHAR(50) NOT NULL,
        campaign_name VARCHAR(255) NULL,
        ad_name VARCHAR(255) NULL,
        purchases INT UNSIGNED NOT NULL,
        revenue_original DECIMAL(12,2) NULL,
        PRIMARY KEY (ad_id, snapshot_date, sale_hour),
        KEY idx_account_date (account_id, snapshot_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'ad_hourly_reads' => "CREATE TABLE IF NOT EXISTS ad_hourly_reads (
        account_id VARCHAR(50) NOT NULL,
        snapshot_date DATE NOT NULL,
        read_at DATETIME NOT NULL,
        PRIMARY KEY (account_id, snapshot_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];

/** Nada daqui lança exceção: falha na hora das vendas fica anotada para registrar() e não atrapalha a coleta dos totais. */
class VendasPorHora {
    const DIAS = 8;                                           // hoje e os sete anteriores, a que a Meta ainda atribui compra
    const COMPRA = 'offsite_conversion.fb_pixel_purchase';    // a mesma ação que o total conta

    private $db, $versao, $token, $pronto = false, $parou = false, $lidas = 0, $falhas = [], $outroFuso = [];

    public function __construct($db, string $versao, string $token) {
        $this->db = $db; $this->versao = $versao; $this->token = $token;
    }

    /** Lê os oito dias da conta num pedido só e troca o que havia deles. Para a hora e o total baterem, chamar logo depois de gravar o total da mesma conta. */
    public function coletar(string $conta, string $nome, string $hoje): void {
        if ($this->parou) return;
        try {
            if (!$this->pronto) { foreach (VENDAS_HORA_TABELAS as $sql) $this->db->execute($sql); $this->pronto = true; }
            $de = date('Y-m-d', strtotime("$hoje -" . (self::DIAS - 1) . ' days'));
            $fuso = $this->fuso($conta);
            if (!$this->mesmaHoraDoPainel($fuso, $de) || !$this->mesmaHoraDoPainel($fuso, $hoje)) { $this->outroFuso[] = "$nome ($fuso)"; return; }
            $quando = date('Y-m-d H:i:s');   // antes do pedido: a hora em que ele começou ainda não tinha acabado
            $compras = $this->compras($conta, $de, $hoje);
            if (!$compras) {
                // a documentação da Meta não garante a compra do pixel separada por hora: ela pode deixar de vir sem dar erro
                $total = (int)$this->db->fetch('SELECT COALESCE(SUM(purchases), 0) AS n FROM campaign_conversion_snapshots WHERE account_id=? AND snapshot_date BETWEEN ? AND ?', [$conta, $de, $hoje])['n'];
                if ($total > 0) throw new RuntimeException("a Meta não informou a hora de nenhuma das {$total} compras");
            }
            $this->gravar($conta, $de, $hoje, $quando, $compras);
            $this->lidas++;
        } catch (Throwable $e) {
            $this->falhas[] = "$nome: " . mb_substr(str_replace($this->token, '***', $e->getMessage()), 0, 160);
        }
    }

    /** Anota a rodada em sync_log e devolve o resumo. */
    public function registrar(): string {
        if (!$this->lidas && !$this->falhas && !$this->outroFuso) return '';
        $msg = "{$this->lidas} conta(s), " . self::DIAS . ' dias';
        if ($this->falhas) $msg .= ' · Falhas: ' . implode(' | ', $this->falhas);
        if ($this->parou) $msg .= ' · as outras contas ficam para a próxima rodada';
        if ($this->outroFuso) $msg .= ' · Hora não mostrada, o fuso da conta não é o do painel: ' . implode(', ', $this->outroFuso);
        $status = !$this->falhas ? 'ok' : ($this->lidas ? 'partial' : 'error');
        try { $this->db->execute("INSERT INTO sync_log (sync_type, status, message, accounts_synced) VALUES ('sales_hourly', ?, ?, ?)", [$status, mb_substr($msg, 0, 1000), $this->lidas]); }
        catch (Throwable $e) { error_log('vendas por hora, registro: ' . $e->getMessage()); }
        return $msg;
    }

    /** O fuso da conta, como America/Sao_Paulo. A Meta não o troca depois que a conta existe: é perguntado uma vez e fica em system_settings. */
    private function fuso(string $conta): string {
        $fuso = $this->db->fetch('SELECT `value` AS v FROM system_settings WHERE `key`=?', ["fuso_$conta"])['v'] ?? '';
        if ($fuso) return $fuso;
        $fuso = $this->pedir("$conta?fields=timezone_name")['timezone_name'] ?? '';
        if (!$fuso) throw new RuntimeException('a Meta não informou o fuso da conta');
        $this->db->execute('REPLACE INTO system_settings (`key`, `value`) VALUES (?, ?)', ["fuso_$conta", $fuso]);
        return $fuso;
    }

    /**
     * A Meta dá a hora no fuso da conta. Só serve se ele marcar a mesma hora que o do painel (o da Bahia serve, o de Manaus não).
     * Converter mudaria a venda de dia, e a soma das horas deixaria de bater com o total.
     */
    private function mesmaHoraDoPainel(string $fuso, string $dia): bool {
        $t = new DateTime("$dia 12:00");
        return (new DateTimeZone($fuso))->getOffset($t) === $t->getOffset();
    }

    /** Uma compra por anúncio, dia e hora, de todas as páginas. Se uma não vier, lança: leitura pela metade não pode tomar o lugar do que já está gravado. */
    private function compras(string $conta, string $de, string $ate): array {
        $caminho = "$conta/insights?fields=ad_id,ad_name,campaign_id,campaign_name,actions,action_values"
            . '&level=ad&time_increment=1&breakdowns=hourly_stats_aggregated_by_advertiser_time_zone&limit=500'
            . '&time_range=' . urlencode(json_encode(['since' => $de, 'until' => $ate]))
            . '&filtering=' . urlencode(json_encode([['field' => 'actions:' . self::COMPRA, 'operator' => 'GREATER_THAN', 'value' => 0]]));
        $compras = []; $depois = '';
        for ($pagina = 1; $pagina <= MAX_PAGES; $pagina++) {
            $r = $this->pedir($caminho . $depois);
            foreach ($r['data'] ?? [] as $l) {
                $dia = $l['date_start'] ?? ''; $hora = substr($l['hourly_stats_aggregated_by_advertiser_time_zone'] ?? '', 0, 2);   // "18:00:00 - 18:59:59"
                if (empty($l['ad_id']) || empty($l['campaign_id']) || $dia < $de || $dia > $ate || !ctype_digit($hora) || $hora > 23) continue;   // a venda fica no total, sem hora
                $n = 0; $valor = null;
                foreach ($l['actions'] ?? [] as $a) if (($a['action_type'] ?? '') === self::COMPRA) $n += (int)($a['value'] ?? 0);
                foreach ($l['action_values'] ?? [] as $a) if (($a['action_type'] ?? '') === self::COMPRA) $valor = round($valor + (float)($a['value'] ?? 0), 2);
                if ($n > 0) $compras["{$l['ad_id']}|$dia|$hora"] = ['ad_id' => $l['ad_id'], 'snapshot_date' => $dia, 'sale_hour' => (int)$hora, 'account_id' => $conta, 'campaign_id' => $l['campaign_id'],
                    'campaign_name' => mb_substr($l['campaign_name'] ?? '', 0, 255), 'ad_name' => mb_substr($l['ad_name'] ?? '', 0, 255), 'purchases' => $n, 'revenue_original' => $valor];
            }
            if (empty($r['paging']['next'])) return $compras;
            if (empty($r['paging']['cursors']['after'])) break;
            // a URL que a Meta manda em "next" não funciona com este token (includes/conv_insights.php); o mesmo pedido com o cursor, sim
            $depois = '&after=' . urlencode($r['paging']['cursors']['after']);
            usleep(120000);
        }
        throw new RuntimeException('a Meta anunciou mais páginas do que deu para ler');
    }

    /** Um pedido à Meta, com as repetições e o prazo de pedir() (includes/conv_insights.php). Lança se ela recusar. */
    private function pedir(string $caminho): array {
        $r = pedir("https://graph.facebook.com/{$this->versao}/{$caminho}&access_token={$this->token}");
        if (is_array($r) && !isset($r['error'])) return $r;
        if (limiteDeChamadas($r)) $this->parou = true;   // vale para todas as contas, e pedir() já esperou e tentou de novo
        throw new RuntimeException($r['error']['message'] ?? 'sem resposta da Meta');
    }

    /** Troca os dias da conta numa transação, para não sobrar linha velha quando a Meta corrige um deles. Se a gravação falhar, o que havia continua. */
    private function gravar(string $conta, string $de, string $ate, string $quando, array $compras): void {
        $pdo = conexaoViva($this->db);   // o banco derruba a conexão que ficou parada durante a conversa com a Meta
        $pdo->beginTransaction();
        try {   // tudo pela conexão que abriu a transação
            $pdo->prepare('DELETE FROM ad_hourly_sales WHERE account_id=? AND snapshot_date BETWEEN ? AND ?')->execute([$conta, $de, $ate]);
            $venda = $pdo->prepare('INSERT INTO ad_hourly_sales (ad_id, snapshot_date, sale_hour, account_id, campaign_id, campaign_name, ad_name, purchases, revenue_original)
                VALUES (:ad_id, :snapshot_date, :sale_hour, :account_id, :campaign_id, :campaign_name, :ad_name, :purchases, :revenue_original)');
            foreach ($compras as $c) $venda->execute($c);
            $lido = $pdo->prepare('REPLACE INTO ad_hourly_reads (account_id, snapshot_date, read_at) VALUES (?,?,?)');
            for ($dia = $de; $dia <= $ate; $dia = date('Y-m-d', strtotime("$dia +1 day"))) $lido->execute([$conta, $dia, $quando]);
            $pdo->commit();
        } catch (Throwable $e) {
            try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $outro) {}   // com a conexão caída também falha; o erro que vale é o primeiro
            throw $e;
        }
    }
}
