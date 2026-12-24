<x-mail::message :brand="$brand ?? null">
# {{ __('Hay un pago por revisar') }}

{{ match ($reason) {
    'duplicate' => __(':account pagó dos veces la misma factura. Devuélvele uno de los dos pagos.', ['account' => $accountName]),
    'unapplied' => __(':account pagó más de lo que debía. Devuélvele la diferencia o tenla en cuenta en la próxima factura.', ['account' => $accountName]),
    'after_cancel' => __('A :account le entró un cobro después de terminar el cobro automático. Mira si hay que devolverlo.', ['account' => $accountName]),
    'mismatch' => __('El pago de :account no coincide con el valor de su factura. No la marcamos como pagada.', ['account' => $accountName]),
    'partial' => __('Se devolvió una parte del pago de :account. La factura sigue pagada: si la devolución no la hiciste tú, míralo en la pasarela.', ['account' => $accountName]),
    default => __('Se devolvió un pago de :account, o el banco abrió una disputa. La factura ya no está pagada.', ['account' => $accountName]),
} }}

- {{ __('Pago') }}: {{ $currency }} {{ number_format((float) $amount, $currency === 'COP' ? 0 : 2, ',', '.') }} ({{ $provider }}, {{ $reference }})
@if ($number)
- {{ __('Factura') }}: {{ $number }}
@endif

{{ __('Las devoluciones se hacen en :provider. Después márcalo como revisado en Plataforma → Cobros.', ['provider' => $provider]) }}

<x-mail::button :url="$url">
{{ __('Abrir el panel') }}
</x-mail::button>
</x-mail::message>
