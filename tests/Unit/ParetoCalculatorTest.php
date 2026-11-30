<?php

use App\Support\Pareto\ParetoCalculator;

/**
 * Criterios de aceptación del requerimiento «Análisis de Pareto» (MR LANA) y
 * paridad de forma con el ParetoCalculator de Chat Manager (mesa-de-control §4).
 */
function paretoItems(array $values): array
{
    $items = [];
    foreach (array_values($values) as $i => $value) {
        $key = is_string(array_keys($values)[$i]) ? array_keys($values)[$i] : (string) ($i + 1);
        $items[] = ['key' => $key, 'label' => 'Unidad '.$key, 'value' => $value];
    }

    return $items;
}

it('el ejemplo didáctico 450…8 corta en 2 de 10 (20%) con el 80%', function () {
    $r = ParetoCalculator::calculate(paretoItems([450, 350, 50, 40, 30, 25, 20, 15, 12, 8]), 'sucursales', 'del EBITDA positivo');

    expect($r['no_base'])->toBeFalse()
        ->and($r['total'])->toBe(1000)
        ->and($r['cut_position'])->toBe(2)
        ->and($r['group']['count'])->toBe(2)
        ->and($r['group']['categories_pct'])->toEqual(20.0)
        ->and($r['group']['value'])->toBe(800)
        ->and($r['group']['value_pct'])->toEqual(80.0)
        ->and($r['rest']['count'])->toBe(8)
        ->and($r['rest']['value_pct'])->toEqual(20.0)
        ->and($r['items'][0])->toMatchArray(['position' => 1, 'value' => 450, 'in_group' => true])
        ->and($r['items'][1]['in_group'])->toBeTrue()
        ->and($r['items'][2]['in_group'])->toBeFalse()
        ->and($r['items'][9]['cumulative'])->toEqual(100.0)
        ->and($r['reading'])->toBe('2 de 10 sucursales (20%) concentran el 80% del EBITDA positivo; las 8 restantes concentran el 20%');
});

