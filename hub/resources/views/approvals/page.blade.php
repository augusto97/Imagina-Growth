@extends('cases.layout')
{{-- Aprobar una o varias campañas desde un enlace (0.94.0, docs/diseno/para-la-agencia.md §3). Todo es un solo formulario: funciona sin JavaScript. --}}
@php
    $many = count($rows) > 1;
    // Quien la pidió, con su panel abierto en este navegador, la ve sin botones (`LinkVisitor`).
    $form = $open > 0 && $only === null;
@endphp
@section('title', ! $many && $rows[0]['head'] !== '' ? $rows[0]['head'] : trans_choice('Aprobar una campaña|Aprobar :count campañas', count($rows), ['count' => count($rows)]))
@section('head')
    @include('approvals._og')
@endsection
@section('style')
    <style>
        .card:focus { outline: none; }
        .lead { font-size: 17px; }
        .note { display: flex; }
        .note.card > * + * { margin-top: 0; }
        .note .i { margin: 2px 10px 0 0; }
        .note:focus { outline: none; }
        .note a { display: inline-block; padding: 4px 0; }
        .tag { display: inline-block; padding: 3px 10px; border-radius: 999px; background: var(--soft); color: var(--fg); font-size: 13.5px; font-weight: 600; }
        .tag.approved { background: var(--ok-soft); color: var(--ok); }
        .tag.changes, .tag.outdated, .tag.late { background: var(--warn-soft); color: var(--warn); }

        .list { list-style: none; margin-bottom: 0; padding: 0; border-top: 1px solid var(--line); }
        .list a { display: flex; align-items: center; justify-content: space-between; min-height: 48px; padding: 8px 0; border-bottom: 1px solid var(--line); text-decoration: none; }
        .list li:last-child a { border-bottom: 0; }
        .list .what { min-width: 0; margin-right: 12px; overflow-wrap: anywhere; }
        .list .what b { display: block; font-weight: 600; }
        .list .what span { display: block; max-width: 100%; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
        .list .tag { flex: none; max-width: 45%; }

        details > summary { list-style: none; cursor: pointer; }
        details > summary::-webkit-details-marker { display: none; }
        .me > summary { display: inline-block; min-height: 40px; padding: 8px 0; }
        .me > summary u { text-underline-offset: 3px; }
        .me .field { margin-top: 4px; }

        .seen { margin-right: 0; margin-bottom: 0; margin-left: 0; }
        .seen + .seen { margin-top: 20px; }
        figcaption { margin-bottom: 8px; }
        .ver { display: block; color: var(--fg); font-size: 16px; }
        .goes { margin-top: 6px; overflow-wrap: anywhere; }

        /* El fondo y las burbujas, con los colores de WhatsApp en claro y en oscuro. */
        .wa, .sms { padding: 16px 12px; border-radius: 14px; background: #efeae2; }
        .bubble { width: fit-content; min-width: 60%; max-width: 420px; margin: 0; padding: 7px 10px 9px; border-radius: 4px 12px 12px 12px; background: #fff; color: #111b21; font-size: 15px; line-height: 1.45; overflow-wrap: anywhere; box-shadow: 0 1px 1px rgba(11, 20, 26, .13); }
        .bubble > * + * { margin-top: 6px; }
        .bubble img, .bubble video { display: block; width: 100%; max-height: 340px; margin: -3px 0 2px; border-radius: 8px; object-fit: cover; background: #dfe5e7; }
        .bubble video { object-fit: contain; background: #000; }
        .media { display: flex; align-items: center; justify-content: center; min-height: 64px; padding: 10px; border-radius: 8px; background: rgba(11, 20, 26, .07); font-size: 14px; }
        .media .i { margin-right: 8px; }
        .wa-head { font-weight: 700; }
        .wa-text, .sms .bubble { white-space: pre-wrap; }
        .wa-text code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .92em; }
        .wa-text a, .wa-btns a, .wa-btns span { color: #02689a; }
        .wa-foot { color: #5b6b75; font-size: 13.5px; }
        .wa-btns { list-style: none; max-width: 420px; margin: 3px 0 0; padding: 0; }
        .wa-btns li { margin-top: 3px; border-radius: 10px; background: #fff; box-shadow: 0 1px 1px rgba(11, 20, 26, .13); }
        .wa-btns a, .wa-btns span { display: flex; align-items: center; justify-content: center; min-height: 44px; padding: 6px 12px; font-size: 15px; font-weight: 500; text-align: center; text-decoration: none; }
        .sms { background: var(--soft); }
        .sms .bubble { background: #e2e8f0; color: #0f172a; box-shadow: none; border-radius: 4px 16px 16px 16px; }
        @media (prefers-color-scheme: dark) {
            .wa { background: #0b141a; }
            .wa .bubble, .wa-btns li { background: #202c33; color: #e9edef; }
            .media { background: rgba(255, 255, 255, .08); }
            .wa-text a, .wa-btns a, .wa-btns span { color: #53bdeb; }
            .wa-foot { color: #9fb0ba; }
            .sms .bubble { background: #2a3342; color: #f1f5f9; }
        }

        /* Un correo siempre llega en blanco. */
        .mail { border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
        .mail-head { padding: 12px 14px; border-bottom: 1px solid var(--line); background: var(--soft); overflow-wrap: anywhere; }
        .mail-head .muted { display: block; }
        .mail iframe { display: block; width: 100%; height: 460px; border: 0; background: #fff; color-scheme: light; }
        .mail.cut { position: relative; }
        .mail.cut::after { content: ""; position: absolute; right: 0; bottom: 0; left: 0; height: 64px; background: linear-gradient(rgba(255, 255, 255, 0), #fff); pointer-events: none; }
        .mail-more { margin-top: 2px; }

        .facts { margin-bottom: 0; }
        .facts div { padding: 10px 0; border-top: 1px solid var(--line); }
        .facts dt { color: var(--muted); font-size: 14px; }
        .facts dd { margin: 0; overflow-wrap: anywhere; }
        .facts dd b { display: block; font-size: 17px; font-weight: 600; }
        .facts dd span { display: block; margin-top: 2px; color: var(--muted); font-size: 14px; }
        .diff { list-style: none; margin: 8px 0 0; padding: 0; }
        .diff li { padding: 8px 0 0; overflow-wrap: anywhere; }
        .diff b { display: block; }
        .diff span { display: block; }

        .act { padding-top: 14px; border-top: 1px solid var(--line); }
        .act > * + * { margin-top: 10px; }
        .btn.yes { min-width: 180px; }
        .ask[open] { width: 100%; }
        .ask[open] > summary { margin-bottom: 12px; }
        .ask .btn:not(summary) { margin-top: 10px; }
        .ask textarea { min-height: 96px; }
        .past > summary { display: inline-flex; align-items: center; min-height: 40px; text-decoration: underline; text-underline-offset: 3px; }
        .past[open] > summary { margin-bottom: 12px; }
        .past > * + * { margin-top: 12px; }
        .quote { white-space: pre-line; overflow-wrap: anywhere; }
        @media (max-width: 379px) { .btn.yes, .ask, .ask > summary { width: 100%; } }
        @media (min-width: 620px) { .facts div { display: flex; } .facts dt { flex: none; width: 140px; padding-top: 2px; } }
    </style>
@endsection
@section('content')
    @if ($only !== null)
        <p class="preview" role="note"><b>{{ __('Así lo ve :name.', ['name' => $only['person']]) }}</b>@if ($open > 0) {{ __('Aquí solo puedes mirar, porque en este navegador está abierta la cuenta de :user. :name responde desde su celular o su computador.', ['user' => $only['account'], 'name' => $only['who']]) }}@endif</p>
    @endif
    @if ($form)<form method="post" action="{{ $self }}" novalidate data-form data-sending="{{ __('Enviando…') }}">
        {{-- Enter en «Tu nombre» no puede aprobar nada: el primer botón del formulario está apagado. --}}
        <button type="submit" disabled hidden></button>
    @endif
    @if ($done)
        <p class="note ok card" role="status" tabindex="-1" data-focus>@include('cases._icon', ['i' => 'check'])<span>{{ $done }}@if ($next) <a href="#{{ $next }}">{{ __('Ir a la que sigue') }}</a>@endif</span></p>
    @endif

    @if ($open > 0 || $many)
        <div class="card">
            <h1>{{ $open > 0 ? trans_choice('¿Apruebas esta campaña?|¿Apruebas estas :count campañas?', $open, ['count' => $open]) : __('Ya no te falta ninguna') }}</h1>
            <p class="lead">{{ $asks !== null
                ? trans_choice(':asks la preparó para :client.|:asks las preparó para :client.', count($rows), ['asks' => $asks, 'client' => $client])
                : trans_choice('Es para :client.|Son para :client.', count($rows), ['client' => $client]) }}</p>
            @if ($until !== null)
                <p>{{ $dated ? trans_choice('Responde antes del :until: sin tu aprobación no sale.|Responde antes del :until, cuando sale la primera: sin tu aprobación no salen.', $open, ['until' => $until]) : __('Puedes responder hasta el :until.', ['until' => $until]) }}</p>
            @endif
            @if ($many)
                <ol class="list">
                    @foreach ($rows as $row)
                        <li><a href="#{{ $row['anchor'] }}"><span class="what"><b>{{ $row['title'] }}</b>@if ($row['shows'])<span class="small muted">{{ $row['words'] }}</span>@endif</span><span class="tag {{ $row['state'] }}">{{ ['open' => __('Falta'), 'approved' => __('Aprobada'), 'changes' => __('Con un cambio'), 'outdated' => __('Cambió'), 'late' => __('Venció')][$row['state']] ?? __('Anulada') }}</span></a></li>
                    @endforeach
                </ol>
            @endif
            @if ($form)
                <details class="me" @if ($failed === 'name' || $name !== '') open @endif>
                    <summary>{{ __('Respondes como :name.', ['name' => $person]) }} <u>{{ __('¿No eres tú?') }}</u></summary>
                    <div class="field">
                        <label for="name">{{ __('Escribe tu nombre') }}</label>
                        <p class="hint" id="name-hint">{{ __('Queda guardado con tu respuesta.') }}</p>
                        {{-- Con qué nombre se ve esta página: es el que queda si no se escribe otro. --}}
                        <input type="hidden" name="as" value="{{ $person }}">
                        <input type="text" id="name" name="name" value="{{ $name }}" maxlength="80" autocomplete="name" aria-describedby="name-hint name-error" @if ($failed === 'name') aria-invalid="true" data-focus @endif>
                        <p class="err" id="name-error" role="alert">{{ $failed === 'name' ? $error : '' }}</p>
                    </div>
                </details>
            @endif
        </div>
    @endif

    @foreach ($rows as $row)
        @php $wait = $row['state'] === 'open'; $h = $many ? 'h2' : 'h1'; @endphp
        <section class="card" id="{{ $row['anchor'] }}" aria-labelledby="{{ $row['anchor'] }}-t" tabindex="-1">
            @if ($wait)
                @if ($many)
                    <p class="small muted">{{ __(':n de :total', ['n' => $loop->iteration, 'total' => count($rows)]) }}</p>
                @endif
                <h2 id="{{ $row['anchor'] }}-t">{{ $row['title'] }}</h2>
                @if ($row['changes'] !== [])
                    <div class="note warn"><div>
                        <b>{{ __('Esto cambió desde la última vez que la viste') }}</b>
                        <ul class="diff">
                            @foreach ($row['changes'] as $change)
                                <li><b>{{ $change['label'] }}</b>@if ($change['before'] !== null)<span>{{ __('Antes: :text', ['text' => $change['before']]) }}</span>@endif @if ($change['after'] !== null)<span>{{ $change['before'] !== null ? __('Ahora: :text', ['text' => $change['after']]) : $change['after'] }}</span>@endif</li>
                            @endforeach
                        </ul>
                    </div></div>
                @endif
                @include('approvals._campaign')
                @if ($form)<input type="hidden" name="seen[{{ $row['id'] }}]" value="{{ $row['fingerprint'] }}">@endif
                <div class="act">
                    <p class="muted" id="{{ $row['anchor'] }}-after">{{ $row['after'] }}</p>
                    @if ($form)<div class="btns">
                        <button type="submit" class="btn yes" name="do" value="approve:{{ $row['id'] }}" aria-describedby="{{ $row['anchor'] }}-after" @if ($many) aria-label="{{ __('Aprobar la :n de :total: :title', ['n' => $loop->iteration, 'total' => count($rows), 'title' => $row['title']]) }}" @endif>@include('cases._icon', ['i' => 'check']){{ __('Aprobar') }}</button>
                        <details class="ask" @if ($failed === $row['id'] || trim($comments[$row['id']] ?? '') !== '') open @endif>
                            <summary class="btn quiet" @if ($many) aria-label="{{ __('Pedir un cambio en la :n de :total: :title', ['n' => $loop->iteration, 'total' => count($rows), 'title' => $row['title']]) }}" @endif>{{ __('Pedir un cambio') }}</summary>
                            <div class="field">
                                <label for="{{ $row['anchor'] }}-c">{{ __('¿Qué quieres cambiar?') }}</label>
                                <textarea id="{{ $row['anchor'] }}-c" name="comment[{{ $row['id'] }}]" maxlength="1000" rows="3" aria-describedby="{{ $row['anchor'] }}-e" @if ($failed === $row['id']) aria-invalid="true" data-focus @endif>{{ $comments[$row['id']] ?? '' }}</textarea>
                                <p class="err" id="{{ $row['anchor'] }}-e" role="alert">{{ $failed === $row['id'] ? $error : '' }}</p>
                            </div>
                            <button type="submit" class="btn" name="do" value="change:{{ $row['id'] }}">{{ __('Enviar') }}</button>
                        </details>
                    </div>@endif
                </div>
            @else
                @if ($many)
                    <p class="small muted">{{ __(':n de :total', ['n' => $loop->iteration, 'total' => count($rows)]) }} · {{ $row['title'] }}</p>
                @endif
                <{{ $h }} id="{{ $row['anchor'] }}-t">{{ $row['head'] }}</{{ $h }}>
                @foreach ($row['says'] as $line)
                    <p class="{{ $loop->first && $row['state'] === 'changes' ? 'quote' : '' }}">{{ $line }}</p>
                @endforeach
                @if ($row['newer'])
                    <p><a class="btn" href="{{ $row['newer'] }}">{{ __('Ver la nueva') }}</a></p>
                @endif
                @if ($row['shows'])
                    <details class="past">
                        <summary>{{ $row['state'] === 'approved' ? __('Ver lo que aprobaste') : __('Ver lo que te mandaron') }}</summary>
                        @include('approvals._campaign')
                    </details>
                @endif
            @endif
        </section>
    @endforeach

    @if ($form && $open > 1)
        <div class="card">
            <h2>{{ __('¿Todas están bien?') }}</h2>
            <p class="muted">{{ __('Apruébalas de una vez.') }}</p>
            <button type="submit" class="btn yes" name="do" value="approve_all">@include('cases._icon', ['i' => 'check']){{ $open === count($rows) ? __('Aprobar las :count', ['count' => $open]) : __('Aprobar las :count que faltan', ['count' => $open]) }}</button>
        </div>
    @endif
    @if ($form)</form>@endif
@endsection
@section('scripts')
    @include('approvals._script')
@endsection
