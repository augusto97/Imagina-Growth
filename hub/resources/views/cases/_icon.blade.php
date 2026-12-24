{{-- Los dibujos de las páginas de los casos: dentro del HTML, sin pedir nada afuera. --}}
@php
    $draw = [
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'clip' => '<path d="M21 11.5l-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l8.6-8.6a3.7 3.7 0 0 1 5.2 5.2l-8.6 8.6a1.8 1.8 0 0 1-2.6-2.6l7.9-7.9"/>',
        'photo' => '<path d="M14.5 5h-5L7.5 7.5H4A1.5 1.5 0 0 0 2.5 9v9.5A1.5 1.5 0 0 0 4 20h16a1.5 1.5 0 0 0 1.5-1.5V9A1.5 1.5 0 0 0 20 7.5h-3.5z"/><circle cx="12" cy="13.5" r="3.5"/>',
        'link' => '<path d="M9.5 14.5l5-5"/><path d="M11 7l2.2-2.2a4 4 0 0 1 5.7 5.7L16.5 13"/><path d="M13 17l-2.2 2.2a4 4 0 0 1-5.7-5.7L7.5 11"/>',
        'chat' => '<path d="M20.5 11.5a8.3 8.3 0 0 1-12.3 7.3L3.5 20.5l1.7-4.7a8.3 8.3 0 1 1 15.3-4.3z"/>',
        'print' => '<path d="M7 9V3.5h10V9M7 17.5H4.5v-7A1.5 1.5 0 0 1 6 9h12a1.5 1.5 0 0 1 1.5 1.5v7H17"/><path d="M7 14.5h10v6H7z"/>',
    ][$i];
@endphp
<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">{!! $draw !!}</svg>
