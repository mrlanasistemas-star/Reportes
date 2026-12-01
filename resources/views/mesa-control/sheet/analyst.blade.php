@extends('mesa-control.sheet.layout')

@php
    $results = $board['results'];
    $times = $board['times'];
    $quality = $board['quality'];
    $flow = $board['flow'];
    $sla = $times['sla_closures'];
    $slaValue = $fmt::value($sla);
    $slaTone = $slaValue === null ? '' : ($slaValue >= 100 ? 'green' : ($slaValue >= 90 ? 'amber' : 'red'));
    $fpy = $fmt::value($quality['fpy']);
    $fpyFirst = $fpy === null ? null : (int) round($fpy / 100 * $results['processed']);
    $rowHeight = max(16, min(31, 196 / (count($rows) + 1)));
    $tableFont = $rowHeight >= 26 ? 14.5 : ($rowHeight >= 20 ? 13 : 11);
    $totalCompliance = $board['goal']['compliance'];
@endphp

@section('body')
    @include('mesa-control.sheet.partials.kpis')

    <section style="display: grid; grid-template-columns: 707px 355px 409px; gap: 16px">
        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'chart', 'tone' => 'green', 'text' => 'CUMPLIMIENTO DE META '.['day' => 'DIARIA', 'week' => 'SEMANAL', 'month' => 'MENSUAL'][$rowsUnit]])
            <div class="goal-legend">
                <span><i style="background: var(--lime)"></i> Procesadas</span>
                <span style="color: var(--teal)"><i style="background: var(--cyan)"></i> Meta</span>
            </div>
            @php $g = $goalChart; @endphp
            @if ($rows === [])
                <div class="pareto-empty">Sin días con jornada en este periodo.</div>
            @else
                <svg viewBox="0 0 {{ $g['width'] }} {{ $g['height'] }}" width="{{ $g['width'] }}" height="{{ $g['height'] }}" style="display: block; overflow: visible">
                    @foreach ($g['ticks'] as $tick)
                        <line x1="{{ $g['pad']['left'] }}" x2="{{ $g['width'] - $g['pad']['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" stroke="#E6E9EB"/>
                        <text x="{{ $g['pad']['left'] - 10 }}" y="{{ $tick['y'] }}" text-anchor="end" dominant-baseline="middle" font-size="13" fill="#4A5056">{{ $tick['label'] }}</text>
                    @endforeach
                    @foreach ($g['groups'] as $group)
                        <rect x="{{ $group['processed']['x'] }}" y="{{ $group['processed']['y'] }}" width="{{ $g['bar_width'] }}" height="{{ $group['processed']['height'] }}" rx="2" fill="#9BDD4F" stroke="#86C93F"/>
                        <rect x="{{ $group['goal']['x'] }}" y="{{ $group['goal']['y'] }}" width="{{ $g['bar_width'] }}" height="{{ $group['goal']['height'] }}" rx="2" fill="#80D8E8" stroke="#62C3D6"/>
                        <text x="{{ $group['processed']['x'] + $g['bar_width'] / 2 }}" y="{{ $group['processed']['y'] - 7 }}" text-anchor="middle" font-size="{{ $g['font'] }}" font-weight="700">{{ $group['processed']['text'] }}</text>
                        <text x="{{ $group['goal']['x'] + $g['bar_width'] / 2 }}" y="{{ $group['goal']['y'] - 7 }}" text-anchor="middle" font-size="{{ $g['font'] }}" font-weight="700">{{ $group['goal']['text'] }}</text>
                        <text x="{{ $group['center'] }}" y="{{ $g['label_y'] }}" text-anchor="middle" font-size="{{ $g['font'] + 1 }}" font-weight="700" fill="#3D4349">{{ $group['label'] }}</text>
                        <rect x="{{ $group['pill']['x'] }}" y="{{ $g['pill_y'] }}" width="{{ $group['pill']['width'] }}" height="25" rx="12.5" fill="{{ $group['pill']['tone'] === 'good' ? '#E3F4D4' : ($group['pill']['tone'] === 'bad' ? '#FADDE0' : '#ECEEF0') }}"/>
                        <text x="{{ $group['center'] }}" y="{{ $g['pill_y'] + 17.5 }}" text-anchor="middle" font-size="{{ min(14, $g['font']) }}" font-weight="700" fill="{{ $group['pill']['tone'] === 'good' ? '#3D7A1F' : ($group['pill']['tone'] === 'bad' ? '#B03A3A' : '#5D646B') }}">{{ $group['pill']['text'] }}</text>
                    @endforeach
                </svg>
            @endif
        </div>

        @include('mesa-control.sheet.partials.ring')

        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'pulse', 'tone' => 'amber', 'text' => 'RITMO Y NIVEL DE SERVICIO'])
            <div style="display: flex; justify-content: space-between; margin-top: 10px">
                <div>
                    <div @class(['na' => ! $fmt::has($results['productivity'])]) style="font-size: 40px; font-weight: 800; line-height: 1.05">{{ $fmt::decimal($results['productivity'], 2) }}</div>
                    <div style="font-size: 16px; color: #3D4349; margin-top: 2px">solicitudes / hora</div>
                </div>
                <div style="text-align: right; padding-top: 4px">
                    <div @class(['na' => ! $fmt::has($results['net_hours'])]) style="font-size: 25px; font-weight: 800">{{ $fmt::hours($results['net_hours']) }}</div>
                    <div style="font-size: 13.5px; color: #3D4349; margin-top: 6px">horas netas</div>
                </div>
            </div>
            <div class="divider" style="margin: 10px 0 8px"></div>
            <div class="kv">
                <span class="k" style="font-weight: 700; font-size: 16px">SLA de cierres</span>
                <span @class(['v', $slaTone, 'na' => $slaValue === null]) style="font-size: 25px">{{ $fmt::pct($sla, 1) }}</span>
            </div>
            <div style="height: 13px; background: #E3E6E8; border-radius: 7px; margin: 6px 0 4px; overflow: hidden">
                <div style="height: 100%; width: {{ max(0, min(100, $slaValue ?? 0)) }}%; background: var(--lime); border-radius: 7px"></div>
            </div>
            <div class="kv">
                <span class="k">Tiempo prom. por solicitud</span>
                <span @class(['v', 'na' => ! $fmt::has($results['minutes_per_request'])])>{{ $fmt::decimal($results['minutes_per_request'], 2, ' min') }}</span>
            </div>
            <div style="font-size: 11.5px; color: var(--muted); margin-top: 1px">60 ÷ productividad (sin redondear)</div>
            <div class="kv" style="margin-top: 6px">
                <span class="k">Solicitudes pendientes</span>
                <span class="v">{{ $fmt::count($flow['final_pending']) }}</span>
            </div>
            <div class="kv" style="margin-top: 12px">
                <span class="k">Pendientes fuera del SLA</span>
                <span @class(['v', 'red' => $flow['out_of_sla_pending'] > 0])>{{ $fmt::count($flow['out_of_sla_pending']) }}</span>
            </div>
        </div>
    </section>

    <section style="display: grid; grid-template-columns: 739px 417px 314px; gap: 17px">
        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'list', 'tone' => 'green', 'text' => $rowsTitle])
            <table class="grid" style="margin-top: 8px; font-size: {{ $tableFont }}px">
                <thead>
                    <tr><th style="width: 22%">{{ $rowsNote === null ? 'Día' : 'Periodo' }}</th><th>Proc.</th><th>Meta</th><th>Cumpl.</th><th>Aut.</th><th>Rech.</th><th>Canc.</th></tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php $value = $fmt::value($row['compliance']); @endphp
                        <tr style="height: {{ $rowHeight }}px">
                            <td style="white-space: nowrap">{{ $row['label'] }}</td>
                            <td>{{ $fmt::count($row['processed']) }}</td>
                            <td>{{ $fmt::count($row['goal']) }}</td>
                            <td @class(['good' => $value !== null && $value >= 100, 'bad' => $value !== null && $value < 100])>{{ $value === null ? '—' : $fmt::wholePct($value) }}</td>
                            <td>{{ $fmt::count($row['approved']) }}</td>
                            <td>{{ $fmt::count($row['rejected']) }}</td>
                            <td>{{ $fmt::count($row['cancelled']) }}</td>
                        </tr>
                    @endforeach
                    @php $total = $fmt::value($totalCompliance); @endphp
                    <tr class="total" style="height: {{ $rowHeight }}px">
                        <td>TOTAL</td>
                        <td>{{ $fmt::count($results['processed']) }}</td>
                        <td>{{ $fmt::count($board['goal']['goal']) }}</td>
                        <td @class(['good' => $total !== null && $total >= 100, 'bad' => $total !== null && $total < 100])>{{ $total === null ? '—' : $fmt::trim($total, 2).'%' }}</td>
                        <td>{{ $fmt::count($results['approved']) }}</td>
                        <td>{{ $fmt::count($results['rejected']) }}</td>
                        <td>{{ $fmt::count($results['cancelled']) }}</td>
                    </tr>
                </tbody>
            </table>
            @if ($rowsNote)
                <div style="position: absolute; top: 26px; right: 24px; width: 200px; text-align: right; font-size: 11.5px; line-height: 1.25; color: var(--muted)">{{ $rowsNote }}</div>
            @endif
        </div>

        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'clock', 'tone' => 'cyan', 'text' => 'TIEMPOS Y ESTADÍSTICA'])
            @php
                $timeRows = [
                    ['Lead Time medio', $times['lead_time']],
                    ['Atención activa', $times['active_attention']],
                    ['Tiempo en cola', $times['queue_time']],
                    ['P90 Lead Time', $times['lead_time_p90'] ?? null],
                    ['Desv. estándar LT', $times['lead_time_stddev']],
                ];
            @endphp
            <div style="margin-top: 6px">
                @foreach ($timeRows as [$label, $metric])
                    <div class="kv" style="height: 42.5px; align-items: center; @if (! $loop->last) border-bottom: 1px solid var(--line); @endif">
                        <span class="k" style="font-size: 15.5px">{{ $label }}</span>
                        <span @class(['v', 'na' => ! $fmt::has($metric)]) style="font-size: 20px">{{ $fmt::duration($metric) }}</span>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'check', 'tone' => 'green', 'text' => 'CALIDAD Y FLUJO'])
            <div style="display: flex; justify-content: space-between; margin-top: 10px">
                <div>
                    <div @class(['na' => $fpy === null]) style="font-size: 35px; font-weight: 800; line-height: 1.05">{{ $fmt::pct($quality['fpy'], 1) }}</div>
                    <div style="font-size: 13.5px; color: var(--muted); margin-top: 6px">FPY{{ $fpyFirst !== null ? ' · '.$fmt::count($fpyFirst).'/'.$fmt::count($results['processed']) : '' }}</div>
                </div>
                <div style="text-align: right; padding-top: 6px">
                    <div @class(['na' => ! $fmt::has($quality['reprocess_pct'])]) style="font-size: 25px; font-weight: 800; color: var(--amber)">{{ $fmt::pct($quality['reprocess_pct'], 1) }}</div>
                    <div style="font-size: 13.5px; color: var(--muted); margin-top: 6px">Reprocesos</div>
                </div>
            </div>
            <div class="divider" style="margin: 12px 0 8px"></div>
            @foreach ([['Iniciales', $flow['initial']], ['Recibidas', $flow['received']], ['Resueltas', $flow['processed']], ['Pend. finales', $flow['final_pending']]] as [$label, $value])
                <div class="kv" style="height: 32.5px; align-items: center">
                    <span class="k">{{ $label }}</span>
                    <span class="v" style="font-size: 20px">{{ $fmt::count($value) }}</span>
                </div>
            @endforeach
        </div>
    </section>

    @include('mesa-control.sheet.partials.findings')
@endsection
