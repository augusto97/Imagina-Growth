<x-mail::message :brand="$brand ?? null">
# {{ __('Recibimos tu pago') }}

{{ __('Hola, :account. La factura :number del periodo :period quedó pagada: :total con :provider. Te la adjuntamos.', ['account' => $accountName, 'number' => $invoice->number, 'period' => $invoice->periodText(), 'total' => $invoice->currency.' '.number_format((float) $invoice->total, $invoice->currency === 'COP' ? 0 : 2, ',', '.'), 'provider' => $provider]) }}

@if ($nextCharge)
{{ __('El próximo cobro automático es el :date.', ['date' => $nextCharge->locale('es')->isoFormat('D [de] MMMM [de] YYYY')]) }}
@endif

<x-mail::button :url="$url">
{{ __('Ver mis facturas') }}
</x-mail::button>

{{ $brand->name }}
</x-mail::message>
