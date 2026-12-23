{{-- Solo si el negocio tiene algo que abre un enlace personal (0.79.0) o alguien con un paquete por usar (0.83.0). --}}
@if (! empty($askUrl))
    @if (! empty($askPackages))
        <p class="muted small" style="margin:16px 0 0">{{ __('¿Tienes un paquete?') }} <a href="{{ $askUrl }}">{{ __('Pide tu enlace para agendar con él.') }}</a></p>
    @endif
    @if ($askOthers ?? true)
        <p class="muted small" style="margin:{{ empty($askPackages) ? 16 : 4 }}px 0 0">{{ __('¿Ya eres cliente?') }} <a href="{{ $askUrl }}">{{ __('Pide tu enlace para agendar con lo que tienes.') }}</a></p>
    @endif
@endif
