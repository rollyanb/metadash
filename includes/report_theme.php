<?php
// includes/report_theme.php
// Paleta única dos relatórios (PDF e HTML). Cada cor tem UMA função.

const REPORT_COLORS = [
    'brand'   => '#0F3D3A', // petróleo escuro: capa e faixas
    'accent'  => '#0F5E5A', // petróleo do site: títulos e destaques de marca
    'gold'    => '#B8935A', // dourado: apenas acabamento (filetes, numeração)
    'paper'   => '#FAF6EF', // fundo creme
    'card'    => '#FFFFFF',
    'line'    => '#E9E2D5',
    'soft'    => '#F3EEE4',
    'ink'     => '#16302F', // números e texto principal (inclui gasto)
    'muted'   => '#62736F', // explicações
    'spend'   => '#3F5452', // grafite: barras de investimento
    'revenue' => '#17754F', // verde: SOMENTE faturamento e saldo positivo
    'alert'   => '#B4442E', // vermelho: SOMENTE saldo negativo ou orçamento estourando
];

const REPORT_COLOR_LEGEND = [
    ['spend',   'Grafite',  'Investimento (barras de gasto) e números neutros'],
    ['revenue', 'Verde',    'Faturamento e saldo positivo'],
    ['alert',   'Vermelho', 'Apenas saldo negativo ou orçamento no limite'],
    ['accent',  'Petróleo', 'Títulos, orçamento dentro do limite e leads por dia'],
    ['gold',    'Dourado',  'Acabamento; não indica resultado'],
];
