<x-mail::message :brand="$brand ?? null">
# {{ __('Te invitaron a :workspace', ['workspace' => $workspaceName]) }}

{{ __(':name te invitó a trabajar en :workspace con el rol «:role».', ['name' => $inviterName, 'workspace' => $workspaceName, 'role' => __('roles.'.$role->value)]) }}

<x-mail::button :url="$url">
{{ __('Aceptar la invitación') }}
</x-mail::button>

{{ __('La invitación vence en 7 días. Si no esperabas este correo, puedes ignorarlo.') }}
</x-mail::message>
