<?php
// includes/local_report_mail.php — SMTP, fila e envio do relatório mensal.
// Regras: a senha nunca é exibida nem registrada; teste vai só para o e-mail do dono;
// automático desligado por padrão (geral e por cliente); um envio por cliente e mês.
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/local_report_data.php';

const LR_MAX_TENTATIVAS = 3;

function lrConfig($db, string $chave, string $padrao = ''): string {
    $r = $db->fetch("SELECT `value` FROM system_settings WHERE `key`=?", ['lr_' . $chave]);
    return $r ? (string)$r['value'] : $padrao;
}
function lrSalvarConfig($db, string $chave, string $valor): void {
    $db->execute("DELETE FROM system_settings WHERE `key`=?", ['lr_' . $chave]);
    $db->execute("INSERT INTO system_settings (`key`,`value`) VALUES (?,?)", ['lr_' . $chave, $valor]);
}
function lrEmailValido($e): bool { return (bool)filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n,;]/', $e); }

/** Grava o SMTP. Senha vazia mantém a atual. Devolve a mensagem de erro ou null. */
function lrSalvarSmtp($db, array $p): ?string {
    $host = trim($p['smtp_host'] ?? ''); $porta = (int)($p['smtp_port'] ?? 587);
    $seg = ($p['smtp_secure'] ?? 'tls') === 'ssl' ? 'ssl' : 'tls';
    $remetente = trim($p['smtp_from'] ?? ''); $dono = trim($p['email_dono'] ?? '');
    if ($host !== '' && !preg_match('/^[a-z0-9.-]+$/i', $host)) return 'Servidor SMTP inválido.';
    if ($porta < 1 || $porta > 65535) return 'Porta inválida.';
    if ($remetente !== '' && !lrEmailValido($remetente)) return 'E-mail remetente inválido.';
    if ($dono !== '' && !lrEmailValido($dono)) return 'E-mail do dono inválido.';
    $senha = (string)($p['smtp_pass'] ?? '');
    if ($senha !== '' && !Crypto::enabled()) return 'O servidor não tem chave de cifragem: a senha não foi salva.';
    foreach (['smtp_host'=>$host, 'smtp_port'=>(string)$porta, 'smtp_secure'=>$seg, 'smtp_user'=>trim($p['smtp_user'] ?? ''),
              'smtp_from'=>$remetente, 'email_dono'=>$dono, 'auto_geral'=>empty($p['auto_geral']) ? '0' : '1',
              'dia_envio'=>(string)max(8, min(28, (int)($p['dia_envio'] ?? 8)))] as $k => $v) lrSalvarConfig($db, $k, $v);
    if ($senha !== '') lrSalvarConfig($db, 'smtp_pass', Crypto::encrypt($senha));
    return null;
}

/** Tira a senha (e o base64 dela) de qualquer mensagem antes de gravar ou mostrar. */
function lrLimparErro(string $msg, string $senha = ''): string {
    if ($senha !== '') $msg = str_replace([$senha, base64_encode($senha)], '***', $msg);
    return mb_substr(trim(preg_replace('/\s+/', ' ', $msg)), 0, 250);
}

/** Texto do mês grande demais para o PDF? Devolve o aviso; nada é cortado sem avisar. */
function lrExcessoDeTexto(array $p): ?string {
    foreach (['fizemos'=>'O que fizemos', 'proximo'=>'O que vem', 'precisamos'=>'Precisamos de você'] as $k => $rotulo) {
        $l = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($p[$k] ?? ''))), 'strlen'));
        if (count($l) > 3) return "\"$rotulo\" tem mais de 3 itens.";
        foreach ($l as $i => $item) if (mb_strlen($item) > 70) return "\"$rotulo\", item " . ($i + 1) . ' tem ' . mb_strlen($item) . ' letras (máximo 70).';
    }
    return null;
}

