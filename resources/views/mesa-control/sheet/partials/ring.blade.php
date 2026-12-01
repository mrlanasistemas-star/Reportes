{{-- Progress ring of the period: processed against the goal. --}}
@php
    $goal = $board['goal'];
    $gap = $goal['gap'];
    $noun = fn (int $n): string => abs($n) === 1 ? 'SOLICITUD' : 'SOLICITUDES';
@endphp
<div class="card ring-card">
    @include('mesa-control.sheet.partials.card-title', ['icon' => 'target', 'tone' => 'cyan', 'text' => $progressTitle])
    <div class="ring-wrap">
        <svg viewBox="0 0 200 200">
            <circle cx="100" cy="100" r="{{ $ring['radius'] }}" fill="none" stroke="#DDE5DD" stroke-width="15"/>
            @if ($ring['dash'] > 0)
                <circle cx="100" cy="100" r="{{ $ring['radius'] }}" fill="none" stroke="var(--green-dark)" stroke-width="15" stroke-linecap="butt"
                    stroke-dasharray="{{ $ring['dash'] }} {{ $ring['circumference'] }}" transform="rotate(-90 100 100)"/>
            @endif
        </svg>
        <div class="ring-center">
            <div class="ring-big">{{ $fmt::count($goal['processed']) }}</div>
            <div class="ring-of">{{ $goal['goal'] > 0 ? 'de '.$fmt::count($goal['goal']).' solicitudes' : 'sin meta configurada' }}</div>
        </div>
    </div>
    <div @class(['ring-pct', 'na' => ! $fmt::has($goal['compliance'])])>{{ $fmt::pct($goal['compliance'], 2) }}</div>
    <div style="margin-top: 7px">
        @if ($gap === null)
            <span class="pill grey">SIN META</span>
        @elseif ($gap < 0)
            <span class="pill amber">BRECHA {{ $fmt::signed($gap) }} {{ $noun($gap) }}</span>
        @else
            <span class="pill green">META CUMPLIDA {{ $gap > 0 ? $fmt::signed($gap).' '.$noun($gap) : '' }}</span>
        @endif
    </div>
</div>
