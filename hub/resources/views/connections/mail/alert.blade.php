<x-mail::message :brand="$brand ?? null">
@if ($state === 'expires_7d' || $state === 'expires_1d')
# {{ $state === 'expires_1d' ? __('Tu conexión con :provider vence mañana', ['provider' => $provider]) : __('Tu conexión con :provider vence pronto', ['provider' => $provider]) }}

{{ __('El permiso que diste a :workspace para usar :provider:account vence el :date. Vuelve a conectarlo antes de esa fecha: toma un minuto y no se pierde nada.', ['workspace' => $workspaceName, 'provider' => $provider, 'account' => $account !== null ? ' ('.$account.')' : '', 'date' => (string) $expiresOn]) }}
@elseif ($state === 'disconnected')
# {{ __('Tu :provider se desconectó', ['provider' => $provider]) }}

{{ __('Meta desconectó :account de :workspace. Mientras no lo vuelvas a conectar, no salen mensajes por ese número y lo que te escriban no llega a la bandeja.', ['account' => $account ?? $provider, 'workspace' => $workspaceName]) }}
@elseif ($state === 'reconnecting')
# {{ __('Tu :provider todavía no vuelve', ['provider' => $provider]) }}

{{ __('Cambiaste de celular o reinstalaste WhatsApp Business y Meta lleva varias horas reconectando :account en :workspace. Mientras tanto, lo que escribas desde Imagina Growth espera y la IA no contesta.', ['account' => $account ?? $provider, 'workspace' => $workspaceName]) }}

{{ __('Abre WhatsApp Business en tu celular y déjalo un momento con internet. Si no vuelve, conéctalo otra vez en Conexiones: no se pierde ningún chat.') }}
@elseif ($state === 'problem')
# {{ __('Tu :provider dejó de enviar', ['provider' => $provider]) }}

{{ $detail }}

{{ __('Mientras tanto, las campañas de :workspace por :account quedan en pausa y los mensajes automáticos esperan hasta un día. Cuando lo arregles salen solos y nadie recibe el mismo mensaje dos veces.', ['workspace' => $workspaceName, 'account' => $account ?? $provider]) }}
@elseif ($state === 'problem_ok')
# {{ __('Tu :provider ya funciona otra vez', ['provider' => $provider]) }}

{{ __('Los mensajes de :workspace vuelven a salir por :account. No tienes que hacer nada más.', ['workspace' => $workspaceName, 'account' => $account ?? $provider]) }}
@elseif ($state === 'mail_quiet')
# {{ __('Dejaron de llegar los correos de :account', ['account' => $account]) }}

{{ $detail }}

{{ __('Entra a Conexiones y toca «Probar ahora»: te mandas un correo y ves si llega. Mientras tanto abre ese buzón, porque lo que tus clientes escriban no está entrando a Conversaciones en :workspace.', ['workspace' => $workspaceName]) }}
@elseif ($state === 'mail_back')
# {{ __('Vuelven a llegar los correos de :account', ['account' => $account]) }}

{{ __('Ya entran otra vez a Conversaciones en :workspace. Los que llegaron mientras tanto no entran solos: míralos en ese buzón.', ['workspace' => $workspaceName]) }}
@elseif ($state === 'restricted')
# {{ __('Meta restringió tu :provider', ['provider' => $provider]) }}

{{ $detail }}
@elseif ($state === 'restricted_ok')
# {{ __('Meta quitó la restricción de tu :provider', ['provider' => $provider]) }}

{{ __('Los mensajes de :workspace vuelven a salir por :account. Las campañas que esperaban siguen solas.', ['workspace' => $workspaceName, 'account' => $account ?? $provider]) }}
@elseif ($state === 'ai_key')
# {{ __('Tu clave de IA de :provider dejó de funcionar', ['provider' => $provider]) }}

{{ $detail }}

