@php
/**
 * Resumen «Conciliación de devoluciones» del PDF del Estado de Resultados (01-dic-2026).
 * $dev = ErRefundsSection::build() — conciliation.devoluciones del dataset (el mismo de la web). No recalcula.
 */
$c = $dev['cuadre'];
$pending = array_values(array_filter($dev['rows'], fn ($r) => $r['state'] === 'ambigua'));
@endphp
<section class="page-break" id="devoluciones">
    {!! $head() !!}
    <h2><span class="secnum">{{ $secnum }}</span> <span class="g">Conciliación de devoluciones</span> <span class="muted" style="font-size:8pt;font-weight:500">requisiciones · nunca ingreso</span></h2>
    <div class="kpis fin-kpis">
        @foreach($dev['totals'] as $t)
            @continue($t['count'] === 0 && ! in_array($t['label'], ['Identificadas', 'Aplicadas (reducen gasto)'], true))
            <div class="kpi small"><div class="l">{{ $t['label'] }}</div><div class="v">{{ $money($t['amount']) }}</div><div class="s">{{ (int) $t['count'] }} movimiento(s)</div></div>
        @endforeach
    </div>
    <p class="note">{{ $dev['rule'] }}</p>

    @if($c['rows'])
        <h3>Cuadre por requisición</h3>
        <table>
            <thead><tr><th>Folio</th><th>Sucursal</th><th class="n">Gasto ERP bruto</th><th class="n">Aplicado antes</th><th class="n">Aplicadas aquí</th><th class="n">Ya en ERP</th><th class="n">Gasto neto</th></tr></thead>
            <tbody>
            @foreach($c['rows'] as $r)
                <tr><td>{{ $r['folio'] }}</td><td>{{ $r['branch'] ?? '—' }}</td><td class="n">{{ $money($r['gasto_bruto']) }}</td><td class="n">{{ $money($r['aplicado_otros_periodos']) }}</td><td class="n">{{ $money($r['aplicadas']) }}</td><td class="n">{{ $money($r['ya_en_erp']) }}</td><td class="n">{{ $money($r['gasto_neto']) }}@if(! $r['ok']) <span class="badge warn">Revisar</span>@endif</td></tr>
            @endforeach
            <tr class="tot"><td colspan="2">Gasto bruto − devoluciones no consideradas = neto</td><td class="n">{{ $money($c['gasto_bruto']) }}</td><td></td><td class="n">{{ $money($c['devoluciones_no_consideradas']) }}</td><td></td><td class="n">{{ $money($c['gasto_neto']) }}</td></tr>
            </tbody>
        </table>
    @endif

    @if($pending)
        <h3>En revisión <span class="badge warn">No suman</span></h3>
        <table>
            <thead><tr><th style="width:62px">Fecha</th><th style="width:70px">Folio</th><th class="n" style="width:70px">Importe</th><th>Dato que falta</th></tr></thead>
            <tbody>
            @foreach(array_slice($pending, 0, 25) as $r)
                <tr><td>{{ $fmtDate($r['date']) }}</td><td>{{ $r['folio'] ?? 'S/R' }}</td><td class="n">{{ $money($r['amount']) }}</td><td>{{ $r['missing'] }}</td></tr>
            @endforeach
            @if(count($pending) > 25)<tr class="dim"><td colspan="4">… y {{ count($pending) - 25 }} más (detalle en el Excel, hoja «Devoluciones»).</td></tr>@endif
            </tbody>
        </table>
    @endif
</section>
