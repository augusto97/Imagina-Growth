<x-mail::message :brand="$brand ?? null">
# {{ $title }}

@foreach ($lines as $line)
- **{{ $line['name'] }}**: {{ $line['amount'] }}
@endforeach

<x-mail::button :url="$url">
{{ __('Ver tus clientes') }}
</x-mail::button>

{{ __('Cuando le cobres, toca «Ya le cobré» en Agencia → Clientes. La app no le cobra a nadie por ti.') }}

{{ __('Recibes este aviso porque eres dueño de :agency; a los demás del equipo no les llega. Lo apagas en la campana de avisos del panel → «Mis avisos» → «Cobros a tus clientes».', ['agency' => $agency]) }}

{{ $brand->name }}
</x-mail::message>
