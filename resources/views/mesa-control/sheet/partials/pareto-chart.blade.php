{{--
    Classic Pareto of the processed requests per analyst ($pareto, $paretoChart):
    the group up to 80 % green on a light band, the rest cyan, the cumulative
    line with markers, the dashed 80 % reference and the cut marker. Shared by
    the gerencial sheet and the standalone Pareto sheet.
--}}
@php
    $c = $paretoChart;
    $totalAnalysts = ($pareto['group']['count'] ?? 0) + ($pareto['rest']['count'] ?? 0);
    $noun = fn (int $n): string => $n === 1 ? 'ANALISTA' : 'ANALISTAS';
    $requests = fn (int|float $n): string => $fmt::count($n).' '.((int) $n === 1 ? 'solicitud' : 'solicitudes');
    $scale = $scale ?? 1;
@endphp
<div class="pareto-legend" style="font-size: {{ 13 * $scale }}px">
    <span><i style="background: var(--lime)"></i> Grupo hasta 80%</span>
    <span><i style="background: var(--cyan)"></i> Resto</span>
    <span><svg width="30" height="10"><line x1="1" x2="29" y1="5" y2="5" stroke="#1E6672" stroke-width="2.5"/><circle cx="15" cy="5" r="3.5" fill="#fff" stroke="#1E6672" stroke-width="2"/></svg> % acumulado</span>
    <span><svg width="26" height="10"><line x1="1" x2="25" y1="5" y2="5" stroke="#B03A3A" stroke-width="2" stroke-dasharray="5 3"/></svg> Referencia 80%</span>
</div>
@if ($c === null)
    <div class="pareto-empty">Sin base para calcular la concentración: no hay solicitudes procesadas en este periodo.</div>
