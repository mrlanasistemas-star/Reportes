@extends('mesa-control.sheet.layout')

@php
    $capacity = $board['capacity'];
    $flow = $board['flow'];
    $team = $board['team_row'];
    $count = count($analysts);
    $barRow = $count === 0 ? 33 : max(9, min(33, 238 / $count));
    $barFont = min(15, max(8.5, round($barRow * 0.72, 1)));
    $tableRow = max(8.5, min(28.5, 206 / ($count + 1)));
    $tableFont = min(14.5, max(8, round($tableRow * 0.85, 1)));
    $complianceClass = fn (array $metric): string => ! $fmt::has($metric) ? '' : ($fmt::value($metric) >= 100 ? 'good' : 'bad');
@endphp

@section('body')
    @include('mesa-control.sheet.partials.kpis')

    <section style="display: grid; grid-template-columns: 707px 355px 409px; gap: 16px">
        <div class="card" style="padding-bottom: 10px">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'chart', 'tone' => 'cyan', 'text' => 'DIAGRAMA DE PARETO · SOLICITUDES PROCESADAS'])
            @include('mesa-control.sheet.partials.pareto-chart')
        </div>

        @include('mesa-control.sheet.partials.ring')

        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'users', 'tone' => 'green', 'text' => 'CAPACIDAD Y CONTROL'])
            <div style="font-size: 42px; font-weight: 800; line-height: 1.1; margin-top: 8px">
                @if ($capacity['analysts_evaluable'] > 0)
                    {{ $fmt::count($capacity['analysts_in_goal']) }} de {{ $fmt::count($capacity['analysts_evaluable']) }}
                @else
                    <span class="na">No aplica</span>
                @endif
            </div>
            <div style="font-size: 16px; color: #3D4349; margin-top: 4px">{{ $capacity['analysts_evaluable'] > 0 ? 'analistas alcanzan su meta' : 'sin analistas con meta en el periodo' }}</div>
            <div class="divider" style="margin: 12px 0 4px"></div>
            @php
                $capacityRows = [
                    ['Demanda', $fmt::count($capacity['demand']), '', false],
                    ['Pendientes', $fmt::count($flow['final_pending']), '', false],
                    ['Vencidas SLA', $fmt::count($flow['out_of_sla_pending']), $flow['out_of_sla_pending'] > 0 ? 'red' : '', false],
                    ['Takt Time', $fmt::decimal($capacity['takt_minutes'], 2, ' min'), 'teal', ! $fmt::has($capacity['takt_minutes'])],
                    ['Horas disponibles', $fmt::hours($capacity['available_hours']), '', ! $fmt::has($capacity['available_hours'])],
                ];
            @endphp
            @foreach ($capacityRows as [$label, $value, $tone, $missing])
                <div class="kv" style="height: 34.5px; align-items: center">
                    <span class="k">{{ $label }}</span>
                    <span @class(['v', $tone, 'na' => $missing])>{{ $value }}</span>
                </div>
            @endforeach
        </div>
    </section>

    <section style="display: grid; grid-template-columns: 606px 881px; gap: 17px">
        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'chart', 'tone' => 'green', 'text' => 'CUMPLIMIENTO POR ANALISTA'])
            <div style="margin-top: 4px">
                @forelse ($analysts as $row)
                    @php $value = $fmt::value($row['compliance']); @endphp
                    <div style="display: flex; align-items: center; height: {{ $barRow }}px; font-size: {{ $barFont }}px">
                        <div style="width: 112px; font-weight: 700; color: #4A5056; white-space: nowrap; overflow: hidden; text-overflow: ellipsis" title="{{ $row['name'] }}">{{ $row['name'] }}</div>
                        <div style="flex: 1; height: {{ max(4, min(13, $barRow * 0.4)) }}px; background: #E6E9EB; border-radius: 7px; margin: 0 22px 0 0; overflow: hidden">
                            @if ($value !== null)
                                <div style="height: 100%; width: {{ max(0, min(100, $value / $barScale * 100)) }}%; background: {{ $value >= 100 ? 'var(--lime)' : 'var(--red)' }}; border-radius: 7px"></div>
                            @endif
                        </div>
                        <div style="width: 84px; text-align: right; font-weight: 700; color: {{ $value === null ? 'var(--muted)' : ($value >= 100 ? 'var(--ink)' : 'var(--red)') }}">{{ $value === null ? 'No aplica' : $fmt::fixed($value, 1).'%' }}</div>
                    </div>
                @empty
                    <div class="pareto-empty">Sin analistas en el filtro.</div>
                @endforelse
            </div>
        </div>

        <div class="card">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'list', 'tone' => 'green', 'text' => 'COMPARATIVA ENTRE ANALISTAS'])
            <table class="grid" style="margin-top: 6px; font-size: {{ $tableFont }}px">
                <thead>
                    <tr><th style="width: 22%">Analista</th><th>Proc.</th><th>Meta</th><th>Cumpl.</th><th>Sol/h</th><th>SLA</th><th>FPY</th></tr>
                </thead>
                <tbody>
                    @foreach ([...$analysts, $team] as $row)
                        <tr @class(['total' => $loop->last]) style="height: {{ $tableRow }}px">
                            <td style="white-space: nowrap; max-width: 190px; overflow: hidden; text-overflow: ellipsis">{{ $row['name'] }}</td>
                            <td>{{ $fmt::count($row['processed']) }}</td>
                            <td>{{ $fmt::count($row['goal']) }}</td>
                            <td class="{{ $complianceClass($row['compliance']) }}">{{ $fmt::has($row['compliance']) ? $fmt::fixed($fmt::value($row['compliance']), 2).'%' : $fmt::reason($row['compliance']) }}</td>
                            <td>{{ $fmt::decimal($row['productivity'], 2) }}</td>
                            <td>{{ $fmt::pct($row['sla_closures'], 1) }}</td>
                            <td>{{ $fmt::pct($row['fpy'], 1) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @include('mesa-control.sheet.partials.findings')
@endsection