{{ __('Mientras tanto, los chats que la IA de :workspace atendía con esa clave esperan a tu equipo. Cuando lo arregles, la IA vuelve sola y contesta los chats recientes que nadie haya tomado.', ['workspace' => $workspaceName]) }}
@elseif ($state === 'ai_key_ok')
# {{ __('Tu clave de IA de :provider ya funciona otra vez', ['provider' => $provider]) }}

{{ __('La IA de :workspace volvió a responder con tu clave. No tienes que hacer nada más.', ['workspace' => $workspaceName]) }}
@elseif ($state === 'lead_ads')
# {{ __('Dejaron de llegar los leads de :provider', ['provider' => $provider]) }}

{{ $detail }}

{{ __('Las personas que llenen los formularios de :account mientras tanto no se pierden: si lo arreglas antes de 90 días, las traemos con su fecha real.', ['account' => $account ?? $provider]) }}
@elseif ($state === 'low_balance')
# {{ __('Te queda poco saldo de :provider', ['provider' => $provider]) }}

{{ $detail }}
@elseif ($state === 'other_assistant')
# {{ __('Otro asistente está contestando en tu :provider', ['provider' => $provider]) }}

{{ __('Pasa en el :account de :workspace.', ['account' => $account ?? $provider, 'workspace' => $workspaceName]) }} {{ $detail }}

{{ __('Si no fue a propósito, haz esto para que los chats vuelvan:') }}

@foreach (\App\Domain\Messaging\OtherAssistant\OtherAssistant::steps($brand->name) as $i => $step)
{{ $i + 1 }}. {{ $step }}
@endforeach

{{ __('Los chats que ya tiene el otro asistente siguen con él hasta que pasen 24 horas sin que el cliente escriba.') }}
@elseif ($state === 'other_assistant_ok')
# {{ __('Los chats de tu :provider vuelven a llegar aquí', ['provider' => $provider]) }}

{{ $detail }}
@elseif ($state === 'sheet')
# {{ __('«:account» dejó de guardarse en tu hoja de Google', ['account' => $account]) }}

{{ $detail }}

{{ __('Lo que falta no se pierde: cuando lo arregles se escribe solo, sin repetir ninguna fila.') }}
@elseif ($provider === \App\Domain\Sheets\Support\SheetsConnection::LABEL)
# {{ __('Hay que volver a conectar :provider', ['provider' => $provider]) }}

{{ __('Google dejó de darnos permiso para usar la cuenta :account de :workspace. Mientras no la vuelvas a conectar, tus hojas de Google dejan de actualizarse. Lo que falta por guardar no se pierde: se escribe solo cuando la conectes.', ['account' => $account ?? $provider, 'workspace' => $workspaceName]) }}
@else
# {{ __('Hay que volver a conectar :provider', ['provider' => $provider]) }}

{{ __('La conexión de :workspace con :provider:account se cerró o venció. Mientras no la vuelvas a conectar, no podemos usarla: no salen las ventas hacia tus anuncios, los mensajes de ese canal ni lo que dependa de ella.', ['workspace' => $workspaceName, 'provider' => $provider, 'account' => $account !== null ? ' ('.$account.')' : '']) }}
@endif

@if ($detail !== null && $detail !== '' && ! in_array($state, ['ai_key', 'problem', 'mail_quiet', 'restricted', 'lead_ads', 'low_balance', 'other_assistant', 'other_assistant_ok', 'sheet'], true))
{{ __('Detalle: :detail', ['detail' => $detail]) }}
@endif

<x-mail::button :url="$url">
{{ match (true) { str_starts_with($state, 'ai_key') => __('Ir a Ajustes → IA'), str_starts_with($state, 'problem'), str_starts_with($state, 'restricted'), $state === 'low_balance', str_starts_with($state, 'mail_') => __('Ir a Conexiones'), str_starts_with($state, 'other_assistant') => __('Ver el número'), $state === 'lead_ads' => __('Ir a Leads de anuncios'), $state === 'sheet' => __('Arreglarla'), default => __('Reconectar') } }}
</x-mail::button>

{{ __('Te avisamos una sola vez por cada cambio. Si ya lo resolviste, ignora este correo.') }}

{{ $brand->name }}
</x-mail::message>
