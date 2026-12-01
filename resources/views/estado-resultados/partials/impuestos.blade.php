@php
/**
 * Resumen fiscal del PDF del Estado de Resultados (01-dic-2026).
 * $tax = ErTaxSection::build() — bloque `taxes` del dataset (el mismo de la web). No recalcula.
 */
$k = $tax['kpis'] ?? [];
$isr = $tax['isr'] ?? [];
$crit = $tax['criterion'] ?? [];
@endphp
<section class="page-break" id="impuestos">
    {!! $head() !!}
    <h2><span class="secnum">{{ $secnum }}</span> <span class="g">Impuestos</span> <span class="muted" style="font-size:8pt;font-weight:500">pagos fiscales del periodo · el total pagado no es gasto</span></h2>
    @if($tax['legacy'] ?? false)
        <p class="warnnote">{{ $tax['note'] }}</p>
    @elseif(! ($tax['has_file'] ?? false))
        <p class="warnnote"><span class="badge warn">Pendiente</span> Sin archivo de impuestos: el ISR queda pendiente, nunca $0.00.</p>
    @else
        <div class="kpis fin-kpis">
            <div class="kpi small info"><div class="l">Total de pagos fiscales</div><div class="v">{{ $money($k['total_paid'] ?? null) }}</div><div class="s">{{ (int) ($tax['totals']['count'] ?? 0) }} pago(s) · no es gasto</div></div>
            <div class="kpi small main"><div class="l">ISR propio reconocido</div><div class="v {{ ($isr['recognized'] ?? null) === null ? 'pend' : '' }}">{{ $money($isr['recognized'] ?? null) }}</div><div class="s">{{ $isr['label'] ?? '' }}</div></div>
            <div class="kpi small"><div class="l">Retenciones enteradas</div><div class="v">{{ $money($k['retenciones'] ?? null) }}</div><div class="s">ISR {{ $money($k['isr_retenido'] ?? null) }} · IVA {{ $money($k['iva_retenido'] ?? null) }}</div></div>
            <div class="kpi small"><div class="l">IVA propio por enterar</div><div class="v">{{ $money($k['iva_propio'] ?? null) }}</div><div class="s">flujo de IVA</div></div>
            <div class="kpi small"><div class="l">Actualizaciones</div><div class="v">{{ $money($k['actualizaciones'] ?? null) }}</div><div class="s">aparte del ISR</div></div>
            <div class="kpi small"><div class="l">Recargos</div><div class="v">{{ $money($k['recargos'] ?? null) }}</div><div class="s">aparte del ISR</div></div>
        </div>
        <p class="note"><b>Criterio ISR:</b> {{ $crit['isr_label'] ?? '' }} @if(! ($crit['approved'] ?? false))<span class="badge warn">Pendiente de aprobar</span>@endif · <b>Actualizaciones y recargos:</b> {{ $crit['accessories_label'] ?? '' }}</p>

        <h3>Por categoría</h3>
        <table>
            <thead><tr><th>Categoría</th><th style="width:20%">Naturaleza</th><th class="n" style="width:50px">Pagos</th><th class="n" style="width:80px">Impuesto</th><th class="n" style="width:70px">Actualiz.</th><th class="n" style="width:70px">Recargos</th><th class="n" style="width:84px">Total</th></tr></thead>
            <tbody>
            @foreach($tax['by_category'] as $c)
                <tr><td>{{ $c['label'] }}</td><td>{{ \App\Services\EstadoResultados\Export\ErTaxSection::nature($c['nature']) }}</td><td class="n">{{ (int) $c['count'] }}</td><td class="n">{{ $money($c['principal']) }}</td><td class="n">{{ $money($c['update']) }}</td><td class="n">{{ $money($c['surcharge']) }}</td><td class="n">{{ $money($c['total']) }}</td></tr>
            @endforeach
            @if(! $tax['by_category'])<tr class="dim"><td colspan="7">Sin pagos de impuestos con fecha en este periodo.</td></tr>@endif
            <tr class="tot"><td colspan="2">Total del periodo</td><td class="n">{{ (int) $tax['totals']['count'] }}</td><td class="n">{{ $money($tax['totals']['principal']) }}</td><td class="n">{{ $money($tax['totals']['update']) }}</td><td class="n">{{ $money($tax['totals']['surcharge']) }}</td><td class="n">{{ $money($tax['totals']['total']) }}</td></tr>
            </tbody>
        </table>

        <h3>Controles y diferencias</h3>
        <table>
            <tbody>
            @foreach($tax['checks'] ?? [] as $c)
                <tr><td>{{ $c['label'] }}</td><td class="n" style="width:90px">{{ $c['difference'] !== null ? $money($c['difference']) : '—' }}</td><td style="width:70px"><span class="badge {{ $c['ok'] ? 'ok' : 'bad' }}">{{ $c['ok'] ? 'Cuadra' : 'Revisar' }}</span></td></tr>
            @endforeach
            @foreach($tax['differences'] ?? [] as $d)
                <tr><td>{{ $d['label'] }}</td><td class="n">{{ $money($d['amount']) }}</td><td><span class="badge warn">Diferencia</span></td></tr>
            @endforeach
            @if(($tax['pending_classification'] ?? 0) > 0)
                <tr><td>Pagos pendientes de clasificar</td><td class="n">{{ (int) $tax['pending_classification'] }}</td><td><span class="badge warn">Pendiente</span></td></tr>
            @endif
            </tbody>
        </table>
        <div class="fin-note"><b>Nota:</b> {{ \App\Services\EstadoResultados\Taxes\TaxService::NOT_EXPENSE_NOTE }}</div>
    @endif
</section>
