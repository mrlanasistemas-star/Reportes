@extends('mesa-control.sheet.layout')

@php
    $scale = 1.15;
    $tableFont = $tableRow >= 20 ? 14.5 : ($tableRow >= 14 ? 12 : 9.5);
@endphp

@section('body')
    <div class="card" style="padding: 18px 26px 14px">
        <div style="display: flex; justify-content: space-between; align-items: center">
            @include('mesa-control.sheet.partials.card-title', ['icon' => 'chart', 'tone' => 'cyan', 'text' => 'DIAGRAMA DE PARETO · SOLICITUDES PROCESADAS'])
            <div style="font-size: 16px; color: #3D4349">Total: <b style="font-size: 22px; color: var(--ink)">{{ $fmt::count($pareto['total'] ?? 0) }}</b> solicitudes procesadas</div>
        </div>
        @include('mesa-control.sheet.partials.pareto-chart')
        @if (! ($pareto['no_base'] ?? false))
            <p style="margin-top: 10px; font-size: 16px; text-align: center; color: #23292E">{{ $pareto['reading'] }}</p>
        @endif
    </div>

    <div class="card">
        @include('mesa-control.sheet.partials.card-title', ['icon' => 'list', 'tone' => 'green', 'text' => 'DETALLE POR ANALISTA'])
        @if (($pareto['items'] ?? []) === [])
            <div class="pareto-empty">Sin solicitudes procesadas en este periodo.</div>
        @else
            <div style="display: grid; grid-template-columns: repeat({{ count($tableColumns) }}, 1fr); gap: 24px; margin-top: 8px">
                @foreach ($tableColumns as $items)
                    <table class="grid" style="font-size: {{ $tableFont }}px">
                        <thead>
                            <tr><th style="width: 8%">#</th><th>Analista</th><th>Solicitudes</th><th>Participación</th><th>Acumulado</th><th>Corte</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr style="height: {{ $tableRow }}px">
                                    <td>{{ $item['position'] }}</td>
                                    <td style="white-space: nowrap; max-width: 300px; overflow: hidden; text-overflow: ellipsis">{{ $item['label'] }}</td>
                                    <td>{{ $fmt::count($item['value']) }}</td>
                                    <td>{{ $fmt::fixed($item['share'], 2) }}%</td>
                                    <td>{{ $fmt::fixed($item['cumulative'], 2) }}%</td>
                                    <td @class(['good' => $item['in_group']]) style="{{ $item['in_group'] ? '' : 'color: var(--teal); font-weight: 700' }}">{{ $item['in_group'] ? 'Grupo 80%' : 'Resto' }}{{ ($pareto['cut_position'] ?? null) === $item['position'] ? ' · corte' : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endforeach
            </div>
        @endif
    </div>
@endsection
