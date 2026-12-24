<header class="brand">
    @if ($logo)
        <img src="{{ $logo }}" alt="{{ $business }}" referrerpolicy="no-referrer">
    @else
        <span class="mono" aria-hidden="true">{{ $initial }}</span><strong>{{ $business }}</strong>
    @endif
</header>
