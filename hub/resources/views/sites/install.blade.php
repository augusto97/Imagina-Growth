@extends('cases.layout')
@section('title', __('Pon el chat en :host', ['host' => $host]))
{{-- La página para quien maneja la web de un negocio (0.95.0, `InstallPageController`): se lee completa sin JavaScript; con él, «Copiar» y elegir sin botón. --}}
@section('style')
    <style>
        h2 { font-size: 18px; }
        /* La flecha va dibujada: la del navegador queda pegada al borde. */
        select { display: block; width: 100%; min-height: 48px; margin-top: 6px; padding: 10px 40px 10px 13px; border: 1.5px solid var(--field); border-radius: 12px; color: var(--fg); font: inherit; font-size: 16px; -webkit-appearance: none; appearance: none;
            background: linear-gradient(45deg, transparent 50%, var(--muted) 50%) calc(100% - 20px) 50% / 6px 6px no-repeat, linear-gradient(135deg, var(--muted) 50%, transparent 50%) calc(100% - 14px) 50% / 6px 6px no-repeat, var(--card); }
        .card > .pick { display: flex; flex-wrap: wrap; align-items: flex-end; margin: 14px -10px 0 0; }
        .pick > * { margin: 0 10px 10px 0; }
        .pick > div { flex: 1 1 220px; }
        .card > .steps { margin: 22px 0 0; padding: 0; list-style: none; counter-reset: paso; }
        .steps li { position: relative; min-height: 30px; padding: 3px 0 3px 42px; counter-increment: paso; }
        .steps li + li { margin-top: 12px; }
        .steps li::before { content: counter(paso); position: absolute; left: 0; top: 0; width: 30px; height: 30px; border-radius: 999px; background: var(--soft); color: var(--fg); font-weight: 700; font-size: 14.5px; line-height: 30px; text-align: center; }
        code { padding: 1px 5px; border-radius: 6px; background: var(--soft); font: 14.5px/1.5 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; overflow-wrap: anywhere; }
        .code { margin: 6px 0 0; padding: 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--soft); white-space: pre-wrap; overflow-wrap: anywhere; -webkit-user-select: all; user-select: all; }
        .code code { padding: 0; background: none; }
        .card > .list { margin: 18px 0 0; padding-left: 20px; }
        .list li + li { margin-top: 6px; }
        .note strong { display: block; }
        .note.ok, .note.warn, .note.bad { scroll-margin-top: 16px; }
        .allow { margin: 10px 0 0; }
        .allow dt { font-weight: 600; font-size: 14px; }
        .allow dd { margin: 2px 0 8px; }
        .allow code { background: transparent; padding: 0; color: inherit; }
        .js .pick .btn { display: none; }
    </style>
