{{--
    «Tablero» de una hoja de Mesa de Control (App\Services\MesaControl\Sheet\BoardSheet),
    réplica del que imprime Chat Manager. El mismo documento es el PDF (carta
    horizontal, impreso al 0.66 para que el lienzo de 1600 × 1236 llene una
    página), el PNG (1600 px, escala 2) y la vista previa: autocontenido, sin
    recursos remotos. El único script es la señal __PDF_READY__ del motor de
    PDF (espera a que Montserrat esté lista).
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width={{ $width }}">
    <title>{{ $title }} · {{ $heading }}</title>
    @include('mesa-control.sheet.partials.styles')
    <script>
        window.__PDF_READY__ = false;
        (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(function () { window.__PDF_READY__ = true; });
        setTimeout(function () { window.__PDF_READY__ = true; }, 4000);
    </script>
</head>
<body>
<main class="sheet">
    <header class="sh-header">
        <div class="sh-logo">
            @if ($logo)
                <img src="{{ $logo }}" alt="Mr. Lana">
            @endif
        </div>
        <div class="sh-titles">
            <h1>{{ $title }}</h1>
            <div class="sh-subtitle">MESA DE CONTROL <span class="dot">·</span> {{ $subject }}</div>
            <div class="sh-tagline">PRODUCTIVIDAD · EFICIENCIA · CALIDAD · RESULTADOS</div>
        </div>
        <div class="sh-period">
            <div class="sh-badge">{{ $badge }}</div>
            <div class="sh-heading">{{ $heading }}</div>
            <div class="sh-types">
                <span @class(['on' => $periodType === 'day'])>DÍA</span> /
                <span @class(['on' => $periodType === 'week'])>SEMANA</span> /
                <span @class(['on' => $periodType === 'month'])>MES</span>@if ($periodType === 'range') / <span class="on">RANGO</span>@endif
            </div>
        </div>
    </header>
    <div class="sh-rule"></div>

    <div class="sh-body" @if ($bodyStyle) style="{{ $bodyStyle }}" @endif>
        @yield('body')
    </div>

    <footer class="sh-footer">
        <span>
            @if ($folio)
                Folio <b>{{ $folio }}</b> · Emitido {{ $issuedAt }}
            @else
                Vista previa · Consultado {{ $issuedAt }}
            @endif
            @if ($periodOpen) · Periodo en curso: cifras al momento @endif
            · Fuente: Chat Manager @isset($signatures) · Firmas autógrafas @endisset
        </span>
        <span>MR LANA · Reportes · 1 / 1</span>
    </footer>
</main>
</body>
</html>