@else
    <svg class="pareto-svg" viewBox="0 0 {{ $c['width'] }} {{ $c['height'] }}" width="{{ $c['width'] }}" height="{{ $c['height'] }}" role="img" aria-label="{{ $pareto['reading'] }}">
        <text x="{{ $c['pad']['left'] + 16 }}" y="11" font-size="12" font-weight="700" fill="#3D4349" letter-spacing="0.4">SOLICITUDES</text>
        <text x="{{ $c['right_x'] + 48 }}" y="11" text-anchor="end" font-size="12" font-weight="700" fill="#3D4349" letter-spacing="0.4">% ACUM.</text>
        @if ($c['group_band'])
            <rect x="{{ $c['group_band']['x'] }}" y="{{ $c['plot_top'] }}" width="{{ $c['group_band']['width'] }}" height="{{ $c['baseline'] - $c['plot_top'] }}" fill="#F1F8E8"/>
        @endif
        @if ($c['rest_band'])
            <rect x="{{ $c['rest_band']['x'] }}" y="{{ $c['plot_top'] }}" width="{{ $c['rest_band']['width'] }}" height="{{ $c['baseline'] - $c['plot_top'] }}" fill="#EEF8FA"/>
        @endif
        @foreach ($c['left_ticks'] as $tick)
            <text x="{{ $c['pad']['left'] - 10 }}" y="{{ $tick['y'] }}" text-anchor="end" dominant-baseline="middle" font-size="13" fill="#4A5056">{{ $tick['label'] }}</text>
        @endforeach
        @foreach ($c['right_ticks'] as $tick)
            <text x="{{ $c['right_x'] + 10 }}" y="{{ $tick['y'] }}" dominant-baseline="middle" font-size="13" @if ($tick['threshold']) font-weight="700" fill="#B03A3A" @else fill="#4A5056" @endif>{{ $tick['label'] }}</text>
        @endforeach
        <line x1="{{ $c['pad']['left'] }}" x2="{{ $c['right_x'] }}" y1="{{ $c['baseline'] }}" y2="{{ $c['baseline'] }}" stroke="#C9CED2"/>
        @foreach ($c['bars'] as $bar)
            <rect x="{{ $bar['x'] }}" y="{{ $bar['y'] }}" width="{{ $bar['width'] }}" height="{{ $bar['height'] }}" rx="2" fill="{{ $bar['in_group'] ? '#9BDD4F' : '#80D8E8' }}" stroke="{{ $bar['in_group'] ? '#86C93F' : '#62C3D6' }}"/>
            <text x="{{ $bar['cx'] }}" y="{{ $bar['value_y'] }}" text-anchor="middle" font-size="{{ $c['value_font'] }}" font-weight="700" fill="#15191C">{{ $bar['value'] }}</text>
            @if ($c['rotate'])
                <text transform="translate({{ $bar['cx'] + 4 }} {{ $c['baseline'] + 12 }}) rotate(-40)" text-anchor="end" font-size="{{ $c['font'] }}" font-weight="700" fill="#2B3136"><title>{{ $bar['full_label'] }}</title>{{ $bar['label'] }}</text>
            @else
                <text x="{{ $bar['cx'] }}" y="{{ $c['baseline'] + 17 }}" text-anchor="middle" font-size="{{ $c['font'] }}" font-weight="700" fill="#2B3136"><title>{{ $bar['full_label'] }}</title>{{ $bar['label'] }}</text>
            @endif
        @endforeach
        <line x1="{{ $c['pad']['left'] }}" x2="{{ $c['right_x'] }}" y1="{{ $c['threshold_y'] }}" y2="{{ $c['threshold_y'] }}" stroke="#B03A3A" stroke-width="1.6" stroke-dasharray="6 4"/>
        @if ($c['cut'])
            <line x1="{{ $c['cut']['x'] }}" x2="{{ $c['cut']['x'] }}" y1="{{ $c['cut']['y'] }}" y2="{{ $c['baseline'] }}" stroke="#B03A3A" stroke-width="1.5" stroke-dasharray="4 4"/>
        @endif
        @if ($c['line'])
            <path d="{{ $c['line'] }}" fill="none" stroke="#1E6672" stroke-width="3" stroke-linejoin="round"/>
        @endif
        @foreach ($c['points'] as $point)
            <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="{{ $c['marker'] }}" fill="#fff" stroke="#1E6672" stroke-width="2.2"/>
        @endforeach
        @if ($c['cut'])
            <circle cx="{{ $c['cut']['x'] }}" cy="{{ $c['cut']['y'] }}" r="{{ $c['marker'] + 1.5 }}" fill="#fff" stroke="#B03A3A" stroke-width="2.6"/>
            <rect x="{{ $c['cut']['x'] - $c['cut']['box_width'] / 2 }}" y="{{ max(14, $c['cut']['y'] - 30) }}" width="{{ $c['cut']['box_width'] }}" height="21" rx="4" fill="#FCEDEE" stroke="#E6A3A8" stroke-width="1.5"/>
            <text x="{{ $c['cut']['x'] }}" y="{{ max(14, $c['cut']['y'] - 30) + 15.5 }}" text-anchor="middle" font-size="14" font-weight="700" fill="#B03A3A">{{ $c['cut']['text'] }}</text>
        @endif
    </svg>
    <div class="pareto-boxes" style="font-size: {{ 13.5 * $scale }}px">
        <div class="pbox group">
            <div>{{ $fmt::count($pareto['group']['count']) }} DE {{ $fmt::count($totalAnalysts) }} {{ $noun($totalAnalysts) }} ({{ $fmt::trim($pareto['group']['categories_pct'], 1) }}%)</div>
            <div class="b">{{ $requests($pareto['group']['value']) }} · {{ $fmt::trim($pareto['group']['value_pct'], 1) }}%</div>
        </div>
        <div class="pbox rest">
            @if (($pareto['rest']['count'] ?? 0) > 0)
                <div>{{ $fmt::count($pareto['rest']['count']) }} DE {{ $fmt::count($totalAnalysts) }} {{ $noun($totalAnalysts) }} ({{ $fmt::trim($pareto['rest']['categories_pct'], 1) }}%)</div>
                <div class="b">{{ $requests($pareto['rest']['value']) }} · {{ $fmt::trim($pareto['rest']['value_pct'], 1) }}%</div>
            @else
                <div>SIN RESTO</div>
                <div class="b">El grupo concentra el 100%</div>
            @endif
        </div>
    </div>
@endif