@endsection
@section('content')
    <div class="card">
        <h1>{{ __('Pon el chat de :business en :host', ['business' => $business, 'host' => $host]) }}</h1>
        <p class="muted">{{ __('Es una línea de código que se pega una sola vez. Con ella aparecen el chat, el botón de WhatsApp y los formularios del negocio.') }}</p>
        @if ($works && $says === null)
            <p class="note ok"><strong>{{ __('El código ya funciona en :host', ['host' => $host]) }}</strong>{{ __('Si cambias de tema o rehaces la web, vuelve a pegarlo.') }}</p>
        @endif
    </div>

    <section class="card" aria-labelledby="pasos">
        <h2 id="pasos">{{ $platform === 'other' ? __('Los pasos') : __('Los pasos en :platform', ['platform' => $guide['name']]) }}</h2>
        <form class="pick" method="get" action="{{ $path }}">
            <div>
                <label for="web">{{ __('¿Con qué está hecha la web?') }}</label>
                <select id="web" name="web">
                    @foreach ($platforms as $key => $name)
                        <option value="{{ $key }}" @selected($key === $platform)>{{ $key === 'tag_manager' ? __('Lo pongo con :name', ['name' => $name]) : ($key === 'other' ? __('Otra o hecha a la medida') : $name) }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn quiet" type="submit">{{ __('Ver estos pasos') }}</button>
        </form>
        @if ($guide['before'] !== [])
            <div class="note">
                <strong>{{ __('Antes de empezar') }}</strong>
                @if (count($guide['before']) === 1)
                    {{ \App\Domain\Sites\Web\WebGuide::html($guide['before'][0]) }}
                @else
                    <ul>
                        @foreach ($guide['before'] as $line)
                            <li>{{ \App\Domain\Sites\Web\WebGuide::html($line) }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
        <div>
            <p id="codigo-titulo"><strong>{{ __('El código') }}</strong></p>
            <pre class="code" tabindex="0" aria-labelledby="codigo-titulo"><code id="codigo">{{ $code }}</code></pre>
        </div>
        <div class="btns onlyjs">
            <button class="btn" type="button" id="copiar">{{ __('Copiar el código') }}</button>
        </div>
        <p class="sr" role="status" id="copiado"></p>
        <ol class="steps">
            @foreach ($guide['steps'] as $step)
                <li>{{ \App\Domain\Sites\Web\WebGuide::html($step) }}</li>
            @endforeach
        </ol>
        @if ($guide['after'] !== [])
            <ul class="list muted small">
                @foreach ($guide['after'] as $line)
                    <li>{{ \App\Domain\Sites\Web\WebGuide::html($line) }}</li>
                @endforeach
            </ul>
        @endif
        @if ($guide['help'] !== null)
            <p><a class="link" href="{{ $guide['help'] }}" target="_blank" rel="noopener noreferrer">{{ __('Ver la ayuda oficial de :platform', ['platform' => $guide['name']]) }}<span class="sr"> {{ __('(se abre en otra pestaña)') }}</span></a></p>
        @endif
    </section>

    <section class="card" aria-labelledby="comprobar" id="resultado">
        <h2 id="comprobar">{{ __('¿Ya lo pegaste?') }}</h2>
        @if ($wait)
            <p class="note warn" role="alert"><strong>{{ __('Espera unos minutos') }}</strong>{{ __('Ya lo comprobaste muchas veces seguidas. Vuelve a intentarlo en un rato.') }}</p>
        @elseif ($says !== null)
            <div class="note {{ ['ok' => 'ok', 'warning' => 'warn', 'error' => 'bad', 'wait' => 'warn'][$says['tone']] }}" role="status">
                <strong>{{ $says['title'] }}</strong>
                @if ($says['text'] !== null)
                    {{ \App\Domain\Sites\Web\WebGuide::html($says['text']) }}
                @endif
                @if ($says['copy'] !== [])
                    <dl class="allow">
                        @foreach ($says['copy'] as $row)
                            <dt>{{ $row['label'] }}</dt>
                            <dd><code>{{ $row['value'] }}</code></dd>
                        @endforeach
                    </dl>
                @endif
            </div>
        @else
            <p class="muted">{{ __('Miramos la web y te decimos si quedó. Puede tardar unos segundos.') }}</p>
        @endif
        <form method="post" action="{{ $path }}" id="revisar">
            @if ($chosen !== null)
                <input type="hidden" name="web" value="{{ $chosen }}">
            @endif
            <button class="btn" type="submit">{{ $says !== null ? __('Comprobar otra vez') : __('Comprobar') }}</button>
        </form>
    </section>
@endsection
@section('foot')
    <p>{{ __('¿Tienes una duda? Escríbele a quien te mandó este enlace.') }}</p>
@endsection
@section('scripts')
    <script nonce="{{ $nonce }}">
        (function () {
            var code = document.getElementById('codigo'), copy = document.getElementById('copiar'), said = document.getElementById('copiado'), web = document.getElementById('web'), form = document.getElementById('revisar');
            var label = copy.textContent;
            function done(ok) {
                copy.textContent = ok ? @json(__('Copiado')) : label;
                said.textContent = ok ? @json(__('Copiado')) : @json(__('No se pudo copiar: selecciona el código y cópialo.'));
                setTimeout(function () { copy.textContent = label; }, 2500);
            }
            function old() {
                var range = document.createRange(), all = window.getSelection();
                range.selectNodeContents(code);
                all.removeAllRanges();
                all.addRange(range);
                try { done(document.execCommand('copy')); } catch (e) { done(false); }
            }
            copy.addEventListener('click', function () {
                if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(code.textContent).then(function () { done(true); }, old); } else { old(); }
            });
            web.addEventListener('change', function () { web.form.submit(); });
            form.addEventListener('submit', function () {
                var button = form.querySelector('button');
                button.textContent = @json(__('Comprobando…'));
                setTimeout(function () { button.disabled = true; }, 0);
            });
        })();
    </script>
@endsection