it('el ejemplo del documento (A 450k, B 350k, C 60k y resto 140k) corta en A y B', function () {
    $values = ['A' => 450_000, 'B' => 350_000, 'C' => 60_000, 'D' => 40_000, 'E' => 30_000, 'F' => 25_000, 'G' => 20_000, 'H' => 12_000, 'I' => 8_000, 'J' => 5_000];
    $r = ParetoCalculator::calculate(paretoItems($values), 'sucursales', 'del EBITDA');

    expect($r['total'])->toBe(1_000_000)
        ->and(array_column($r['items'], 'key'))->toBe(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'])
        ->and($r['items'][0]['share'])->toEqual(45.0)
        ->and($r['items'][1]['cumulative'])->toEqual(80.0)
        ->and($r['items'][2]['cumulative'])->toEqual(86.0)
        ->and($r['cut_position'])->toBe(2)
        ->and($r['rest']['value'])->toBe(200_000);
});

it('no fuerza el 80/20: si el corte llega con 4 de 10 lo reporta como 40%', function () {
    $r = ParetoCalculator::calculate(paretoItems([30, 20, 20, 15, 5, 3, 3, 2, 1, 1]), 'sucursales', 'de la colocación');

    expect($r['cut_position'])->toBe(4)
        ->and($r['group']['categories_pct'])->toEqual(40.0)
        ->and($r['group']['value_pct'])->toEqual(85.0)
        ->and($r['reading'])->toStartWith('4 de 10 sucursales (40%) concentran el 85% de la colocación');
});

it('resuelve empates con un orden estable por clave y los marca igual que el resto', function () {
    $r = ParetoCalculator::calculate([
        ['key' => '20', 'label' => 'B', 'value' => 100],
        ['key' => '3', 'label' => 'A', 'value' => 100],
        ['key' => '10', 'label' => 'C', 'value' => 100],
        ['key' => '1', 'label' => 'D', 'value' => 100],
        ['key' => '2', 'label' => 'E', 'value' => 100],
    ], 'gestores', 'de la recuperación', false);

    // Orden natural de la clave en el empate: 1, 2, 3, 10, 20.
    expect(array_column($r['items'], 'key'))->toBe(['1', '2', '3', '10', '20'])
        ->and($r['cut_position'])->toBe(4)
        ->and($r['reading'])->toBe('4 de 5 gestores (80%) concentran el 80% de la recuperación; el restante concentra el 20%');

    // Mismo resultado sin importar el orden de entrada.
    $shuffled = ParetoCalculator::calculate(array_reverse([
        ['key' => '20', 'label' => 'B', 'value' => 100],
        ['key' => '3', 'label' => 'A', 'value' => 100],
        ['key' => '10', 'label' => 'C', 'value' => 100],
        ['key' => '1', 'label' => 'D', 'value' => 100],
        ['key' => '2', 'label' => 'E', 'value' => 100],
    ]), 'gestores', 'de la recuperación', false);
    expect(array_column($shuffled['items'], 'key'))->toBe(array_column($r['items'], 'key'));
});

it('con una sola categoría el grupo es esa categoría (100%)', function () {
    $r = ParetoCalculator::calculate([['key' => 'tula', 'label' => 'TULA', 'value' => 1234.56]], 'sucursales', 'del OPEX');

    expect($r['cut_position'])->toBe(1)
        ->and($r['group']['count'])->toBe(1)
        ->and($r['group']['categories_pct'])->toEqual(100.0)
        ->and($r['rest']['count'])->toBe(0)
        ->and($r['items'][0]['cumulative'])->toEqual(100.0)
        ->and($r['reading'])->toBe('1 de 1 sucursales (100%) concentra el 100% del OPEX');
});

it('con valores iguales el corte es la primera categoría que llega al 80%', function () {
    $r = ParetoCalculator::calculate(paretoItems([10, 10, 10, 10, 10, 10, 10, 10, 10, 10]));

    expect($r['cut_position'])->toBe(8)
        ->and($r['items'][7]['cumulative'])->toEqual(80.0)
        ->and($r['group']['categories_pct'])->toEqual(80.0);

    $three = ParetoCalculator::calculate(paretoItems([5, 5, 5]));
    expect($three['cut_position'])->toBe(3); // 66.67% < 80% con 2
});

it('total cero: sin base para calcular, sin porcentajes ficticios', function () {
    $r = ParetoCalculator::calculate(paretoItems([0, 0, 0]));

    expect($r['no_base'])->toBeTrue()
        ->and($r['reading'])->toBe(ParetoCalculator::NO_BASE_READING)
        ->and($r['items'])->toBe([])
        ->and($r['cut_position'])->toBeNull()
        ->and($r['group']['value_pct'])->toEqual(0.0)
        ->and($r['reconciliation']['zero_count'])->toBe(3);

    $empty = ParetoCalculator::calculate([]);
    expect($empty['no_base'])->toBeTrue()->and($empty['total'])->toBe(0);
});

it('negativos: participaciones sobre los positivos, Pareto de pérdidas aparte y conciliación', function () {
    $r = ParetoCalculator::calculate([
        ['key' => 'a', 'label' => 'A', 'value' => 600_000],
        ['key' => 'b', 'label' => 'B', 'value' => 300_000],
        ['key' => 'c', 'label' => 'C', 'value' => 100_000],
        ['key' => 'd', 'label' => 'D', 'value' => -50_000],
        ['key' => 'e', 'label' => 'E', 'value' => -150_000],
        ['key' => 'f', 'label' => 'F', 'value' => 0],
    ], 'sucursales', 'del EBITDA positivo');

    expect($r['total'])->toBe(1_000_000)
        ->and($r['items'][0]['share'])->toEqual(60.0) // sobre 1,000,000, no sobre 800,000
        ->and($r['items'][1]['cumulative'])->toEqual(90.0)
        ->and($r['cut_position'])->toBe(2)
        ->and($r['reconciliation'])->toBe(['positive' => 1_000_000, 'negative' => -200_000, 'net' => 800_000, 'zero_count' => 1])
        ->and(array_column($r['losses'], 'key'))->toBe(['e', 'd'])
        ->and($r['losses'][0]['value'])->toBe(-150_000)
        ->and($r['losses'][0]['share'])->toEqual(75.0)
        ->and($r['losses'][0]['in_group'])->toBeTrue()
        ->and($r['losses'][1]['cumulative'])->toEqual(100.0);
});

it('solo pérdidas: no hay base positiva pero sí Pareto de pérdidas', function () {
    $r = ParetoCalculator::calculate(paretoItems([-10, -30]));

    expect($r['no_base'])->toBeTrue()
        ->and($r['items'])->toBe([])
        ->and(array_column($r['losses'], 'value'))->toBe([-30, -10])
        ->and($r['reconciliation']['net'])->toBe(-40);
});

it('el corte usa precisión completa: 79.99999% no alcanza y el 80% exacto sí, aun con suma de flotantes', function () {
    $below = ParetoCalculator::calculate(paretoItems([79.99999, 20.00001]));
    expect($below['items'][0]['cumulative'])->toBeLessThan(80.0)
        ->and($below['cut_position'])->toBe(2); // redondeado a 2 decimales diría 80.00%, pero no alcanza

    $exact = ParetoCalculator::calculate(paretoItems([80, 20]));
    expect($exact['cut_position'])->toBe(1);

    // 25,283.61 + 12,804.15 = 38,087.76 = 80% exacto de 47,609.70, pero la suma en
    // punto flotante da 79.99999999999999 %: el corte debe quedar en 2.
    $float = ParetoCalculator::calculate(paretoItems([25_283.61, 12_804.15, 9_521.94]));
    expect($float['cut_position'])->toBe(2)
        ->and(round($float['items'][1]['cumulative'], 6))->toEqual(80.0);

    // Un centavo menos ya no llega.
    $short = ParetoCalculator::calculate(paretoItems([25_283.61, 12_804.14, 9_521.95]));
    expect($short['cut_position'])->toBe(3);
});

it('las participaciones de una base positiva concilian al 100%', function () {
    $r = ParetoCalculator::calculate(paretoItems([123.45, 678.9, 0.01, 999.99, 50]));

    expect(array_sum(array_column($r['items'], 'share')))->toEqualWithDelta(100.0, 1e-9)
        ->and(end($r['items'])['cumulative'])->toEqualWithDelta(100.0, 1e-9);
});
