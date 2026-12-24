<x-mail::message :brand="$brand ?? null">
# {{ $heading }}

@if ($solved)
{{ __('El problema del que te avisamos ya se resolvió. No tienes que hacer nada.') }}
@else
{{ $detail }}

{{ __('Lo ves en Plataforma → Instalación. Te escribimos otra vez solo cuando se resuelva.') }}
@endif

<x-mail::button :url="$url">
{{ __('Abrir el panel') }}
</x-mail::button>
</x-mail::message>
