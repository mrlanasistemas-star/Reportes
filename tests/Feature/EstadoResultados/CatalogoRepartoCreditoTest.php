<?php

use App\Models\Period;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Support\Treatment as T;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/**
 * Reparto interés/capital en reglas del catálogo (02-dic-2026): «PAGO CREDITO» ⇒ una parte es
 * interés/comisión (Gasto financiero, EBT) y el resto capital (fuera del ER), para este y los
 * siguientes movimientos con el mismo texto. Σ partes = bruto; lo manual sigue ganando.
 */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
});

function rcBuild(Period $period): array
{
    app(EstadoResultadosProcessor::class)->process($period);

    return app(EstadoResultadosDatasetBuilder::class)->build($period, 'CONSOLIDADO');
}

function rcRule(array $over = []): void
{
    app(ConceptCatalogService::class)->create(array_replace([
        'name' => 'Pago de crédito', 'match_text' => 'pago credito', 'match_mode' => 'contiene',
        'fields' => ['concept', 'observations'], 'account_slot' => null, 'direction' => 'cargo',
        'treatment' => T::CAPITAL_DEUDA, 'split_mode' => 'porcentaje', 'split_value' => 10, 'priority' => 100,
    ], $over), null);
}

it('reparte cada pago de crédito: interés al gasto financiero y capital fuera del ER', function () {
    $period = F::period();
    G::import($period, F::adminXlsx([
        ['2026-09-03', 45045.00, null, 'S/R', 'PAGO CREDITO3', 'CORPORATIVO'],
        ['2026-09-10', 10000.00, null, 'S/R', 'PAGO CREDITO', 'CORPORATIVO'],
    ]));
    rcRule();

    $d = rcBuild($period);
    $m = collect($d['movements'])->firstWhere('concept', 'PAGO CREDITO3');

    expect($m['treatment'])->toBe(T::GASTO_FINANCIERO)
        ->and($m['credit_split']['financial'])->toBe('4504.50')
        ->and($m['credit_split']['capital'])->toBe('40540.50')
        ->and($m['amounts']['recognized'])->toBe('4504.50')
        ->and($m['amounts']['excluded'])->toBe('40540.50');

    $parts = collect($m['parts'])->pluck('amount', 'key')->all();
    expect($parts[T::CAPITAL_DEUDA])->toBe('40540.50')->and($parts[T::GASTO_FINANCIERO])->toBe('4504.50');

    $fin = collect($d['statement'])->firstWhere('key', 'financiero');
    $line = collect($fin['lines'] ?? [])->firstWhere('key', 'fin_creditos_reglas');
    expect($line)->not->toBeNull();
    expect(abs((float) $line['amount']))->toBe(5504.5);
});

it('monto fijo por pago y validaciones del reparto', function () {
    $c = app(ConceptCatalogService::class);
    expect(ConceptCatalogService::financialPart(['mode' => 'monto', 'value' => '966.12'], '14922.37'))->toBe('966.12')
        ->and(ConceptCatalogService::financialPart(['mode' => 'monto', 'value' => '999999'], '500'))->toBe('500.00');

    expect(fn () => rcRule(['split_value' => 150]))->toThrow(InvalidArgumentException::class);
    expect(fn () => rcRule(['direction' => 'cualquiera']))->toThrow(InvalidArgumentException::class);
    expect(fn () => rcRule(['treatment' => T::OPEX_CORPORATIVO]))->toThrow(InvalidArgumentException::class);
    expect($c->list())->toBe([]);
});
