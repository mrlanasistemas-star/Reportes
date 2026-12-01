{{-- Line icons of the sheet (lucide-style), drawn with the current color. --}}
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('list')
            <path d="M4 6h16M4 12h16M4 18h16"/>
            @break
        @case('check')
            <path d="M20 6 9 17l-5-5"/>
            @break
        @case('ban')
            <circle cx="12" cy="12" r="9"/><path d="m5.7 5.7 12.6 12.6"/>
            @break
        @case('x')
            <path d="M18 6 6 18M6 6l12 12"/>
            @break
        @case('dollar')
            <path d="M12 2v20"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>
            @break
        @case('pulse')
            <path d="M3 19 8.5 6l5 11L17 9l4 1"/>
            @break
        @case('chart')
            <path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="m7 15 4-5 3 3 6-7"/>
            @break
        @case('target')
            <circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/>
            @break
        @case('users')
            <circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><circle cx="17.5" cy="8.5" r="2.5"/><path d="M18 14a5 5 0 0 1 4 5"/>
            @break
        @case('clock')
            <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
            @break
        @case('pencil')
            <path d="M21.2 6.8a2.8 2.8 0 0 0-4-4L3.8 16.2a2 2 0 0 0-.5.8l-1.3 4.4a.5.5 0 0 0 .6.6l4.4-1.3a2 2 0 0 0 .8-.5z"/>
            @break
    @endswitch
</svg>
