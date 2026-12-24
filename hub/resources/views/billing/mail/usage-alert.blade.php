<x-mail::message :brand="$brand ?? null">
@if ($metric === \App\Domain\Billing\Usage\UsageAlerts::AI)
# {{ $threshold >= 100 ? __('Se acabó tu cupo de IA de este mes') : __('Ya usaste el :pct % de tu cupo de IA', ['pct' => $threshold]) }}

@if ($agent === 'own')
{{ __('El agente de :workspace sigue contestando: usa tu propia clave, que no tiene cupo.', ['workspace' => $workspaceName]) }}

@endif
@if ($agent !== 'stops')
{{ $threshold >= 100 ? __('Los análisis, la redacción y los resúmenes con IA que paga tu plan se detienen hasta el 1 del mes.') : __('Si llega al 100 %, los análisis, la redacción y los resúmenes con IA que paga tu plan se detienen hasta el 1 del mes.') }}
@elseif ($threshold >= 100)
{{ __('El agente con IA de :workspace dejó de contestar. Los chats nuevos esperan a tu equipo hasta el 1 del mes, cuando el cupo empieza de cero.', ['workspace' => $workspaceName]) }}
@else
{{ __('Si llega al 100 %, el agente con IA de :workspace deja de contestar y los chats nuevos esperan a tu equipo hasta el 1 del mes.', ['workspace' => $workspaceName]) }}
@endif

{{ $canBringKey && $agent !== 'own' ? __('Para ampliarlo, sube de plan: vale al momento. También puedes conectar tu propia clave en Ajustes → IA; ese consumo lo pagas directo a tu proveedor y no tiene cupo.') : __('Para ampliarlo, sube de plan: vale al momento.') }}
@elseif ($metric === \App\Domain\Billing\Usage\UsageAlerts::OWN_AI)
# {{ $threshold >= 100 ? __('Tu clave de IA llegó al tope de este mes') : __('Tu clave de IA ya pasó el :pct % de tu tope del mes', ['pct' => $threshold]) }}

@if ($agent !== 'stops')
{{ $threshold >= 100 ? __('Lo que usa esa clave en :workspace se detuvo hasta el 1 del mes.', ['workspace' => $workspaceName]) : __('Si llega al 100 %, lo que usa esa clave en :workspace se detiene hasta el 1 del mes.', ['workspace' => $workspaceName]) }}
@elseif ($threshold >= 100)
{{ __('El agente con IA de :workspace dejó de contestar. Los chats nuevos esperan a tu equipo hasta el 1 del mes, cuando el tope empieza de cero.', ['workspace' => $workspaceName]) }}
@else
{{ __('Si llega al 100 %, el agente con IA de :workspace deja de contestar y los chats nuevos esperan a tu equipo hasta el 1 del mes.', ['workspace' => $workspaceName]) }}
@endif

{{ __('El tope lo puso tu equipo en Ajustes → IA. Ahí lo puedes subir o quitar, y vale al momento.') }}
@else
# {{ $threshold >= 100 ? __('Llegaste al límite de tu plan') : __('Vas en el :pct % de tu plan', ['pct' => $threshold]) }}

{{ __(':workspace lleva :value de :limit :metric incluidos este mes.', ['workspace' => $workspaceName, 'value' => number_format($value, 0, ',', '.'), 'limit' => number_format($limit, 0, ',', '.'), 'metric' => __('billing.metric.'.$metric)]) }}

@if ($threshold >= 100)
{{ __('No cortamos nada de golpe: todo sigue funcionando y tienes un periodo de gracia para cambiar de plan o sumar un paquete.') }}
@else
{{ __('Si crees que lo vas a superar, revisa los planes con tiempo.') }}
@endif
@endif

<x-mail::button :url="$url">
{{ $metric === \App\Domain\Billing\Usage\UsageAlerts::OWN_AI ? __('Cambiar el tope') : __('Ver mi plan y uso') }}
</x-mail::button>

{{ $brand->name }}
</x-mail::message>
