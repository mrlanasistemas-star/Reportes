{{-- Row 4: findings, action plan and signatures. Empty findings leave ruled space for handwriting. --}}
<section class="row4">
    <div class="card">
        @include('mesa-control.sheet.partials.card-title', ['icon' => 'target', 'tone' => 'green', 'text' => 'HALLAZGOS'])
        @if ($findingTexts !== [])
            <div class="free-text" style="max-height: 92px">
                @foreach ($findingTexts as $text)
                    <p @class(['clamp-3' => count($findingTexts) === 1, 'clamp-2' => count($findingTexts) > 1])>{{ $text }}</p>
                @endforeach
            </div>
        @else
            <div class="ruled" style="height: 90px"></div>
        @endif
    </div>
    <div class="card">
        @include('mesa-control.sheet.partials.card-title', ['icon' => 'pencil', 'tone' => 'cyan', 'text' => 'PLAN DE ACCIÓN'])
        @if ($actionTexts !== [])
            <div class="free-text" style="max-height: 46px">
                <p class="clamp-2">{{ implode(' ', $actionTexts) }}</p>
            </div>
        @else
            <div class="ruled" style="height: 30px"></div>
        @endif
        <div class="commit">
            <div class="label">Responsable / fecha compromiso:</div>
            <div class="line">{{ implode(' ; ', $commitments) }}</div>
        </div>
    </div>
    <div class="card">
        @include('mesa-control.sheet.partials.card-title', ['icon' => 'check', 'tone' => 'green', 'text' => 'FIRMAS DE SEGUIMIENTO'])
        <div class="signs">
            @foreach ($signatures as $signature)
                <div class="sign">
                    <div class="space"></div>
                    <div class="line"></div>
                    <div class="role">{{ $signature['role'] }}</div>
                    {{-- Siempre presente (vacía si no hay nombre) para que las dos líneas de firma queden a la misma altura. --}}
                    <div class="name">{{ $signature['name'] ?? '' }}&nbsp;</div>
                </div>
            @endforeach
        </div>
    </div>
</section>
