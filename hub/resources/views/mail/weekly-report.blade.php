<x-mail::message :brand="$brand ?? null">
# {{ $greeting }}

{{ $intro }}

<x-mail::table>
| {{ __('Indicador') }} | {{ __('Semana') }} | {{ __('Frente a la anterior') }} |
|:--|--:|--:|
@foreach ($numbers as $n)
| {{ $n['label'] }} | **{{ $n['value'] }}** | {{ $n['change'] ?? '—' }} |
@endforeach
</x-mail::table>

@if ($chats)
## {{ __('Lo que vendiste por tus chats') }}

{{ $chats['sales'] }}

{{ $chats['work'] }}

[{{ __('Ver tus conversaciones') }}]({{ $urls['inbox'] }})

@endif
@if ($analysis)
## {{ __('El análisis de la semana') }}

{{ $analysis }}

_{{ __('Escrito con IA') }}_

@endif
## {{ __('Qué hacer esta semana') }}

@foreach ($actions as $line)
{{ $line }}

@if ($loop->first)
<x-mail::button :url="$actionUrl">
{{ __('Hazlo ahora') }}
</x-mail::button>

@endif
@endforeach
@if ($insights !== [])
## {{ __('Otras recomendaciones') }}

@foreach ($insights as $line)
- {{ $line }}
@endforeach

[{{ __('Ver todas tus recomendaciones') }}]({{ $urls['insights'] }})

@endif
@foreach ($leads as $funnel)
## {{ count($leads) > 1 ? __('Tu embudo de leads: :name', ['name' => $funnel['name']]) : __('Tu embudo de leads') }}

<x-mail::table>
| {{ __('Etapa') }} | {{ __('Semana') }} | {{ __('Anterior') }} |
|:--|--:|--:|
@foreach ($funnel['stages'] as $s)
| {{ $s['label'] }} | **{{ $s['reached'] }}** | {{ $s['previous'] }} |
@endforeach
</x-mail::table>

@foreach ($funnel['lines'] as $line)
{{ $line }}

@endforeach
@if ($funnel['ai'])
_{{ __('Escrito con IA') }}_

@endif
[{{ __('Ver el embudo') }}]({{ $urls['leads'] }}) · [{{ __('A quién escribirle hoy') }}]({{ $urls['today'] }})

@endforeach
@if ($conversations)
## {{ __('Tus chats esta semana') }}

{{ $conversations['summary'] }}

@if ($conversations['topics'] !== [])
<x-mail::table>
| {{ __('Tema') }} | {{ __('Chats') }} | {{ __('Semana anterior') }} | {{ __('Nota') }} |
|:--|--:|--:|--:|
@foreach ($conversations['topics'] as $t)
| {{ $t['name'] }} | **{{ $t['chats'] }}** | {{ $t['previous'] }} | {{ $t['average'] ?? '—' }} |
@endforeach
</x-mail::table>

@endif
**{{ __('Qué cambió esta semana:') }}** {{ $conversations['text'] }}

@if ($conversations['ai'])
_{{ __('Escrito con IA') }}_

@endif
[{{ __('Ver el desempeño de tus chats') }}]({{ $urls['quality'] }})

@endif
[{{ __('Ver tus resultados') }}]({{ $urls['results'] }})

<x-slot:subcopy>
{{ implode(' ', $notes) }}

{{ __('¿No quieres recibir este correo?') }} [{{ __('Apágalo en Informes') }}]({{ $urls['reports'] }}).
</x-slot:subcopy>
</x-mail::message>
