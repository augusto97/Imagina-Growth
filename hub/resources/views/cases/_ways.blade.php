{{-- Por dónde más escribirle al negocio cuando la página no puede recibirlo (`PublicCases::ways`). --}}
@if ($ways['whatsapp'] ?? null)
    <p><a href="{{ $ways['whatsapp'] }}" target="_blank" rel="noopener noreferrer">{{ __('Escríbenos por WhatsApp') }}</a></p>
@elseif ($ways['contact'] ?? null)
    <p>{{ __('Escríbenos a :contact', ['contact' => $ways['contact']]) }}</p>
@endif