/** Entra na fila. Envio a cliente é um só por cliente e mês (chave única); teste pode repetir. */
function lrEnfileirar($db, int $cliente, string $mes, string $tipo, string $para, ?int $usuario): bool {
    if (!lrEmailValido($para)) return false;
    try {
        $db->execute("INSERT INTO local_report_queue (client_id,month,kind,recipient,created_by,created_at,envio_key) VALUES (?,?,?,?,?,?,?)",
            [$cliente, $mes, $tipo, $para, $usuario, date('Y-m-d H:i:s'), $tipo === 'cliente' ? "$cliente:$mes" : null]);
        return true;
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') return false;
        throw $e;
    }
}

/** Teste: o destinatário é sempre o e-mail do dono gravado no servidor. */
function lrEnfileirarTeste($db, int $cliente, string $mes, ?int $usuario): bool {
    return lrEnfileirar($db, $cliente, $mes, 'teste', lrConfig($db, 'email_dono'), $usuario);
}

function lrContasDoCliente($db, int $cliente): array {
    return array_column($db->fetchAll("SELECT account_id FROM local_client_accounts WHERE client_id=?", [$cliente]), 'account_id');
}
function lrDadosDoCliente($db, int $cliente, string $mes, ?string $hoje = null): array {
    $c = $db->fetch("SELECT name FROM local_clients WHERE id=?", [$cliente]);
    $n = $db->fetch("SELECT * FROM local_report_notes WHERE client_id=? AND month=?", [$cliente, $mes]);
    return lrDadosDoMes($db, lrContasDoCliente($db, $cliente), (string)($c['name'] ?? ''), $mes, ['pct_cartao' => lrPct($db, $cliente, $mes)] + ($n ?: []), $hoje);
}

/** % do cartão usado no relatório do mês: só o gravado para ele. Sem registro, 0 (relatório antigo não muda sozinho). */
function lrPct($db, int $cliente, string $mes): float {
    return pctSalvo($db, "pct_dolar_local_{$cliente}_$mes");
}

/** Valor que preenche o campo: o do mês; sem ele, o último do cliente. */
function lrPctCampo($db, int $cliente, string $mes): float {
    return pctSalvo($db, "pct_dolar_local_{$cliente}_$mes", pctSalvo($db, "pct_dolar_local_$cliente"));
}

/** Grava o % do mês. O "último" do cliente só anda pelo mês atual ou o anterior. */
function lrSalvarPct($db, int $cliente, string $mes, float $pct, ?string $hoje = null): void {
    salvarPct($db, "pct_dolar_local_{$cliente}_$mes", $pct);
    if ($mes >= lrMesAnterior(substr($hoje ?: date('Y-m-d'), 0, 7))) salvarPct($db, "pct_dolar_local_$cliente", $pct);
}

/** Ao gerar ou enviar, deixa registrado o valor usado no mês. */
function lrFixarPct($db, int $cliente, string $mes): void {
    if (pctSalvo($db, "pct_dolar_local_{$cliente}_$mes", -1) < 0) {
        try { salvarPct($db, "pct_dolar_local_{$cliente}_$mes", 0); }
        catch (PDOException $e) { if (!preg_match('/no such table|doesn\'t exist/i', $e->getMessage())) throw $e; }
    }
}

