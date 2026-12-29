@php
    $money = $subscription->currency.' '.number_format((float) $subscription->amount, $subscription->currency === 'COP' ? 0 : 2, ',', '.');
    $day = fn ($date) => $date?->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    $plan = $subscription->lines[0]['concept'] ?? $subscription->plan_id;
@endphp
<x-mail::message :brand="$brand ?? null">
@if ($kind === 'failed')
# {{ __('No pudimos cobrar tu plan') }}

{{ $why
    ? __(':provider no pudo cobrar :total del :plan de :account: :why.', ['provider' => $provider, 'total' => $money, 'plan' => $plan, 'account' => $accountName, 'why' => $why])
    : __(':provider no pudo cobrar :total del :plan de :account. Revisa que la tarjeta esté vigente y tenga cupo.', ['provider' => $provider, 'total' => $money, 'plan' => $plan, 'account' => $accountName]) }}

@if ($subscription->retrying)
{{ __(':provider lo va a intentar de nuevo en los próximos días. Si quieres pagar con otra tarjeta, cambia el medio de pago en «Plan y facturación».', ['provider' => $provider]) }}
@else
{{ __('Paga la factura o cambia el medio de pago antes del :date para que todo siga igual.', ['date' => $day($invoice?->due_at)]) }}

@if ($payUrl)
<x-mail::button :url="$payUrl">
{{ __('Pagar la factura') }}
</x-mail::button>
@endif
@endif

<x-mail::button :url="$url" color="success">
{{ __('Cambiar el medio de pago') }}
</x-mail::button>
@elseif ($kind === 'upcoming')
# {{ __('El :date se cobra tu plan', ['date' => $at->locale('es')->isoFormat('D [de] MMMM')]) }}

{{ $subscription->months > 1
    ? __('Hola, :account. El :date, :provider cobra :total por un año más del :plan.', ['account' => $accountName, 'date' => $day($at), 'provider' => $provider, 'total' => $money, 'plan' => $plan])
    : __('Hola, :account. El :date, :provider cobra :total por un mes más del :plan.', ['account' => $accountName, 'date' => $day($at), 'provider' => $provider, 'total' => $money, 'plan' => $plan]) }}

{{ __('No tienes que hacer nada. Si quieres cambiar de plan, pagar con otra tarjeta o cancelar, hazlo antes de ese día en «Plan y facturación»: no tiene ningún costo.') }}

<x-mail::button :url="$url">
{{ __('Ver mi plan') }}
</x-mail::button>
@elseif ($kind === 'ended')
# {{ __('Tu cobro automático terminó') }}

{{ $subscription->cancel_reason === 'provider'
    ? __(':provider dejó de cobrar el :plan de :account: la suscripción se canceló o se pausó allá.', ['provider' => $provider, 'plan' => $plan, 'account' => $accountName])
    : __('Ya no te vamos a cobrar solo el :plan de :account con :provider.', ['provider' => $provider, 'plan' => $plan, 'account' => $accountName]) }}

@if ($subscription->cancel_mode === 'plan')
{{ $subscription->ends_at?->isFuture()
    ? __('Tu plan sigue hasta el :date. Después tu cuenta queda sin plan: entras a ver tus datos, pero no atiendes chats.', ['date' => $day($subscription->ends_at)])
    : __('Tu cuenta quedó sin plan: entras a ver tus datos, pero no atiendes chats.') }}
@else
{{ __('Tu plan sigue igual: desde ahora te enviamos la factura de cada periodo para que la pagues. Puedes volver a activar el cobro automático cuando quieras.') }}
@endif

<x-mail::button :url="$url">
{{ __('Ver mi plan') }}
</x-mail::button>
@else
# {{ __('Tu cobro automático está activo') }}

{{ $subscription->months > 1
    ? __('Hola, :account. :provider va a cobrar :total cada año por el :plan.', ['account' => $accountName, 'provider' => $provider, 'total' => $money, 'plan' => $plan])
    : __('Hola, :account. :provider va a cobrar :total cada mes por el :plan.', ['account' => $accountName, 'provider' => $provider, 'total' => $money, 'plan' => $plan]) }}

@if ($subscription->start_at?->isFuture())
{{ __('El primer cobro es el :date: hasta entonces ya está facturado.', ['date' => $day($subscription->start_at)]) }}
@endif

{{ __('Te avisamos por correo unos días antes de cada cobro y te enviamos el recibo. Puedes cancelarlo cuando quieras en «Plan y facturación».') }}

<x-mail::button :url="$url">
{{ __('Ver mi plan') }}
</x-mail::button>
@endif

{{ $brand->name }}
</x-mail::message>
