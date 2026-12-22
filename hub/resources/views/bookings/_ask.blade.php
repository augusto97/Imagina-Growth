{{-- Solo si el negocio tiene algo que abre un enlace personal (0.79.0). --}}
@if (! empty($askUrl))
    <p class="muted small" style="margin:16px 0 0">{{ __('¿Ya eres cliente?') }} <a href="{{ $askUrl }}">{{ __('Pide tu enlace para agendar con lo que tienes.') }}</a></p>
@endif
