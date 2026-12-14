<?php
// includes/local_report_pdf.php — PDF mensal do negócio local (desenho "amostra 3").
require_once __DIR__ . '/event_report_pdf.php';
require_once __DIR__ . '/local_report_data.php';
require_once __DIR__ . '/local_report_extra.php';

/** Baixa a imagem do anúncio (só dos servidores da Meta) e devolve um JPG temporário, ou null. */
function lrBaixarImagem(?string $url): ?string {
    $p = parse_url((string)$url);
    if (($p['scheme'] ?? '') !== 'https' || !preg_match('/(^|\.)(fbcdn\.net|cdninstagram\.com|facebook\.com)$/i', $p['host'] ?? '')) return null;
    if (!function_exists('curl_init') || !function_exists('imagecreatefromstring')) return null;
    $ch = curl_init($url); $buf = '';
    curl_setopt_array($ch, [CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_WRITEFUNCTION => function ($h, $parte) use (&$buf) { $buf .= $parte; return strlen($buf) > 4000000 ? 0 : strlen($parte); }]);
    $ok = curl_exec($ch); curl_close($ch);
    if (!$ok || !($img = @imagecreatefromstring($buf))) return null;
    $base = tempnam(sys_get_temp_dir(), 'lr'); $f = $base . '.jpg';
    imagejpeg($img, $f, 88); imagedestroy($img); @unlink($base);
    return $f;
}

class LocalReportPdf extends ReportPdf
{
    const AZUL = '#2F5BEA', TINTA = '#0F172A', CINZA = '#5B6677', FUNDO = '#F7F8FA', LINHA = '#E4E7EC', VERDE = '#17754F';
    public $rodape = '';

    function Header() {}
    function Footer() {
        $this->at(13, 290, $this->rodape !== '' ? $this->rodape : $this->meta['name'] . ' · ' . $this->meta['mes'], '', 8, self::CINZA);
        $this->at(147, 290, 'Página ' . $this->PageNo() . ' de ' . $this->meta['paginas'], '', 8, self::CINZA, 'R', 50);
    }

    public function marca($x, $y, $fundo, $letra, $nome) {
        $this->box($x, $y, 7, 7, 2, $fundo);
        $this->at($x, $y + 5, 'M', 'bold', 11, $letra, 'C', 7);
        $this->at($x + 9.5, $y + 5, 'Meta', 'bold', 11.5, $nome);
        $this->at($x + 9.5 + $this->GetStringWidth('Meta'), $y + 5, 'Dash', 'bold', 11.5, $nome === '#FFFFFF' ? $nome : self::AZUL);
    }
    public function triangulo($x, $y, $cor, $paraCima) {
        $this->fill($cor); $k = $this->k; $h = $this->h;
        $p = $paraCima ? [[$x, $y], [$x + 3, $y], [$x + 1.5, $y - 2.6]] : [[$x, $y - 2.6], [$x + 3, $y - 2.6], [$x + 1.5, $y]];
        $this->_out(sprintf('%.2F %.2F m %.2F %.2F l %.2F %.2F l f', $p[0][0]*$k, ($h-$p[0][1])*$k, $p[1][0]*$k, ($h-$p[1][1])*$k, $p[2][0]*$k, ($h-$p[2][1])*$k));
    }
    public function imagemCortada($arquivo, $x, $y, $lado) {
        list($w, $h) = getimagesize($arquivo);
        $e = $lado / min($w, $h);
        $this->_out(sprintf('q %.2F %.2F %.2F %.2F re W n', $x * $this->k, ($this->h - $y - $lado) * $this->k, $lado * $this->k, $lado * $this->k));
        $this->Image($arquivo, $x - ($w * $e - $lado) / 2, $y - ($h * $e - $lado) / 2, $w * $e, $h * $e);
        $this->_out('Q');
    }
}

