<x-mail::message :brand="$brand ?? null">
# {{ __('Hola, :name', ['name' => $person]) }}

@if ($again)
{{ trans_choice('Todavía no has respondido por esta campaña de :business.|Todavía no has respondido por estas campañas de :business.', count($campaigns), ['business' => $business]) }}
@elseif ($asks !== '')
{{ trans_choice(':asks preparó esta campaña de :business y necesita tu aprobación.|:asks preparó estas campañas de :business y necesita tu aprobación.', count($campaigns), ['asks' => $asks, 'business' => $business]) }}
@else
{{ trans_choice('Esta campaña de :business necesita tu aprobación.|Estas campañas de :business necesitan tu aprobación.', count($campaigns), ['business' => $business]) }}
@endif

@foreach ($campaigns as $campaign)
- **{{ $campaign['title'] }}**<br>{{ $campaign['line'] }}
@endforeach

<x-mail::button :url="$url">
{{ __('Ver y aprobar') }}
</x-mail::button>

{{ __('Ves el mensaje tal como va a llegar y lo apruebas o pides un cambio, sin crear una cuenta.') }}
{{ $sends ? __('Responde antes del :until: sin tu aprobación no sale.', ['until' => $until]) : __('El enlace sirve hasta el :until.', ['until' => $until]) }}

{{ __('El enlace es tuyo: quien lo tenga puede responder por ti.') }}

{{ $brand->name }}
</x-mail::message>
