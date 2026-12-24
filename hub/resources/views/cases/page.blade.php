@extends('cases.layout')
@php
    $error ??= null;
    $failed ??= null;
    $needed = $can['add'] && $onCustomer;
    $say = ['agregado' => __('Listo, lo agregamos a tu caso.'), 'abierto' => __('Listo, lo volvimos a abrir.'), 'calificado' => __('Gracias por calificarlo.')][$done ?? ''] ?? null;
@endphp
@section('title', __('Caso :number', ['number' => $number]).' · '.$badge['label'])
@section('style')
    <style>
        .top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; }
        .top h1 { margin-right: 12px; }
        .badge { display: inline-block; margin: 4px 0; padding: 4px 12px; border-radius: 999px; background: var(--soft); color: var(--fg); font-size: 14px; font-weight: 600; }
        .badge.wait { background: var(--warn-soft); color: var(--warn); }
        .badge.done { background: var(--ok-soft); color: var(--ok); }
        .lead { font-size: 17px; }
        .facts { margin-bottom: 0; padding: 0; }
        .facts div:first-child { border-top: 1px solid var(--line); }
        .facts div:last-child { border-bottom: 0; padding-bottom: 0; }
        .facts div { display: flex; flex-wrap: wrap; justify-content: space-between; padding: 9px 0; border-bottom: 1px solid var(--line); }
        .facts dt { margin-right: 16px; color: var(--muted); }
        .facts dd { margin: 0; font-weight: 600; }
        .note { display: flex; }
        .note .i { margin: 2px 10px 0 0; }
        .answer { padding: 2px 0 2px 16px; border-left: 4px solid var(--mark); }
        .answer > * + * { margin-top: 8px; }
        .attached { list-style: none; margin: 6px 0 0; padding: 0; }
        .attached li { display: flex; flex-wrap: wrap; align-items: center; }
        .attached a { display: inline-flex; align-items: center; min-height: 40px; margin-right: 8px; max-width: 100%; word-break: break-word; }
        .attached .i { width: 18px; height: 18px; margin-right: 6px; color: var(--muted); }

        .steps { list-style: none; margin-bottom: 0; padding: 0; }
        .steps li { position: relative; min-height: 40px; padding: 0 0 16px 38px; color: var(--muted); }
        .steps li:last-child { min-height: 0; padding-bottom: 0; }
        .steps li::before { content: ""; position: absolute; top: 2px; left: 0; width: 22px; height: 22px; border: 2px solid var(--field); border-radius: 50%; background: var(--card); }
        .steps li::after { content: ""; position: absolute; top: 26px; bottom: 2px; left: 10px; width: 2px; background: var(--line); }
        .steps li:last-child::after { display: none; }
        .steps b { display: block; color: var(--fg); font-weight: 600; }
        .steps .next b { color: var(--muted); font-weight: 500; }
        .steps .done::before, .steps .now::before { border-color: var(--mark); }
        .steps .done::before { background: var(--accent); }
        .steps .done::after { background: var(--mark); }
        .steps .i { position: absolute; top: 6px; left: 4px; width: 14px; height: 14px; color: var(--accent-fg); stroke-width: 3; }
        .steps .now::before { box-shadow: inset 0 0 0 4px var(--card), inset 0 0 0 12px var(--mark); }
        .steps .when, .steps .what { display: block; font-size: 14px; }
        .steps + h3 { padding-top: 14px; border-top: 1px solid var(--line); font-size: 15px; }
        .checks { list-style: none; margin-bottom: 0; padding: 0; }
        .steps + h3 + .checks { margin-top: 4px; }
        .checks li { display: flex; align-items: center; min-height: 36px; }
        .checks .i { margin-right: 10px; color: var(--ok); }
        .checks .dot { width: 20px; height: 20px; margin-right: 10px; flex: none; border: 2px solid var(--field); border-radius: 50%; }

        .talk { list-style: none; margin-bottom: 0; padding: 0; }
        .talk li { padding: 12px 0; border-top: 1px solid var(--line); }
        .talk li:first-child { padding-top: 0; border-top: 0; }
        .talk li:last-child { padding-bottom: 0; }
        .talk .head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; }
        .talk .head b { margin-right: 12px; font-weight: 600; }
        .talk .app b { font-weight: 500; }
        .talk .text { margin-top: 4px; }

        .url { padding: 10px 12px; border-radius: 10px; background: var(--soft); font-size: 14px; word-break: break-all; }
        form > * + * { margin-top: 16px; }
        .send > * + * { margin-top: 10px; }
        .rate { display: flex; margin: 8px 0 0; }
        .rate .btn { flex: 1; max-width: 84px; min-width: 0; min-height: 50px; padding: 0; margin-right: 8px; font-size: 18px; }
        .rate .btn:last-child { margin-right: 0; }
        .rate .btn[aria-pressed=true] { background: var(--accent); color: var(--accent-fg); border-color: var(--edge); }
        .scale { display: flex; justify-content: space-between; max-width: 452px; margin-top: 4px; }
        details > summary { list-style: none; }
        details > summary::-webkit-details-marker { display: none; }
        details[open] > summary { margin-bottom: 16px; }
        @media (min-width: 620px) {
            .wrap { max-width: 700px; }
            .steps { display: flex; }
            .steps li { flex: 1; padding: 34px 10px 0 0; }
            .steps li::after { top: 12px; right: 0; bottom: auto; left: 28px; width: auto; height: 2px; }
        }
        /* En papel no salen los fondos: el chulo va en negro sobre blanco. */
        @media print {
            .steps li::before { border-color: #000 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .steps .done::before { background: #fff; }
            .steps li::after { background: #999 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .steps .i { color: #000; }
            .badge { padding: 0; }
            .answer { border-left-color: #000; }
            .talk li, .steps li, .answer { page-break-inside: avoid; }
        }
    </style>
@endsection
@section('content')
    <section class="card">
        @if ($fresh ?? false)
            <p class="note ok" role="status">@include('cases._icon', ['i' => 'check'])<span>{{ $mailed ? __('Listo, lo recibimos. Te mandamos una copia a tu correo.') : __('Listo, lo recibimos. Este es tu número y abajo está tu enlace: guárdalo para ver la respuesta.') }}</span></p>
        @elseif ($say)
            <p class="note ok" role="status">@include('cases._icon', ['i' => 'check'])<span>{{ $say }}</span></p>
        @endif
        @if ($error)
            <p class="note bad" role="alert"><span>{{ $error }}</span></p>
        @endif
        @if ($locked ?? false)
            <p class="note warn" role="status"><span>{{ __('Un PDF que subiste está protegido. Si pide una clave para abrirse, no podremos verlo: agrega una foto o una captura.') }}</span></p>
        @endif
        <div>
            <p class="muted">{{ $kind }}</p>
            <div class="top">
                <h1>{{ __('Caso :number', ['number' => $number]) }}</h1>
                <span class="badge {{ $badge['tone'] }}">{{ $badge['label'] }}</span>
            </div>
        </div>
        <p class="lead">{{ $headline }}</p>
        @if ($cancelled)
            <p class="text">{{ $cancelled }}</p>
        @endif
        <dl class="facts">
            <div><dt>{{ __('Recibido') }}</dt><dd>{{ $received }}</dd></div>
            @if ($due)
                <div><dt>{{ __('Respuesta a más tardar') }}</dt><dd>{{ $due }}</dd></div>
            @endif
            @if ($order)
                <div><dt>{{ __('Pedido o factura') }}</dt><dd>{{ $order }}</dd></div>
            @endif
            @if ($parent)
                <div><dt>{{ __('Viene del caso') }}</dt><dd>{{ $parent }}</dd></div>
            @endif
        </dl>
        @if ($answer)
            <div class="answer">
                <h2>{{ __('Nuestra respuesta') }}</h2>
                <p class="muted small">{{ $answer['when'] }}</p>
                <p class="text">{{ $answer['text'] }}</p>
                @include('cases._attached', ['files' => $answer['files']])
            </div>
        @endif
    </section>

    @if ($can['rate'])
        <section class="card noprint" id="calificar">
            <h2>{{ $rating ? __('Lo calificaste con :rating de 5', ['rating' => $rating]) : __('¿Cómo te atendimos?') }}</h2>
            <form method="post" action="{{ $self }}/calificar">
                <div class="rate" role="group" aria-label="{{ __('De 1 a 5') }}">
                    @for ($i = 1; $i <= 5; $i++)
                        <button type="{{ $preview ? 'button' : 'submit' }}" name="rating" value="{{ $i }}" class="btn quiet" aria-pressed="{{ $rating === $i ? 'true' : 'false' }}" aria-label="{{ __(':rating de 5', ['rating' => $i]) }}">{{ $i }}</button>
                    @endfor
                </div>
                <p class="scale muted small" aria-hidden="true"><span>{{ __('Muy mal') }}</span><span>{{ __('Muy bien') }}</span></p>
            </form>
            @if ($can['reopen'])
                <details id="reabrir"{{ $failed && $error ? ' open' : '' }}>
                    <summary class="btn quiet">{{ __('No quedó resuelto') }}</summary>
                    @include('cases._write', ['action' => 'reabrir', 'ask' => __('¿Qué faltó?'), 'need' => __('Cuéntanos qué faltó.'), 'button' => __('Volver a abrirlo')])
                </details>
                <p class="muted small">{{ __('Puedes volver a abrirlo hasta el :day.', ['day' => $until]) }}</p>
            @endif
        </section>
    @endif

    @if ($needed)
        @include('cases._add')
    @endif
    @if ($fresh ?? false)
        @include('cases._keep')
    @endif

    @if ($steps !== [])
        <section class="card">
            <h2>{{ __('En qué va') }}</h2>
            <ol class="steps">
                @foreach ($steps as $step)
                    <li class="{{ $step['state'] }}" @if ($step['state'] === 'now') aria-current="step" @endif>
                        @if ($step['state'] === 'done')@include('cases._icon', ['i' => 'check'])@endif
                        <b>{{ $step['label'] }}@if ($step['state'] === 'done')<span class="sr"> ({{ __('listo') }})</span>@endif</b>
                        @if ($step['when'])<span class="when">{{ $step['when'] }}</span>@endif
                        @if ($step['note'])<span class="what">{{ $step['note'] }}</span>@endif
                    </li>
                @endforeach
            </ol>
            @if ($list !== [])
                <h3>{{ $listTitle }}</h3>
                <ul class="checks">
                    @foreach ($list as $item)
                        <li>@if ($item['when'])@include('cases._icon', ['i' => 'check'])@else<span class="dot"></span>@endif<span>{{ $item['label'] }}@if ($item['when'])<span class="sr"> ({{ __('listo') }})</span> <span class="muted small">{{ $item['when'] }}</span>@endif</span></li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    <section class="card">
        <h2>{{ __('Lo que ha pasado') }}</h2>
        <ol class="talk">
            @foreach ($talk as $item)
                <li class="{{ $item['who'] }}">
                    <p class="head"><b>{{ $item['title'] }}</b> <span class="muted small">{{ $item['when'] }}</span></p>
                    @if ($item['text'])<p class="text">{{ $item['text'] }}</p>@endif
                    @include('cases._attached', ['files' => $item['files']])
                </li>
            @endforeach
        </ol>
    </section>

    @if ($can['add'] && ! $needed)
        @include('cases._add')
    @endif
    @if ($can['again'])
        <section class="card noprint" id="otro">
            <div>
                <h2>{{ __('¿Volvió a pasar o falta algo?') }}</h2>
                <p class="muted">{{ __('Este caso ya se cerró. Abre otro: queda unido a este y no tienes que contar todo de nuevo.') }}</p>
            </div>
            @include('cases._write', ['action' => 'otro', 'ask' => __('¿Qué pasó?'), 'need' => __('Cuéntanos qué pasó.'), 'button' => __('Abrir otro caso')])
        </section>
    @endif
    @unless ($fresh ?? false)
        @include('cases._keep')
    @endunless
    <p class="paper">{{ __('Este caso en internet:') }} {{ $url }}</p>
@endsection
@section('foot')
    @include('cases._foot', ['lost' => false])
@endsection
@section('scripts')
    @unless ($preview)
        @include('cases._script')
    @endunless
@endsection
