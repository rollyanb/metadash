<?php
// includes/report_theme.php
// Cores dos relatórios em tela (o PDF usa os mesmos nomes, com os tons de ReportPdf::CORES). Cada cor tem UMA função.

const REPORT_COLORS = [
    'accent'  => '#2F5BEA', // azul do painel: faixa do alto, botões e filetes
    'spend'   => '#2F5BEA', // barras de investimento: o mesmo azul
    'revenue' => '#17754F', // verde: SOMENTE faturamento, entradas e resultado positivo
    'alert'   => '#B4442E', // vermelho: SOMENTE notícia ruim (saldo ou ROI negativo, orçamento no limite, maior queda, aviso)
    'ink'     => '#121829', // números e texto
    'muted'   => '#5B6478', // explicações
    'line'    => '#E3E7F0',
    'soft'    => '#F6F7F9', // quadros
    'fundo'   => '#EEF0F4', // atrás da página
];

const REPORT_COLOR_LEGEND = [
    ['accent',  'Azul',     'Investimento e leads por dia, etapas do funil e orçamento dentro do limite'],
    ['revenue', 'Verde',    'Faturamento e saldo positivo'],
    ['alert',   'Vermelho', 'Saldo negativo, orçamento no limite e, no funil, onde a contagem mais cai'],
];

const FINANCE_COLOR_LEGEND = [
    ['accent',  'Azul',     'A parte de cada categoria nas despesas'],
    ['revenue', 'Verde',    'Entradas'],
    ['alert',   'Vermelho', 'Prejuízo'],
];
