<x-mail::message :brand="$brand ?? null">
# {{ $title }}

@if (count($clients) === 1 && count($clients[0]['lines']) === 1)
{{ $clients[0]['lines'][0]['detail'] ?? '' }}
@else
@foreach ($clients as $client)
@if (count($clients) > 1)
## {{ $client['name'] }}

@endif
@foreach ($client['lines'] as $line)
- **{{ $line['what'] }}**@if ($line['detail'] !== null). {{ $line['detail'] }}@endif

@endforeach

@if ($down && (count($clients) > 1 || count($client['links']) > 1))
@foreach ($client['links'] as $link => $label)
[{{ $label }}]({{ $link }}){{ $loop->last ? '' : ' · ' }}
@endforeach

@endif
@endforeach
@endif

@if (! $down)
{{ __('No tienes que hacer nada más.') }}

@endif
<x-mail::button :url="$url">
{{ $place }}
</x-mail::button>

@if ($down)
{{ __('Te escribimos otra vez cuando vuelva.') }}

@endif
{{ __('Recibes este aviso porque eres del equipo de :agency. Eliges si te llega y por dónde en la campana de avisos del panel → «Mis avisos» → «Clientes de tu agencia».', ['agency' => $agency]) }}

{{ $brand->name }}
</x-mail::message>
