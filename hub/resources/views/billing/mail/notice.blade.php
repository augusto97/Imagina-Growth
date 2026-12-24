<x-mail::message :brand="$brand ?? null">
@if ($status === 'trial')
# {{ __('Tu prueba termina el :date', ['date' => $date]) }}

{{ __('La prueba de :account está por terminar. Elige tu plan antes de esa fecha para seguir sin interrupciones. Si no lo haces, tienes unos días más antes de que se pausen los envíos de marketing y las importaciones nuevas.', ['account' => $accountName]) }}
@elseif ($status === 'suspended')
# {{ __('Pausamos los envíos de marketing') }}

{{ __('Terminó el periodo de gracia de :account. Mientras se resuelve, no salen campañas ni mensajes de marketing de las automatizaciones y no se pueden hacer importaciones nuevas. Los datos, la medición, la bandeja y los mensajes de servicio siguen funcionando.', ['account' => $accountName]) }}
@else
# {{ __('Empezó tu periodo de gracia') }}

@if ($reason === 'overdue')
{{ __(':account tiene una factura vencida.', ['account' => $accountName]) }}
@elseif ($reason === 'trial')
{{ __('Terminó la prueba de :account y todavía no tiene un plan pago.', ['account' => $accountName]) }}
@else
{{ __(':account superó el volumen de su plan este mes.', ['account' => $accountName]) }}
@endif
{{ __('Todo sigue funcionando hasta el :date. Después se pausan solo los envíos de marketing y las importaciones nuevas.', ['date' => $date]) }}
@endif

<x-mail::button :url="$url">
{{ __('Ver mi plan y facturas') }}
</x-mail::button>

{{ $brand->name }}
</x-mail::message>
