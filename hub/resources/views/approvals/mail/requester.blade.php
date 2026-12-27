<x-mail::message :brand="$brand ?? null">
# {{ $title }}

{{ $body }}

<x-mail::button :url="$url">
{{ __('Abrir la campaña') }}
</x-mail::button>

{{ __('Recibes este correo porque pediste la aprobación de esta campaña de :client. Eliges si te llegan y por dónde en la campana de avisos del panel → «Mis avisos» → «Clientes de tu agencia».', ['client' => $client]) }}

{{ $brand->name }}
</x-mail::message>