function lrReais($v) { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function lrInt($v) { return number_format((int)$v, 0, ',', '.'); }

/** $opc: rodape (texto). $d['anuncios'][i]['thumb_file'] é opcional. */
function renderLocalReportPdf(array $d, array $opc = []): string {
    // Páginas novas só no relatório de um mês.
    $extras = $d['tem_dados'] && ($d['periodo'] ?? 'mes') === 'mes' ? lrPaginasExtra($d) : [];
    $temExtra = [];
    if ($d['alcance'] !== null) $temExtra[] = [lrInt($d['alcance']), 'pessoas viram seus anúncios', lrDiferenca($d['alcance'], $d['alcance_ant'], !empty($d['parcial']) ? ' que de 1 a ' . $d['ate_ant'] . ' de ' . $d['mes_anterior'] : ' que em ' . $d['mes_anterior'])];
    if ($d['interacoes'] !== null) $temExtra[] = [lrInt($d['interacoes']), 'curtidas, comentários, envios e salvos', lrDiferenca($d['interacoes'], $d['interacoes_ant'])];
    if ($d['seguidores'] !== null) $temExtra[] = [lrInt($d['seguidores']), 'seguidores vindos dos anúncios', 'não é o total do perfil'];
    if ($d['video'] !== null) $temExtra[] = [(string)$d['video'], 'de cada 100 viram os vídeos até o fim', 'entre os que passaram do começo'];

    $fizemos = $d['fizemos'];
    if ($d['novas']) array_unshift($fizemos, 'Colocamos ' . $d['novas'][0] . ($d['novas'][0] == 1 ? ' peça nova' : ' peças novas') . ' no ar, em '
        . $d['novas'][1] . ($d['novas'][1] == 1 ? ' dia de troca.' : ' dias de troca.'));
    $planos = [];
    if ($fizemos) $planos[] = ['O que fizemos', $fizemos, false];
    if ($d['proximo']) $planos[] = ['O que vem em ' . $d['mes_seguinte'], $d['proximo'], false];
    if ($d['precisamos']) $planos[] = ['Precisamos de você', $d['precisamos'], true];
    $duas = $d['anuncios'] || $planos || $temExtra;

    $parcial = !empty($d['parcial']);
    $livre = ($d['periodo'] ?? 'mes') !== 'mes';
    $intervalo = $livre ? ($d['de'] === $d['ate_data'] ? lrBr($d['de']) : lrBr($d['de']) . ' a ' . lrBr($d['ate_data'])) : '';
    $neste = !$livre ? 'neste mês' : ($d['periodo'] === 'ano' ? 'neste ano' : 'neste período');
    $titulo = ($livre ? 'Relatório do período' : 'Relatório de ' . $d['mes_nome']) . ($parcial ? ' (parcial)' : '');
    $quando = $livre ? $intervalo : $d['mes_nome'] . ' de ' . $d['ano'];
    $mesmoPeriodo = $livre ? ' que no período anterior' : ($parcial ? ' que de 1 a ' . $d['ate_ant'] . ' de ' . $d['mes_anterior'] : ' que em ' . $d['mes_anterior']);
    $pdf = new LocalReportPdf(['typeLabel' => $titulo, 'name' => $d['nome'], 'mes' => $quando . ($parcial ? ' · parcial' : ''), 'paginas' => ($duas ? 2 : 1)]);
    $contar = function (array $pags) {     // blocos que não cabem abrem continuação: mede desenhando à parte
        $p = new LocalReportPdf(['typeLabel' => '', 'name' => '', 'mes' => '', 'paginas' => 0]);
        lrDesenharExtra($p, $pags, '');
        return $p->PageNo();
    };
    if ($extras) $pdf->meta['paginas'] += $contar($extras);
    $pdf->rodape = $opc['rodape'] ?? '';
    $pdf->AddPage();
    $A = LocalReportPdf::AZUL; $T = LocalReportPdf::TINTA; $C = LocalReportPdf::CINZA; $F = LocalReportPdf::FUNDO;

    // ── página 1: a resposta ──
    $pdf->fill($A); $pdf->Rect(0, 0, 210, 119, 'F');
    $pdf->marca(13, 12, '#FFFFFF', $A, '#FFFFFF');
    $pdf->at(97, 15.5, $titulo . ($livre ? '' : ' · ' . $d['ano']), '', 9, '#FFFFFF', 'R', 100);
    if ($livre) $pdf->at(97, 20.5, ($parcial ? 'Parcial: ' : '') . $intervalo, 'bold', 9, '#FFFFFF', 'R', 100);
    elseif ($parcial && $d['ate'] > 0) $pdf->at(97, 20.5, 'Parcial: de 1 a ' . $d['ate'] . ' de ' . $d['mes_nome'], 'bold', 9, '#FFFFFF', 'R', 100);
    $pdf->fit(13, 33, 184, lrCorta($d['nome'], 40), '', mb_strlen($d['nome']) > 30 ? 13 : 15, '#FFFFFF');
    if (!$d['tem_dados']) {
        $pdf->at(13, 62, $livre ? 'Sem dados neste período.' : ($parcial ? 'Sem dado: nenhum dia fechado neste mês.' : 'Não há dados de anúncios neste mês.'), 'bold', 19, '#FFFFFF');
        if (!empty($d['desde'])) $pdf->at(13, 73, 'Há dados desde ' . lrBr($d['desde']) . '.', '', 12, '#FFFFFF');
        return $pdf->Output('S');
    }
    $pdf->at(13, 69, lrInt($d['conversas']), 'bold', $d['conversas'] > 999 ? 90 : 112, '#FFFFFF');
    $pdf->at(13, 83.5, $d['conversas'] == 1 ? 'conversa começou com o seu negócio' : 'conversas começaram com o seu negócio', 'bold', 19, '#FFFFFF');
    $pdf->at(13, 92, 'pelos seus anúncios ' . ($parcial ? 'até agora ' : '') . $neste, 'bold', 19, '#FFFFFF');
    if ($d['conversas_ant'] !== null) {
        $dif = $d['conversas'] - $d['conversas_ant'];
        $txt = $dif == 0 ? 'o mesmo' . $mesmoPeriodo
             : lrInt(abs($dif)) . ($dif > 0 ? ' a mais' : ' a menos') . $mesmoPeriodo . ' (' . lrInt($d['conversas_ant']) . ')';
        $cor = $dif > 0 ? LocalReportPdf::VERDE : ($dif < 0 ? '#B4442E' : $C);
        $pdf->font('bold', 10); $w = $pdf->GetStringWidth($txt) + ($dif ? 13 : 8);
        $pdf->box(13, 96.5, $w, 8, 4, '#FFFFFF');
        if ($dif) $pdf->triangulo(17, 101.8, $cor, $dif > 0);
        $pdf->at($dif ? 22 : 17, 101.8, $txt, 'bold', 10, $cor);
    }

    $trio = [];
    if ($d['investido'] > 0) {
        $imp = $d['imposto'] ?? null; $base = $d['base_imposto'] ?? null;
        $trio[] = !empty($d['cartao'])
            ? ['Valor gasto em anúncios', lrReais($d['investido']), 'Com imposto: ' . lrReais($d['com_imposto']),
               'Cartão ' . fmtPct($d['pct']) . ': ' . lrReais($d['cartao']) . ($imp !== null ? '. Meta: ' . lrReais($imp) : '') . '.']
            : ['Valor gasto em anúncios', lrReais($d['investido']), $imp !== null ? 'Valor gasto em imposto: ' . lrReais($imp) : '',
               $base !== null ? 'Só sobre ' . lrReais($base) . ' em real.' : ''];
    }
    if ($d['custo'] > 0) {
        $v = '';
        if ($d['custo_ant'] !== null && abs($d['custo'] - $d['custo_ant']) >= 0.005)
            $v = lrReais(abs($d['custo'] - $d['custo_ant'])) . ($d['custo'] < $d['custo_ant'] ? ' mais barata' : ' mais cara');
        $trio[] = ['Cada conversa custou', lrReais($d['custo']), $v, lrReais($d['gasto_conversa']) . ' em anúncios de conversa ÷ ' . lrInt($d['conversas_custo'])];
    }
    if ($d['primeiras'] !== null) $trio[] = ['Falaram pela 1ª vez', lrInt($d['primeiras']), '', ''];
    foreach ($trio as $i => $t) {
        $col = 187.5 / count($trio); $x = 13 + $i * $col;
        if ($i) $pdf->rule($x - 5, 126, .25, LocalReportPdf::LINHA, $d['texto_dolar'] ? 26 : 28);
        $pdf->at($x, 129.5, $t[0], 'bold', 9.5, $C);
        $pdf->fit($x, 139.5, $col - 8.5, $t[1], 'bold', strlen($t[1]) > 12 ? 20 : 25, $T);
        $y = 144.5;
        if ($t[2] !== '') { $pdf->fit($x, $y, $col - 7, $t[2], 'bold', 9.5, strpos($t[2], 'barata') !== false ? LocalReportPdf::VERDE : $T); $y += 4.3; }
        $pdf->para($x, $y, $col - 7, $t[3], 8.5, $C, 3.9);
    }

    // conta paga em dólar: em toda a largura, logo abaixo dos indicadores (até 2 linhas, acima dos quadros)
    if ($d['texto_dolar']) $pdf->para(13, 156.8, 184, $d['texto_dolar'], 8.5, '#3F4A5C', 3.8);

    $larg = $d['canais'] ? 89.5 : 184;
    if ($d['semanas']) {
        $pdf->box(13, 162, $larg, 74, 5, $F);
        $pdf->at(18, 171, !$livre || count($d['semanas']) < 1 ? 'Conversas por semana' : 'Conversas no período', 'bold', 11.5, $T);
        $max = max(1, max(array_column($d['semanas'], 1)));
        $qtd = $livre ? count($d['semanas']) : 4;
        $gap = $qtd > 6 ? 1 : 3;
        $cw = ($larg - 10 - $gap * ($qtd - 1)) / $qtd;
        foreach ($d['semanas'] as $i => $s) {
            $x = 18 + $i * ($cw + $gap); $h = $s[1] / $max * 46;
            if ($h > 0) {
                $pdf->box($x, 226 - $h, $cw, $h, 2, $A);
                $pdf->fill($A); $pdf->Rect($x, 226 - min($h, 2.2), $cw, min($h, 2.2), 'F');    // base reta
            }
            $pdf->at($x, 224 - $h, lrInt($s[1]), 'bold', $qtd > 6 ? 7 : 12, $T, 'C', $cw);
            $pdf->at($x, 231, $s[0], '', $qtd > 6 ? 6 : 8, $C, 'C', $cw);
        }
        if ($d['canal_unico']) $pdf->at(92, 171, 'Os anúncios chamaram pelo ' . $d['canal_unico'] . '.', '', 8.5, $C, 'R', 100);
    }
    if ($d['canais']) {
        $x = $d['semanas'] ? 107.5 : 13;
        $pdf->box($x, 162, 89.5, 74, 5, $F);
        $pdf->at($x + 5, 171, 'Para onde o anúncio chamou', 'bold', 11.5, $T);
        $max = max(array_column($d['canais'], 1)); $y = 180;
        foreach ($d['canais'] as $c) {
            $pdf->at($x + 5, $y + 1.3, $c[0], '', 9.5, $T);
            $pdf->box($x + 41, $y - 2, max(1.5, 33 * $c[1] / $max), 4, 1, $A);
            $pdf->at($x + 70, $y + 1.3, lrInt($c[1]), 'bold', 9.5, $T, 'R', 14.5);
            $y += 8.6;
        }
        $pdf->para($x + 5, $y + 2, 79, 'Conta o destino escolhido no anúncio. Quem chegou sem anúncio não entra.', 8.5, $C, 3.9);
    }

    $sobe = $d['semanas'] || $d['canais'] ? 0 : 71.5;     // sem os dois quadros, a caixa de vendas sobe
    $pdf->box(13, 241.5 - $sobe, 184, 29, 5, $A); $pdf->box(13.6, 242.1 - $sobe, 182.8, 27.8, 4.5, '#FFFFFF');
    if ($d['vendas'] === null) {
        $pdf->at(19.5, 252 - $sobe, 'Quantas viraram venda?', 'bold', 14, $T);
        $pdf->para(19.5, 258 - $sobe, 112, 'Só você sabe. Anote e nos conte: assim o próximo relatório mostra quanto custou cada cliente.', 9.5, '#3F4A5C', 4.6);
        $pdf->rule(157, 259 - $sobe, 34, $C, .25); $pdf->at(157, 264 - $sobe, 'vendas', '', 9, $C, 'C', 34);
    } elseif ($d['vendas'] > 0) {
        $pdf->at(19.5, 254 - $sobe, lrInt($d['vendas']) . ($d['vendas'] == 1 ? ' virou venda' : ' viraram venda'), 'bold', 20, $T);
        if ($d['gasto_conversa'] > 0) {
            $pdf->at(19.5, 261.5 - $sobe, 'Cada cliente custou ' . lrReais($d['gasto_conversa'] / $d['vendas']), '', 9.5, '#3F4A5C');
            $pdf->at(19.5, 266.5 - $sobe, lrReais($d['gasto_conversa']) . ' em anúncios de conversa ÷ ' . lrInt($d['vendas']) . ($d['vendas'] == 1 ? ' venda' : ' vendas'), '', 8.5, $C);
        }
    } else {
        $pdf->at(19.5, 258 - $sobe, 'Nenhuma venda informada como fechada ' . $neste . '.', 'bold', 14, $T);
    }
    if ($livre && !empty($d['desde']) && $d['desde'] > $d['de']) $d['sem_dado'][] = 'dias antes de ' . lrBr($d['desde']) . ' (há dados desde então)';
    if ($d['investido'] > 0) $pdf->at(13, 273.5, 'ROAS e ROI: sem faturamento informado.', '', 8.5, $C);
    if (!empty($d['sem_dado'])) $pdf->para(13, 277, 184, 'Sem dado neste período: ' . implode(', ', $d['sem_dado']) . '.', 8.5, $C, 3.8);
    if (!$duas) { lrDesenharExtra($pdf, $extras, $d['nome'] . ' · ' . $quando); return $pdf->Output('S'); }

    // ── página 2: por quê e o que vem ──
    $pdf->AddPage();
    $pdf->marca(13, 12, $A, '#FFFFFF', $T);
    $pdf->fit(97, 17, 100, $d['nome'] . ' · ' . $quando, '', 9, $C, 'R');
    $pdf->rule(13, 22, 184, LocalReportPdf::LINHA);
    $y = 30;
    if ($d['anuncios']) {
        $pdf->at(13, 37.5, count($d['anuncios']) === 1 ? 'O anúncio que trouxe conversas' : 'Os anúncios que mais trouxeram conversas', 'bold', 21, $T);
        $y = 47; $max = max(1, $d['anuncios'][0]['conversas']);
        foreach ($d['anuncios'] as $i => $a) {
            if (!empty($a['thumb_file']) && is_file($a['thumb_file'])) $pdf->imagemCortada($a['thumb_file'], 13, $y, 30);
            else $pdf->box(13, $y, 30, 30, 4, $A);
            $pdf->box(14.5, $y + 23, 14, 5.5, 2, $T); $pdf->at(14.5, $y + 26.8, $a['video'] === null ? 'Anúncio' : ($a['video'] ? 'Vídeo' : 'Foto'), 'bold', 9, '#FFFFFF', 'C', 14);
            $pdf->at(48, $y + 7, ($i + 1) . 'º', 'bold', 9.5, $A);
            $pdf->fit(48, $y + 13.5, 149, lrCorta($a['nome'], 40), 'bold', 13, $T);
            $n = lrInt($a['conversas']);
            $pdf->at(48, $y + 22, $n, 'bold', 20, $T);
            $pdf->font('bold', 20); $nw = $pdf->GetStringWidth($n);
            $pdf->at(50 + $nw, $y + 22, $a['conversas'] == 1 ? 'conversa' : 'conversas', '', 10.5, '#3F4A5C');
            if ($a['custo'] > 0) $pdf->at(147, $y + 22, lrReais($a['custo']) . ' cada', 'bold', 10.5, $T, 'R', 50);
            $pdf->box(48, $y + 24.5, 149, 2.5, 1.2, '#F0F2F5');
            $pdf->box(48, $y + 24.5, max(2.5, 149 * $a['conversas'] / $max), 2.5, 1.2, $A);
            $pdf->rule(13, $y + 33.7, 184, LocalReportPdf::LINHA);
            $y += 37.3;
        }
        $y += 3.7;
    }
    if ($planos) {
        $w = (184 - 4 * (count($planos) - 1)) / count($planos);
        // altura pelo maior bloco; a fonte diminui se o texto for grande demais
        for ($size = 9.5; ; $size -= .5) {
            $alt = 0;
            foreach ($planos as $p) { $h = 15; foreach ($p[1] as $item) $h += count($pdf->lines($item, $w - 9, '', $size)) * $size * .48 + 3.5; $alt = max($alt, $h); }
            if ($alt <= 66 || $size <= 8) break;
        }
        $alt = min(80, count($planos) === 1 ? $alt : max(45, $alt));   // grupo único: só a altura do texto
        foreach ($planos as $i => $p) {
            $x = 13 + $i * ($w + 4); $claro = !$p[2];
            $pdf->box($x, $y, $w, $alt, 5, $claro ? $F : $T);
            $pdf->fit($x + 4.5, $y + 9, $w - 9, $p[0], 'bold', 11.5, $claro ? $T : '#FFFFFF');
            $yy = $y + 13;
            foreach ($p[1] as $item) {
                $linhas = $pdf->lines($item, $w - 9, '', $size);
                $pdf->rule($x + 4.5, $yy, $w - 9, $claro ? '#D5D9E0' : '#2E3547');
                $yy += 5;
                foreach ($linhas as $l) { $pdf->at($x + 4.5, $yy, $l, '', $size, $claro ? $T : '#FFFFFF'); $yy += $size * .48; }
                $yy -= 1;
            }
        }
        $y += $alt + 11;
    }
    if ($temExtra) {
        $pdf->at(13, $y, 'Também vale saber', 'bold', 13, $T);
        $w = (184 - 4 * (count($temExtra) - 1)) / count($temExtra);
        foreach ($temExtra as $i => $e) {
            $x = 13 + $i * ($w + 4);
            $pdf->rule($x, $y + 5, $w, $A, .8);
            $pdf->at($x, $y + 15, $e[0], 'bold', 19, $T);
            $yy = $pdf->para($x, $y + 20.5, $w, $e[1], 9, $T, 4, 'bold');
            if ($e[2] !== '') $pdf->para($x, $yy + .5, $w, $e[2], 8, $C, 3.6);
        }
    }
    if ($extras) lrDesenharExtra($pdf, $extras, $d['nome'] . ' · ' . $quando);
    return $pdf->Output('S');
}

function lrCorta($t, $n) { return mb_strlen($t) > $n ? rtrim(mb_substr($t, 0, $n - 1)) . '…' : $t; }

function lrDiferenca($atual, $ant, $sufixo = '') {
    if ($ant === null) return '';
    $d = $atual - $ant;
    if ($d == 0) return 'o mesmo' . $sufixo;
    return lrInt(abs($d)) . ($d > 0 ? ' a mais' : ' a menos') . $sufixo;
}
