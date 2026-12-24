<x-mail::message :brand="$brand ?? null">
# {{ __('Te invitaron a :workspace', ['workspace' => $workspaceName]) }}

{{ __(':name te invitó a trabajar en :workspace con el rol «:role».', ['name' => $inviterName, 'workspace' => $workspaceName, 'role' => __('roles.'.$role->value)]) }}
@if ($agency)

{{ __('Al aceptar también entras a los negocios de todos los clientes de la agencia.') }}
@endif

<x-mail::button :url="$url">
{{ __('Aceptar la invitación') }}
</x-mail::button>

{{ __('La invitación vence en :days días. Si no esperabas este correo, puedes ignorarlo.', ['days' => $days]) }}
</x-mail::message>
