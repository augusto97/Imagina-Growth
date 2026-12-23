{{-- El calendario del mes con los días libres y las horas del día elegido. Funciona sin JavaScript: cada día y cada hora son enlaces (`_script` los carga sin recargar). --}}
@php
    $free = collect($weeks)->flatten(1)->filter(fn (array $d) => $d['url'] !== null)->count();
    $periods = ['morning' => __('Mañana'), 'afternoon' => __('Tarde'), 'evening' => __('Noche')];
@endphp
<div class="picker {{ $selectedDay ? 'has-times' : '' }}" id="picker" data-picker data-status="{{ $monthLabel }}: {{ trans_choice('{0} sin horarios libres|{1} :count día con horarios libres|[2,*] :count días con horarios libres', $free, ['count' => $free]) }}">
    <div class="cal">
        <div class="cal-head">
            <strong data-month tabindex="-1">{{ $monthLabel }}</strong>
            <span class="arrows">
                @if ($prevUrl)
                    <a class="arrow" href="{{ $prevUrl }}" data-nav data-dir="prev" aria-label="{{ __('Mes anterior') }}">@include('bookings._icon', ['name' => 'left'])</a>
                @else
                    <span class="arrow" aria-disabled="true">@include('bookings._icon', ['name' => 'left'])</span>
                @endif
                @if ($nextUrl)
                    <a class="arrow" href="{{ $nextUrl }}" data-nav data-dir="next" aria-label="{{ __('Mes siguiente') }}">@include('bookings._icon', ['name' => 'right'])</a>
                @else
                    <span class="arrow" aria-disabled="true">@include('bookings._icon', ['name' => 'right'])</span>
                @endif
            </span>
        </div>
        <table class="month">
            <thead><tr>@foreach ($weekdays as $w)<th scope="col">{{ $w }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach ($weeks as $week)
                    <tr>
                        @foreach ($week as $d)
                            <td>
                                @if (! $d['in'])
                                    <span class="d" aria-hidden="true"></span>
                                @elseif ($d['url'])
                                    <a class="d {{ $d['today'] ? 'today' : '' }}" href="{{ $d['url'] }}#horarios" data-nav @if ($d['selected']) aria-current="date" @endif aria-label="{{ $d['label'] }} · {{ trans_choice(':count horario libre|:count horarios libres', $d['count'], ['count' => $d['count']]) }}">{{ $d['number'] }}</a>
                                @else
                                    <span class="d {{ $d['today'] ? 'today' : '' }}" aria-label="{{ $d['label'] }} · {{ __('sin horarios') }}">{{ $d['number'] }}</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if (! empty($tooLate))
            <p class="empty">{{ $tooLate }}</p>
        @elseif ($monthEmpty)
            <p class="empty">{{ __('No hay horarios libres este mes.') }}@if ($nextUrl) <a href="{{ $nextUrl }}" data-nav>{{ __('Ver el mes siguiente') }}</a>@endif @if ($othersUrl ?? null)· <a href="{{ $othersUrl }}">{{ __('Ver las horas de los demás') }}</a>@endif</p>
        @endif
        @unless ($selectedDay)
            <p class="tz">@include('bookings._icon', ['name' => 'globe']){{ __('Horas de :zone', ['zone' => $zone]) }}</p>
        @endunless
    </div>
    @if ($selectedDay)
        <div class="times" id="horarios" tabindex="-1">
            <h3>{{ $selectedDayLabel }}</h3>
            <p class="tz">@include('bookings._icon', ['name' => 'globe']){{ __('Horas de :zone', ['zone' => $zone]) }}</p>
            <div class="times-list">
                @foreach ($periods as $p => $label)
                    @if (! empty($times[$p]))
                        <p class="period">@include('bookings._icon', ['name' => $p]){{ $label }}</p>
                        <div class="slots">
                            @foreach ($times[$p] as $s)
                                <a class="slot" href="{{ $s['url'] }}" data-slot data-when="{{ $s['full'] }}" @if (($current ?? null) === $s['value']) aria-current="true" @endif>{{ $s['label'] }}</a>
                            @endforeach
                        </div>
                    @endif
                @endforeach
            </div>
        </div>
    @endif
</div>
