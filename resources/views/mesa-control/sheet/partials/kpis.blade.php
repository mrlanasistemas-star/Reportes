{{-- Row 1: the seven KPI cards. --}}
<section class="kpis">
    @foreach ($kpis as $kpi)
        <div class="card kpi tone-{{ $kpi['tone'] }}" data-kpi="{{ $kpi['key'] }}">
            <div class="kpi-label">
                <span class="chip {{ $kpi['tone'] === 'amber' ? 'amber' : ($kpi['tone'] === 'cyan' ? 'cyan' : $kpi['tone']) }}">@include('mesa-control.sheet.partials.icon', ['name' => $kpi['icon']])</span>
                {{ $kpi['label'] }}
            </div>
            <div @class(['kpi-value', 'red' => $kpi['tone'] === 'red', 'amber' => $kpi['tone'] === 'amber', 'na' => $kpi['muted']]) style="font-size: {{ $fmt::kpiSize($kpi['value']) }}px">{{ $kpi['value'] }}</div>
            <div class="kpi-sub">{{ $kpi['sub'] }}</div>
        </div>
    @endforeach
</section>
