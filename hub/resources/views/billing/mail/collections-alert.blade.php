<x-mail::message :brand="$brand ?? null">
@if ($kind === 'keys')
# {{ __(':provider dejó de aceptar tus llaves', ['provider' => $provider]) }}

{{ __('Alguien las cambió o las revocó. Mientras tanto tus clientes no pueden pagar los planes con :provider y no se confirma ningún pago.', ['provider' => $provider]) }}

{{ __('Copia las llaves vigentes de tu cuenta y guárdalas en Plataforma → Ajustes → Cobros en línea. Al probar la conexión se retoma todo.') }}
@elseif ($kind === 'trials')
# {{ __('Hay clientes en prueba sin fecha de fin') }}

{{ __('Estas cuentas siguen en prueba y nada las termina: no se facturan ni se frenan solas.') }}

@foreach ($accounts as $account)
- {{ $account }}
@endforeach

{{ __('En Plataforma → Clientes, ponles hasta cuándo va la prueba o déjalas en automático para que se rijan por su plan y sus facturas.') }}
@else
# {{ __('Hay cobros automáticos que no llegaron') }}

{{ __('Estas cuentas tienen el cobro automático activo, pero la pasarela no lo cobró en la fecha ni dijo que falló:') }}

@foreach ($accounts as $account)
- {{ $account }}
@endforeach

{{ __('Míralas en Plataforma → Cobros y en la pasarela. Si la tarjeta ya no sirve, pídeles que cambien el medio de pago.') }}
@endif

<x-mail::button :url="$url">
{{ __('Abrir el panel') }}
</x-mail::button>
</x-mail::message>
