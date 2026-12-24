<x-mail::message :brand="$brand ?? null">
@if ($keeps)
# {{ __('Quiere quedarse con su plan') }}

{{ __(':account está en prueba y quiere quedarse con el plan :plan. Al aplicar el pedido, la prueba termina y el plan empieza.', ['account' => $accountName, 'plan' => $toPlan]) }}
@else
# {{ __('Pedido de cambio de plan') }}

{{ __(':account pide pasar de :from a :to.', ['account' => $accountName, 'from' => $fromPlan ?? __('sin plan'), 'to' => $toPlan]) }}
@endif
@if ($annual)

{{ __('Quiere pagar el año completo.') }}
@endif

@if ($note)
> {{ $note }}
@endif

<x-mail::button :url="$url">
{{ __('Abrir el panel de la plataforma') }}
</x-mail::button>
</x-mail::message>
