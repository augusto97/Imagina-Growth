{{-- Una cotización como la ve el cliente (0.92.0, `QuotePage`). Todo funciona con formularios de siempre; `_script` lo hace más cómodo. --}}
@extends('sales-quotes.layout')
@section('title', $number)
@php
    $can = in_array($state, ['open', 'declined'], true) && ! $preview;
    $pick = $can && $code === null; // ya firmó: lo que marcó no cambia mientras escribe el código
    $go = $code !== null ? __('Escribir el código') : __('Aceptar la cotización');
    // Una sola cosa, sin impuestos ni anticipo: el total ya está arriba y en su renglón.
    $simple = $account && count($lines) === 1 && $options === [] && $account['rows'] === [] && ! $account['saved'] && ! $account['deposit'] && ! $account['note'];
@endphp
@section('content')
    @if ($preview)
        <p class="team" role="note">@include('sales-quotes._icon', ['name' => 'eye'])<span>{{ __('Vista previa: así la va a ver tu cliente. Desde aquí no se acepta ni se paga.') }}</span></p>
    @elseif ($team)
        <p class="team" role="note">@include('sales-quotes._icon', ['name' => 'eye'])<span>{{ __('Estás viendo lo que ve tu cliente. Tu visita no cuenta como que la abrió.') }}@if ($can) {{ __('Si está contigo, puede aceptarla aquí mismo.') }}@endif</span></p>
    @endif
    @include('sales-quotes._brand')
    <div class="cols">
        <section class="intro">
            <p class="kicker">{{ $number }}@if ($sentOn) · {{ $sentOn }}@endif</p>
            <h1>{{ $title }}</h1>
            @if ($person)<p class="for">{{ __('Para :name', ['name' => $person]) }}</p>@endif
            @include('sales-quotes._status')
        </section>

        @if ($account)
            <aside class="card side sum" aria-label="{{ __('Resumen') }}">
                @if ($state === 'accepted')
                    @include('sales-quotes._pay')
                @else
                    <dl>
                        <div class="big"><dt>{{ __('Total') }}</dt><dd class="num" data-q="total" aria-live="polite">{{ $account['total'] }}</dd></div>
                        @if ($plan)<div class="pair" data-q-row="deposit" @if (! $account['deposit']) hidden @endif><dt>{{ __('Para empezar') }}</dt><dd class="num" data-q="deposit">{{ $account['deposit'] }}</dd></div>@endif
                        @if ($until && $state !== 'expired')<div class="pair"><dt>{{ __('Vale hasta') }}</dt><dd>{{ $until }}@if ($left)<small @if ($soon) class="soon" @endif>{{ $left }}</small>@endif</dd></div>@endif
                    </dl>
                    @if ($can)<a class="btn go wide" href="#aceptar">{{ $go }}</a>@endif
                @endif
                @include('sales-quotes._papers', ['class' => 'wide'])
            </aside>
        @endif

        @if ($lines !== [])
            <section class="card" aria-labelledby="t-incluye">
                <h2 id="t-incluye">{{ __('Qué incluye') }}</h2>
                <ul>
                    @foreach ($lines as $l)<li class="line">@include('sales-quotes._line')</li>@endforeach
                </ul>
            </section>
        @endif

        @if ($options !== [])
            <section class="card" aria-labelledby="t-opcional">
                <h2 id="t-opcional">{{ $lines === [] ? __('Elige lo que quieras') : __('Puedes agregar') }}</h2>
                <p class="muted">{{ $pick ? __('Márcalo y mira cómo cambia el total.') : ($can ? __('Así lo marcaste.') : __('Lo que se podía agregar.')) }}</p>
                @foreach ($options as $l)
                    <label class="opt {{ $l['chosen'] ? 'on' : '' }}">
                        <input type="checkbox" name="con[]" value="{{ $l['id'] }}" form="f-aceptar" @checked($l['chosen']) @disabled(! $pick)>
                        <span class="line">@include('sales-quotes._line')</span>
                    </label>
                @endforeach
                @if ($pick)<noscript><button class="btn quiet" style="margin-top:12px" form="f-aceptar" formmethod="get" formaction="{{ $base }}" formnovalidate>{{ __('Ver el total con lo que marqué') }}</button></noscript>@endif
            </section>
        @endif

        @if ($account && ! $simple)
            <section class="card" id="cuenta" aria-label="{{ __('La cuenta') }}">
                <div data-q="account">@include('sales-quotes._account')</div>
            </section>
        @endif

        @if ($terms)
            <section class="card" aria-labelledby="t-condiciones">
                <h2 id="t-condiciones">{{ __('Condiciones') }}</h2>
                <p class="pre">{{ $terms }}</p>
            </section>
        @endif

        @if ($accepted)@include('sales-quotes._stamp')@endif
        @if ($can)@include($code !== null ? 'sales-quotes._code' : 'sales-quotes._sign')@endif
        @unless ($preview)@include('sales-quotes._talk')@endunless
        @if ($account)<div class="narrow">@include('sales-quotes._papers', ['class' => ''])</div>@endif
    </div>

    <footer>
        <p>{{ $business }}@if ($address) · {{ $address }}@endif</p>
        @if ($reach)<p>{{ $reach }}</p>@endif
        @if ($privacyUrl)<p class="no-print"><a href="{{ $privacyUrl }}" target="_blank" rel="noopener noreferrer">{{ __('Política de datos de :business', ['business' => $business]) }}</a></p>@endif
        <p class="by">{{ __('Cotizaciones con :brand', ['brand' => $poweredBy]) }}</p>
    </footer>

    @if ($can)
        <div class="bar" data-bar>
            <span class="t"><small>{{ __('Total') }}</small><b class="num" data-q="total">{{ $account['total'] }}</b></span>
            <a class="btn" href="#aceptar">{{ $code !== null ? $go : __('Aceptar') }}</a>
        </div>
    @endif
@endsection
@section('scripts')
    @unless ($preview)@include('sales-quotes._script')@endunless
@endsection