/** Contas deste cliente que também estão em outro cliente não arquivado. */
function lrContasCompartilhadas($db, int $cliente): array {
    return array_column($db->fetchAll("SELECT DISTINCT a.account_id FROM local_client_accounts a
        JOIN local_client_accounts o ON o.account_id=a.account_id AND o.client_id<>a.client_id
        JOIN local_clients c ON c.id=o.client_id AND c.status<>'archived' WHERE a.client_id=?", [$cliente]), 'account_id');
}

/** Por que o relatório deste mês não pode sair para o cliente? null = pode. */
/** Dados do PDF de um período escolhido na tela. Os textos e vendas são do mês: só entram quando o período é um mês. */
function lrDadosDoPeriodo($db, int $cliente, array $per, ?string $hoje = null): array {
    if ($per['tipo'] === 'mes') return lrDadosDoCliente($db, $cliente, $per['mes'], $hoje);
    $c = $db->fetch("SELECT name FROM local_clients WHERE id=?", [$cliente]);
    return lrDadosDoMes($db, lrContasDoCliente($db, $cliente), (string)($c['name'] ?? ''), '', ['pct_cartao' => lrPct($db, $cliente, substr($per['ate'], 0, 7))], $hoje, $per);
}
function lrImpedimento($db, int $cliente, string $mes, ?string $hoje = null): ?string {
    if (lrContasCompartilhadas($db, $cliente)) return 'conta de anúncio ligada a mais de um cliente';
    $d = lrDadosDoCliente($db, $cliente, $mes, $hoje);
    if ($d['parcial']) return 'mês em andamento (parcial)';   // parcial nunca vai ao cliente sozinho
    if (!$d['tem_dados']) return 'sem dados no mês';
    if (!$d['cambio_ok']) return 'sem cotação real do dólar em algum dia';
    if (!$d['completo']) return 'mês incompleto';
    if ($d['conversas'] < 1) return 'nenhuma conversa no mês';
    return null;
}

/** O item de cliente continua liberado? Devolve o motivo do cancelamento ou null. */
function lrMotivoCancelar($db, array $item, string $hoje): ?string {
    if ($item['month'] < lrMesAnterior(substr($hoje, 0, 7))) return 'prazo vencido';
    if (lrConfig($db, 'auto_geral', '0') !== '1') return 'envio automático desligado';
    $r = $db->fetch("SELECT g.report_auto, g.report_email, c.status FROM local_report_config g JOIN local_clients c ON c.id=g.client_id WHERE g.client_id=?", [$item['client_id']]);
    if (!$r || (int)$r['report_auto'] !== 1 || $r['status'] !== 'active') return 'envio desligado para o cliente';
    if ($r['report_email'] !== $item['recipient']) return 'e-mail do cliente mudou';
    return lrImpedimento($db, (int)$item['client_id'], $item['month'], $hoje);
}

/**
 * Cancela o que deixou de estar liberado e solta a chave, para poder entrar de novo.
 * Item com erro definitivo também solta a chave quando o e-mail do cliente muda.
 */
function lrLimparFila($db, string $hoje): void {
    foreach ($db->fetchAll("SELECT * FROM local_report_queue WHERE kind='cliente' AND status='pendente'") as $i) {
        $motivo = lrMotivoCancelar($db, $i, $hoje);
        if ($motivo !== null) $db->execute("UPDATE local_report_queue SET status='cancelado', envio_key=NULL, error=? WHERE id=? AND status='pendente'", [$motivo, $i['id']]);
    }
    $db->execute("UPDATE local_report_queue SET envio_key=NULL WHERE status='erro' AND envio_key IS NOT NULL
        AND EXISTS (SELECT 1 FROM local_report_config g WHERE g.client_id=local_report_queue.client_id
                    AND COALESCE(g.report_email,'') <> local_report_queue.recipient)");
}

/** Automático: interruptor geral e do cliente ligados, a partir do dia marcado (mínimo 8) e sem impedimento. */
function lrEnfileirarAutomatico($db, string $hoje): int {
    if (lrConfig($db, 'auto_geral', '0') !== '1' || (int)substr($hoje, 8, 2) < max(8, (int)lrConfig($db, 'dia_envio', '8'))) return 0;
    lrLimparFila($db, $hoje);
    $mes = lrMesAnterior(substr($hoje, 0, 7)); $n = 0;
    foreach ($db->fetchAll("SELECT g.client_id, g.report_email FROM local_report_config g
        JOIN local_clients c ON c.id=g.client_id AND c.status='active' WHERE g.report_auto=1") as $r) {
        if (lrImpedimento($db, (int)$r['client_id'], $mes, $hoje) === null
            && lrEnfileirar($db, (int)$r['client_id'], $mes, 'cliente', (string)$r['report_email'], null)) $n++;
    }
    return $n;
}

/**
 * Processa a fila. $gerar(cliente, mes) devolve [pdf, assunto, texto, nomeArquivo];
 * $enviar(para, assunto, texto, pdf, nome) devolve ['ok'=>bool, 'incerto'=>bool, 'erro'=>string].
 * Falha antes da entrega volta para a fila (até 3); sem confirmação fica 'incerto' e não repete sozinho.
 */
function lrProcessarFila($db, callable $gerar, callable $enviar, ?int $somenteId = null, ?string $hoje = null): array {
    $r = ['enviado'=>0, 'erro'=>0, 'incerto'=>0];
    $db->execute("UPDATE local_report_queue SET status='incerto', error='interrompido durante o envio' WHERE status='enviando' AND claimed_at < ?",
        [date('Y-m-d H:i:s', time() - 1800)]);
    lrLimparFila($db, $hoje ?: date('Y-m-d'));
    $itens = $db->fetchAll("SELECT * FROM local_report_queue WHERE status='pendente'" . ($somenteId ? " AND id=" . (int)$somenteId : '') . " ORDER BY attempts, id LIMIT 30");
    foreach ($itens as $i) {
        $marca = bin2hex(random_bytes(8));
        $db->execute("UPDATE local_report_queue SET status='enviando', claim=?, claimed_at=?, attempts=attempts+1 WHERE id=? AND status='pendente'",
            [$marca, date('Y-m-d H:i:s'), $i['id']]);
        $meu = $db->fetch("SELECT attempts FROM local_report_queue WHERE id=? AND claim=? AND status='enviando'", [$i['id'], $marca]);
        if (!$meu) continue;                                      // outro processo pegou
        try {
            list($pdf, $assunto, $texto, $nome) = $gerar((int)$i['client_id'], $i['month']);
        } catch (Throwable $e) {
            $res = ['ok'=>false, 'incerto'=>false, 'erro'=>lrLimparErro($e->getMessage())];
            $pdf = null;
        }
        if ($pdf !== null) {
            try { $res = $enviar($i['recipient'], $assunto, $texto, $pdf, $nome); }
            catch (Throwable $e) { $res = ['ok'=>false, 'incerto'=>true, 'erro'=>lrLimparErro($e->getMessage())]; }
        }
        if ($res['ok']) { $status = 'enviado'; $r['enviado']++; }
        elseif (!empty($res['incerto'])) { $status = 'incerto'; $r['incerto']++; }
        else { $status = $meu['attempts'] >= LR_MAX_TENTATIVAS || $i['kind'] === 'teste' ? 'erro' : 'pendente'; $r['erro']++; }
        $db->execute("UPDATE local_report_queue SET status=?, error=?, sent_at=? WHERE id=?",
            [$status, $res['ok'] ? null : ($res['erro'] ?? 'falha'), $res['ok'] ? date('Y-m-d H:i:s') : null, $i['id']]);
    }
    return $r;
}

function lrBibliotecaInstalada(): bool { return is_file(__DIR__ . '/../lib/phpmailer/PHPMailer.php'); }

/**
 * Envio real por SMTP (TLS com certificado conferido). Precisa da PHPMailer em lib/phpmailer.
 * $ajuste existe só para o teste com servidor falso local; em produção nunca é passado.
 */
function lrEnviadorSmtp($db, ?callable $ajuste = null): callable {
    return function ($para, $assunto, $texto, $pdf, $nome) use ($db, $ajuste) {
        if (!lrBibliotecaInstalada()) return ['ok'=>false, 'incerto'=>false, 'erro'=>'Biblioteca de e-mail ainda não instalada.'];
        $host = lrConfig($db, 'smtp_host'); $de = lrConfig($db, 'smtp_from'); $senha = (string)Crypto::decrypt(lrConfig($db, 'smtp_pass'));
        if ($host === '' || $de === '' || $senha === '') return ['ok'=>false, 'incerto'=>false, 'erro'=>'SMTP não configurado.'];
        foreach (['Exception', 'SMTP', 'PHPMailer'] as $f) require_once __DIR__ . "/../lib/phpmailer/$f.php";
        // Código da última resposta do servidor. Lido na hora em que chega, porque a biblioteca apaga o erro
        // ao mandar QUIT (senha errada e destinatário recusado sumiriam). Nada da conversa é guardado.
        $codigo = '';
        try {
            $m = new PHPMailer\PHPMailer\PHPMailer(true);
            $m->isSMTP(); $m->SMTPDebug = 2;
            $m->Debugoutput = function ($linha) use (&$codigo) {
                if (strpos($linha, 'SERVER -> CLIENT:') !== 0) return;
                $c = preg_match('/^SERVER -> CLIENT: (\d{3})/', $linha, $r) ? $r[1] : '';
                if ($c !== '221') $codigo = $c;                  // 221 é só a despedida
            }; $m->CharSet = 'UTF-8'; $m->Timeout = 30;
            $m->Host = $host; $m->Port = (int)lrConfig($db, 'smtp_port', '587');
            $m->SMTPSecure = lrConfig($db, 'smtp_secure', 'tls') === 'ssl' ? 'ssl' : 'tls';
            $m->SMTPAuth = true; $m->Username = lrConfig($db, 'smtp_user') ?: $de; $m->Password = $senha;
            $m->setFrom($de, 'MetaDash'); $m->addAddress($para);
            $m->Subject = $assunto; $m->Body = $texto;
            $m->addStringAttachment($pdf, $nome, 'base64', 'application/pdf');
            if ($ajuste) $ajuste($m);
            $m->send();
            return ['ok'=>true, 'incerto'=>false, 'erro'=>''];
        } catch (Exception $e) {
            return lrResultadoFalha($codigo);
        }
    };
}

/**
 * Falha no envio. Só é seguro repetir quando o servidor respondeu com recusa (4xx/5xx).
 * Sem código (inclusive tempo esgotado depois do DATA) a mensagem pode ter saído: "incerto".
 */
function lrResultadoFalha(string $codigo): array {
    if (!preg_match('/^[45]\d\d\z/', $codigo))
        return ['ok'=>false, 'incerto'=>true, 'erro'=>'Sem confirmação de que o e-mail chegou.'];
    if (in_array($codigo, ['530', '534', '535'], true)) $msg = 'Usuário ou senha recusados pelo servidor de e-mail.';
    elseif (in_array($codigo, ['550', '551', '553'], true)) $msg = 'O servidor recusou o endereço de e-mail.';
    else $msg = 'O servidor de e-mail recusou a mensagem (código ' . $codigo . ').';
    return ['ok'=>false, 'incerto'=>false, 'erro'=>$msg];
}

/** PDF e texto do e-mail de um cliente. */
/** PDF com as miniaturas dos anúncios. */
function lrPdfComImagens(array $d): string {
    require_once __DIR__ . '/local_report_pdf.php';
    $temp = [];
    foreach ($d['anuncios'] as &$a) if ($f = lrBaixarImagem($a['thumb_url'])) $a['thumb_file'] = $temp[] = $f;
    unset($a);
    $pdf = renderLocalReportPdf($d);
    foreach ($temp as $f) @unlink($f);
    return $pdf;
}
function lrGeradorPadrao($db): callable {
    return function (int $cliente, string $mes) use ($db) {
        $d = lrDadosDoCliente($db, $cliente, $mes);
        if (!$d['tem_dados']) throw new RuntimeException('Sem dados no mês.');
        lrFixarPct($db, $cliente, $mes);
        $pdf = lrPdfComImagens($d);
        $p = $d['parcial'] ? ' parcial' : '';
        return [$pdf, 'Relatório' . $p . ' de ' . $d['mes_nome'] . ' · ' . $d['nome'],
                "Olá!\n\nSegue em anexo o relatório$p dos anúncios de {$d['mes_nome']}.\n", "relatorio-$mes" . ($d['parcial'] ? '-parcial' : '') . '.pdf'];
    };
}
